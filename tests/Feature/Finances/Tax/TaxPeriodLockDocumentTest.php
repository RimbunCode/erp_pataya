<?php

namespace Tests\Feature\Finances\Tax;

use App\Enums\FormStatus;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Exceptions\Finances\TaxPeriodLockedException;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\LanguageMiddleware;
use App\Listeners\Finances\Ledger\PostSalesInvoiceGeneralLedger;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileRule;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Finances\TaxRuleVersion;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Posting\PostingProfileService;
use App\Services\Finances\Tax\TaxPeriodLockService;
use App\Services\Finances\Tax\TaxRuleVersionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 12 (Requirement 11.3, 11.7): kunci masa pajak pada posting dokumen sungguhan lewat engine
 * (Sales Invoice ber-PPN), jurnal pembalik, akun PPN lewat aturan bersyarat dan peran `tax_input`, serta bentuk galat
 * untuk pengguna. Hari uji 11 Desember 2026.
 */
class TaxPeriodLockDocumentTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $taxOutput;
    private Account $taxInput;
    private Tax $tax;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, SalesInvoice::class, FiscalYear::class, FiscalPeriod::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class]);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 09:00:00', 'UTC'));
        app(FiscalPeriodService::class)->generateYear(2026);

        $receivable      = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $revenue         = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->taxOutput = $this->makeAccount('2300', 'PPN Keluaran', 'liability', 'credit');
        $this->taxInput  = $this->makeAccount('1300', 'PPN Masukan', 'asset', 'debit');

        $profiles = app(PostingProfileService::class);
        $profiles->activate($profiles->createDraft('Profil kunci pajak', '2020-01-01', null, [
            'receivable' => $receivable->id,
            'revenue'    => $revenue->id,
            'tax_output' => $this->taxOutput->id,
        ]));

        app(SettingsService::class)->updateInternal(FinanceSetting::class, ['tax_split_from' => ['sales_invoice' => '2026-01-01', 'purchase_invoice' => null]]);

        $this->tax = Tax::query()->create(['name' => 'PPN 12', 'rate' => 12, 'category' => Tax::CATEGORY_PPN_STANDARD, 'is_creditable' => true]);
        app(TaxRuleVersionService::class)->createInitialVersion($this->tax);

        $this->switchPeriodEnforcement(true);
        $locker = User::factory()->create();
        $this->grantFiscalPeriodPermissions($locker, ['lock_tax_period']);
        app(TaxPeriodLockService::class)->change('2026-12-05', null, $locker);
    }

    private function salesInvoice(string $date): SalesInvoice {
        $invoice = SalesInvoice::factory()->create(['date' => $date, 'branch_id' => $this->branch->id, 'status' => [FormStatus::SUBMITTED]]);
        $version = $this->tax->fresh()->ruleVersions()->first() ?? null;
        SalesInvoiceItem::factory()->create([
            'sales_invoice_id'    => $invoice->id,
            'quantity'            => 1,
            'price'               => 1_000_000,
            'tax_id'              => $this->tax->getKey(),
            'tax_rate'            => 12,
            'tax_rule_version_id' => TaxRuleVersion::query()->where('tax_id', $this->tax->getKey())->value('id'),
        ]);
        GlPostingStatus::create(['referenceable_type' => SalesInvoice::class, 'referenceable_id' => $invoice->id, 'status' => FormStatus::PENDING]);

        return $invoice->fresh();
    }

    private function postInvoice(SalesInvoice $invoice): void {
        $total = (float) $invoice->items()->get()->sum(fn ($item): float => (float) $item->basic_amount - (float) $item->discount_amount + (float) $item->tax_amount);
        $date  = app(FiscalPeriodService::class)->bookingDate($invoice->date);
        (new PostSalesInvoiceGeneralLedger)->handle(new SalesInvoiceGeneralLedgerPostingRequested($invoice, $total, false, $date, null, null));
    }

    public function test_posting_a_vat_invoice_dated_in_the_locked_period_is_refused_with_nothing_saved(): void {
        $invoice = $this->salesInvoice('2026-12-03');

        try {
            $this->postInvoice($invoice);
            $this->fail('Posting pada masa terkunci harus ditolak.');
        } catch (TaxPeriodLockedException $e) {
            $this->assertStringContainsString('locked tax period', $e->getMessage());
        }

        $this->assertSame(0, Journal::query()->count());
    }

    public function test_the_same_invoice_dated_after_the_lock_posts_normally(): void {
        $this->postInvoice($this->salesInvoice('2026-12-08'));

        $this->assertSame(1, Journal::query()->count());
        $this->assertTrue(GeneralLedger::query()->where('account_id', $this->taxOutput->id)->exists());
    }

    public function test_a_reversal_of_a_vat_journal_is_refused_on_or_before_the_lock_and_allowed_after_it(): void {
        $journal = null;
        $this->postInvoice($this->salesInvoice('2026-12-08'));
        $journal = Journal::query()->firstOrFail();

        try {
            app(JournalReversalService::class)->reverse($journal, CarbonImmutable::parse('2026-12-04', 'UTC'), 'koreksi');
            $this->fail('Pembalik bertanggal masa terkunci harus ditolak.');
        } catch (TaxPeriodLockedException) {
            $this->assertNull(Journal::query()->whereKey($journal->id)->value('reversed_by_journal_id'));
        }

        $reversal = app(JournalReversalService::class)->reverse($journal, CarbonImmutable::parse('2026-12-09', 'UTC'), 'koreksi');
        $this->assertSame($journal->id, $reversal->reverses_journal_id);
        $this->assertSame(2, Journal::query()->count());
    }

    public function test_input_vat_accounts_mapped_through_conditional_rules_count_as_vat_accounts(): void {
        $this->assertSame([$this->taxOutput->id], $this->taxAccountIds());

        $ruleAccount = $this->makeAccount('1310', 'PPN Masukan Khusus', 'asset', 'debit');
        PostingProfileRule::forceCreate([
            'posting_profile_id' => PostingProfile::query()->sole()->id,
            'role'               => 'tax_input',
            'account_id'         => $ruleAccount->id,
            'priority'           => 10,
        ]);

        // Instans baru: hasil dibaca ulang dari database (cache hidup per instance).
        $this->assertEqualsCanonicalizing([$this->taxOutput->id, $ruleAccount->id], $this->taxAccountIds());
    }

    /**
     * @return list<string>
     */
    private function taxAccountIds(): array {
        return array_values(app()->make(TaxPeriodLockService::class)->taxAccountIds());
    }

    public function test_the_refusal_reaches_the_user_as_a_validation_error_not_a_server_error(): void {
        Route::middleware('web')->get('/__tax-lock-probe', fn () => throw TaxPeriodLockedException::locked('2026-12-03', '2026-12-05'));

        $this->actingAs($this->user)->getJson('/__tax-lock-probe')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
    }

    public function test_approving_a_vat_invoice_dated_in_the_locked_period_rolls_back_with_a_validation_error(): void {
        $invoice = $this->salesInvoice('2026-12-03');
        $invoice->forceFill(['status' => [FormStatus::NEED_APPROVAL], 'created_by_id' => User::factory()->create()->id])->saveQuietly();

        $role = Role::create(['name' => 'Approver Faktur', 'description' => '']);
        DB::table('user_role')->insert(['user_id' => $this->user->id, 'role_id' => $role->id, 'created_at' => now(), 'updated_at' => now()]);
        $schemeId = (string) str()->ulid();
        DB::table('approval_schemes')->insert([
            'id'         => $schemeId, 'name' => 'Skema Sales Invoice', 'permission_id' => DB::table('permissions')->where('model', SalesInvoice::class)->value('id'),
            'name_model' => 'SalesInvoice', 'model' => SalesInvoice::class, 'is_active' => 1, 'is_example' => 0, 'trigger_on' => 'submit',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('approval_scheme_steps')->insert([
            'id'                => (string) str()->ulid(), 'sequence' => 0, 'approval_scheme_id' => $schemeId, 'approver_type' => 'role',
            'approverable_type' => Role::class, 'approverable_id' => $role->id, 'is_advanced' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Pengaju bukan approver, supaya langkahnya tidak disetujui otomatis.
        $this->actingAs(User::findOrFail($invoice->created_by_id));
        $instance = ApprovalInstance::makeInstance($invoice);
        $step     = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->firstOrFail();
        $level    = DB::transactionLevel();

        $decide = fn () => $this->actingAs($this->user)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $step->id), ['decision' => 'approve']);

        $decide()->assertStatus(422)->assertJsonValidationErrors(['date']);

        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame(FormStatus::PENDING->value, $step->fresh()->status->value);
        $this->assertContains(FormStatus::NEED_APPROVAL, $invoice->fresh()->status);
        $this->assertSame(0, Journal::query()->count());

        // Kunci dimajukan mundur (dilepas): approve ulang berhasil dan jurnal terbentuk.
        $locker = User::factory()->create();
        $this->grantFiscalPeriodPermissions($locker, ['lock_tax_period']);
        app(TaxPeriodLockService::class)->change(null, 'uji', $locker);
        $decide()->assertRedirect();
        $this->assertSame(1, Journal::query()->count());
    }
}