<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Listeners\Finances\Ledger\PostPurchaseInvoiceGeneralLedger;
use App\Listeners\Finances\Ledger\PostSalesInvoiceGeneralLedger;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\MixedSettlementHistory;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Nota kredit dari retur (Finance Fase 4, Task 8.1 dan 8.3; Requirement 6; keputusan pemilik produk 4 Desember 2026, R1):
 * retur mengurangi sisa faktur asal hanya saat sakelar pelunasan nyala, sisanya kredit terbuka yang dapat dipakai ke
 * faktur lain atau dikembalikan.
 */
class ReturnCreditAllocationTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    // ------------------------------------------------------------------ nota kredit otomatis

    public function test_an_approved_sales_return_reduces_what_is_left_on_the_original_invoice(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->makeSchedule($original, 1000);

        $return = $this->bookedSalesReturn($original, 300);

        $original->refresh();
        $this->assertSame([0.0, 300.0, 700.0], [$original->paid_amount, $original->credited_amount, $original->outstanding_amount]);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $original->status);
        $this->assertSame([0.0, 300.0, 0.0], [$return->paid_amount, $return->credited_amount, $return->outstanding_amount]);
        $this->assertContains(FormStatus::RETURNED, $return->status);

        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame(
            [null, SalesInvoice::class, $return->id, $original->id, 'credit_note', '300.0000', '0.0000', null],
            [$allocation->payment_entry_id, $allocation->source_type, $allocation->source_id, $allocation->allocatable_id, $allocation->kind, $allocation->allocated_amount, $allocation->realized_fx, $allocation->journal_id],
        );
        $schedule = $original->paymentSchedules()->sole();
        $this->assertSame([0.0, 300.0, 700.0], [$schedule->paid_amount, $schedule->credited_amount, $schedule->outstanding_amount]);
        $this->assertSame(0.0, $return->paymentSchedules()->sole()->outstanding_amount);

        $items = $this->customerOpenItems();
        $this->assertSame([['invoice', $original->id, '700.0000', '700.0000']], $this->summary($items));
        $this->assertSame('700.0000', $this->customerBalance());
        $this->assertSame('sebagian', DB::table('report_sales_invoices')->where('id', $original->id)->value('payment_status'));
        $this->assertSame('lunas', DB::table('report_sales_invoices')->where('id', $return->id)->value('payment_status'));
    }

    public function test_a_return_does_not_touch_the_original_invoice_while_the_switch_is_off(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->makeSchedule($original, 1000);

        $return = $this->bookedSalesReturn($original, 300);

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame([0.0, 1000.0], [$original->fresh()->credited_amount, $original->fresh()->outstanding_amount]);
        $this->assertSame([0.0, 300.0], [$return->credited_amount, $return->outstanding_amount]);
        $this->assertSame(1000.0, $original->paymentSchedules()->sole()->outstanding_amount);
        $this->assertSame(
            [['invoice', $original->id, '1000.0000', '1000.0000'], ['credit', $return->id, '300.0000', '-300.0000']],
            $this->summary($this->customerOpenItems()),
        );
    }

    public function test_a_purchase_return_reduces_what_is_owed_on_the_original_invoice(): void {
        $this->enableSettlement();
        $original = $this->bookedPurchaseInvoice(1000, null, null);

        $return = $this->bookedPurchaseReturn($original, 400);

        $this->assertSame([400.0, 600.0], [$original->fresh()->credited_amount, $original->fresh()->outstanding_amount]);
        $this->assertSame(0.0, $return->outstanding_amount);
        $this->assertSame('-600.0000', $this->supplierBalance());
    }

    public function test_only_what_is_still_unpaid_is_absorbed_and_the_rest_stays_as_open_credit(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 700));

        $return = $this->bookedSalesReturn($original->fresh(), 500);

        $original->refresh();
        $this->assertSame([700.0, 300.0, 0.0], [$original->paid_amount, $original->credited_amount, $original->outstanding_amount]);
        $this->assertContains(FormStatus::PAID, $original->status);
        $this->assertNotContains(FormStatus::PARTIALLY_PAID, $original->status);
        $this->assertSame([300.0, 200.0], [$return->credited_amount, $return->outstanding_amount]);
        $this->assertSame([['credit', $return->id, '200.0000', '-200.0000']], $this->summary($this->customerOpenItems()));

        // Pengembalian dana dibatasi kredit yang masih terbuka.
        $this->assertRejected(fn () => $this->approve($this->receipt($return->fresh(), 300, null, ['payment_type' => 'pay'])), 'paid_amount');
        $this->approve($this->receipt($return->fresh(), 200, null, ['payment_type' => 'pay']));

        $this->assertSame(0.0, $return->fresh()->outstanding_amount);
        $this->assertSame([], $this->customerOpenItems());
        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_a_return_on_a_paid_invoice_leaves_the_whole_credit_open(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 1000));

        $return = $this->bookedSalesReturn($original->fresh(), 300);

        $this->assertSame(0, PaymentAllocation::query()->where('kind', 'credit_note')->count());
        $this->assertSame(300.0, $return->outstanding_amount);
    }

    public function test_the_credit_is_created_only_once(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->bookedSalesReturn($original, 300);

        $this->assertNull(app(PaymentAllocationService::class)->autoAllocateCreditNote($return->fresh()));

        app(PaymentAllocationService::class)->reverseAllocation(PaymentAllocation::query()->sole());

        // Sesudah dibatalkan, pengulangan posting tidak menerapkannya lagi diam-diam.
        $this->assertNull(app(PaymentAllocationService::class)->autoAllocateCreditNote($return->fresh()));
        $this->assertSame(1000.0, $original->fresh()->outstanding_amount);
    }

    public function test_with_queued_posting_the_credit_is_created_after_the_return_is_posted(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->draftSalesReturn($original, 300);
        $captured = null;
        Event::fake([SalesInvoiceGeneralLedgerPostingRequested::class]);

        app(SalesInvoiceService::class)->onApproved($return);
        Event::assertDispatched(SalesInvoiceGeneralLedgerPostingRequested::class, function (SalesInvoiceGeneralLedgerPostingRequested $event) use (&$captured): bool {
            $captured = $event;

            return true;
        });

        $this->assertSame(0, PaymentAllocation::query()->count());

        (new PostSalesInvoiceGeneralLedger)->handle($captured);

        $this->assertSame('300.0000', PaymentAllocation::query()->sole()->allocated_amount);
        $this->assertSame(700.0, $original->fresh()->outstanding_amount);
    }

    public function test_with_queued_posting_a_return_on_a_mixed_foreign_invoice_is_still_not_approved(): void {
        $original = $this->bookedSalesInvoice(1000, '15500');
        $this->approveLegacy($this->receipt($original, 200, '15500'));
        $this->enableSettlement();
        $return = $this->draftSalesReturn($original->fresh(), 300, '15600');
        Event::fake([SalesInvoiceGeneralLedgerPostingRequested::class]);

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->onApproved($return), 'return_against');

        Event::assertNotDispatched(SalesInvoiceGeneralLedgerPostingRequested::class);
        $this->assertNotContains(FormStatus::RETURNED, $return->fresh()->status);
        $this->assertSame(0, PaymentAllocation::query()->where('kind', 'credit_note')->count());
    }

    /**
     * @return array<string, array{0: bool, 1: string, 2: string}> retur pembelian?, kurs retur, peran yang dipakai
     */
    public static function exchangeDifferences(): array {
        return [
            'retur penjualan, kurs naik (untung)'  => [false, '15600', 'fx_gain'],
            'retur penjualan, kurs turun (rugi)'   => [false, '15400', 'fx_loss'],
            'retur pembelian, kurs naik (rugi)'    => [true, '15600', 'fx_loss'],
            'retur pembelian, kurs turun (untung)' => [true, '15400', 'fx_gain'],
        ];
    }

    #[DataProvider('exchangeDifferences')]
    public function test_a_return_with_an_exchange_difference_is_not_approved_without_its_account(bool $purchase, string $rate, string $role): void {
        $this->enableSettlement();
        $original = $purchase ? $this->bookedPurchaseInvoice(1000, '15500') : $this->bookedSalesInvoice(1000, '15500');
        $return   = $purchase ? $this->draftPurchaseReturn($original, 300, $rate) : $this->draftSalesReturn($original, 300, $rate);
        $service  = app($purchase ? PurchaseInvoiceService::class : SalesInvoiceService::class);
        $this->unmapRole($role);
        // Posting lewat antrean: tanpa pemeriksaan di depan, persetujuan lolos dan kreditnya baru gagal di job.
        Event::fake([SalesInvoiceGeneralLedgerPostingRequested::class, PurchaseInvoiceGeneralLedgerPostingRequested::class]);

        try {
            $service->onApproved($return->fresh());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($role, implode(' ', $e->errors()['status'] ?? []));
        }

        Event::assertNothingDispatched();
        $this->assertNotContains(FormStatus::RETURNED, $return->fresh()->status);
    }

    #[DataProvider('exchangeDifferences')]
    public function test_only_the_exchange_account_that_will_be_used_is_required(bool $purchase, string $rate, string $role): void {
        $this->enableSettlement();
        $original = $purchase ? $this->bookedPurchaseInvoice(1000, '15500') : $this->bookedSalesInvoice(1000, '15500');
        $this->unmapRole($role === 'fx_gain' ? 'fx_loss' : 'fx_gain');

        $return = $purchase ? $this->bookedPurchaseReturn($original, 300, $rate) : $this->bookedSalesReturn($original, 300, $rate);

        $this->assertContains(FormStatus::RETURNED, $return->status);
        $this->assertSame('300.0000', PaymentAllocation::query()->sole()->allocated_amount);
    }

    /**
     * Kurs retur sama dengan kurs faktur, tetapi sisa nilai dasar faktur di buku besar berbeda satu satuan terkecil dari
     * `sisa x kurs` (tiga pembayaran receh), sehingga nota kreditnya menjurnal rugi kurs receh.
     */
    private function foreignInvoiceWithARoundingRemainder(): SalesInvoice {
        $original = $this->bookedSalesInvoice(100, '15333.33333333');
        foreach (range(1, 3) as $ignored) {
            $this->approve($this->receipt($original->fresh(), 0.01, '15333.33333333'));
        }

        return $original->fresh();
    }

    public function test_a_rounding_difference_at_the_same_rate_needs_its_account_before_approval(): void {
        $this->enableSettlement();
        $return = $this->draftSalesReturn($this->foreignInvoiceWithARoundingRemainder(), 100, '15333.33333333');
        $this->unmapRole('fx_loss');
        Event::fake([SalesInvoiceGeneralLedgerPostingRequested::class]);

        try {
            app(SalesInvoiceService::class)->onApproved($return->fresh());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('fx_loss', implode(' ', $e->errors()['status'] ?? []));
        }

        Event::assertNothingDispatched();
        $this->assertNotContains(FormStatus::RETURNED, $return->fresh()->status);
    }

    public function test_a_rounding_difference_at_the_same_rate_needs_only_the_account_it_uses(): void {
        $this->enableSettlement();
        $original = $this->foreignInvoiceWithARoundingRemainder();
        $this->unmapRole('fx_gain');

        $this->bookedSalesReturn($original, 100, '15333.33333333');

        $credit = PaymentAllocation::query()->where('kind', 'credit_note')->sole();
        $this->assertTrue((float) $credit->realized_fx < 0, "realized_fx {$credit->realized_fx} bukan rugi receh.");
        $this->assertNotNull($credit->journal_id);
    }

    public function test_a_return_on_a_fully_paid_mixed_foreign_invoice_is_approved_without_a_credit(): void {
        $original = $this->bookedSalesInvoice(1000, '15500');
        $this->approveLegacy($this->receipt($original, 1000, '15500'));
        $this->enableSettlement();

        $return = $this->bookedSalesReturn($original->fresh(), 300, '15600');

        $this->assertContains(FormStatus::RETURNED, $return->fresh()->status);
        $this->assertSame(0, PaymentAllocation::query()->where('kind', 'credit_note')->count());
    }

    public function test_with_queued_posting_a_credit_refused_after_approval_keeps_the_sales_journal(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, '15500');
        $this->approve($this->receipt($original, 200, '15500'));
        $return   = $this->draftSalesReturn($original->fresh(), 300, '15600');
        $captured = null;
        Event::fake([SalesInvoiceGeneralLedgerPostingRequested::class]);
        app(SalesInvoiceService::class)->onApproved($return);
        Event::assertDispatched(SalesInvoiceGeneralLedgerPostingRequested::class, function (SalesInvoiceGeneralLedgerPostingRequested $event) use (&$captured): bool {
            $captured = $event;

            return true;
        });
        // Keadaan berubah sesudah persetujuan tersimpan, sebelum job antrean berjalan.
        DB::table('payment_allocations')->update(['journal_id' => null]);

        $this->assertRefusedCreditKeepsJournal(fn () => (new PostSalesInvoiceGeneralLedger)->handle($captured), $return);
        $this->assertSame(800.0, $original->fresh()->outstanding_amount);
    }

    public function test_with_queued_posting_a_credit_refused_after_approval_keeps_the_purchase_journal(): void {
        $this->enableSettlement();
        $original = $this->bookedPurchaseInvoice(1000, '15500');
        $this->approve($this->disbursement($original, 200, '15500'));
        $return   = $this->draftPurchaseReturn($original->fresh(), 300, '15600');
        $captured = null;
        Event::fake([PurchaseInvoiceGeneralLedgerPostingRequested::class]);
        app(PurchaseInvoiceService::class)->onApproved($return);
        Event::assertDispatched(PurchaseInvoiceGeneralLedgerPostingRequested::class, function (PurchaseInvoiceGeneralLedgerPostingRequested $event) use (&$captured): bool {
            $captured = $event;

            return true;
        });
        DB::table('payment_allocations')->update(['journal_id' => null]);

        $this->assertRefusedCreditKeepsJournal(fn () => (new PostPurchaseInvoiceGeneralLedger)->handle($captured), $return);
        $this->assertSame(800.0, $original->fresh()->outstanding_amount);
    }

    /** Job antrean: persetujuan retur sudah tersimpan, jadi penolakan kredit tidak boleh ikut membuang jurnalnya. */
    private function assertRefusedCreditKeepsJournal(Closure $job, SalesInvoice|PurchaseInvoice $return): void {
        $journals = Journal::query()->withoutGlobalScopes()->where('source_type', $return::class)->where('source_id', $return->id);

        $this->assertRejected($job, 'return_against');
        $posted = $journals->count();
        $this->assertGreaterThan(0, $posted);
        $this->assertSame(FormStatus::POSTED, GlPostingStatus::query()->where('referenceable_id', $return->id)->sole()->status);
        // Job diulang antrean: jurnalnya tidak digandakan.
        $this->assertRejected($job, 'return_against');
        $this->assertSame($posted, $journals->count());
        $this->assertSame(0, PaymentAllocation::query()->where('kind', 'credit_note')->count());
    }

    public function test_credit_fills_the_schedules_after_the_payments_oldest_first(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $first    = $this->makeSchedule($original, 500, 5, 50);
        $second   = $this->makeSchedule($original, 500, 10, 50);
        $payment  = $this->approve($this->receipt($original, 200));

        $this->bookedSalesReturn($original->fresh(), 500);

        $this->assertSame([[200.0, 300.0, 0.0], [0.0, 200.0, 300.0]], $this->scheduleRows($first, $second));

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame([[0.0, 500.0, 0.0], [0.0, 0.0, 500.0]], $this->scheduleRows($first, $second));
        $this->assertSame(500.0, $original->fresh()->outstanding_amount);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $original->fresh()->status);
    }

    // ------------------------------------------------------------------ kredit terbuka ke faktur lain (Requirement 6.2)

    public function test_open_credit_can_settle_another_invoice_of_the_same_customer(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 1000));
        $return = $this->bookedSalesReturn($original->fresh(), 300);
        $other  = $this->bookedSalesInvoice(250, null, null);

        $this->allocateCredit($return, $other, 250);

        $this->assertSame([250.0, 0.0], [$other->fresh()->credited_amount, $other->fresh()->outstanding_amount]);
        $this->assertContains(FormStatus::PAID, $other->fresh()->status);
        $this->assertSame([250.0, 50.0], [$return->fresh()->credited_amount, $return->fresh()->outstanding_amount]);
        $this->assertSame([['credit', $return->id, '50.0000', '-50.0000']], $this->summary($this->customerOpenItems()));
        $this->assertSame('-50.0000', $this->customerBalance());
    }

    public function test_open_credit_is_rejected_when_it_does_not_fit_the_target(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 1000));
        $return  = $this->bookedSalesReturn($original->fresh(), 300);
        $other   = $this->bookedSalesInvoice(1000, null, null);
        $foreign = $this->bookedSalesInvoice(10);
        $small   = $this->bookedSalesInvoice(100, null, null);
        $strange = $this->bookedSalesInvoice(100, null, null);
        DB::table('sales_invoices')->where('id', $strange->id)->update(['customer_id' => $this->makeCustomerId()]);
        $purchase = $this->bookedPurchaseInvoice(100, null, null);

        $this->assertRejected(fn () => $this->allocateCredit($return, $other, 300.01), 'allocations.0.amount');
        $this->assertRejected(fn () => $this->allocateCredit($return, $small, 100.01), 'allocations.0.amount');
        $this->assertRejected(fn () => $this->allocateCredit($return, $strange, 100), 'allocations.0.document');
        $this->assertRejected(fn () => $this->allocateCredit($return, $foreign, 10), 'allocations.0.document');
        $this->assertRejected(fn () => $this->allocateCredit($return, $purchase, 100), 'allocations.0.document');
        $this->assertRejected(fn () => $this->allocateCredit($return, $return, 100), 'allocations.0.document');
        $this->assertRejected(fn () => $this->allocateCredit($other, $small, 100), 'credit_note');
        // Dua baris yang bersama-sama melebihi kredit: seluruhnya digulung.
        $this->assertRejected(fn () => app(PaymentAllocationService::class)->allocateCredit($return->fresh(), [
            AllocationInput::for($other, 250), AllocationInput::for($small, 100),
        ]), 'allocations.');

        $this->assertSame(0, PaymentAllocation::query()->where('kind', 'credit_note')->count());
        $this->assertSame(300.0, $return->fresh()->outstanding_amount);
    }

    public function test_credit_allocations_need_the_switch(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->bookedSalesReturn($original, 300);

        $this->assertRejected(fn () => $this->allocateCredit($return, $original, 100), 'status');
    }

    // ------------------------------------------------------------------ selisih kurs nota kredit (Requirement 6.3)

    public function test_a_foreign_sales_return_posts_only_the_exchange_difference(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, '15500');

        $return = $this->bookedSalesReturn($original, 300, '15600');

        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame(['4650000.0000', '4680000.0000', '30000.0000'], [$allocation->base_at_invoice_rate, $allocation->base_at_payment_rate, $allocation->realized_fx]);
        $journal = Journal::query()->withoutGlobalScopes()->findOrFail($allocation->journal_id);
        $this->assertSame(SalesInvoice::class . ":{$return->id}:credit_note:{$allocation->id}", $journal->posting_key);
        $this->assertSame([SalesInvoice::class, $return->id], [$journal->source_type, $journal->source_id]);
        $this->assertJournalLines([[$this->receivable, 30_000, 0], [$this->fxGain, 0, 30_000]], $journal);
        // Finance G1b (10 Desember 2026, U-G1b-3/4): jurnal selisih kurs mengikuti cabang dokumen retur, di header dan setiap baris
        // (sebelumnya, keputusan Fase 5 6 Desember 2026, jurnal alokasi tidak membawa cabang).
        $this->assertSame([$this->branch->id, $this->branch->id], [$return->fresh()->branch_id, $journal->branch_id]);
        $this->assertSame(2, DB::table('general_ledgers')->where('journal_id', $journal->id)->where('branch_id', $this->branch->id)->count());

        $this->assertSame([['invoice', $original->id, '700.0000', '10850000.0000']], $this->summary($this->customerOpenItems()));
        $this->assertSame('10850000.0000', $this->customerBalance());
        $this->assertCount(0, app(MixedSettlementHistory::class)->invoices());

        // Pelunasan sisanya tetap berjalan dan menghabiskan nilai dasar faktur.
        $this->approve($this->receipt($original->fresh(), 700, '15700'));

        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame([], $this->customerOpenItems());
    }

    public function test_a_foreign_purchase_return_posts_the_exchange_difference_against_the_payable(): void {
        $this->enableSettlement();
        $original = $this->bookedPurchaseInvoice(1000, '15500');

        $this->bookedPurchaseReturn($original, 300, '15600');

        $journal = Journal::query()->withoutGlobalScopes()->findOrFail(PaymentAllocation::query()->sole()->journal_id);
        $this->assertJournalLines([[$this->fxLoss, 30_000, 0], [$this->payable, 0, 30_000]], $journal);
        $this->assertSame('-10850000.0000', $this->supplierBalance());
    }

    public function test_a_credit_at_the_same_rate_needs_no_journal_and_is_not_a_mixed_history(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, '15500');

        $this->bookedSalesReturn($original, 300);

        $this->assertNull(PaymentAllocation::query()->sole()->journal_id);
        $this->assertCount(0, app(MixedSettlementHistory::class)->invoices());
        $this->approve($this->receipt($original->fresh(), 700, '15500'));
        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_rounding_is_absorbed_when_foreign_credit_is_used_up_in_parts(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(100, '15333.33333333');
        $this->approve($this->receipt($original, 100, '15333.33333333'));
        $return  = $this->bookedSalesReturn($original->fresh(), 100, '15111.11111111');
        $targets = [
            [$this->bookedSalesInvoice(33.33, '15222.22222222'), 33.33],
            [$this->bookedSalesInvoice(33.33, '15222.22222222'), 33.33],
            [$this->bookedSalesInvoice(33.34, '15222.22222222'), 33.34],
        ];

        foreach ($targets as [$target, $amount]) {
            $this->allocateCredit($return, $target, $amount);
        }

        $this->assertSame([], $this->customerOpenItems());
        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame(0.0, $return->fresh()->outstanding_amount);
        $this->assertCount(0, app(MixedSettlementHistory::class)->invoices());
    }

    public function test_a_return_on_a_mixed_foreign_invoice_is_not_approved(): void {
        $original = $this->bookedSalesInvoice(1000, '15500');
        $this->approveLegacy($this->receipt($original, 200, '15500'));
        $this->enableSettlement();
        $return = $this->draftSalesReturn($original->fresh(), 300, '15600');

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->onApproved($return), 'return_against');

        $this->assertNotContains(FormStatus::RETURNED, $return->fresh()->status);
        $this->assertSame(0, PaymentAllocation::query()->where('kind', 'credit_note')->count());
        $this->assertSame(800.0, $original->fresh()->outstanding_amount);
    }

    public function test_a_credit_with_an_exchange_difference_but_no_journal_counts_as_mixed(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, '15500');
        $return   = $this->bookedSalesReturn($original, 300, '15600');
        DB::table('payment_allocations')->update(['journal_id' => null]);

        $mixed = app(MixedSettlementHistory::class)->invoices($original->fresh(), 'payment-lain');

        $this->assertSame([$return->code], $mixed->sole()['payments']);
    }

    // ------------------------------------------------------------------ pembatalan

    public function test_canceling_a_return_reverses_its_credit_and_only_then_can_the_original_be_canceled(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, '15500');
        $return   = $this->bookedSalesReturn($original, 300, '15600');
        $service  = app(SalesInvoiceService::class);

        $this->assertRejected(fn () => $service->cancel($original->fresh()), 'status');

        $service->cancel($return->fresh());

        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame('reversed', $allocation->status);
        $this->assertNotNull($allocation->reversed_at);
        $this->assertSame('voided', DB::table('journals')->where('id', $allocation->journal_id)->value('status'));
        $this->assertSame([0.0, 1000.0], [$original->fresh()->credited_amount, $original->fresh()->outstanding_amount]);
        $this->assertContains(FormStatus::UNPAID, $original->fresh()->status);
        $this->assertSame(0.0, $return->fresh()->credited_amount);
        $this->assertSame('15500000.0000', $this->customerBalance());

        $service->cancel($original->fresh());

        $this->assertContains(FormStatus::CANCELED, $original->fresh()->status);
        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_a_credit_with_an_exchange_difference_can_be_reversed_on_its_own(): void {
        $this->enableSettlement();
        $original   = $this->bookedSalesInvoice(1000, '15500');
        $return     = $this->bookedSalesReturn($original, 300, '15600');
        $allocation = PaymentAllocation::query()->sole();

        app(PaymentAllocationService::class)->reverseAllocation($allocation);

        $allocation->refresh();
        $this->assertSame('reversed', $allocation->status);
        $this->assertSame('reversed', DB::table('journals')->where('id', $allocation->journal_id)->value('status'));
        $this->assertSame([0.0, 1000.0], [$original->fresh()->credited_amount, $original->fresh()->outstanding_amount]);
        $this->assertContains(FormStatus::UNPAID, $original->fresh()->status);
        $this->assertSame([0.0, 300.0], [$return->fresh()->credited_amount, $return->fresh()->outstanding_amount]);
        $this->assertSame('10820000.0000', $this->customerBalance());

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
        $this->assertSame('15500000.0000', $this->customerBalance());
    }

    public function test_canceling_a_return_also_releases_credit_used_on_another_invoice(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, '15500');
        $this->approve($this->receipt($original, 800, '15500'));
        $other = $this->bookedSalesInvoice(400, '15450');
        $this->makeSchedule($other, 400);
        $balance      = $this->customerBalance();
        $otherBalance = $this->documentBalance($other);

        $return = $this->bookedSalesReturn($original->fresh(), 500, '15600');
        $this->allocateCredit($return, $other->fresh(), 300);
        $this->assertSame([300.0, 100.0], [$other->fresh()->credited_amount, $other->fresh()->outstanding_amount]);
        $this->assertSame(2, PaymentAllocation::query()->where('kind', 'credit_note')->whereNotNull('journal_id')->count());

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(0, PaymentAllocation::query()->where('kind', 'credit_note')->where('status', 'active')->count());
        $this->assertSame([0.0, 200.0], [$original->fresh()->credited_amount, $original->fresh()->outstanding_amount]);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $original->fresh()->status);
        $this->assertSame([0.0, 400.0], [$other->fresh()->credited_amount, $other->fresh()->outstanding_amount]);
        $this->assertContains(FormStatus::UNPAID, $other->fresh()->status);
        $this->assertSame([[0.0, 0.0, 400.0]], $this->scheduleRows($other->paymentSchedules()->sole()));
        $this->assertSame($balance, $this->customerBalance());
        $this->assertSame($otherBalance, $this->documentBalance($other));
    }

    public function test_a_refunded_return_cannot_be_canceled_and_its_credit_stays(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 800));
        $return = $this->bookedSalesReturn($original->fresh(), 500);
        $this->approve($this->receipt($return, 100, null, ['payment_type' => 'pay']));

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->cancel($return->fresh()), 'status');

        $this->assertNotContains(FormStatus::CANCELED, $return->fresh()->status);
        $this->assertSame([100.0, 200.0], [$return->fresh()->paid_amount, $return->fresh()->credited_amount]);
        $this->assertSame(200.0, $original->fresh()->credited_amount);
        $this->assertSame('active', PaymentAllocation::query()->where('kind', 'credit_note')->sole()->status);
    }

    public function test_canceling_a_purchase_return_reverses_its_credit(): void {
        $this->enableSettlement();
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $return   = $this->bookedPurchaseReturn($original, 300);
        $service  = app(PurchaseInvoiceService::class);

        $this->assertRejected(fn () => $service->cancel($original->fresh()), 'status');

        $service->cancel($return->fresh());

        $this->assertContains(FormStatus::CANCELED, $return->fresh()->status);
        $this->assertSame('reversed', PaymentAllocation::query()->sole()->status);
        $this->assertSame([0.0, 1000.0], [$original->fresh()->credited_amount, $original->fresh()->outstanding_amount]);
        $this->assertContains(FormStatus::UNPAID, $original->fresh()->status);

        $service->cancel($original->fresh());

        $this->assertContains(FormStatus::CANCELED, $original->fresh()->status);
    }

    public function test_a_payment_allocation_cannot_be_reversed_on_its_own(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 400));

        $this->assertRejected(fn () => app(PaymentAllocationService::class)->reverseAllocation(PaymentAllocation::query()->sole()), 'status');

        $this->assertSame(400.0, $original->fresh()->paid_amount);
    }

    // ------------------------------------------------------------------ kolom turunan dan form

    public function test_outstanding_in_base_currency_follows_the_credit(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, '15500');

        $this->bookedSalesReturn($original, 300);

        $row = DB::table('sales_invoices')->where('id', $original->id)->first(['outstanding_amount', 'outstanding_amount_base_currency']);
        $this->assertEqualsWithDelta(700, $row->outstanding_amount, 1e-6);
        $this->assertEqualsWithDelta(700 * 15500, $row->outstanding_amount_base_currency, 1e-6);
    }

    public function test_the_allocation_table_keeps_its_foreign_keys_after_the_column_change(): void {
        $tables = array_map(fn (object $key): string => $key->table, DB::select('PRAGMA foreign_key_list(payment_allocations)'));
        sort($tables);

        $this->assertSame(['journals', 'payment_entries'], $tables);
    }

    public function test_an_invoice_with_credit_cannot_be_paid_beyond_what_is_left(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->bookedSalesReturn($original, 300);

        $this->assertRejected(fn () => $this->approve($this->receipt($original->fresh(), 700.01)), 'paid_amount');
        $this->approve($this->receipt($original->fresh(), 700));

        $this->assertContains(FormStatus::PAID, $original->fresh()->status);
        $this->assertSame(0.0, $original->fresh()->outstanding_amount);
    }

    private function documentBalance(SalesInvoice $invoice): string {
        return app(PartyLedgerService::class)->documentBalance($invoice->fresh());
    }

    private function unmapRole(string $role): void {
        $this->assertSame(1, DB::table('posting_profile_accounts')->where('role', $role)->delete());
    }

    private function allocateCredit(SalesInvoice $return, SalesInvoice|PurchaseInvoice $target, float $amount): void {
        app(PaymentAllocationService::class)->allocateCredit($return->fresh(), [AllocationInput::for($target, $amount)]);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{0: string, 1: string, 2: string, 3: string}> jenis, dokumen, sisa, sisa dasar; faktur dulu
     */
    private function summary(array $items): array {
        $rows = array_map(fn (array $item): array => [$item['kind'], $item['document_id'], $item['outstanding'], $item['outstanding_base']], $items);
        usort($rows, fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        return $rows;
    }

    /**
     * @return list<array{0: float, 1: float, 2: float}> terbayar, kredit, sisa
     */
    private function scheduleRows(object ...$schedules): array {
        return array_map(function (object $schedule): array {
            // Bukan `refresh()`: relasi morph jadwal bernama lain daripada method-nya.
            $row = DB::table('payment_schedules')->where('id', $schedule->id)->first(['paid_amount', 'credited_amount', 'outstanding_amount']);

            return [(float) $row->paid_amount, (float) $row->credited_amount, (float) $row->outstanding_amount];
        }, $schedules);
    }

    private function assertRejected(Closure $action, string $fieldPrefix): void {
        try {
            $action();
        } catch (ValidationException|InvalidAllocationException $e) {
            $keys = array_keys($e->errors());
            $this->assertTrue(
                array_filter($keys, fn (string $key): bool => str_starts_with($key, $fieldPrefix)) !== [],
                'Galat pada ' . implode(', ', $keys) . ", bukan {$fieldPrefix}.",
            );

            return;
        }

        $this->fail('Seharusnya ditolak.');
    }
}
