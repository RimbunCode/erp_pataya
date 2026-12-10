<?php

namespace Tests\Feature\Finances\Closing;

use App\Enums\RateType;
use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileAccount;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 6 (putaran perbaikan review): sisi HTTP revaluasi kurs untuk piutang/utang sungguhan: kode dokumen
 * dan nama pihak hanya bagi yang boleh `select` modulnya, pengguna berbatas cabang hanya melihat ringkasan dan ditolak
 * saat posting/pembalikan (U-6-33), peran belum dipetakan dan kunci posting ganda menjadi galat bisnis (bukan 500), dan
 * pembalikan lewat halaman Jurnal untuk jurnal revaluasi yang butuh izin `post` FxRevaluation.
 */
class FxRevaluationAccessTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $unrealizedGain;
    private Account $unrealizedLoss;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutVite();
        $this->setUpSettlement();
        $this->enableSettlement();
        foreach ([FxRevaluation::class, FiscalYear::class, FiscalPeriod::class] as $model) {
            $model::initPermissions();
        }
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));

        $this->unrealizedGain = $this->makeAccount('4900', 'Untung Kurs Belum Terealisasi', 'income', 'credit');
        $this->unrealizedLoss = $this->makeAccount('5900-U', 'Rugi Kurs Belum Terealisasi', 'expense', 'debit');
        $profile              = PostingProfile::query()->where('status', PostingProfile::STATUS_ACTIVE)->firstOrFail();
        foreach (['unrealized_fx_gain' => $this->unrealizedGain, 'unrealized_fx_loss' => $this->unrealizedLoss] as $role => $account) {
            PostingProfileAccount::forceCreate(['posting_profile_id' => $profile->id, 'role' => $role, 'account_id' => $account->id]);
        }
        app(FiscalPeriodService::class)->generateYear(2026);
    }

    /**
     * @param  array<class-string, list<string>>  $grants  izin per model (FxRevaluation, Journal, Sales Invoice, ...)
     */
    private function actingWith(array $grants): static {
        $this->revokeAllRoles($this->user);
        foreach ($grants as $model => $permissions) {
            $this->grantModelPermissions($this->user, $model, $permissions);
        }
        $this->flushSession();

        return $this->withCookie('lang', 'en')->actingAs($this->user);
    }

    private function period(): FiscalPeriod {
        return FiscalPeriod::query()->where('name', '2026-01')->firstOrFail();
    }

    private function closingRate(): void {
        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
    }

    /**
     * Pengguna menjadi berbatas cabang (tanpa afiliasi cabang) dan cache batas cabangnya dibersihkan.
     */
    private function limitToBranch(): void {
        $this->user->branches()->detach();
        BranchScopeCache::forget();
        $this->app->forgetInstance(FinanceBranchAccess::class);
    }

    /** Baris tanpa jumlah asing yang merujuk `$invoice` pada akun piutang: dokumen tidak dapat direvaluasi. */
    private function untracedLine(SalesInvoice $invoice): void {
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-01-20 05:00:00', 'UTC'),
            lines: [new JournalLineDraft($this->receivable->id, credit: '1.00'), new JournalLineDraft($this->difference->id, debit: '1.00')],
            postingKey: 'tes:stray',
            sourceType: $invoice->getMorphClass(),
            sourceId: $invoice->id,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function previewProps(): array {
        return $this->get(route('fxRevaluations.index') . '?period=' . $this->period()->id)->assertOk()->viewData('page')['props']['preview'];
    }

    // ------------------------------------------------------------------ kode dokumen dan nama pihak (M-3)

    public function test_document_codes_and_party_names_need_select_on_their_own_modules(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $bill    = $this->bookedPurchaseInvoice(500, '15500');
        $this->closingRate();

        $this->actingWith([FxRevaluation::class => ['select', 'read']]);
        $positions = collect($this->previewProps()['positions'])->keyBy('kind');
        $this->assertSame([null, null], [$positions['receivable']['document'], $positions['receivable']['party']]);
        $this->assertSame([null, null], [$positions['payable']['document'], $positions['payable']['party']]);
        $this->assertSame('1200 - Piutang Usaha', $positions['receivable']['account'], 'Akun tetap tampil: bukan data pihak atau dokumen.');

        // Hanya modul Sales Invoice dan pelanggan: piutang terbuka, utang tetap tertutup.
        $this->actingWith([FxRevaluation::class => ['select', 'read'], SalesInvoice::class => ['select'], Customer::class => ['select']]);
        $positions = collect($this->previewProps()['positions'])->keyBy('kind');
        $this->assertSame($invoice->code, $positions['receivable']['document']);
        $this->assertNotNull($positions['receivable']['party']);
        $this->assertSame([null, null], [$positions['payable']['document'], $positions['payable']['party']]);

        $this->actingWith([FxRevaluation::class => ['select', 'read'], PurchaseInvoice::class => ['select'], Supplier::class => ['select']]);
        $positions = collect($this->previewProps()['positions'])->keyBy('kind');
        $this->assertSame([null, null], [$positions['receivable']['document'], $positions['receivable']['party']]);
        $this->assertSame($bill->code, $positions['payable']['document']);
        $this->assertNotNull($positions['payable']['party']);
    }

    public function test_non_revaluable_rows_hide_document_and_party_from_branch_limited_users(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->untracedLine($invoice);
        $this->closingRate();

        $grants = [FxRevaluation::class => ['select', 'read'], SalesInvoice::class => ['select'], Customer::class => ['select']];
        $this->actingWith($grants);
        $row = $this->previewProps()['non_revaluable'][0];
        $this->assertSame(['receivable', 'lines_without_foreign', $invoice->code], [$row['kind'], $row['reason'], $row['document']]);
        $this->assertNotNull($row['party']);

        $this->limitToBranch();
        $preview = $this->actingWith($grants)->previewProps();
        $this->assertFalse($preview['detail_visible']);
        $this->assertNull($preview['positions']);
        $this->assertSame(['receivable', 'lines_without_foreign', null, null], [$preview['non_revaluable'][0]['kind'], $preview['non_revaluable'][0]['reason'], $preview['non_revaluable'][0]['document'], $preview['non_revaluable'][0]['party']]);
        $this->assertSame('1200 - Piutang Usaha', $preview['non_revaluable'][0]['account']);
    }

    // ------------------------------------------------------------------ batas cabang pada posting dan pembalikan (U-6-33)

    public function test_branch_limited_users_are_refused_on_the_server_when_posting_or_reversing(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate();
        $period      = $this->period();
        $fingerprint = $this->actingWith([FxRevaluation::class => ['select', 'read', 'post']])->previewProps()['fingerprint'];
        $revaluation = app(FxRevaluationService::class)->post($period, $this->user);
        $this->assertTrue($this->get(route('fxRevaluations.index'))->viewData('page')['props']['canPost']);

        $this->limitToBranch();
        $this->actingWith([FxRevaluation::class => ['select', 'read', 'post']]);
        $this->assertFalse($this->get(route('fxRevaluations.index'))->viewData('page')['props']['canPost'], 'Tombol hanya kemudahan; server memeriksa.');
        $this->post(route('fxRevaluations.post', $period->id), ['fingerprint' => $fingerprint])->assertForbidden();
        $this->post(route('fxRevaluations.reverse', $revaluation->id), ['reason' => 'koreksi'])->assertForbidden();
        $this->assertSame(FxRevaluation::STATUS_POSTED, $revaluation->fresh()->status);
        $this->assertSame(1, FxRevaluation::query()->count());
    }

    // ------------------------------------------------------------------ galat bisnis, bukan 500 (I-1, I-2)

    public function test_unmapped_roles_are_reported_as_a_validation_error_when_posting_directly(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate();
        $period = $this->period();
        $this->actingWith([FxRevaluation::class => ['select', 'read', 'post']]);
        PostingProfileAccount::query()->whereIn('role', ['unrealized_fx_gain', 'unrealized_fx_loss'])->forceDelete();

        $this->post(route('fxRevaluations.post', $period->id), ['fingerprint' => str_repeat('a', 64)])->assertSessionHasErrors('revaluation')->assertRedirect();
        $this->assertSame(0, FxRevaluation::query()->count());
    }

    public function test_a_duplicate_posting_key_is_reported_as_already_posted(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate();
        $period = $this->period();
        $this->actingWith([FxRevaluation::class => ['select', 'read', 'post']]);
        $fingerprint = $this->previewProps()['fingerprint'];
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-01-31 05:00:00', 'UTC'),
            [new JournalLineDraft($this->difference->id, debit: '1.00'), new JournalLineDraft($this->unrealizedGain->id, credit: '1.00')],
            postingKey: "fx_revaluation:{$period->id}:all:1",
        ));

        $response = $this->post(route('fxRevaluations.post', $period->id), ['fingerprint' => $fingerprint]);

        $response->assertSessionHasErrors('revaluation');
        $this->assertSame(__('finances/fxRevaluation.errors.already_posted', ['period' => '2026-01']), session('errors')->first('revaluation'));
        $this->assertSame(0, FxRevaluation::query()->count());
    }

    // ------------------------------------------------------------------ pembalikan lewat halaman Jurnal (keputusan 7 Desember 2026)

    /**
     * Revaluasi Januari diposting, lalu waktu maju ke hari pembalik.
     */
    /**
     * @param  Branch|null  $invoiceBranch  cabang pembuat faktur; jurnal revaluasi dengan posisi satu cabang ikut bercabang itu (Finance G1b), bukan lagi tanpa cabang
     */
    private function postedRevaluationJournal(?Branch $invoiceBranch = null): Journal {
        $main = $this->branch;
        if ($invoiceBranch !== null) {
            $this->branch = $invoiceBranch;
        }
        try {
            $this->bookedSalesInvoice(1000, '15500');
        } finally {
            $this->branch = $main;
        }
        $this->closingRate();
        $this->grantModelPermissions($this->user, FxRevaluation::class, ['post']);
        $journal = app(FxRevaluationService::class)->post($this->period(), $this->user)->journal;
        $this->travelTo(CarbonImmutable::parse('2026-02-03 10:00:00', 'UTC'));

        return $journal;
    }

    // Catatan: Laravel menyimpan instance controller pada rute selama satu test, jadi izin yang dibaca konstruktor tidak
    // berubah di antara dua request ke rute yang sama; tiap kombinasi izin karena itu menjadi satu test tersendiri.

    public function test_reversing_a_revaluation_journal_needs_the_fx_revaluation_post_permission_besides_journal_reverse(): void {
        $journal = $this->postedRevaluationJournal();

        $this->actingWith([Journal::class => ['select', 'read', 'reverse']]);
        $this->assertFalse($this->get(route('journals.show', $journal))->assertOk()->viewData('page')['props']['canReverse'], 'Tombol tersembunyi.');
        $this->post(route('journals.reverse', $journal), ['reason' => 'koreksi'])->assertForbidden();

        $this->assertSame('posted', $journal->fresh()->status);
        $this->assertSame(0, Journal::query()->whereNotNull('reverses_journal_id')->count());
    }

    public function test_the_fx_revaluation_post_permission_alone_does_not_open_the_journal_reversal(): void {
        $journal = $this->postedRevaluationJournal();

        $this->actingWith([FxRevaluation::class => ['select', 'read', 'post'], Journal::class => ['select', 'read']]);
        $this->post(route('journals.reverse', $journal), ['reason' => 'koreksi'])->assertForbidden();

        $this->assertSame('posted', $journal->fresh()->status);
    }

    public function test_a_branch_limited_user_holding_both_permissions_cannot_reverse_a_revaluation_journal(): void {
        // Sejak G1b jurnal revaluasi satu cabang bercabang itu. Pengguna berbatas cabang yang terafiliasi ke cabang biasa itu
        // melihat jurnalnya, tetapi tetap tidak boleh membaliknya (izin `post` revaluasi mensyaratkan tanpa batas cabang).
        $other   = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $journal = $this->postedRevaluationJournal($other);
        $this->user->branches()->sync([$other->id]);
        $this->user->forceFill(['default_branch_id' => $other->id])->save();
        BranchScopeCache::forget();
        $this->app->forgetInstance(FinanceBranchAccess::class);

        $this->actingWith([FxRevaluation::class => ['select', 'read', 'post'], Journal::class => ['select', 'read', 'reverse']]);
        $this->assertFalse(app(FxRevaluationService::class)->mayPost($this->user));
        $this->post(route('journals.reverse', $journal), ['reason' => 'koreksi'])->assertForbidden();

        $this->assertSame('posted', $journal->fresh()->status);
    }

    /**
     * Finance G1b, Requirement 8.1 dan 8.2: jurnal revaluasi yang bercabang hanya terlihat oleh cabangnya, seperti jurnal
     * otomatis lain (SEC-17), sehingga pengguna cabang lain dijawab 404 sebelum pemeriksaan izin dan jurnalnya tidak berubah.
     */
    public function test_a_user_of_another_branch_gets_not_found_for_a_branch_revaluation_journal(): void {
        $owner   = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $journal = $this->postedRevaluationJournal($owner);
        $other   = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->user->branches()->sync([$other->id]);
        $this->user->forceFill(['default_branch_id' => $other->id])->save();
        BranchScopeCache::forget();
        $this->app->forgetInstance(FinanceBranchAccess::class);

        $this->actingWith([FxRevaluation::class => ['select', 'read', 'post'], Journal::class => ['select', 'read', 'reverse']]);
        $this->post(route('journals.reverse', $journal), ['reason' => 'koreksi'])->assertNotFound();

        $this->assertSame('posted', $journal->fresh()->status);
    }

    public function test_a_user_holding_both_permissions_without_a_branch_limit_reverses_a_revaluation_journal(): void {
        $journal = $this->postedRevaluationJournal();

        $this->actingWith([FxRevaluation::class => ['select', 'read', 'post'], Journal::class => ['select', 'read', 'reverse']]);
        $this->assertTrue($this->get(route('journals.show', $journal))->assertOk()->viewData('page')['props']['canReverse']);
        $this->post(route('journals.reverse', $journal), ['reason' => 'koreksi'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('reversed', $journal->fresh()->status);
        // Penyamaan status revaluasi (tanpa jurnal pembalik baru) terjadi pada pemrosesan revaluasi berikutnya.
        $this->assertSame(1, app(FxRevaluationService::class)->autoReverseDue(now()));
        $this->assertSame(FxRevaluation::STATUS_REVERSED, FxRevaluation::query()->sole()->status);
        $this->assertSame(1, Journal::query()->whereNotNull('reverses_journal_id')->count(), 'Tanpa jurnal pembalik kedua.');
    }

    public function test_an_ordinary_journal_is_still_reversed_with_the_journal_reverse_permission_only(): void {
        $journal = app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-01-09 05:00:00', 'UTC'),
            [new JournalLineDraft($this->difference->id, debit: '5.00'), new JournalLineDraft($this->cash->id, credit: '5.00')],
        ));

        $this->actingWith([Journal::class => ['select', 'read', 'reverse']]);
        $this->post(route('journals.reverse', $journal), ['reason' => 'koreksi'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('reversed', $journal->fresh()->status);
    }
}
