<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalScheme;
use App\Models\Core\Branch;
use App\Models\Finances\ExchangeRate;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Sales\Customer;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Core\BranchAccess;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\OpenDocumentList;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentRateOverride;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Antarmuka alokasi pembayaran lewat HTTP (Finance Fase 4, Task 10; Requirement 11): tagihan terbuka, pratinjau,
 * draft pembayaran dengan baris alokasi, aksi uang muka/kredit dan pembaliknya, panel, override kurs, serta penolakan
 * izin dan cabang (keputusan pemilik produk 4 Desember 2026, UI-1 dan UI-2) pada tiap endpoint.
 */
class PaymentAllocationHttpTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const FULL = ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'submit' => true, 'cancel' => true];

    private Branch $otherBranch;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->otherBranch = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);
    }

    // ---- Tagihan terbuka ------------------------------------------------------------------------------------------

    public function test_open_documents_show_invoice_currency_and_base_values_with_a_party_total(): void {
        $this->enableSettlement();
        $usd = $this->bookedSalesInvoice(100, '15500');
        $idr = $this->bookedSalesInvoice(700, null, null);

        $response = $this->http()->getJson($this->openDocumentsUrl(['currency' => 'IDR']))->assertOk();

        $documents = collect($response->json('documents'))->keyBy('id');
        $this->assertSame(['USD', '100.0000', '1550000.0000', true, true], [
            $documents[$usd->id]['currency_code'], $documents[$usd->id]['outstanding'], $documents[$usd->id]['outstanding_base'],
            $documents[$usd->id]['supported'], $documents[$usd->id]['requires_payment_amount'],
        ]);
        $this->assertSame(['IDR', '700.0000', false], [$documents[$idr->id]['currency_code'], $documents[$idr->id]['outstanding'], $documents[$idr->id]['requires_payment_amount']]);
        $response->assertJsonPath('base_currency', 'IDR')
            ->assertJsonPath('total_outstanding_base', '1550700.0000')
            ->assertJsonPath('balance_base', '1550700.0000');
    }

    public function test_open_documents_hide_other_branches_returns_and_unposted_invoices(): void {
        $this->enableSettlement();
        $mine  = $this->bookedSalesInvoice(700, null, null);
        $other = $this->moveToBranch($this->bookedSalesInvoice(500, null, null), $this->otherBranch);
        $draft = $this->makeUnpaidSalesInvoice(100);
        DB::table('sales_invoices')->where('id', $draft->id)->update(['customer_id' => $this->customerId, 'status' => json_encode(['draft'])]);

        $all = $this->http()->getJson($this->openDocumentsUrl())->assertOk();
        $this->assertEqualsCanonicalizing([$mine->id, $other->id], array_column($all->json('documents'), 'id'));

        $limited = $this->http(user: $this->branchUserWithDefault($this->otherBranch))->getJson($this->openDocumentsUrl())->assertOk();
        $this->assertSame([$other->id], array_column($limited->json('documents'), 'id'));
        // Saldo buku besar mencakup semua cabang, jadi tidak diberikan.
        $limited->assertJsonPath('balance_base', null)->assertJsonPath('total_outstanding_base', '500.0000');

        // Tanpa `across_branches` (dialog uang muka) cabang aktif tetap berlaku, karena aksinya memeriksa cabang aktif.
        $selected = $this->http(session: ['currentBranch' => $this->otherBranch->id])->getJson($this->openDocumentsUrl())->assertOk();
        $this->assertSame([$other->id], array_column($selected->json('documents'), 'id'));
    }

    // ---- Form Payment Entry mengikuti aturan "dapat menjangkau" (keputusan pemilik produk 11 Desember 2026) --------------

    /**
     * @return array{0: Branch, 1: Branch, 2: Branch} cabang aktif pengguna, cabang kedua miliknya, cabang yang bukan miliknya
     */
    private function reachBranches(): array {
        return [Branch::create(['name' => 'Cabang Aktif', 'code' => 'CK']), $this->otherBranch, Branch::create(['name' => 'Cabang Asing', 'code' => 'CA'])];
    }

    public function test_the_payment_form_lists_open_invoices_of_every_reachable_branch(): void {
        $this->enableSettlement();
        [$active, $second, $foreign] = $this->reachBranches();
        $inActive                    = $this->moveToBranch($this->bookedSalesInvoice(100, null, null), $active);
        $inSecond                    = $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $second);
        $inForeign                   = $this->moveToBranch($this->bookedSalesInvoice(400, null, null), $foreign);
        $owner                       = $this->branchOwner($active, $second);

        $response = $this->http(user: $owner, session: ['currentBranch' => $active->id])->getJson($this->openDocumentsUrl(['across_branches' => 1]))->assertOk();

        $documents = collect($response->json('documents'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$inActive->id, $inSecond->id], $documents->keys()->all());
        $this->assertNotContains($inForeign->id, $documents->keys()->all());
        $this->assertSame([$second->id, 'Cabang Lain'], [$documents[$inSecond->id]['branch_id'], $documents[$inSecond->id]['branch_name']]);
        // Total hanya cabang yang dapat dijangkau; saldo buku besar mencakup semua cabang sehingga tidak diberikan.
        $response->assertJsonPath('total_outstanding_base', '300.0000')->assertJsonPath('balance_base', null);

        // Cabang yang dinonaktifkan tidak lagi dapat dijangkau.
        $second->forceFill(['is_disabled' => true])->save();
        $afterDisable = $this->http(user: $owner, session: ['currentBranch' => $active->id])->getJson($this->openDocumentsUrl(['across_branches' => 1]))->assertOk();
        $this->assertSame([$inActive->id], array_column($afterDisable->json('documents'), 'id'));
    }

    public function test_the_payment_form_of_the_main_branch_user_lists_every_branch_even_when_a_normal_branch_is_active(): void {
        $this->enableSettlement();
        $mine  = $this->bookedSalesInvoice(700, null, null);
        $other = $this->moveToBranch($this->bookedSalesInvoice(500, null, null), $this->otherBranch);

        $response = $this->http(session: ['currentBranch' => $this->otherBranch->id])->getJson($this->openDocumentsUrl(['across_branches' => 1]))->assertOk();

        $this->assertEqualsCanonicalizing([$mine->id, $other->id], array_column($response->json('documents'), 'id'));
        $response->assertJsonPath('total_outstanding_base', '1200.0000')->assertJsonPath('balance_base', '1200.0000');
    }

    public function test_the_payment_form_list_keeps_the_only_creator_limit_in_other_branches(): void {
        $this->enableSettlement();
        $mine   = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);
        $theirs = $this->moveToBranch($this->bookedSalesInvoice(500, null, null), $this->otherBranch);
        $owner  = $this->branchOwner($this->otherBranch, Branch::create(['name' => 'Cabang Aktif', 'code' => 'CK']));
        DB::table('sales_invoices')->where('id', $mine->id)->update(['created_by_id' => $owner->id]);

        $response = $this->http(user: $owner, onlyCreator: [SalesInvoice::class], session: ['currentBranch' => $this->otherBranch->id])->getJson($this->openDocumentsUrl(['across_branches' => 1]))->assertOk();

        $this->assertSame([$mine->id], array_column($response->json('documents'), 'id'));
        $this->assertNotContains($theirs->id, array_column($response->json('documents'), 'id'));
    }

    public function test_the_preview_accepts_invoices_of_reachable_branches_and_refuses_the_rest_uniformly(): void {
        $this->enableSettlement();
        [$active, $second, $foreign] = $this->reachBranches();
        $inSecond                    = $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $second);
        $inForeign                   = $this->moveToBranch($this->bookedSalesInvoice(400, null, null), $foreign);
        $owner                       = $this->branchOwner($active, $second);
        $session                     = ['currentBranch' => $active->id];

        $allocated = $this->http(user: $owner, session: $session)->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 200, 'allocations' => [['id' => $inSecond->id, 'amount' => 200]]]))->assertOk();
        $allocated->assertJsonPath('errors', [])->assertJsonPath('rows.0.document_id', $inSecond->id)->assertJsonPath('summary.allocated', '200.0000');
        $linked = $this->http(user: $owner, session: $session)->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 200, 'paymentable' => ['id' => $inSecond->id]]))->assertOk();
        $linked->assertJsonPath('errors', [])->assertJsonPath('rows.0.document_id', $inSecond->id);

        // Faktur cabang yang tidak dapat dijangkau dijawab sama dengan id yang tidak ada.
        foreach ([fn (string $id) => ['allocations' => [['id' => $id, 'amount' => 100]]], fn (string $id) => ['paymentable' => ['id' => $id]]] as $build) {
            $unreachable = $this->http(user: $owner, session: $session)->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 100, ...$build($inForeign->id)]));
            $missing     = $this->http(user: $owner, session: $session)->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 100, ...$build((string) Str::ulid())]));
            $unreachable->assertForbidden();
            $missing->assertForbidden();
            $this->assertSame($missing->getContent(), $unreachable->getContent());
        }
    }

    public function test_the_preview_of_the_main_branch_user_reaches_every_branch(): void {
        $this->enableSettlement();
        $inOther = $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $this->otherBranch);

        $this->http(session: ['currentBranch' => Branch::create(['name' => 'Cabang Aktif', 'code' => 'CK'])->id])
            ->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 200, 'allocations' => [['id' => $inOther->id, 'amount' => 200]]]))
            ->assertOk()->assertJsonPath('errors', [])->assertJsonPath('rows.0.document_id', $inOther->id);
    }

    public function test_the_preview_keeps_the_only_creator_limit_in_a_reachable_branch(): void {
        $this->enableSettlement();
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $this->otherBranch);
        $active  = Branch::create(['name' => 'Cabang Aktif', 'code' => 'CK']);
        $owner   = $this->branchOwner($this->otherBranch, $active);
        $payload = $this->previewPayload(['paid_amount' => 200, 'allocations' => [['id' => $invoice->id, 'amount' => 200]]]);
        $session = ['currentBranch' => $active->id];

        $this->http(user: $owner, onlyCreator: [SalesInvoice::class], session: $session)->postJson('/paymentAllocations/preview', $payload)->assertForbidden();
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['created_by_id' => $owner->id]);
        $this->http(user: $owner, onlyCreator: [SalesInvoice::class], session: $session)->postJson('/paymentAllocations/preview', $payload)->assertOk()->assertJsonPath('errors', []);
    }

    public function test_the_preview_flags_invoices_of_different_branches_and_of_a_disabled_branch(): void {
        $this->enableSettlement();
        $second  = Branch::create(['name' => 'Cabang Kedua', 'code' => 'CK2']);
        $first   = $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $this->otherBranch);
        $later   = $this->moveToBranch($this->bookedSalesInvoice(300, null, null), $second);
        $payload = $this->previewPayload(['paid_amount' => 500, 'allocations' => [['id' => $first->id, 'amount' => 200], ['id' => $later->id, 'amount' => 300]]]);

        $this->http()->postJson('/paymentAllocations/preview', $payload)->assertOk()
            ->assertJsonPath('errors', ['allocations.1.id' => __('core/form.branchConflict')])
            ->assertJsonPath('rows', [])
            ->assertJsonPath('summary', null);

        $second->forceFill(['is_disabled' => true])->save();
        $this->http()->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 300, 'allocations' => [['id' => $later->id, 'amount' => 300]]]))->assertOk()
            ->assertJsonPath('errors', ['allocations.0.id' => __('core/form.branchDisabled')]);
    }

    public function test_the_payment_form_of_the_main_branch_user_hides_invoices_of_a_disabled_branch_but_keeps_those_without_branch(): void {
        $this->enableSettlement();
        $closed   = Branch::create(['name' => 'Cabang Tutup', 'code' => 'CT']);
        $inClosed = $this->moveToBranch($this->bookedSalesInvoice(300, null, null), $closed);
        $inOther  = $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $this->otherBranch);
        $noBranch = $this->bookedSalesInvoice(100, null, null);
        $closed->forceFill(['is_disabled' => true])->save();
        DB::table('sales_invoices')->where('id', $noBranch->id)->update(['branch_id' => null]);

        $response = $this->http()->getJson($this->openDocumentsUrl(['across_branches' => 1]))->assertOk();

        $this->assertEqualsCanonicalizing([$inOther->id, $noBranch->id], array_column($response->json('documents'), 'id'));
        $this->assertNotContains($inClosed->id, array_column($response->json('documents'), 'id'));
        $response->assertJsonPath('total_outstanding_base', '300.0000');
    }

    public function test_the_payment_form_of_a_user_without_a_chosen_branch_lists_the_invoices_of_the_branches_he_owns(): void {
        // Aturan "dapat menjangkau" (11 Desember 2026) tidak bergantung pada cabang terpilih, sama dengan jalur simpan;
        // dialog uang muka tetap gagal-tertutup (U-10-7) karena aksinya memeriksa cabang aktif.
        $this->enableSettlement();
        $mine    = $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $this->otherBranch);
        $foreign = $this->bookedSalesInvoice(400, null, null);
        $user    = $this->branchUser($this->otherBranch);
        $payload = $this->previewPayload(['paid_amount' => 200, 'allocations' => [['id' => $mine->id, 'amount' => 200]]]);

        $this->assertSame([$mine->id], array_column($this->http(user: $user)->getJson($this->openDocumentsUrl(['across_branches' => 1]))->assertOk()->json('documents'), 'id'));
        $this->assertNotContains($foreign->id, array_column($this->http(user: $user)->getJson($this->openDocumentsUrl(['across_branches' => 1]))->json('documents'), 'id'));
        $this->http(user: $user)->postJson('/paymentAllocations/preview', $payload)->assertOk()->assertJsonPath('errors', []);
        $this->http(user: $user)->getJson($this->openDocumentsUrl())->assertOk()->assertJsonPath('documents', []);
    }

    public function test_the_payment_form_of_a_user_without_any_branch_stays_empty_and_refused(): void {
        $this->enableSettlement();
        $invoice      = $this->bookedSalesInvoice(200, null, null);
        $unaffiliated = User::factory()->create();

        $this->http(user: $unaffiliated)->getJson($this->openDocumentsUrl(['across_branches' => 1]))->assertOk()->assertJsonPath('documents', []);
        $this->http(user: $unaffiliated)->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 200, 'allocations' => [['id' => $invoice->id, 'amount' => 200]]]))->assertForbidden();
    }

    public function test_the_preview_tells_an_owner_that_the_branch_of_the_invoice_is_disabled(): void {
        $this->enableSettlement();
        $closed  = Branch::create(['name' => 'Cabang Tutup', 'code' => 'CT']);
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $closed);
        $owner   = $this->branchOwner($closed, $this->otherBranch);
        $closed->forceFill(['is_disabled' => true])->save();

        $this->http(user: $owner, session: ['currentBranch' => $this->otherBranch->id])
            ->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 200, 'allocations' => [['id' => $invoice->id, 'amount' => 200]]]))
            ->assertOk()
            ->assertJsonPath('errors', ['allocations.0.id' => __('core/form.branchDisabled')]);
    }

    public function test_the_advance_dialog_list_still_follows_the_active_branch(): void {
        $this->enableSettlement();
        [$active, $second] = $this->reachBranches();
        $inActive          = $this->moveToBranch($this->bookedSalesInvoice(100, null, null), $active);
        $this->moveToBranch($this->bookedSalesInvoice(200, null, null), $second);

        $response = $this->http(user: $this->branchOwner($active, $second), session: ['currentBranch' => $active->id])->getJson($this->openDocumentsUrl())->assertOk();

        $this->assertSame([$inActive->id], array_column($response->json('documents'), 'id'));
    }

    public function test_choosing_a_branch_in_the_session_does_not_grant_it(): void {
        $this->enableSettlement();
        $this->bookedSalesInvoice(700, null, null);

        $this->http(user: $this->branchUser($this->otherBranch), session: ['currentBranch' => $this->branch->id])
            ->getJson($this->openDocumentsUrl())->assertOk()->assertJsonPath('documents', []);
        $this->http(user: User::factory()->create())->getJson($this->openDocumentsUrl())->assertOk()->assertJsonPath('documents', []);
    }

    /**
     * @return array<string, array{0: array<class-string, array<string, bool>>}>
     */
    public static function openDocumentDenials(): array {
        return [
            'tanpa izin alokasi'       => [[PaymentEntry::class => self::FULL, SalesInvoice::class => self::FULL]],
            'tanpa izin kerja payment' => [[PaymentAllocation::class => self::FULL, SalesInvoice::class => self::FULL, PaymentEntry::class => ['select' => true, 'read' => true]]],
            'tanpa select faktur'      => [[PaymentAllocation::class => self::FULL, PaymentEntry::class => self::FULL]],
        ];
    }

    /**
     * @param  array<class-string, array<string, bool>>  $permissions
     */
    #[DataProvider('openDocumentDenials')]
    public function test_open_documents_require_permissions(array $permissions): void {
        $this->enableSettlement();

        $this->http($permissions)->getJson($this->openDocumentsUrl())->assertForbidden();
    }

    public function test_only_creator_invoice_permission_limits_the_open_documents(): void {
        $this->enableSettlement();
        $mine = $this->bookedSalesInvoice(700, null, null);
        DB::table('sales_invoices')->where('id', $mine->id)->update(['created_by_id' => $this->user->id]);
        $this->bookedSalesInvoice(500, null, null);

        $response = $this->http(onlyCreator: [SalesInvoice::class])->getJson($this->openDocumentsUrl())->assertOk();

        $this->assertSame([$mine->id], array_column($response->json('documents'), 'id'));
        $response->assertJsonPath('balance_base', null);
    }

    // ---- Pratinjau -------------------------------------------------------------------------------------------------

    public function test_preview_returns_the_rate_trail_estimated_fx_and_the_summary(): void {
        $this->enableSettlement();
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());
        $invoice = $this->bookedSalesInvoice(100, '15500');

        $response = $this->http()->postJson('/paymentAllocations/preview', $this->previewPayload(['currency' => ['code' => 'USD'], 'paid_amount' => 120, 'allocations' => [['id' => $invoice->id, 'amount' => 100]]]))->assertOk();

        $response->assertJsonPath('rate.exchange_rate_type', 'transaction')
            ->assertJsonPath('rate.exchange_rate_date', now()->toDateString())
            ->assertJsonPath('rate.error', null)
            ->assertJsonPath('rows.0.document_id', $invoice->id)
            ->assertJsonPath('rows.0.realized_fx', '10000.0000')
            ->assertJsonPath('summary.allocated', '100.0000')
            ->assertJsonPath('summary.unallocated', '20.0000')
            ->assertJsonPath('summary.treatment', 'advance')
            ->assertJsonPath('summary.total_realized_fx', '10000.0000')
            ->assertJsonPath('errors', []);
        $this->assertSame(0, PaymentEntry::query()->count());
        $this->assertSame(0, PaymentAllocation::query()->withoutGlobalScopes()->count());
    }

    public function test_preview_reports_row_errors_and_a_missing_rate(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(700, null, null);

        $this->http()->postJson('/paymentAllocations/preview', $this->previewPayload(['paid_amount' => 900, 'allocations' => [['id' => $invoice->id, 'amount' => 800]]]))
            ->assertOk()
            ->assertJsonPath('summary', null)
            ->assertJsonPath('errors', ['allocations.0.amount' => __('finances/paymentAllocation.errors.exceeds_remaining')]);

        $missing = $this->http()->postJson('/paymentAllocations/preview', $this->previewPayload(['currency' => ['code' => 'EUR'], 'paid_amount' => 10]))->assertOk();
        $this->assertNotEmpty($missing->json('rate.error'));
        $this->assertArrayHasKey('exchange_rate', $missing->json('errors'));
    }

    public function test_preview_refuses_invoices_outside_the_permissions_and_branches(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $payload = $this->previewPayload(['paid_amount' => 700, 'allocations' => [['id' => $invoice->id, 'amount' => 700]]]);
        $linked  = $this->previewPayload(['paid_amount' => 700, 'paymentable' => ['id' => $invoice->id]]);
        $outside = $this->branchUser($this->otherBranch);

        foreach ([$payload, $linked] as $body) {
            $this->http(user: $outside)->postJson('/paymentAllocations/preview', $body)->assertForbidden();
            $this->http([PaymentAllocation::class => self::FULL, PaymentEntry::class => self::FULL])->postJson('/paymentAllocations/preview', $body)->assertForbidden();
            $this->http([PaymentEntry::class => self::FULL, SalesInvoice::class => self::FULL])->postJson('/paymentAllocations/preview', $body)->assertForbidden();
        }
        $this->http([PaymentAllocation::class => self::FULL, SalesInvoice::class => self::FULL, PaymentEntry::class => ['select' => true, 'read' => true]])
            ->postJson('/paymentAllocations/preview', $payload)->assertForbidden();
    }

    // ---- Draft Payment Entry ---------------------------------------------------------------------------------------

    public function test_a_payment_without_a_document_saves_its_lines_and_applies_them_on_approval(): void {
        $this->enableSettlement();
        $first  = $this->bookedSalesInvoice(700, null, null);
        $second = $this->bookedSalesInvoice(500, null, null);

        $this->http()->post('/paymentEntries', $this->storePayload(1500, [['id' => $first->id, 'amount' => 700], ['id' => $second->id, 'amount' => 300]]))
            ->assertSessionHasNoErrors();

        $payment = PaymentEntry::query()->whereNull('paymentable_id')->latest('id')->firstOrFail();
        $this->assertSame([Customer::class, $this->customerId, null], [$payment->partyable_type, $payment->partyable_id, $payment->paymentable_type]);
        $this->assertSame([$first->id, $second->id], array_column($payment->allocation_lines, 'document_id'));
        $this->assertSame(0, PaymentAllocation::query()->withoutGlobalScopes()->count());

        $this->approveAsSubmitted($payment);

        $this->assertSame(2, PaymentAllocation::query()->withoutGlobalScopes()->where('payment_entry_id', $payment->id)->count());
        $this->assertSame([700.0, 300.0], [$first->fresh()->paid_amount, $second->fresh()->paid_amount]);
        // Sisa 500 menjadi uang muka.
        $this->assertSame('500.0000', app(PaymentAllocationService::class)->availableAdvance($payment->fresh()));
    }

    public function test_invalid_lines_are_refused_when_the_draft_is_saved(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(700, null, null);

        $this->http()->post('/paymentEntries', $this->storePayload(1000, [['id' => $invoice->id, 'amount' => 800]]))->assertSessionHasErrors('allocations.0.amount');
        $this->http()->post('/paymentEntries', [...$this->storePayload(1000, [['id' => $invoice->id, 'amount' => 700]]), 'paymentable' => ['id' => $invoice->id]])->assertSessionHasErrors('allocations');
        $this->assertSame(0, PaymentEntry::query()->count());
    }

    public function test_switch_off_keeps_the_single_document_rules(): void {
        $invoice = $this->bookedSalesInvoice(700, null, null);

        $this->http()->post('/paymentEntries', $this->storePayload(700, []))->assertSessionHasErrors('paymentable.id');
        $this->http()->post('/paymentEntries', [...$this->storePayload(700, [['id' => $invoice->id, 'amount' => 700]]), 'paymentable' => ['id' => $invoice->id]])
            ->assertSessionHasErrors('allocations');
        $this->assertSame(0, PaymentEntry::query()->count());
    }

    public function test_a_user_cannot_pay_or_allocate_an_invoice_of_another_branch(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $outside = $this->branchUser($this->otherBranch);
        $session = ['currentBranch' => $this->otherBranch->id];

        // Aturan "dapat menjangkau" (11 Desember 2026): galat seragam `exists`, sama persis dengan id yang tidak ada.
        $unreachable = $this->http(user: $outside, session: $session)->post('/paymentEntries', $this->storePayload(700, [['id' => $invoice->id, 'amount' => 700]]));
        $unreachable->assertSessionHasErrors('allocations.0.id');
        $missing = $this->http(user: $outside, session: $session)->post('/paymentEntries', $this->storePayload(700, [['id' => (string) Str::ulid(), 'amount' => 700]]));
        $this->assertSame($missing->baseResponse->getSession()->get('errors')->get('allocations.0.id'), $unreachable->baseResponse->getSession()->get('errors')->get('allocations.0.id'));
        $this->assertNotSame(trans('finances/paymentEntry.errors.document_branch_forbidden', [], 'en'), $unreachable->baseResponse->getSession()->get('errors')->first('allocations.0.id'));

        $linked = $this->storePayload(700, []);
        unset($linked['partyable']);
        $this->http(user: $outside, session: $session)->post('/paymentEntries', [...$linked, 'paymentable' => ['id' => $invoice->id]])
            // Pemilik faktur tidak terisi otomatis untuk faktur yang tidak boleh diakses.
            ->assertSessionHasErrors(['paymentable.id', 'partyable']);
        $this->assertSame(0, PaymentEntry::query()->count());
    }

    // ---- Cabang Payment Entry mengikuti faktur yang dibayar (keputusan pemilik produk 11 Desember 2026) -----------------

    private function branchOwner(Branch ...$branches): User {
        $user = User::factory()->create();
        foreach ($branches as $branch) {
            $user->branches()->attach($branch->id);
        }
        $user->forceFill(['default_branch_id' => $branches[0]->id])->save();

        return $user;
    }

    public function test_an_owner_of_two_branches_pays_an_invoice_of_the_inactive_branch_and_stays_on_the_active_branch(): void {
        $this->enableSettlement();
        $active  = Branch::create(['name' => 'Cabang Aktif', 'code' => 'CK']);
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);

        $this->http(user: $this->branchOwner($this->otherBranch, $active), session: ['currentBranch' => $active->id])
            ->post('/paymentEntries', $this->storePayload(700, [['id' => $invoice->id, 'amount' => 700]]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('currentBranch', $active->id)
            ->assertSessionHas('branchSwitched', __('core/form.branchSwitched', ['branch' => 'Cabang Lain']));

        $this->assertSame($this->otherBranch->id, PaymentEntry::query()->withoutGlobalScopes()->sole()->branch_id);
    }

    public function test_the_main_branch_user_on_a_normal_branch_saves_in_the_invoice_branch_without_switching(): void {
        $this->enableSettlement();
        $active  = Branch::create(['name' => 'Cabang Aktif', 'code' => 'CK']);
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);

        $this->http(session: ['currentBranch' => $active->id])
            ->post('/paymentEntries', $this->storePayload(700, [['id' => $invoice->id, 'amount' => 700]]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('currentBranch', $active->id);

        $this->assertSame($this->otherBranch->id, PaymentEntry::query()->withoutGlobalScopes()->sole()->branch_id);
    }

    public function test_saving_a_draft_again_with_an_invoice_of_another_reachable_branch_moves_the_payment_to_that_branch(): void {
        $this->enableSettlement();
        $second = Branch::create(['name' => 'Cabang Kedua', 'code' => 'CK2']);
        $first  = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);
        $later  = $this->moveToBranch($this->bookedSalesInvoice(500, null, null), $second);
        $owner  = $this->branchOwner($this->otherBranch, $second);

        $this->http(user: $owner, session: ['currentBranch' => $this->otherBranch->id])->post('/paymentEntries', $this->storePayload(700, [['id' => $first->id, 'amount' => 700]]))->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->withoutGlobalScopes()->sole();
        $this->assertSame($this->otherBranch->id, $draft->branch_id);

        $this->http(user: $owner, session: ['currentBranch' => $this->otherBranch->id])->put("/paymentEntries/{$draft->id}", $this->storePayload(500, [['id' => $later->id, 'amount' => 500]]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('currentBranch', $this->otherBranch->id);

        $this->assertSame($second->id, $draft->fresh()->branch_id);
    }

    public function test_saving_a_draft_again_without_an_invoice_keeps_its_stored_branch(): void {
        $this->enableSettlement();
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);
        $owner   = $this->branchOwner($this->otherBranch);

        $this->http(user: $owner, session: ['currentBranch' => $this->otherBranch->id])->post('/paymentEntries', $this->storePayload(700, [['id' => $invoice->id, 'amount' => 700]]))->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->withoutGlobalScopes()->sole();

        $this->http(user: $owner, session: ['currentBranch' => $this->otherBranch->id])->put("/paymentEntries/{$draft->id}", $this->storePayload(300, []))->assertSessionHasNoErrors();

        $this->assertSame($this->otherBranch->id, $draft->fresh()->branch_id);
    }

    public function test_an_invoice_of_a_disabled_branch_is_refused_for_every_user_with_a_clear_message(): void {
        $this->enableSettlement();
        $closed  = Branch::create(['name' => 'Cabang Tutup', 'code' => 'CT']);
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $closed);
        $closed->forceFill(['is_disabled' => true])->save();
        $payload = $this->storePayload(700, [['id' => $invoice->id, 'amount' => 700]]);

        foreach ([$this->user, $this->branchOwner($this->otherBranch, $closed)] as $user) {
            $this->http(user: $user)->post('/paymentEntries', $payload)->assertSessionHasErrors(['allocations.0.id' => __('core/form.branchDisabled')]);
        }
        $this->assertSame(0, PaymentEntry::query()->withoutGlobalScopes()->count());
    }

    public function test_approval_and_cancellation_check_the_branch_of_the_acting_user(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $linked  = $this->receipt($invoice, 700);
        $this->http()->post('/paymentEntries', $this->storePayload(700, [['id' => $this->bookedSalesInvoice(700, null, null)->id, 'amount' => 700]]))->assertSessionHasNoErrors();
        $unlinked = PaymentEntry::query()->whereNull('paymentable_id')->firstOrFail();

        Auth::login($this->branchUserWithDefault($this->otherBranch));
        foreach ([$linked, $unlinked] as $payment) {
            try {
                app(PaymentEntryService::class)->onApproved($payment->fresh());
                $this->fail('Persetujuan lintas cabang harus ditolak.');
            } catch (ValidationException|ModelNotFoundException $e) {
                // Sesi tanpa cabang sah: dokumen tidak terbaca (scope cabang) atau ditolak validasi; keduanya penolakan tanpa efek.
                if ($e instanceof ValidationException) {
                    // Pembayaran bertaut faktur: dokumen tersembunyi scope cabang (galat di baris alokasi); tanpa faktur: galat cabang.
                    $this->assertNotEmpty($e->errors());
                }
            }
        }
        $this->assertSame(0, PaymentAllocation::query()->withoutGlobalScopes()->count());

        Auth::login($this->user);
        $paid = $this->approve($linked);
        Auth::login($this->branchUserWithDefault($this->otherBranch));
        try {
            app(PaymentEntryService::class)->cancel($paid);
            $this->fail('Pembatalan lintas cabang harus ditolak.');
        } catch (ValidationException|ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_creating_from_an_invoice_of_another_branch_is_forbidden(): void {
        $this->shimJsonOverlaps();
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $this->makeSchedule($invoice, 700);

        $this->http(user: $this->branchUser($this->otherBranch))->get("/paymentEntries/create/salesInvoice/{$invoice->id}")->assertForbidden();
        $this->http()->get("/paymentEntries/create/salesInvoice/{$invoice->id}")->assertOk();
    }

    public function test_a_payment_branch_error_is_reported_on_the_payment_type_field(): void {
        $this->enableSettlement();
        $outside  = $this->branchUser($this->otherBranch);
        $session  = ['currentBranch' => $this->branch->id];
        $transfer = [
            'date'              => now()->toDateString(),
            'payment_type'      => 'internal_transfer',
            'paid_amount'       => 100,
            'account_paid_from' => ['id' => $this->makeAccount('1110', 'Bank A', 'asset', 'debit', 'bank')->id],
            'account_paid_to'   => ['id' => $this->makeAccount('1120', 'Bank B', 'asset', 'debit', 'bank')->id],
        ];
        $error = ['payment_type' => trans('finances/paymentEntry.errors.branch_forbidden', [], 'en')];

        $this->http(user: $outside, session: $session)->post('/paymentEntries', $transfer)->assertSessionHasErrors($error);
        $this->assertSame(0, PaymentEntry::query()->count());

        $this->http(session: $session)->post('/paymentEntries', $this->storePayload(100, []))->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->sole();
        // Pengguna cabang lain: cabang aktifnya diisi cabang miliknya (SEC-9), sehingga draf cabang lain tidak ditemukan.
        $this->http(user: $outside)->put("/paymentEntries/{$draft->id}", $transfer)->assertNotFound();
        $this->http(user: $outside)->put("/paymentEntries/{$draft->id}/submit")->assertNotFound();
        // Tanpa cabang sama sekali drafnya tidak terbaca: sejak batas cabang P3 (4-5 Desember 2026) dokumen yang cabangnya tidak
        // boleh diakses dijawab 404 sebelum validasi, bukan galat isian jenis pembayaran. Penolakan galat isian itu tetap
        // berlaku di service (diuji pada pembuatan transfer di atas).
        $unaffiliated = User::factory()->create();
        $this->http(user: $unaffiliated)->put("/paymentEntries/{$draft->id}", $transfer)->assertNotFound();
        $this->http(user: $unaffiliated)->put("/paymentEntries/{$draft->id}/submit")->assertNotFound();
        $this->assertContains(FormStatus::DRAFT, PaymentEntry::query()->withoutGlobalScopes()->findOrFail($draft->id)->status);

        Auth::login($this->user);
        session(['currentBranch' => null]);
        $paid = $this->approve($this->receipt($this->bookedSalesInvoice(700, null, null), 700));
        $this->http(user: $outside)->put("/paymentEntries/{$paid->id}/cancel")->assertNotFound();
        // Sama alasannya: pengguna tanpa cabang tidak mencapai aksi pembatalan (404, bukan galat isian dari service).
        $this->http(user: $unaffiliated)->put("/paymentEntries/{$paid->id}/cancel")->assertNotFound();
        $this->assertNotContains(FormStatus::CANCELED, PaymentEntry::query()->withoutGlobalScopes()->findOrFail($paid->id)->status);
        Auth::login($this->user);
        session(['currentBranch' => null]);
        $this->assertSame('receive', $draft->fresh()->payment_type);
    }

    public function test_saving_a_draft_never_drops_lines_the_editor_cannot_see(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $this->http()->post('/paymentEntries', $this->storePayload(1000, [['id' => $invoice->id, 'amount' => 700]]))->assertSessionHasNoErrors();
        $draft  = PaymentEntry::query()->whereNull('paymentable_id')->sole();
        $lines  = $draft->allocation_lines;
        $edit   = [...$this->storePayload(1000, []), 'notes' => 'diubah'];
        $hidden = ['allocations' => trans('finances/paymentEntry.errors.allocation_lines_hidden', [], 'en')];
        $url    = "/paymentEntries/{$draft->id}";

        $this->http($this->permissionsWithout(SalesInvoice::class, 'select'))->put($url, $edit)->assertSessionHasErrors($hidden);
        $this->http($this->permissionsWithout(PaymentAllocation::class, 'select'))->put($url, $edit)->assertSessionHasErrors($hidden);
        $colleague = $this->branchUserWithDefault($this->branch);
        $this->http(user: $colleague, onlyCreator: [SalesInvoice::class])->put($url, $edit)->assertSessionHasErrors($hidden);

        app(PaymentSettlementSwitch::class)->disable();
        $linked = [...$edit, 'paymentable' => ['id' => $this->bookedSalesInvoice(1000, null, null)->id]];
        unset($linked['allocations']);
        $this->http()->put($url, $linked)
            ->assertSessionHasErrors(['allocations' => trans('finances/paymentEntry.errors.allocation_lines_switch_off', [], 'en')]);

        $this->assertSame([$lines, null, null], [$draft->fresh()->allocation_lines, $draft->fresh()->notes, $draft->fresh()->paymentable_id]);

        // Penyunting yang melihat barisnya boleh menghapusnya.
        $this->enableSettlement();
        $this->http()->put($url, $edit)->assertSessionHasNoErrors();
        $this->assertSame([null, 'diubah'], [$draft->fresh()->allocation_lines, $draft->fresh()->notes]);
    }

    public function test_amending_does_not_copy_draft_lines_or_the_override_reason(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $this->http()->post('/paymentEntries', $this->storePayload(1000, [['id' => $invoice->id, 'amount' => 700]]))->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->sole();
        DB::table('payment_entries')->where('id', $draft->id)->update([
            'status'                        => json_encode(['canceled']),
            'exchange_rate_override_reason' => 'Kurs bank',
        ]);

        Auth::login($this->user);
        $copy = PaymentEntry::query()->findOrFail($draft->id)->amend()->fresh();

        $this->assertNotSame($draft->id, $copy->id);
        $this->assertSame([null, null], [$copy->allocation_lines, $copy->exchange_rate_override_reason]);
        $this->assertNotNull($draft->fresh()->allocation_lines);
    }

    public function test_a_regular_branch_user_pays_one_invoice_with_the_switch_off(): void {
        $this->shimJsonOverlaps();
        $user    = $this->branchUser($this->otherBranch);
        $session = ['currentBranch' => $this->otherBranch->id];
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);
        $this->makeSchedule($invoice, 700);

        $this->http(user: $user, session: $session)->get("/paymentEntries/create/salesInvoice/{$invoice->id}")->assertOk();
        $payload = [...$this->storePayload(700, []), 'paymentable' => ['id' => $invoice->id]];
        unset($payload['allocations']);
        $this->http(user: $user, session: $session)->post('/paymentEntries', $payload)->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->sole();
        $this->assertSame($this->otherBranch->id, $draft->branch_id);

        Auth::login($user);
        session($session);
        $paid = $this->approveAsSubmitted($draft);
        $this->assertSame(700.0, $invoice->fresh()->paid_amount);

        $this->http(user: $user, session: $session)->put("/paymentEntries/{$paid->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    public function test_open_documents_are_limited_in_sql_and_the_total_covers_every_invoice(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(100, null, null);
        $this->cloneInvoice($invoice, OpenDocumentList::LIMIT + 1);
        $this->cloneInvoice($invoice, 1, ['currency_code' => 'USD', 'exchange_rate' => 15500, 'amount' => 100.5]);

        $lists = [];
        DB::listen(function ($query) use (&$lists): void {
            if (str_starts_with($query->sql, 'select * from "sales_invoices"') && str_contains($query->sql, '"outstanding_amount"')) {
                $lists[] = $query->sql;
            }
        });

        // 202 faktur IDR 100 ditambah USD 100,5 pada kurs 15.500.
        $this->http()->getJson($this->openDocumentsUrl())->assertOk()
            ->assertJsonCount(OpenDocumentList::LIMIT, 'documents')
            ->assertJsonPath('truncated', true)
            ->assertJsonPath('total_outstanding_base', '1577950.0000');

        $this->assertNotEmpty($lists);
        foreach ($lists as $sql) {
            $this->assertStringContainsString(' limit ', $sql);
        }

        // Satu faktur valas tanpa kurs: total tidak dapat dihitung.
        $this->cloneInvoice($invoice, 1, ['currency_code' => 'USD', 'exchange_rate' => null]);
        $this->http()->getJson($this->openDocumentsUrl())->assertOk()->assertJsonPath('total_outstanding_base', null);
    }

    // ---- Override kurs ---------------------------------------------------------------------------------------------

    public function test_a_rate_that_differs_from_the_master_needs_the_permission_and_a_reason(): void {
        $this->enableSettlement();
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());
        $payload = [...$this->storePayload(100, []), 'currency' => ['code' => 'USD'], 'exchange_rate' => 15000];

        $this->http()->post('/paymentEntries', $payload)->assertSessionHasErrors(['exchange_rate' => __('finances/paymentEntry.errors.override_forbidden')]);
        $allowed = [...self::FULL, PaymentRateOverride::PERMISSION => true];
        $this->http([PaymentEntry::class => $allowed])->post('/paymentEntries', $payload)->assertSessionHasErrors('exchange_rate_override_reason');
        $this->assertSame(0, PaymentEntry::query()->count());

        $this->http([PaymentEntry::class => $allowed])->post('/paymentEntries', [...$payload, 'exchange_rate_override_reason' => 'Kurs bank'])->assertSessionHasNoErrors();
        $payment = PaymentEntry::query()->sole();
        $this->assertSame(['manual_input', 15000.0, 'Kurs bank'], [$payment->exchange_rate_source, $payment->exchange_rate, $payment->exchange_rate_override_reason]);

        // Pengguna tanpa izin boleh menyimpan ulang override yang tidak berubah, tetapi tidak mengubahnya.
        $same = [...$payload, 'exchange_rate_override_reason' => 'Kurs bank'];
        $this->http()->put("/paymentEntries/{$payment->id}", $same)->assertSessionHasNoErrors();
        $this->http()->put("/paymentEntries/{$payment->id}", [...$same, 'exchange_rate' => 14000])->assertSessionHasErrors('exchange_rate');
        $this->assertSame(15000.0, $payment->fresh()->exchange_rate);
    }

    /** V-21: peringatan, bukan penolakan, bila revaluasi per tanggal sesudah pembayaran sudah diposting. */
    public function test_preview_reports_a_posted_revaluation_on_or_after_the_payment_date(): void {
        $this->enableSettlement();
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());
        $payload = [...$this->storePayload(100, []), 'currency' => ['code' => 'USD'], 'exchange_rate' => null];
        $this->http()->postJson('/paymentAllocations/preview', $payload)->assertOk()->assertJsonPath('revaluation_as_of', null);

        // FK ditunda sampai commit; transaksi test selalu di-rollback (disableForeignKeyConstraints tak berlaku dalam transaksi).
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('fx_revaluations')->insert([
            'id'         => (string) Str::ulid(), 'fiscal_period_id' => (string) Str::ulid(), 'journal_id' => (string) Str::ulid(),
            'as_of_date' => now()->addDays(3)->toDateString(), 'status' => 'posted', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->http()->postJson('/paymentAllocations/preview', $payload)->assertOk()->assertJsonPath('revaluation_as_of', now()->addDays(3)->toDateString());
    }

    /** T-ALLOC-3/4: pesan alokasi memakai nama isian, bukan `allocations.0.amount`. */
    public function test_a_negative_allocation_is_refused_with_a_readable_message(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(100, null, null);

        $errors = $this->http()->postJson('/paymentAllocations/preview', $this->storePayload(100, [['id' => $invoice->id, 'amount' => '-5']]))
            ->assertStatus(422)->json('errors');

        $this->assertStringNotContainsString('allocations.0', $errors['allocations.0.amount'][0]);
    }

    /** V-30/V-37: kurs ketikan 0, kosong, atau negatif ditolak, bukan diganti master beserta alasannya dibuang. */
    #[DataProvider('invalidTypedRates')]
    public function test_a_chosen_override_requires_a_positive_rate(mixed $rate): void {
        $this->enableSettlement();
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());

        $payload = [...$this->storePayload(100, []), 'currency' => ['code' => 'USD'], 'exchange_rate' => $rate, 'exchange_rate_override_reason' => 'Kurs bank', 'exchange_rate_overridden' => true];

        $this->http($this->rateOverrider())->post('/paymentEntries', $payload)->assertSessionHasErrors('exchange_rate');
        $this->assertSame(0, PaymentEntry::count());
    }

    /** @return array<string, array{0: mixed}> */
    public static function invalidTypedRates(): array {
        return ['nol' => [0], 'kosong' => [null], 'negatif' => [-1]];
    }

    public function test_the_master_rate_needs_no_permission_and_stores_no_reason(): void {
        $this->enableSettlement();
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());

        $this->http()->post('/paymentEntries', [...$this->storePayload(100, []), 'currency' => ['code' => 'USD'], 'exchange_rate' => null, 'exchange_rate_override_reason' => 'diabaikan'])
            ->assertSessionHasNoErrors();

        $payment = PaymentEntry::query()->sole();
        $this->assertSame([15600.0, null], [$payment->exchange_rate, $payment->exchange_rate_override_reason]);
        $this->assertNotNull($payment->exchange_rate_id);
    }

    // ---- Jejak pelaku kurs ketikan (keputusan 5 Desember 2026, P1) -------------------------------------------------

    public function test_a_manual_rate_saved_while_off_cannot_be_applied_once_the_switch_is_on(): void {
        [$invoice, $payload] = $this->manualRatePayment();

        // Data lama: kurs 9.000 tersimpan selagi mati, tanpa pelaku.
        $draft = $this->withCashMethod($this->legacyManualRateDraft($payload));
        $this->assertSame(['manual_input', 9000.0], [$draft->exchange_rate_source, $draft->exchange_rate]);

        $this->enableSettlement();
        $error = ['exchange_rate' => trans('finances/paymentEntry.errors.override_unrecorded', [], 'en')];
        $this->assertRateRefused($draft);
        $this->http()->put("/paymentEntries/{$draft->id}/submit")->assertSessionHasErrors($error);
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::DRAFT, $draft->fresh()->status);
        $this->assertSame(0, Journal::query()->withoutGlobalScopes()->where('source_id', $draft->id)->count());

        // Tanpa izin tidak dapat disimpan ulang; pengguna berizin menyimpannya, lalu persetujuan berjalan.
        $this->http()->put("/paymentEntries/{$draft->id}", $payload)
            ->assertSessionHasErrors(['exchange_rate' => trans('finances/paymentEntry.errors.override_forbidden', [], 'en')]);
        $this->http($this->rateOverrider())->put("/paymentEntries/{$draft->id}", $payload)->assertSessionHasNoErrors();
        $this->assertSame($this->user->id, $draft->fresh()->exchange_rate_override_by_id);

        Auth::login($this->user);
        $this->approveAsSubmitted($draft);
        $this->assertSame(100.0, $invoice->fresh()->paid_amount);
    }

    public function test_approval_with_the_switch_off_ignores_the_missing_rate_trail(): void {
        [$invoice, $payload] = $this->manualRatePayment();
        $draft               = $this->withCashMethod($this->legacyManualRateDraft($payload));
        Auth::login($this->user);

        // Selagi mati pembayaran valas ditolak (26 Desember 2026, no. 1), sebelum jejak kurs diperiksa.
        try {
            $this->approve($draft);
            $this->fail('Pembayaran valas harus ditolak selagi sakelar mati.');
        } catch (ValidationException $e) {
            $this->assertSame(['currency' => [__('finances/paymentEntry.errors.foreign_currency_switch_off')]], $e->errors());
        }
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::DRAFT, $draft->fresh()->status);

        // Jalur lama (tanpa penolakan mata uang): jejak yang hilang tidak diperiksa selagi mati.
        $this->approveLegacy($draft);
        $this->assertSame(100.0, $invoice->fresh()->paid_amount);
    }

    public function test_a_payment_without_a_document_also_needs_the_recorded_rate(): void {
        $this->enableSettlement();
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());
        $invoice = $this->bookedSalesInvoice(100, '15500');
        Auth::login($this->user);
        session(['currentBranch' => null]);

        // Service dipanggil langsung tanpa izin sesi: tidak ada pelaku yang dicatat.
        $draft = $this->withCashMethod(app(PaymentEntryService::class)->create([
            ...$this->storePayload(100, [['id' => $invoice->id, 'amount' => 100]]),
            'currency'                      => ['code' => 'USD'],
            'exchange_rate'                 => 9000,
            'exchange_rate_override_reason' => 'Kurs bank',
            'branch_id'                     => $this->branch->id,
            'exchange_rate_override_by_id'  => $this->user->id,
        ]));

        $this->assertNull($draft->fresh()->exchange_rate_override_by_id);
        $this->assertRateRefused($draft);
        $this->assertSame(0, PaymentAllocation::query()->withoutGlobalScopes()->count());
    }

    public function test_the_rate_actor_cannot_be_supplied_and_follows_each_save(): void {
        [, $payload] = $this->manualRatePayment();
        $this->enableSettlement();
        $colleague = $this->branchUserWithDefault($this->branch);

        $this->http($this->rateOverrider())->post('/paymentEntries', [...$payload, 'exchange_rate_override_by_id' => $colleague->id])->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->sole();
        $this->assertSame($this->user->id, $draft->exchange_rate_override_by_id);

        // Tanpa izin, override yang tidak berubah boleh disimpan ulang dan pelakunya tetap.
        $this->http(user: $colleague)->put("/paymentEntries/{$draft->id}", [...$payload, 'notes' => 'diubah', 'exchange_rate_override_by_id' => $colleague->id])
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->user->id, 'diubah'], [$draft->fresh()->exchange_rate_override_by_id, $draft->fresh()->notes]);

        // Selagi sakelar mati penyimpanan valas ditolak (26 Desember 2026, no. 1) dan jejak tidak pernah dicatat.
        app(PaymentSettlementSwitch::class)->disable();
        $this->http($this->rateOverrider())->put("/paymentEntries/{$draft->id}", $payload)
            ->assertSessionHasErrors(['currency' => trans('finances/paymentEntry.errors.foreign_currency_switch_off', [], 'en')]);
        $this->assertSame($this->user->id, $draft->fresh()->exchange_rate_override_by_id);
        $this->assertNull(app(PaymentRateOverride::class)->recordedActor($draft->fresh(), $draft->fresh()->getAttributes()));

        // Kurs master tidak membawa jejak.
        $this->enableSettlement();
        $this->http($this->rateOverrider())->put("/paymentEntries/{$draft->id}", [...$payload, 'exchange_rate' => null])->assertSessionHasNoErrors();
        $this->assertSame([15600.0, null, null], [$draft->fresh()->exchange_rate, $draft->fresh()->exchange_rate_override_by_id, $draft->fresh()->exchange_rate_override_reason]);
    }

    public function test_an_amended_payment_must_save_its_manual_rate_again(): void {
        [, $payload] = $this->manualRatePayment();
        $this->enableSettlement();
        $this->http($this->rateOverrider())->post('/paymentEntries', $payload)->assertSessionHasNoErrors();
        $draft = $this->withCashMethod(PaymentEntry::query()->sole());
        DB::table('payment_entries')->where('id', $draft->id)->update(['status' => json_encode(['canceled'])]);

        Auth::login($this->user);
        $copy = PaymentEntry::query()->findOrFail($draft->id)->amend()->fresh();

        $this->assertSame(['manual_input', 9000.0, null, null], [$copy->exchange_rate_source, $copy->exchange_rate, $copy->exchange_rate_override_by_id, $copy->exchange_rate_override_reason]);
        $this->http()->put("/paymentEntries/{$copy->id}/submit")
            ->assertSessionHasErrors(['exchange_rate' => trans('finances/paymentEntry.errors.override_unrecorded', [], 'en')]);
        $this->http()->put("/paymentEntries/{$copy->id}", $payload)->assertSessionHasErrors('exchange_rate');
        $this->assertContains(FormStatus::DRAFT, $copy->fresh()->status);
    }

    public function test_a_staged_approval_cannot_apply_a_manual_rate_without_its_trail(): void {
        [$invoice, $payload] = $this->manualRatePayment();
        $first               = $this->branchUser($this->branch);
        $second              = $this->branchUser($this->branch);
        $this->createApprovalScheme([$first, $second]);
        $this->enableSettlement();
        $this->http($this->rateOverrider())->post('/paymentEntries', $payload)->assertSessionHasNoErrors();
        $draft = $this->withCashMethod(PaymentEntry::query()->sole());

        // Data lama: diajukan selagi mati (tanpa jejak pelaku), disetujui sesudah sakelar nyala.
        $this->http()->put("/paymentEntries/{$draft->id}/submit")->assertSessionHasNoErrors();
        $this->assertContains(FormStatus::NEED_APPROVAL, $draft->fresh()->status);
        DB::table('payment_entries')->where('id', $draft->id)->update(['exchange_rate_override_by_id' => null]);
        $steps = ApprovalInstance::query()->where('document_id', $draft->id)->sole()->steps()->orderBy('sequence')->get();

        $this->http(user: $first)->post(route('approvalInstances.decision', $steps[0]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->http(user: $second)->post(route('approvalInstances.decision', $steps[1]->fresh()), ['decision' => 'approve'])
            ->assertSessionHasErrors(['exchange_rate' => trans('finances/paymentEntry.errors.override_unrecorded', [], 'en')]);

        $this->assertSame(FormStatus::PENDING, $steps[1]->fresh()->status);
        $this->assertContains(FormStatus::NEED_APPROVAL, $draft->fresh()->status);
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    public function test_submitting_into_an_approval_scheme_refuses_a_manual_rate_without_its_trail(): void {
        [, $payload] = $this->manualRatePayment();
        $this->createApprovalScheme([$this->branchUser($this->branch)]);
        $draft = $this->legacyManualRateDraft($payload);
        $this->enableSettlement();

        $this->http()->put("/paymentEntries/{$draft->id}/submit")
            ->assertSessionHasErrors(['exchange_rate' => trans('finances/paymentEntry.errors.override_unrecorded', [], 'en')]);

        $this->assertContains(FormStatus::DRAFT, $draft->fresh()->status);
        $this->assertSame(0, ApprovalInstance::query()->where('document_id', $draft->id)->count());
    }

    // ---- Cabang bawaan bila belum memilih (keputusan 5 Desember 2026, P2) -------------------------------------------

    public function test_without_a_selected_branch_the_owned_default_branch_applies(): void {
        $second = Branch::create(['name' => 'Cabang Dua', 'code' => 'C2']);
        $user   = $this->branchUserWithDefault($this->otherBranch);
        $user->branches()->attach($second->id);
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);

        Auth::login($user);
        session(['currentBranch' => null]);
        $access = app(FinanceBranchAccess::class);
        $this->assertSame([$this->otherBranch->id, [$this->otherBranch->id]], [$access->effectiveBranchId(), $access->allowedBranchIds()]);

        $payload = [...$this->storePayload(700, []), 'paymentable' => ['id' => $invoice->id]];
        unset($payload['allocations']);
        $this->http(user: $user)->post('/paymentEntries', $payload)->assertSessionHasNoErrors();
        $this->assertSame($this->otherBranch->id, PaymentEntry::query()->sole()->branch_id);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function unusableDefaults(): array {
        return ['tanpa cabang bawaan' => [false], 'cabang bawaan bukan miliknya' => [true]];
    }

    #[DataProvider('unusableDefaults')]
    public function test_without_a_usable_default_branch_a_regular_user_is_refused(bool $foreignDefault): void {
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);
        $draft   = $this->receipt($invoice, 700, extra: ['branch_id' => $this->otherBranch->id]);
        $user    = $this->branchUser($this->otherBranch);
        $foreign = Branch::create(['name' => 'Cabang Asing', 'code' => 'CA']);
        $user->forceFill(['default_branch_id' => $foreignDefault ? $foreign->id : null])->save();

        Auth::login($user);
        session(['currentBranch' => null]);
        $this->assertSame([], app(FinanceBranchAccess::class)->allowedBranchIds());

        $payload = [...$this->storePayload(700, []), 'paymentable' => ['id' => $invoice->id]];
        unset($payload['allocations']);
        // Membuat Payment Entry untuk faktur di cabang miliknya kini boleh walau belum ada cabang aktif yang sah: cabang
        // dokumen mengikuti faktur dan hak dinilai dari cabang yang dapat dijangkau (keputusan 11 Desember 2026).
        $this->http(user: $user)->post('/paymentEntries', $payload)->assertSessionHasNoErrors();
        $submit = $this->http(user: $user)->put("/paymentEntries/{$draft->id}/submit");
        // Tanpa cabang bawaan yang sah pengguna ini tidak boleh mengakses cabang mana pun (batas cabang P3), tetapi ia memiliki
        // cabang drafnya: ia mendapat pesan yang bisa ditindaklanjuti (pilih cabang dulu; keputusan pemilik produk 8 Desember
        // 2026), bukan lagi galat isian jenis pembayaran dari service. Dokumen cabang yang bukan miliknya tetap 404 seragam.
        $submit->assertSessionHas('alert.message', trans('core/form.branchChoose', [], 'en'))->assertSessionHasErrors('branch_id');
        $this->assertContains(FormStatus::DRAFT, PaymentEntry::query()->withoutGlobalScopes()->findOrFail($draft->id)->status);
        $this->assertSame(2, PaymentEntry::query()->withoutGlobalScopes()->count());
        $this->assertSame($this->otherBranch->id, PaymentEntry::query()->withoutGlobalScopes()->whereKeyNot($draft->id)->sole()->branch_id);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableDefaultKinds(): array {
        return ['nonaktif' => ['disabled'], 'alamat pelanggan' => ['customer'], 'bukan miliknya' => ['foreign']];
    }

    /**
     * SEC-16: cabang bawaan yang nonaktif, alamat pelanggan/pemasok, atau bukan milik pengguna tidak pernah dianggap
     * cabang terpilih. Middleware memasang cabang miliknya yang aktif sebagai cadangan, tetapi pembayaran tetap ditolak.
     */
    #[DataProvider('unusableDefaultKinds')]
    public function test_an_unusable_default_branch_never_counts_as_a_payment_branch(string $kind): void {
        $this->enableSettlement();
        $default = match ($kind) {
            'disabled' => Branch::create(['name' => 'Cabang Nonaktif', 'code' => 'NA', 'is_disabled' => true]),
            'customer' => Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]),
            default    => Branch::create(['name' => 'Cabang Asing', 'code' => 'CA']),
        };
        $user = $this->branchUser($this->otherBranch);
        if ($kind !== 'foreign') {
            $user->branches()->attach($default->id);
        }
        $user->forceFill(['default_branch_id' => $default->id])->save();

        Auth::login($user);
        session(['currentBranch' => null]);
        BranchAccess::activate(session()->driver(), $user);
        $this->assertSame($this->otherBranch->id, session('currentBranch'));
        $this->assertSame([], app(FinanceBranchAccess::class)->allowedBranchIds());

        $transfer = [
            'date'              => now()->toDateString(),
            'payment_type'      => 'internal_transfer',
            'paid_amount'       => 100,
            'account_paid_from' => ['id' => $this->makeAccount('1110', 'Bank A', 'asset', 'debit', 'bank')->id],
            'account_paid_to'   => ['id' => $this->makeAccount('1120', 'Bank B', 'asset', 'debit', 'bank')->id],
        ];
        $error = ['payment_type' => trans('finances/paymentEntry.errors.branch_forbidden', [], 'en')];
        $this->http(user: $user)->post('/paymentEntries', $transfer)->assertSessionHasErrors($error);
        $this->assertSame(0, PaymentEntry::query()->count());
    }

    public function test_a_usable_default_branch_is_accepted_for_payments(): void {
        $this->enableSettlement();
        $user = $this->branchUserWithDefault($this->otherBranch);

        $this->http(user: $user)->post('/paymentEntries', $this->storePayload(100, []))->assertSessionHasNoErrors();
        $this->assertSame([$this->otherBranch->id], PaymentEntry::query()->withoutGlobalScopes()->pluck('branch_id')->all());
    }

    public function test_a_main_branch_user_without_a_default_branch_stays_unrestricted(): void {
        Auth::login($this->user);
        session(['currentBranch' => null]);

        $access = app(FinanceBranchAccess::class);
        $this->assertSame([null, null], [$access->effectiveBranchId(), $access->allowedBranchIds()]);
    }

    public function test_a_payment_without_a_branch_is_left_to_unrestricted_users(): void {
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);
        $draft   = $this->withCashMethod($this->receipt($invoice, 700));
        DB::table('payment_entries')->where('id', $draft->id)->update(['branch_id' => null]);

        Auth::login($this->branchUserWithDefault($this->otherBranch));
        session(['currentBranch' => null]);
        try {
            app(PaymentEntryService::class)->onApproved($draft->fresh());
            $this->fail('Pembayaran tanpa cabang hanya untuk pengguna tanpa batasan.');
        } catch (ValidationException|ModelNotFoundException $e) {
            if ($e instanceof ValidationException) {
                $this->assertSame(['payment_type' => [__('finances/paymentEntry.errors.branch_forbidden')]], $e->errors());
            }
        }

        Auth::login($this->user);
        $this->approve($draft);
        $this->assertSame(700.0, $invoice->fresh()->paid_amount);
    }

    // ---- Persetujuan kurs gugur bila transaksinya diganti (keputusan 5 Desember 2026, N-1) --------------------------

    public function test_changing_the_paid_invoice_needs_the_rate_to_be_approved_again(): void {
        [$invoice, $payload] = $this->manualRatePayment();
        $other               = $this->bookedSalesInvoice(100, '15500');
        $this->enableSettlement();
        $this->http($this->rateOverrider())->post('/paymentEntries', $payload)->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->sole();

        // Pihak yang terisi otomatis dari faktur yang sama bukan penggantian.
        $same = $payload;
        unset($same['partyable']);
        $this->http()->put("/paymentEntries/{$draft->id}", $same)->assertSessionHasNoErrors();
        $this->assertSame($this->user->id, $draft->fresh()->exchange_rate_override_by_id);

        $moved = [...$payload, 'paymentable' => ['id' => $other->id]];
        $this->http()->put("/paymentEntries/{$draft->id}", $moved)
            ->assertSessionHasErrors(['exchange_rate' => trans('finances/paymentEntry.errors.override_forbidden', [], 'en')]);
        $this->assertSame($invoice->id, $draft->fresh()->paymentable_id);

        $this->http($this->rateOverrider())->put("/paymentEntries/{$draft->id}", $moved)->assertSessionHasNoErrors();
        $this->assertSame([$other->id, $this->user->id], [$draft->fresh()->paymentable_id, $draft->fresh()->exchange_rate_override_by_id]);
    }

    public function test_changing_the_allocated_invoices_needs_the_rate_to_be_approved_again(): void {
        $this->enableSettlement();
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());
        $first   = $this->bookedSalesInvoice(100, '15500');
        $second  = $this->bookedSalesInvoice(100, '15500');
        $payload = fn (array $lines): array => [...$this->storePayload(100, $lines), 'currency' => ['code' => 'USD'], 'exchange_rate' => 9000, 'exchange_rate_override_reason' => 'Kurs bank'];
        $this->http($this->rateOverrider())->post('/paymentEntries', $payload([['id' => $first->id, 'amount' => 60]]))->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->sole();

        // Jumlah pada faktur yang sama bukan penggantian faktur tujuan.
        $this->http()->put("/paymentEntries/{$draft->id}", $payload([['id' => $first->id, 'amount' => 50]]))->assertSessionHasNoErrors();
        $this->assertSame($this->user->id, $draft->fresh()->exchange_rate_override_by_id);

        foreach ([[['id' => $second->id, 'amount' => 50]], [['id' => $first->id, 'amount' => 50], ['id' => $second->id, 'amount' => 10]], []] as $lines) {
            $this->http()->put("/paymentEntries/{$draft->id}", $payload($lines))->assertSessionHasErrors('exchange_rate');
        }
        $this->assertSame([$first->id], array_column($draft->fresh()->allocation_lines, 'document_id'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function rateTransactionChanges(): array {
        $line = fn (string ...$ids): array => array_map(fn (string $id): array => ['document_id' => $id], $ids);

        return [
            'tidak berubah'              => [[], true],
            'urutan baris saja'          => [['allocation_lines' => $line('inv-b', 'inv-a')], true],
            'jenis pembayaran'           => [['payment_type' => 'pay'], false],
            'jenis pihak'                => [['party_type' => 'supplier'], false],
            'pihak'                      => [['partyable_id' => 'party-2'], false],
            'dokumen yang dibayar'       => [['paymentable_id' => 'inv-c'], false],
            'faktur tujuan diganti'      => [['allocation_lines' => $line('inv-a', 'inv-c')], false],
            'faktur tujuan dihapus'      => [['allocation_lines' => $line('inv-a')], false],
            'daftar alokasi dikosongkan' => [['allocation_lines' => null], false],
        ];
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('rateTransactionChanges')]
    public function test_the_recorded_rate_actor_belongs_to_one_transaction(array $change, bool $kept): void {
        $this->enableSettlement();
        $transaction = [
            'payment_type'     => 'receive',
            'party_type'       => 'customer',
            'partyable_id'     => 'party-1',
            'paymentable_id'   => null,
            'allocation_lines' => [['document_id' => 'inv-a'], ['document_id' => 'inv-b']],
        ];
        $rate = [
            'currency_code'                 => 'USD',
            'exchange_rate'                 => '9000',
            'exchange_rate_date'            => '2026-12-05',
            'exchange_rate_source'          => 'manual_input',
            'exchange_rate_override_reason' => 'Kurs bank',
        ];
        $existing = (new PaymentEntry)->forceFill([...$transaction, ...$rate, 'exchange_rate_override_by_id' => 'actor-1']);
        // Tanpa izin sesi: hanya pelaku tersimpan yang dapat dipertahankan.
        Auth::login($this->user);

        $actor = app(PaymentRateOverride::class)->recordedActor($existing, [...$transaction, ...$rate, ...$change]);

        $this->assertSame($kept ? 'actor-1' : null, $actor);
    }

    // ---- Aksi alokasi ----------------------------------------------------------------------------------------------

    public function test_an_advance_can_be_applied_and_reversed(): void {
        $this->enableSettlement();
        $payment = $this->advance(1000);
        $invoice = $this->bookedSalesInvoice(700, null, null);

        $this->http()->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => [['id' => $invoice->id, 'amount' => 600]]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $allocation = PaymentAllocation::query()->withoutGlobalScopes()->sole();
        $this->assertSame([600.0, 'advance_application'], [$invoice->fresh()->paid_amount, $allocation->kind]);

        $this->http()->post("/paymentAllocations/{$allocation->id}/reverse")->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([0.0, 'reversed'], [$invoice->fresh()->paid_amount, PaymentAllocation::query()->withoutGlobalScopes()->sole()->status]);
        $this->http()->post("/paymentAllocations/{$allocation->id}/reverse")->assertForbidden();
    }

    /** Aturan Cabang butir 3: pengguna cabang utama mengubah dokumen cabang lain tanpa berpindah cabang. */
    public function test_the_main_branch_user_applies_and_reverses_an_advance_of_another_branch(): void {
        $this->enableSettlement();
        $active  = Branch::create(['name' => 'Cabang Aktif', 'code' => 'CK']);
        $session = ['currentBranch' => $active->id];
        $payment = $this->advance(1000);
        DB::table('payment_entries')->where('id', $payment->id)->update(['branch_id' => $this->otherBranch->id]);
        $invoice = $this->moveToBranch($this->bookedSalesInvoice(700, null, null), $this->otherBranch);

        $this->http(session: $session)->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => [['id' => $invoice->id, 'amount' => 600]]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $allocation = PaymentAllocation::query()->withoutGlobalScopes()->sole();

        $panel = $this->panel("/paymentEntries/{$payment->id}", 'PaymentEntries/Show', session: $session);
        $this->assertTrue($panel['rows'][0]['can_reverse']);

        $this->http(user: $this->branchOwner($active), session: $session)->post("/paymentAllocations/{$allocation->id}/reverse")->assertNotFound();
        $this->http(session: $session)->post("/paymentAllocations/{$allocation->id}/reverse")
            ->assertSessionHasNoErrors()->assertSessionHas('success')->assertSessionHas('currentBranch', $active->id);
        $this->assertSame('reversed', $allocation->fresh()->status);
    }

    public function test_service_errors_of_an_action_come_back_on_the_row(): void {
        $this->enableSettlement();
        $payment = $this->advance(1000);
        $invoice = $this->bookedSalesInvoice(700, null, null);

        $this->http()->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => [['id' => $invoice->id, 'amount' => 800]]])
            ->assertSessionHasErrors('allocations.0.amount');
        $this->http()->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => []])->assertSessionHasErrors('allocations');
        $this->assertSame(0, PaymentAllocation::query()->withoutGlobalScopes()->count());
    }

    /**
     * @return array<string, array{0: class-string, 1: string}>
     */
    public static function advanceDenials(): array {
        return [
            'tanpa izin alokasi'       => [PaymentAllocation::class, 'read'],
            'tanpa submit pembayaran'  => [PaymentEntry::class, 'submit'],
            'tanpa read faktur tujuan' => [SalesInvoice::class, 'read'],
        ];
    }

    #[DataProvider('advanceDenials')]
    public function test_applying_an_advance_requires_each_permission(string $model, string $action): void {
        $this->enableSettlement();
        $payment = $this->advance(1000);
        $invoice = $this->bookedSalesInvoice(700, null, null);

        $this->http($this->permissionsWithout($model, $action))
            ->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => [['id' => $invoice->id, 'amount' => 600]]])
            ->assertForbidden();
        $this->assertSame(0, PaymentAllocation::query()->withoutGlobalScopes()->count());
    }

    public function test_applying_an_advance_checks_the_branch_of_the_payment_and_of_every_invoice(): void {
        $this->enableSettlement();
        $payment = $this->advance(1000);
        $mine    = $this->bookedSalesInvoice(700, null, null);
        $other   = $this->moveToBranch($this->bookedSalesInvoice(300, null, null), $this->otherBranch);

        // Pembayaran di cabang utama, pengguna cabang lain: sejak SEC-10 pembayaran cabang lain tak terbaca scope cabang dan dijawab
        // 404 seragam (keberadaannya tidak bocor), bukan 403.
        $this->http(user: $this->branchUser($this->otherBranch))
            ->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => [['id' => $other->id, 'amount' => 100]]])->assertNotFound();

        // Pembayaran di cabangnya sendiri: faktur cabang lain di daftar ditolak seluruhnya.
        DB::table('payment_entries')->where('id', $payment->id)->update(['branch_id' => $this->otherBranch->id]);
        $this->http(user: $this->branchUserWithDefault($this->otherBranch))
            ->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => [['id' => $other->id, 'amount' => 100], ['id' => $mine->id, 'amount' => 100]]])->assertForbidden();
        $this->assertSame(0, PaymentAllocation::query()->withoutGlobalScopes()->count());
    }

    public function test_return_credit_can_be_applied_to_another_invoice(): void {
        $this->enableSettlement();
        [$return, $target] = $this->openCredit();

        $this->http()->getJson("/paymentAllocations/open-documents/salesInvoice/{$return->id}")
            ->assertOk()->assertJsonPath('documents.0.id', $target->id);
        $this->http()->post("/paymentAllocations/credit/salesInvoice/{$return->id}", ['allocations' => [['id' => $target->id, 'amount' => 100]]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(100.0, $target->fresh()->credited_amount);
    }

    public function test_credit_endpoints_require_permissions_and_branch(): void {
        $this->enableSettlement();
        [$return, $target] = $this->openCredit();
        $body              = ['allocations' => [['id' => $target->id, 'amount' => 100]]];
        $before            = PaymentAllocation::query()->withoutGlobalScopes()->count();

        foreach ([$this->permissionsWithout(PaymentAllocation::class, 'read'), $this->permissionsWithout(SalesInvoice::class, 'submit')] as $permissions) {
            $this->http($permissions)->getJson("/paymentAllocations/open-documents/salesInvoice/{$return->id}")->assertForbidden();
            $this->http($permissions)->post("/paymentAllocations/credit/salesInvoice/{$return->id}", $body)->assertForbidden();
        }
        $outside = $this->branchUser($this->otherBranch);
        // Cabang aktifnya diisi cabang miliknya (SEC-9), sehingga retur cabang lain tidak ditemukan.
        $this->http(user: $outside)->getJson("/paymentAllocations/open-documents/salesInvoice/{$return->id}")->assertNotFound();
        $this->http(user: $outside)->post("/paymentAllocations/credit/salesInvoice/{$return->id}", $body)->assertNotFound();
        // Retur boleh diakses, faktur tujuannya tidak.
        $this->moveToBranch($return, $this->otherBranch);
        $outside = $this->branchUserWithDefault($this->otherBranch);
        $this->http(user: $outside)->post("/paymentAllocations/credit/salesInvoice/{$return->id}", $body)->assertForbidden();
        // Faktur biasa bukan sumber kredit.
        $this->http()->post("/paymentAllocations/credit/salesInvoice/{$target->id}", $body)->assertForbidden();
        $this->assertSame($before, PaymentAllocation::query()->withoutGlobalScopes()->count());

        // Cabang utama yang dipilih menjangkau retur dan tujuan di cabang lain.
        $this->moveToBranch($target, $this->otherBranch);
        $this->http(session: ['currentBranch' => $this->branch->id])->post("/paymentAllocations/credit/salesInvoice/{$return->id}", $body)->assertSessionHasNoErrors();
        $this->assertSame($before + 1, PaymentAllocation::query()->withoutGlobalScopes()->count());
    }

    public function test_reversal_requires_the_cancel_permission_and_the_branch(): void {
        $this->enableSettlement();
        $payment = $this->advance(1000);
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $this->http()->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => [['id' => $invoice->id, 'amount' => 600]]])->assertSessionHasNoErrors();
        $allocation = PaymentAllocation::query()->withoutGlobalScopes()->sole();
        $url        = "/paymentAllocations/{$allocation->id}/reverse";

        $this->http($this->permissionsWithout(PaymentAllocation::class, 'read'))->post($url)->assertForbidden();
        $this->http($this->permissionsWithout(PaymentEntry::class, 'cancel'))->post($url)->assertForbidden();
        // Route model binding memakai saringan cabang: alokasi cabang lain tidak ditemukan.
        $this->http(user: $this->branchUser($this->otherBranch))->post($url)->assertNotFound();
        $this->assertSame('active', PaymentAllocation::query()->withoutGlobalScopes()->sole()->status);
    }

    public function test_a_payment_allocation_cannot_be_reversed_alone(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $this->approve($this->receipt($invoice, 700));
        $allocation = PaymentAllocation::query()->withoutGlobalScopes()->sole();

        $this->http()->post("/paymentAllocations/{$allocation->id}/reverse")->assertForbidden();
    }

    // ---- Saringan dan panel ----------------------------------------------------------------------------------------

    public function test_allocation_queries_follow_the_payment_or_source_branch(): void {
        $this->enableSettlement();
        [$return, $target] = $this->openCredit();
        $this->http()->post("/paymentAllocations/credit/salesInvoice/{$return->id}", ['allocations' => [['id' => $target->id, 'amount' => 100]]])->assertSessionHasNoErrors();
        $total = PaymentAllocation::query()->withoutGlobalScopes()->count();
        $this->assertGreaterThan(0, $total);

        Auth::login($this->branchUserWithDefault($this->otherBranch));
        // Cabang utama yang bukan miliknya sebagai pilihan: ditolak seluruhnya (SEC-5).
        session(['currentBranch' => $this->branch->id, BranchAccess::FALLBACK_SESSION_KEY => null]);
        $this->assertSame(0, PaymentAllocation::query()->count());
        session(['currentBranch' => null]);
        $this->assertSame(0, PaymentAllocation::query()->count());
        Auth::login($this->user);
        $this->assertSame($total, PaymentAllocation::query()->count());

        // Alokasi tanpa Payment Entry mengikuti cabang dokumen sumbernya (M-5).
        $this->moveToBranch($return, $this->otherBranch);
        $this->moveToBranch($target, $this->otherBranch);
        $credit = fn () => PaymentAllocation::query()->whereNull('payment_entry_id')->where('allocatable_id', $target->id)->count();
        Auth::login($this->branchUserWithDefault($this->otherBranch));
        $this->assertSame(1, $credit());
    }

    public function test_detail_pages_expose_the_allocation_panel_and_actions(): void {
        $this->enableSettlement();
        $payment = $this->advance(1000);
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $this->http()->post("/paymentAllocations/advance/{$payment->id}", ['allocations' => [['id' => $invoice->id, 'amount' => 600]]])->assertSessionHasNoErrors();

        $panel = $this->panel("/paymentEntries/{$payment->id}", 'PaymentEntries/Show');
        $this->assertFalse($panel['forbidden']);
        $this->assertSame([$invoice->id, true], [$panel['rows'][0]['target']['id'], $panel['rows'][0]['can_reverse']]);
        $this->assertSame('400.0000', $panel['advance']['available']);
        $this->assertIsBool($panel['advance']['can_override_rate']);
        $withoutOverride = $this->panel("/paymentEntries/{$payment->id}", 'PaymentEntries/Show', $this->permissionsWithout(PaymentEntry::class, 'override_exchange_rate'));
        $this->assertFalse($withoutOverride['advance']['can_override_rate']);
        $this->assertNotEmpty($panel['journals']);

        $onInvoice = $this->panel("/salesInvoices/{$invoice->id}", 'SalesInvoice/Show');
        $this->assertSame($payment->id, $onInvoice['rows'][0]['payment']['id']);
        $this->assertNull($onInvoice['credit']);

        $this->assertPanelRegistered("/paymentEntries/{$payment->id}", true);
        $this->assertPanelRegistered("/salesInvoices/{$invoice->id}", true);
        $this->assertPanelRegistered('/purchaseInvoices/' . $this->bookedPurchaseInvoice(100, null, null)->id, true);
        $this->assertPanelRegistered("/paymentEntries/{$payment->id}", false, $this->permissionsWithout(PaymentAllocation::class, 'select'));
        $this->assertPanelRegistered("/salesInvoices/{$invoice->id}", false, $this->permissionsWithout(PaymentAllocation::class, 'select'));

        $withoutJournal = $this->panel("/paymentEntries/{$payment->id}", 'PaymentEntries/Show', $this->permissionsWithout(Journal::class, 'read'));
        $this->assertNull($withoutJournal['journals']);
        $this->assertNull($withoutJournal['rows'][0]['journal']);

        // Pembayaran cabang utama tidak terbaca pengguna cabang lain (batas cabang P3): halamannya dijawab 404.
        $this->http(user: $this->branchUser($this->otherBranch))->get("/paymentEntries/{$payment->id}")->assertNotFound();
    }

    public function test_the_panel_is_registered_with_the_switch_off_only_when_rows_exist(): void {
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $this->makeSchedule($invoice, 700);
        $draft = $this->receipt($invoice, 700);

        $this->assertPanelRegistered("/paymentEntries/{$draft->id}", false);
        $this->assertPanelRegistered("/salesInvoices/{$invoice->id}", false);

        $this->approve($draft);

        $this->assertPanelRegistered("/paymentEntries/{$draft->id}", true);
        $this->assertPanelRegistered("/salesInvoices/{$invoice->id}", true);
    }

    public function test_reloading_other_props_does_not_check_whether_the_panel_applies(): void {
        $this->shimJsonOverlaps();
        $invoice = $this->bookedSalesInvoice(700, null, null);
        $payment = $this->receipt($invoice, 700);
        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            $queries += str_contains($query->sql, '"payment_allocations"') ? 1 : 0;
        });
        $reload = fn (string $url, string $component, string $only) => $this->http()->get($url, [
            'X-Inertia'                   => 'true',
            'X-Inertia-Partial-Component' => "Finances/{$component}",
            'X-Inertia-Partial-Data'      => $only,
            'X-Requested-With'            => 'XMLHttpRequest',
            'X-Inertia-Version'           => $this->inertiaVersion(),
        ])->assertOk();

        // Sakelar mati: relevansi panel perlu membaca `payment_allocations`.
        $reload("/paymentEntries/{$payment->id}", 'PaymentEntries/Show', 'paymentSettings');
        $reload("/salesInvoices/{$invoice->id}", 'SalesInvoice/Show', 'taxRuleVersions');
        $this->assertSame(0, $queries);

        $reload("/paymentEntries/{$payment->id}", 'PaymentEntries/Show', 'allocationPanelVisible')->assertJsonPath('props.allocationPanelVisible', false);
        $this->assertSame(1, $queries);
    }

    public function test_the_allocation_panel_queries_do_not_grow_with_its_rows(): void {
        $this->enableSettlement();
        $payment  = $this->advance(1000);
        $invoices = array_map(fn (): SalesInvoice => $this->bookedSalesInvoice(100, null, null), range(1, 3));
        $apply    = fn (array $targets) => $this->http()->post("/paymentAllocations/advance/{$payment->id}", [
            'allocations' => array_map(fn (SalesInvoice $invoice): array => ['id' => $invoice->id, 'amount' => 100], $targets),
        ])->assertSessionHasNoErrors();

        $queries  = 0;
        $counting = false;
        DB::listen(function () use (&$queries, &$counting): void {
            $queries += $counting ? 1 : 0;
        });
        $measure = function () use (&$queries, &$counting, $payment): array {
            $queries  = 0;
            $counting = true;
            $panel    = $this->panel("/paymentEntries/{$payment->id}", 'PaymentEntries/Show');
            $counting = false;

            return [\count($panel['rows']), $queries];
        };

        $apply([$invoices[0]]);
        [$oneRow, $oneRowQueries] = $measure();
        $apply([$invoices[1], $invoices[2]]);
        [$threeRows, $threeRowQueries] = $measure();

        $this->assertSame([1, 3], [$oneRow, $threeRows]);
        $this->assertSame($oneRowQueries, $threeRowQueries);
    }

    public function test_branch_access_is_resolved_once_per_request_and_follows_the_user(): void {
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            $reads += str_starts_with($query->sql, 'select') && str_contains($query->sql, '"user_branch"') ? 1 : 0;
        });
        $allowed = fn (): ?array => app(FinanceBranchAccess::class)->allowedBranchIds();
        $other   = $this->branchUserWithDefault($this->otherBranch);
        session(['currentBranch' => null]);

        Auth::login($this->user);
        $reads = 0;
        $this->assertNull($allowed());
        $this->assertNull($allowed());
        $this->assertSame(1, $reads);

        Auth::login($other);
        $reads = 0;
        $this->assertSame([$this->otherBranch->id], $allowed());
        $this->assertSame([$this->otherBranch->id], $allowed());
        // Status cabang utama dan keanggotaan pivot dibaca lewat `BranchAccess` (cache yang sama dengan listing), sekali
        // masing-masing; pemanggilan kedua tidak membaca lagi.
        $this->assertSame(2, $reads);

        // Cabang terpilih lain: dihitung ulang.
        $third = Branch::create(['name' => 'Cabang Tiga', 'code' => 'CT']);
        session(['currentBranch' => $third->id]);
        $this->assertSame([], $allowed());

        // Request baru: keanggotaan dibaca lagi.
        $other->branches()->attach($third->id);
        $this->assertSame([], $allowed());
        // Request (proses) baru: cache keanggotaan `BranchAccess` juga mulai kosong.
        BranchScopeCache::forget();
        app()->instance('request', Request::create('/'));
        $this->assertSame([$third->id], $allowed());
    }

    // ---- Bantuan ---------------------------------------------------------------------------------------------------

    /**
     * @return array<class-string, array<string, bool>>
     */
    private function allPermissions(): array {
        return array_fill_keys([PaymentEntry::class, PaymentAllocation::class, SalesInvoice::class, PurchaseInvoice::class, Journal::class, ExchangeRate::class], self::FULL);
    }

    /**
     * @return array<class-string, array<string, bool>>
     */
    private function permissionsWithout(string $model, string $action): array {
        $permissions = $this->allPermissions();
        unset($permissions[$model][$action]);

        return $permissions;
    }

    /**
     * @param  array<class-string, array<string, bool>>|null  $permissions  null = semua; yang diberikan menggantikan
     *                                                                      seluruhnya, kecuali hanya `PaymentEntry`
     * @param  array<string, mixed>  $session
     * @param  list<class-string>  $onlyCreator
     */
    private function http(?array $permissions = null, ?User $user = null, array $session = [], array $onlyCreator = []): static {
        if ($permissions === null) {
            $permissions = $this->allPermissions();
        } elseif (array_keys($permissions) === [PaymentEntry::class]) {
            $permissions = [...$this->allPermissions(), ...$permissions];
        }

        $rows = [];
        foreach ($permissions as $model => $actions) {
            $mine         = \in_array($model, $onlyCreator, true);
            $rows[$model] = [0 => [$mine ? 'true' : 0 => ['model' => $model, 'level' => 0, 'only_creator' => $mine, 'permissions' => $actions]]];
        }

        $this->flushSession();
        // Izin diperiksa di konstruktor controller, dan Laravel menyimpan instance-nya pada Route. Tanpa ini request
        // kedua ke rute yang sama dalam satu tes tidak diperiksa lagi (di produksi tiap request memakai instance baru).
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }

        // withCredentials: tanpa ini getJson/postJson tidak mengirim cookie `lang`.
        return $this
            ->withCredentials()
            ->withSession(['permissions' => $rows, 'permissions_version' => '0|0|0|0', 'currentBranch' => null, ...$session])
            ->withCookie('lang', 'en')
            ->actingAs($user ?? $this->user);
    }

    /**
     * Faktur USD 100 dan isian penerimaannya pada kurs ketikan 9.000 (master 15.600).
     *
     * @return array{0: SalesInvoice, 1: array<string, mixed>}
     */
    private function manualRatePayment(): array {
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());
        $invoice = $this->bookedSalesInvoice(100, '15500');
        $payload = [
            ...$this->storePayload(100, []),
            'paymentable'                   => ['id' => $invoice->id],
            'currency'                      => ['code' => 'USD'],
            'exchange_rate'                 => 9000,
            'exchange_rate_override_reason' => 'Kurs bank',
        ];
        unset($payload['allocations']);

        return [$invoice, $payload];
    }

    /**
     * Draft kurs ketikan tanpa jejak pelaku, seperti yang disimpan selagi sakelar mati sebelum keputusan 26 Desember 2026
     * (no. 1) menolak pembayaran valas. Sakelar ditinggalkan mati.
     *
     * @param  array<string, mixed>  $payload
     */
    private function legacyManualRateDraft(array $payload): PaymentEntry {
        $this->enableSettlement();
        $this->http($this->rateOverrider())->post('/paymentEntries', $payload)->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->sole();
        DB::table('payment_entries')->where('id', $draft->id)->update(['exchange_rate_override_by_id' => null]);
        app(PaymentSettlementSwitch::class)->disable();

        return $draft->fresh();
    }

    /**
     * @return array<class-string, array<string, bool>>
     */
    private function rateOverrider(): array {
        return [PaymentEntry::class => [...self::FULL, PaymentRateOverride::PERMISSION => true]];
    }

    private function withCashMethod(PaymentEntry $payment): PaymentEntry {
        DB::table('payment_entries')->where('id', $payment->id)->update(['payment_method_id' => $this->makeCashPaymentMethod($this->cash)->id]);

        return $payment->fresh();
    }

    private function assertRateRefused(PaymentEntry $payment): void {
        Auth::login($this->user);
        try {
            $this->approve($payment);
            $this->fail('Kurs ketikan tanpa jejak pelaku harus ditolak saat disetujui.');
        } catch (ValidationException $e) {
            $this->assertSame(['exchange_rate' => [__('finances/paymentEntry.errors.override_unrecorded')]], $e->errors());
        }
    }

    /**
     * @param  list<User>  $approvers  satu langkah per approver, berurutan
     */
    private function createApprovalScheme(array $approvers): void {
        $scheme = ApprovalScheme::create([
            'name'          => 'Skema Payment Entry',
            'permission_id' => Permission::query()->where('model', PaymentEntry::class)->value('id'),
            'name_model'    => 'PaymentEntry',
            'model'         => PaymentEntry::class,
            'is_active'     => true,
            'trigger_on'    => 'submit',
        ]);
        foreach ($approvers as $sequence => $approver) {
            $scheme->steps()->create(['sequence' => $sequence, 'approver_type' => 'user', 'approverable_type' => User::class, 'approverable_id' => $approver->id]);
        }
    }

    /** Pengguna satu cabang yang cabang itu juga cabang bawaannya (dipakai bila belum memilih cabang, P2). */
    private function branchUserWithDefault(Branch $branch): User {
        $user = $this->branchUser($branch);
        $user->forceFill(['default_branch_id' => $branch->id])->save();

        return $user;
    }

    private function branchUser(Branch $branch): User {
        $user = User::factory()->create();
        $user->branches()->attach($branch->id);

        return $user;
    }

    /**
     * @template T of SalesInvoice|PurchaseInvoice
     *
     * @param  T  $invoice
     * @return T
     */
    private function moveToBranch(SalesInvoice|PurchaseInvoice $invoice, Branch $branch): SalesInvoice|PurchaseInvoice {
        DB::table($invoice->getTable())->where('id', $invoice->id)->update(['branch_id' => $branch->id]);

        return $invoice->fresh();
    }

    /**
     * @param  array<string, string>  $query
     */
    private function openDocumentsUrl(array $query = []): string {
        return '/paymentAllocations/open-documents?' . http_build_query(['payment_type' => 'receive', 'party_id' => $this->customerId, ...$query]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function previewPayload(array $extra): array {
        return ['payment_type' => 'receive', 'party_type' => 'customer', 'partyable' => ['id' => $this->customerId], 'date' => now()->toDateString(), ...$extra];
    }

    /**
     * @param  list<array<string, mixed>>  $allocations
     * @return array<string, mixed>
     */
    private function storePayload(float $paid, array $allocations): array {
        return [
            'date'         => now()->toDateString(),
            'payment_type' => 'receive',
            'party_type'   => 'customer',
            'partyable'    => ['id' => $this->customerId],
            'paid_amount'  => $paid,
            'allocations'  => $allocations,
        ];
    }

    /** Draft disetujui lewat service seperti alur persetujuan (metode pembayaran untuk jurnal kas). */
    private function approveAsSubmitted(PaymentEntry $payment): PaymentEntry {
        DB::table('payment_entries')->where('id', $payment->id)->update(['payment_method_id' => $this->makeCashPaymentMethod($this->cash)->id]);

        return $this->approve($payment);
    }

    /** Penerimaan tanpa dokumen yang sudah disetujui: seluruhnya uang muka. */
    private function advance(float $amount): PaymentEntry {
        return $this->approve($this->unlinkedReceipt($amount, null, ['partyable_id' => $this->customerId]));
    }

    /**
     * Retur atas faktur yang sudah lunas, sehingga kreditnya terbuka, dan faktur lain milik pihak yang sama.
     *
     * @return array{0: SalesInvoice, 1: SalesInvoice}
     */
    private function openCredit(): array {
        $original = $this->bookedSalesInvoice(500, null, null);
        $this->makeSchedule($original, 500);
        $this->approve($this->receipt($original, 500));
        $return = $this->bookedSalesReturn($original->fresh(), 200);
        $target = $this->bookedSalesInvoice(700, null, null);

        return [$return, $target];
    }

    /**
     * @param  array<class-string, array<string, bool>>|null  $permissions
     * @return array<string, mixed>
     */
    private function panel(string $url, string $component, ?array $permissions = null, ?User $user = null, array $session = []): array {
        $response = $this->http($permissions, $user, $session)->get($url, [
            'X-Inertia'                   => 'true',
            'X-Inertia-Partial-Component' => "Finances/{$component}",
            'X-Inertia-Partial-Data'      => 'allocationPanel',
            'X-Requested-With'            => 'XMLHttpRequest',
            'X-Inertia-Version'           => $this->inertiaVersion(),
        ])->assertOk();

        return $response->json('props.allocationPanel');
    }

    /**
     * Halaman penuh: panel yang tidak berlaku tidak boleh didaftarkan sebagai deferred prop (tanpa request sia-sia).
     *
     * @param  array<class-string, array<string, bool>>|null  $permissions
     */
    private function assertPanelRegistered(string $url, bool $expected, ?array $permissions = null, ?User $user = null): void {
        $this->shimJsonOverlaps();
        $response = $this->http($permissions, $user)->get($url, [
            'X-Inertia'         => 'true',
            'X-Requested-With'  => 'XMLHttpRequest',
            'X-Inertia-Version' => $this->inertiaVersion(),
        ])->assertOk();

        $deferred = array_merge([], ...array_values($response->json('deferredProps') ?? []));
        $this->assertSame([$expected, $expected], [$response->json('props.allocationPanelVisible'), \in_array('allocationPanel', $deferred, true)], $url);
    }

    /**
     * Salinan mentah sebuah faktur (cukup untuk daftar tagihan terbuka; tanpa jurnal).
     *
     * @param  array<string, mixed>  $changes
     */
    private function cloneInvoice(SalesInvoice $invoice, int $count, array $changes = []): void {
        $generated = array_column(array_filter(Schema::getColumns('sales_invoices'), fn (array $column): bool => $column['generation'] !== null), 'name');
        $row       = array_diff_key((array) DB::table('sales_invoices')->where('id', $invoice->id)->first(), array_flip($generated));
        $rows      = array_map(fn (): array => [...$row, ...$changes, 'id' => strtolower((string) Str::ulid()), 'code' => 'SI-BULK-' . Str::random(12)], range(1, $count));

        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('sales_invoices')->insert($chunk);
        }
    }

    private function inertiaVersion(): string {
        return (string) app(HandleInertiaRequests::class)->version(request());
    }

    private function shimJsonOverlaps(): void {
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', function (?string $a, ?string $b): int {
            $left  = json_decode($a ?? '[]', true) ?? [];
            $right = json_decode($b ?? '[]', true) ?? [];

            return array_intersect($left, $right) !== [] ? 1 : 0;
        }, 2);
    }
}
