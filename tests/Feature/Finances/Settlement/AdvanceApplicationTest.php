<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\MixedSettlementHistory;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Pemakaian uang muka (Finance Fase 4, Task 8.2 dan 8.3; Requirement 5.8): uang muka Payment Entry yang sudah `paid`
 * dipindahkan ke piutang/utang faktur dengan jurnal reklasifikasi pada tanggal alokasi.
 */
class AdvanceApplicationTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_applying_a_customer_advance_moves_it_to_the_receivable(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(1000);
        $invoice = $this->bookedSalesInvoice(700, null, null);

        $allocation = $this->apply($payment, $invoice, 600)->sole();

        $this->assertSame(
            [$payment->id, 'advance_application', '600.0000', now()->toDateString()],
            [$allocation->payment_entry_id, $allocation->kind, $allocation->allocated_amount, $allocation->allocated_at->toDateString()],
        );
        $journal = $this->journalOf($payment, "advance_application:{$allocation->id}");
        $this->assertSame($journal->id, $allocation->journal_id);
        $this->assertSame(now()->toDateString(), $journal->transaction_date->toDateString());
        $this->assertJournalLines([[$this->customerAdvance, 600, 0], [$this->receivable, 0, 600]], $journal);
        // Jurnal pelunasan pembayaran tidak diganti alokasi baru.
        $this->assertSame(1, Journal::query()->withoutGlobalScopes()->where('posting_key', PaymentEntry::class . ":{$payment->id}:settlement")->count());

        $this->assertSame([600.0, 100.0], [$invoice->fresh()->paid_amount, $invoice->fresh()->outstanding_amount]);
        $this->assertContains(FormStatus::PARTIALLY_PAID, $invoice->fresh()->status);
        $this->assertSame(['advance' => ['400.0000', '-400.0000'], 'invoice' => ['100.0000', '100.0000']], $this->openByKind());
        $this->assertSame('-300.0000', $this->customerBalance());

        $this->apply($payment, $invoice, 100);

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertSame(['advance' => ['300.0000', '-300.0000']], $this->openByKind());
    }

    public function test_applying_a_supplier_advance_moves_it_to_the_payable(): void {
        $this->enableSettlement();
        $payment = $this->supplierAdvanceOf(1000);
        $invoice = $this->bookedPurchaseInvoice(1000, null, null);

        $allocation = $this->apply($payment, $invoice, 1000)->sole();

        $this->assertJournalLines([[$this->payable, 1000, 0], [$this->supplierAdvance, 0, 1000]], $this->journalOf($payment, "advance_application:{$allocation->id}"));
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertSame('0.0000', $this->supplierBalance());
        $this->assertSame([], app(PartyLedgerService::class)->openItems(['type' => Supplier::class, 'id' => $this->supplierId], now()->addDay()->format('Y-m-d')));
    }

    public function test_a_foreign_advance_realizes_the_exchange_difference_and_clears_both_sides(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(1000, '15600');
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $first = $this->apply($payment, $invoice, 400)->sole();

        $this->assertSame(['6200000.0000', '6240000.0000', '40000.0000'], [$first->base_at_invoice_rate, $first->base_at_payment_rate, $first->realized_fx]);
        $this->assertJournalLines([
            [$this->customerAdvance, 6_240_000, 0, 400],
            [$this->receivable, 0, 6_200_000, 400],
            [$this->fxGain, 0, 40_000],
        ], $this->journalOf($payment, "advance_application:{$first->id}"));

        $this->apply($payment, $invoice, 600);

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame([], $this->customerOpenItems());
        $this->assertCount(0, app(MixedSettlementHistory::class)->invoices());
    }

    public function test_a_foreign_supplier_advance_realizes_a_loss_when_the_rate_fell(): void {
        $this->enableSettlement();
        $payment = $this->supplierAdvanceOf(1000, '15600');
        $invoice = $this->bookedPurchaseInvoice(1000, '15500');

        $allocation = $this->apply($payment, $invoice, 1000)->sole();

        $this->assertJournalLines([
            [$this->payable, 15_500_000, 0, 1000],
            [$this->supplierAdvance, 0, 15_600_000, 1000],
            [$this->fxLoss, 100_000, 0],
        ], $this->journalOf($payment, "advance_application:{$allocation->id}"));
        $this->assertSame('0.0000', $this->supplierBalance());
    }

    public function test_rounding_is_absorbed_when_a_foreign_advance_is_used_up_in_parts(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(100, '15333.33333333');
        $invoice = $this->bookedSalesInvoice(100, '15111.11111111');

        foreach ([33.33, 33.33, 33.34] as $amount) {
            $this->apply($payment, $invoice, $amount);
        }

        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame([], $this->customerOpenItems());
    }

    /**
     * Jumlah pembayaran 15.700.000 untuk USD 1.000 (kurs tersirat 15.700 vs master/faktur 15.500, selisih 1,3 persen) berada di
     * dalam toleransi `finance.payment_implied_rate_tolerance_percent` (2 persen, 17 Desember 2026); nilai lama 15.900.000
     * (2,6 persen) kini wajib izin dan alasan (`ImpliedRateGuardTest`).
     */
    public function test_a_base_currency_advance_can_pay_a_foreign_invoice(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(16_000_000);
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        app(PaymentAllocationService::class)->applyAdvance($payment->fresh(), [AllocationInput::for($invoice, 1000, 15_700_000)]);

        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame(['15500000.0000', '15700000.0000', '200000.0000'], [$allocation->base_at_invoice_rate, $allocation->base_at_payment_rate, $allocation->realized_fx]);
        $this->assertSame(['advance' => ['300000.0000', '-300000.0000']], $this->openByKind());
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    public function test_the_advance_is_taken_from_the_account_that_holds_it(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(1000);
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $other   = $this->makeAccount('2301', 'Uang Muka Pelanggan Baru', 'liability', 'credit');
        $profile = DB::table('posting_profiles')->where('status', 'active')->value('id');
        DB::table('posting_profile_accounts')->where('posting_profile_id', $profile)->where('role', 'customer_advance')->update(['account_id' => $other->id]);
        // Akun lama tetap akun kontrol lewat versi profil yang sudah pensiun.
        $retired = (string) Str::ulid();
        $row     = (array) DB::table('posting_profiles')->where('id', $profile)->first();
        DB::table('posting_profiles')->insert([...$row, 'id' => $retired, 'status' => 'retired', 'version' => $row['version'] + 100]);
        $account = (array) DB::table('posting_profile_accounts')->where('posting_profile_id', $profile)->where('role', 'customer_advance')->first();
        DB::table('posting_profile_accounts')->insert([...$account, 'id' => (string) Str::ulid(), 'posting_profile_id' => $retired, 'account_id' => $this->customerAdvance->id]);

        $allocation = $this->apply($payment, $invoice, 1000)->sole();

        $this->assertJournalLines([[$this->customerAdvance, 1000, 0], [$this->receivable, 0, 1000]], $this->journalOf($payment, "advance_application:{$allocation->id}"));
    }

    // ------------------------------------------------------------------ urutan kunci

    /**
     * @return array<string, array{0: bool}>
     */
    public static function explicitAllocationPaths(): array {
        return ['alokasi saat persetujuan' => [false], 'pemakaian uang muka' => [true]];
    }

    #[DataProvider('explicitAllocationPaths')]
    public function test_documents_are_locked_by_id_whatever_order_they_are_requested_in(bool $advance): void {
        $this->enableSettlement();
        $payment  = $advance ? $this->customerAdvanceOf(200) : $this->unlinkedReceipt(200);
        $invoices = [$this->bookedSalesInvoice(100, null, null), $this->bookedSalesInvoice(100, null, null)];
        usort($invoices, fn (SalesInvoice $a, SalesInvoice $b): int => $b->id <=> $a->id);
        $ids  = array_map(fn (SalesInvoice $invoice): string => (string) $invoice->id, $invoices);
        $read = [];
        DB::listen(function (QueryExecuted $query) use (&$read, $ids): void {
            if (str_starts_with($query->sql, 'select * from "sales_invoices"')) {
                foreach (array_intersect(array_map('strval', $query->bindings), $ids) as $id) {
                    $read[$id] = $id;
                }
            }
        });

        if ($advance) {
            app(PaymentAllocationService::class)->applyAdvance($payment->fresh(), [AllocationInput::for($invoices[0], 100), AllocationInput::for($invoices[1], 100)]);
        } else {
            $this->approveWithAllocations($payment, [[$invoices[0], '100'], [$invoices[1], '100']]);
        }

        $this->assertSame(array_reverse($ids), array_values($read));
    }

    // ------------------------------------------------------------------ penolakan

    public function test_an_application_that_does_not_fit_is_rejected_and_writes_nothing(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(500);
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $small   = $this->bookedSalesInvoice(100, null, null);
        $strange = $this->bookedSalesInvoice(100, null, null);
        DB::table('sales_invoices')->where('id', $strange->id)->update(['customer_id' => $this->makeCustomerId()]);
        $purchase = $this->bookedPurchaseInvoice(100, null, null);
        $journals = Journal::query()->withoutGlobalScopes()->count();

        $this->assertRejected(fn () => $this->apply($payment, $invoice, 500.01), 'allocations.0.amount');
        $this->assertRejected(fn () => $this->apply($payment, $small, 100.01), 'allocations.0.amount');
        $this->assertRejected(fn () => $this->apply($payment, $strange, 100), 'allocations.0.document');
        $this->assertRejected(fn () => $this->apply($payment, $purchase, 100), 'allocations.0.document');
        $this->assertRejected(fn () => app(PaymentAllocationService::class)->applyAdvance($payment->fresh(), [
            AllocationInput::for($invoice, 450), AllocationInput::for($small, 100),
        ]), 'allocations.');

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame($journals, Journal::query()->withoutGlobalScopes()->count());
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    public function test_an_advance_booked_without_a_settlement_journal_is_not_moved(): void {
        // Pembayaran lama dengan satu dokumen, dijurnal Fase 2 selagi sakelar mati: tidak punya akun uang muka.
        $old     = $this->approve($this->receipt($this->bookedSalesInvoice(500, null, null), 500));
        $invoice = $this->bookedSalesInvoice(500, null, null);
        $this->enableSettlement();

        $this->assertRejected(fn () => $this->apply($old, $invoice, 100), 'status');
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    public function test_applying_an_advance_needs_the_switch(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(500);
        $invoice = $this->bookedSalesInvoice(500, null, null);
        app(PaymentSettlementSwitch::class)->disable();

        $this->assertRejected(fn () => $this->apply($payment, $invoice, 500), 'status');
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    /**
     * @return array<string, array{0: Closure(PaymentEntry): mixed}>
     */
    public static function unlinkedApprovalPaths(): array {
        return [
            'submit tanpa skema persetujuan' => [fn (PaymentEntry $payment) => app(PaymentEntryService::class)->submit($payment)],
            'persetujuan approver'           => [fn (PaymentEntry $payment) => app(PaymentEntryService::class)->onApproved($payment)],
            'alokasi eksplisit kosong'       => [fn (PaymentEntry $payment) => app(PaymentAllocationService::class)->allocate($payment, [], fn () => null)],
        ];
    }

    #[DataProvider('unlinkedApprovalPaths')]
    public function test_a_payment_without_a_document_is_rejected_while_the_switch_is_off(Closure $approve): void {
        $payment = $this->unlinkedReceipt(500);

        try {
            $approve($payment->fresh());
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__('finances/paymentAllocation.errors.unlinked_needs_settlement')], $e->errors()['paymentable'] ?? null);
        }

        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame(0, Journal::query()->withoutGlobalScopes()->where('source_id', $payment->id)->count());
    }

    // ------------------------------------------------------------------ uang muka lewat persetujuan biasa

    /**
     * @return array<string, array{0: Closure(PaymentEntry): mixed}>
     */
    public static function ordinaryApprovalPaths(): array {
        return [
            'submit tanpa skema persetujuan' => [fn (PaymentEntry $payment) => app(PaymentEntryService::class)->submit($payment)],
            'persetujuan approver'           => [fn (PaymentEntry $payment) => app(PaymentEntryService::class)->onApproved($payment)],
        ];
    }

    #[DataProvider('ordinaryApprovalPaths')]
    public function test_a_payment_without_a_document_is_approved_as_a_pure_advance(Closure $approve): void {
        $this->enableSettlement();
        $payment  = $this->unlinkedReceipt(500);
        $journals = fn (): int => Journal::query()->withoutGlobalScopes()->where('source_id', $payment->id)->count();

        $approve($payment->fresh());

        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertJournalLines([[$this->cash, 500, 0], [$this->customerAdvance, 0, 500]], $this->journalOf($payment));
        $this->assertSame(['advance' => ['500.0000', '-500.0000']], $this->openByKind());

        // Persetujuan ulang diabaikan, sama dengan alur berdokumen.
        app(PaymentEntryService::class)->onApproved($payment->fresh());
        $this->assertSame(1, $journals());

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
        $this->assertSame([], $this->openByKind());
        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_a_supplier_payment_without_a_document_is_approved_as_a_supplier_advance(): void {
        $this->enableSettlement();
        $template = $this->makeUnpaidPurchaseInvoice(1);
        $payment  = $this->disbursement($template, 300, null, ['paymentable_type' => null, 'paymentable_id' => null])->fresh();

        app(PaymentEntryService::class)->submit($payment);

        $this->assertContains(FormStatus::PAID, $payment->fresh()->status);
        $this->assertJournalLines([[$this->cash, 0, 300], [$this->supplierAdvance, 300, 0]], $this->journalOf($payment));
    }

    public function test_an_advance_without_a_party_is_refused_with_a_message(): void {
        $this->enableSettlement();
        $payment = $this->unlinkedReceipt(500, null, ['partyable_id' => null, 'partyable_type' => null]);

        try {
            app(PaymentEntryService::class)->submit($payment);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__('finances/paymentAllocation.errors.advance_party_required')], $e->errors()['partyable'] ?? null);
        }

        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->withoutGlobalScopes()->where('source_id', $payment->id)->count());
    }

    public function test_a_payment_that_gained_a_document_while_being_approved_is_refused(): void {
        $this->enableSettlement();
        $payment = $this->unlinkedReceipt(500);
        $invoice = $this->bookedSalesInvoice(500, null, null);
        DB::table('payment_entries')->where('id', $payment->id)->update(['paymentable_type' => SalesInvoice::class, 'paymentable_id' => $invoice->id]);

        try {
            app(PaymentEntryService::class)->onApproved($payment);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__('finances/paymentEntry.errors.paymentable_changed')], $e->errors()['paymentable'] ?? null);
        }

        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    public function test_a_small_payment_difference_is_not_an_advance(): void {
        $this->enableSettlement();
        $paid    = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->approve($this->receipt($paid, 1000.004));
        $invoice = $this->bookedSalesInvoice(500, null, null);

        $this->assertRejected(fn () => $this->apply($payment, $invoice, 0.004), 'status');
    }

    // ------------------------------------------------------------------ pembatalan

    public function test_canceling_the_payment_also_undoes_the_applications(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(1000, '15600');
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->apply($payment, $invoice, 400);

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame('reversed', PaymentAllocation::query()->sole()->status);
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::UNPAID, $invoice->fresh()->status);
        $this->assertSame('15500000.0000', $this->customerBalance());
        $this->assertSame(['invoice' => ['1000.0000', '15500000.0000']], $this->openByKind());
    }

    public function test_an_application_can_be_reversed_on_its_own_and_applied_again(): void {
        $this->enableSettlement();
        $payment    = $this->customerAdvanceOf(1000, '15600');
        $invoice    = $this->bookedSalesInvoice(1000, '15500');
        $allocation = $this->apply($payment, $invoice, 1000)->sole();

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->cancel($invoice->fresh()), 'status');
        app(PaymentAllocationService::class)->reverseAllocation($allocation);

        $this->assertSame('reversed', $allocation->fresh()->status);
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertContains(FormStatus::UNPAID, $invoice->fresh()->status);
        $this->assertSame(['advance' => ['1000.0000', '-15600000.0000'], 'invoice' => ['1000.0000', '15500000.0000']], $this->openByKind());

        $this->apply($payment, $invoice, 1000);

        $this->assertSame('0.0000', $this->customerBalance());

        // Pembatalan pembayaran sesudah ada pembalikan tetap bersih.
        app(PaymentEntryService::class)->cancel($payment->fresh());
        $this->assertSame('15500000.0000', $this->customerBalance());
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
    }

    public function test_an_application_whose_journal_was_already_reversed_can_still_be_released(): void {
        $this->enableSettlement();
        $payment    = $this->customerAdvanceOf(1000, '15600');
        $invoice    = $this->bookedSalesInvoice(1000, '15500');
        $allocation = $this->apply($payment, $invoice, 1000)->sole();
        app(JournalReversalService::class)->reverse(Journal::query()->withoutGlobalScopes()->findOrFail($allocation->journal_id));
        $journals = Journal::query()->withoutGlobalScopes()->count();

        app(PaymentAllocationService::class)->reverseAllocation($allocation);

        $this->assertSame('reversed', $allocation->fresh()->status);
        $this->assertSame(0.0, $invoice->fresh()->paid_amount);
        $this->assertSame($journals, Journal::query()->withoutGlobalScopes()->count());
    }

    public function test_the_rest_of_an_invoice_can_be_settled_after_an_application(): void {
        $this->enableSettlement();
        $payment = $this->customerAdvanceOf(400, '15600');
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->apply($payment, $invoice, 400);

        $this->approve($this->receipt($invoice->fresh(), 600, '15700'));

        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame([], $this->customerOpenItems());
    }

    public function test_reversing_an_application_of_a_deleted_invoice_says_the_document_is_gone(): void {
        $this->enableSettlement();
        $payment    = $this->customerAdvanceOf(500);
        $invoice    = $this->bookedSalesInvoice(500, null, null);
        $allocation = $this->apply($payment, $invoice, 500)->sole();
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['deleted_at' => now()]);

        $this->assertReversalRefusedAsMissing($allocation);
    }

    public function test_reversing_a_credit_of_a_deleted_return_says_the_document_is_gone(): void {
        $this->enableSettlement();
        $original   = $this->bookedSalesInvoice(1000, '15500');
        $return     = $this->bookedSalesReturn($original, 300, '15600');
        $allocation = PaymentAllocation::query()->sole();
        DB::table('sales_invoices')->where('id', $return->id)->update(['deleted_at' => now()]);

        $this->assertReversalRefusedAsMissing($allocation);
        $this->assertSame(300.0, $original->fresh()->credited_amount);
    }

    private function assertReversalRefusedAsMissing(PaymentAllocation $allocation): void {
        $journals = Journal::query()->withoutGlobalScopes()->count();

        try {
            app(PaymentAllocationService::class)->reverseAllocation($allocation);
            $this->fail('Seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__('finances/paymentAllocation.errors.reverse_document_missing')], $e->errors()['status']);
        }

        $this->assertSame('active', $allocation->fresh()->status);
        $this->assertSame($journals, Journal::query()->withoutGlobalScopes()->count());
    }

    private function customerAdvanceOf(float $amount, ?string $rate = null): PaymentEntry {
        return $this->approveWithAllocations($this->unlinkedReceipt($amount, $rate), []);
    }

    private function supplierAdvanceOf(float $amount, ?string $rate = null): PaymentEntry {
        $template = $this->makeUnpaidPurchaseInvoice(1);
        $payment  = $this->disbursement($template, $amount, $rate, ['paymentable_type' => null, 'paymentable_id' => null]);

        return $this->approveWithAllocations($payment->fresh(), []);
    }

    /**
     * @return Collection<int, PaymentAllocation>
     */
    private function apply(PaymentEntry $payment, SalesInvoice|PurchaseInvoice $invoice, float $amount): Collection {
        return app(PaymentAllocationService::class)->applyAdvance($payment->fresh(), [AllocationInput::for($invoice, $amount)]);
    }

    /**
     * @return array<string, array{0: string, 1: string}> jenis open item pelanggan => sisa, sisa dasar
     */
    private function openByKind(): array {
        $items = [];
        foreach ($this->customerOpenItems() as $item) {
            $items[$item['kind']] = [$item['outstanding'], $item['outstanding_base']];
        }
        ksort($items);

        return $items;
    }

    private function assertRejected(Closure $action, string $fieldPrefix): void {
        try {
            $action();
        } catch (ValidationException $e) {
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
