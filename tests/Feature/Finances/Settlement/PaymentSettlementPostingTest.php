<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Exceptions\Finances\DuplicatePostingException;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PostingProfile;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\Accounting\PaymentEntryLedgerPoster;
use App\Services\Finances\Accounting\PaymentEntryPanelSource;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Posting\AccountPanel\PanelPreviewUnavailableException;
use App\Services\Finances\Settlement\ControlAccountSet;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 7.2 dan 7.4 (Requirement 7.1-7.9, 12.1; golden test G1-G6; P-6, P-9): jurnal pelunasan, selisih
 * kurs terealisasi, uang muka, selisih kecil, penyerapan pembulatan pelunasan terakhir, dan sub-ledger sesudahnya.
 */
class PaymentSettlementPostingTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
    }

    // ------------------------------------------------------------------ golden test

    public function test_g1_receipt_at_a_higher_rate_books_a_realized_gain(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $payment = $this->approve($this->receipt($invoice, 1000, '15800'));

        $journal = $this->journalOf($payment);
        $this->assertJournalLines([
            [$this->cash, 15_800_000, 0],
            [$this->receivable, 0, 15_500_000, 1000],
            [$this->fxGain, 0, 300_000],
        ], $journal);
        $allocation = PaymentAllocation::query()->sole();
        $this->assertSame($journal->id, $allocation->journal_id);
        $this->assertSame('300000.0000', $allocation->realized_fx);
        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);

        $control = DB::table('general_ledgers')->where('journal_id', $journal->id)->where('account_id', $this->receivable->id)->first();
        $this->assertSame([Customer::class, $this->customerId, 'USD'], [$control->partyable_type, $control->partyable_id, $control->foreign_currency_code]);
        $this->assertSame(15500.0, (float) $control->exchange_rate);
        $this->assertSame($invoice->code, $control->description, 'Dokumen yang dilunasi tercatat pada keterangan baris.');
        $this->assertSame(0, DB::table('general_ledgers')->where('journal_id', $journal->id)->where('account_id', '!=', $this->receivable->id)->whereNotNull('partyable_id')->count());
    }

    public function test_p8_the_settlement_control_line_keeps_the_rate_trace_of_the_invoice(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $rate    = $this->makeRate('USD', 'IDR', '15500', '2026-11-01');
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['exchange_rate_id' => $rate->id]);

        $payment = $this->approve($this->receipt($invoice, 1000, '15800'));

        $control = DB::table('general_ledgers')->where('journal_id', $this->journalOf($payment)->id)->where('account_id', $this->receivable->id)->first();
        $this->assertSame('USD', $control->foreign_currency_code);
        $this->assertSame((string) $rate->id, (string) $control->exchange_rate_id, 'Baris piutang pelunasan valas menunjuk kurs master yang dipakai invoice.');
    }

    public function test_g2_receipt_at_a_lower_rate_books_a_realized_loss(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $payment = $this->approve($this->receipt($invoice, 1000, '15200'));

        $this->assertJournalLines([
            [$this->cash, 15_200_000, 0],
            [$this->fxLoss, 300_000, 0],
            [$this->receivable, 0, 15_500_000, 1000],
        ], $this->journalOf($payment));
        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_g3_purchase_payment_reverses_the_sides_and_a_higher_rate_is_a_loss(): void {
        $invoice = $this->bookedPurchaseInvoice(1000, '15500');

        $payment = $this->approve($this->disbursement($invoice, 1000, '15800'));

        $this->assertJournalLines([
            [$this->payable, 15_500_000, 0, 1000],
            [$this->fxLoss, 300_000, 0],
            [$this->cash, 0, 15_800_000],
        ], $this->journalOf($payment));
        $this->assertSame('0.0000', $this->supplierBalance());
    }

    public function test_g4_one_payment_for_two_invoices_keeps_one_control_line_per_allocation_and_gross_fx(): void {
        $first   = $this->bookedSalesInvoice(1000, '15500');
        $second  = $this->bookedSalesInvoice(500, '15900');
        $payment = $this->unlinkedReceipt(1500, '15800');

        $payment = $this->approveWithAllocations($payment, [[$first, '1000'], [$second, '500']]);

        $journal = $this->journalOf($payment);
        $this->assertJournalLines([
            [$this->cash, 23_700_000, 0],
            [$this->receivable, 0, 15_500_000, 1000],
            [$this->receivable, 0, 7_950_000, 500],
            [$this->fxGain, 0, 300_000],
            [$this->fxLoss, 50_000, 0],
        ], $journal);
        $this->assertSame([$journal->id], PaymentAllocation::query()->pluck('journal_id')->unique()->values()->all());
        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_g5_unallocated_money_is_booked_as_a_customer_advance_at_the_payment_rate(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->approveWithAllocations($this->unlinkedReceipt(1000, '15800'), [[$invoice, '600']]);

        $journal = $this->journalOf($payment);
        $this->assertJournalLines([
            [$this->cash, 15_800_000, 0],
            [$this->receivable, 0, 9_300_000, 600],
            [$this->customerAdvance, 0, 6_320_000, 400],
            [$this->fxGain, 0, 180_000],
        ], $journal);
        $this->assertSame($this->customerId, DB::table('general_ledgers')->where('journal_id', $journal->id)->where('account_id', $this->customerAdvance->id)->value('partyable_id'));

        // Saldo pihak neto terhadap uang muka, dan open item uang muka berasal dari buku besar.
        $this->assertSame('-120000.0000', $this->customerBalance());
        $items = collect($this->customerOpenItems())->keyBy('kind');
        $this->assertSame(['400.0000', '-6320000.0000'], [$items['advance']['outstanding'], $items['advance']['outstanding_base']]);
        $this->assertSame(['400.0000', '6200000.0000'], [$items['invoice']['outstanding'], $items['invoice']['outstanding_base']]);
        $this->assertContains($this->customerAdvance->id, app(ControlAccountSet::class)->ids());
        $this->assertContains($this->supplierAdvance->id, app(ControlAccountSet::class)->ids());
    }

    public function test_a_payment_without_any_allocation_is_entirely_an_advance(): void {
        $payment = $this->approveWithAllocations($this->unlinkedReceipt(750_000), []);

        $this->assertJournalLines([
            [$this->cash, 750_000, 0],
            [$this->customerAdvance, 0, 750_000],
        ], $this->journalOf($payment));
        $this->assertSame('-750000.0000', $this->customerBalance());
    }

    public function test_a_supplier_advance_is_a_debit_on_the_supplier_advance_account(): void {
        $payment = $this->unlinkedReceipt(200, '15000', ['payment_type' => 'pay', 'partyable_type' => Supplier::class, 'partyable_id' => $this->supplierId, 'account_paid_from_id' => $this->cash->id]);

        $payment = $this->approveWithAllocations($payment, []);

        $this->assertJournalLines([
            [$this->supplierAdvance, 3_000_000, 0, 200],
            [$this->cash, 0, 3_000_000],
        ], $this->journalOf($payment));
        $this->assertSame('3000000.0000', $this->supplierBalance());
    }

    public function test_g6_two_partial_payments_each_book_their_own_amounts(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $first  = $this->approve($this->receipt($invoice, 400, '15800'));
        $second = $this->approve($this->receipt($invoice, 600, '15200'));

        $this->assertJournalLines([
            [$this->cash, 6_320_000, 0],
            [$this->receivable, 0, 6_200_000, 400],
            [$this->fxGain, 0, 120_000],
        ], $this->journalOf($first));
        $this->assertJournalLines([
            [$this->cash, 9_120_000, 0],
            [$this->fxLoss, 180_000, 0],
            [$this->receivable, 0, 9_300_000, 600],
        ], $this->journalOf($second));
        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame([], $this->customerOpenItems());
    }

    public function test_base_currency_settlement_has_no_fx_lines(): void {
        $invoice = $this->bookedSalesInvoice(500_000, null, null);

        $payment = $this->approve($this->receipt($invoice, 200_000));

        $this->assertJournalLines([
            [$this->cash, 200_000, 0],
            [$this->receivable, 0, 200_000],
        ], $this->journalOf($payment));
    }

    public function test_a_foreign_invoice_paid_in_the_base_currency_uses_the_money_actually_received(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $payment = $this->approveWithAllocations($this->unlinkedReceipt(15_750_000), [[$invoice, '1000', '15750000']]);

        $this->assertJournalLines([
            [$this->cash, 15_750_000, 0],
            [$this->receivable, 0, 15_500_000, 1000],
            [$this->fxGain, 0, 250_000],
        ], $this->journalOf($payment));
    }

    // ------------------------------------------------------------------ pembulatan pelunasan terakhir (Requirement 7.9)

    public function test_the_final_settlement_absorbs_the_rounding_so_the_receivable_ends_at_zero(): void {
        // 3 USD x 100,0049 dibukukan 300,01; tiga kali 1 USD dibulatkan sendiri-sendiri hanya 300,00.
        $invoice = $this->bookedSalesInvoice(3, '100.0049');

        $this->approve($this->receipt($invoice, 1, '100.0049'));
        $this->approve($this->receipt($invoice, 1, '100.0049'));
        $last = $this->approve($this->receipt($invoice, 1, '100.0049'));

        $this->assertJournalLines([
            [$this->cash, 100, 0],
            [$this->fxLoss, 0.01, 0],
            [$this->receivable, 0, 100, 1],
            [$this->receivable, 0, 0.01],
        ], $this->journalOf($last));
        $allocation = PaymentAllocation::query()->where('payment_entry_id', $last->id)->sole();
        $this->assertSame(['100.0100', '100.0000', '-0.0100'], [$allocation->base_at_invoice_rate, $allocation->base_at_payment_rate, $allocation->realized_fx]);
        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_the_final_purchase_settlement_absorbs_the_rounding_with_the_sides_reversed(): void {
        $invoice = $this->bookedPurchaseInvoice(3, '100.0049');

        $this->approve($this->disbursement($invoice, 1, '100.0049'));
        $this->approve($this->disbursement($invoice, 1, '100.0049'));
        $last = $this->approve($this->disbursement($invoice, 1, '100.0049'));

        $this->assertJournalLines([
            [$this->payable, 100, 0, 1],
            [$this->payable, 0.01, 0],
            [$this->cash, 0, 100],
            [$this->fxGain, 0, 0.01],
        ], $this->journalOf($last));
        $allocation = PaymentAllocation::query()->where('payment_entry_id', $last->id)->sole();
        $this->assertSame(['100.0100', '100.0000', '0.0100'], [$allocation->base_at_invoice_rate, $allocation->base_at_payment_rate, $allocation->realized_fx]);
        $this->assertSame('0.0000', $this->supplierBalance());
    }

    public function test_three_currencies_and_a_foreign_payment_of_a_base_invoice_are_rejected_with_the_switch_on(): void {
        $foreign = $this->bookedSalesInvoice(1000, '15500');
        $base    = $this->bookedSalesInvoice(1000, null, null);

        $this->assertRejected(fn () => $this->approve($this->receipt($foreign, 100, '17000', ['currency_code' => 'EUR'])), 'currency', 'unsupported_currencies');
        $this->assertRejected(fn () => $this->approve($this->receipt($base, 100, '15800')), 'currency', 'unsupported_currencies');
        $this->assertRejected(fn () => $this->approveWithAllocations($this->unlinkedReceipt(100, '17000', ['currency_code' => 'EUR']), [[$foreign, '100', '100']]), 'allocations.0.document', 'unsupported_currencies');

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame(0, DB::table('journals')->where('source_type', PaymentEntry::class)->count());
    }

    public function test_cancelling_and_paying_again_absorbs_against_the_remaining_active_allocations(): void {
        $invoice = $this->bookedSalesInvoice(3, '100.0049');
        $first   = $this->approve($this->receipt($invoice, 1, '100.0049'));
        $this->approve($this->receipt($invoice, 2, '100.0049'));

        app(PaymentEntryService::class)->cancel($first->fresh());

        $this->assertSame(0, DB::table('general_ledgers')->where('referenceable_id', $first->id)->whereNull('deleted_at')->count(), 'Pembatalan mengikuti Fase 2 (D-13).');
        $this->assertSame(PaymentAllocation::STATUS_REVERSED, PaymentAllocation::query()->where('payment_entry_id', $first->id)->value('status'));

        $this->approve($this->receipt($invoice, 1, '100.0049'));

        $this->assertSame('0.0000', $this->customerBalance());
    }

    public function test_the_final_settlement_of_an_invoice_missing_from_the_ledger_is_rejected(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['customer_id' => $this->customerId, 'currency_code' => 'USD', 'exchange_rate' => 15500]);

        $this->assertRejected(fn () => $this->approve($this->receipt($invoice->fresh(), 1000, '15800')), 'currency', 'invoice_base_mismatch');

        $this->assertNothingApplied($invoice->id);
    }

    public function test_a_ledger_value_far_from_the_allocation_history_is_rejected_instead_of_booked_as_fx(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['exchange_rate' => 15000]);

        $this->assertRejected(fn () => $this->approve($this->receipt($invoice->fresh(), 1000, '15800')), 'currency', 'invoice_base_mismatch');
    }

    public function test_the_final_settlement_without_a_complete_allocation_history_is_rejected(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        // Dibayar lewat alur lama sebelum backfill alokasi (Task 9).
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 600]);

        $this->assertRejected(fn () => $this->approve($this->receipt($invoice->fresh(), 400, '15800')), 'currency', 'settlement_history_incomplete');

        $this->assertSame(0, PaymentAllocation::query()->count());
    }

    // ------------------------------------------------------------------ selisih kecil dan uang muka

    public function test_a_small_overpayment_within_the_tolerance_goes_to_the_difference_account(): void {
        app(PaymentSettlementSwitch::class)->setTolerance('10');
        $invoice = $this->bookedSalesInvoice(1000, null, null);

        $payment = $this->approveWithAllocations($this->unlinkedReceipt(1005), [[$invoice, '1000']]);

        $this->assertJournalLines([
            [$this->cash, 1005, 0],
            [$this->receivable, 0, 1000],
            [$this->difference, 0, 5],
        ], $this->journalOf($payment));
        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame([], $this->customerOpenItems(), 'Selisih kecil bukan uang muka.');
    }

    public function test_an_overpayment_above_the_tolerance_or_without_allocation_stays_an_advance(): void {
        app(PaymentSettlementSwitch::class)->setTolerance('10');
        $invoice = $this->bookedSalesInvoice(1000, null, null);

        $above = $this->approveWithAllocations($this->unlinkedReceipt(1011), [[$invoice, '1000']]);
        $alone = $this->approveWithAllocations($this->unlinkedReceipt(5), []);

        $this->assertContains([$this->customerAdvance->account_number, '0.00', '11.00', ''], $this->linesOf($this->journalOf($above)));
        $this->assertContains([$this->customerAdvance->account_number, '0.00', '5.00', ''], $this->linesOf($this->journalOf($alone)));
    }

    public function test_with_the_default_tolerance_a_remainder_above_half_a_cent_is_an_advance(): void {
        $this->assertSame('0.0000', app(PaymentSettlementSwitch::class)->tolerance());
        $invoice = $this->bookedSalesInvoice(1000, null, null);

        $payment = $this->approveWithAllocations($this->unlinkedReceipt(1000.01), [[$invoice, '1000']]);

        $this->assertContains([$this->customerAdvance->account_number, '0.00', '0.01', ''], $this->linesOf($this->journalOf($payment)));
    }

    public function test_an_advance_requires_a_party_matching_the_direction(): void {
        $withoutParty = $this->unlinkedReceipt(100, null, ['partyable_type' => null, 'partyable_id' => null]);
        $this->assertRejected(fn () => $this->approveWithAllocations($withoutParty, []), 'partyable', 'advance_party_required');

        $wrongParty = $this->unlinkedReceipt(100, null, ['partyable_type' => Supplier::class, 'partyable_id' => $this->supplierId]);
        $this->assertRejected(fn () => $this->approveWithAllocations($wrongParty, []), 'paid_amount', 'advance_party_direction');

        $this->assertContains(FormStatus::DRAFT, $withoutParty->fresh()->status);
        $this->assertSame(0, DB::table('journals')->count());
    }

    public function test_an_unmapped_settlement_role_fails_with_a_clear_message_and_rolls_back(): void {
        // Profil pengganti tanpa `fx_gain`.
        PostingProfile::query()->withoutGlobalScopes()->where('status', PostingProfile::STATUS_ACTIVE)->get()
            ->each(fn (PostingProfile $profile) => DB::table('posting_profile_accounts')->where('posting_profile_id', $profile->id)->where('role', 'fx_gain')->delete());
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->receipt($invoice, 1000, '15800');

        try {
            $this->approve($payment);
            $this->fail('Peran fx_gain yang belum dipetakan harus menggagalkan persetujuan.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('"fx_gain"', implode(' ', collect($e->errors())->flatten()->all()));
        }

        $this->assertNothingApplied($invoice->id);
        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
    }

    // ------------------------------------------------------------------ kelebihan receh (Requirement 7.8)

    public function test_a_leftover_up_to_half_a_cent_goes_to_the_difference_account_even_with_zero_tolerance(): void {
        $this->assertSame('0.0000', app(PaymentSettlementSwitch::class)->tolerance());
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $payment = $this->approve($this->receipt($invoice, 1000.004, '15800'));

        $this->assertJournalLines([
            [$this->cash, 15_800_063.20, 0],
            [$this->receivable, 0, 15_500_000, 1000],
            [$this->fxGain, 0, 300_000],
            [$this->difference, 0, 63.20],
        ], $this->journalOf($payment));
        $this->assertSame('0.0000', $this->customerBalance());
        $this->assertSame([], $this->customerOpenItems(), 'Receh bukan uang muka.');
    }

    public function test_the_half_cent_limit_is_inclusive_and_measured_in_the_payment_currency(): void {
        $first  = $this->bookedSalesInvoice(1000, '15500');
        $second = $this->bookedSalesInvoice(1000, '15500');

        $within = $this->approveWithAllocations($this->unlinkedReceipt(1000.005, '15800'), [[$first, '1000']]);
        $above  = $this->approveWithAllocations($this->unlinkedReceipt(1000.0051, '15800'), [[$second, '1000']]);

        $this->assertContains([$this->difference->account_number, '0.00', '79.00', ''], $this->linesOf($this->journalOf($within)));
        $this->assertContains([$this->customerAdvance->account_number, '0.00', '80.58', '0.0051'], $this->linesOf($this->journalOf($above)));
    }

    public function test_a_payment_without_a_party_is_not_rejected_because_of_a_half_cent_leftover(): void {
        $invoice = $this->makeUnpaidSalesInvoice(1000);

        $payment = $this->approve($this->receipt($invoice, 1000.005, null, ['partyable_type' => null, 'partyable_id' => null]));

        $this->assertJournalLines([
            [$this->cash, 1000.01, 0],
            [$this->receivable, 0, 1000],
            [$this->difference, 0, 0.01],
        ], $this->journalOf($payment));
    }

    public function test_a_half_cent_leftover_with_an_unmapped_difference_account_fails_clearly_and_rolls_back(): void {
        DB::table('posting_profile_accounts')->where('role', 'payment_difference')->delete();
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->receipt($invoice, 1000.004, '15800');

        try {
            $this->approve($payment);
            $this->fail('Peran payment_difference yang belum dipetakan harus menggagalkan persetujuan.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('"payment_difference"', implode(' ', collect($e->errors())->flatten()->all()));
        }

        $this->assertNothingApplied($invoice->id);
        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
    }

    // ------------------------------------------------------------------ daftar uang muka, pencatatan akun, tautan jurnal

    /** Requirement 5.9: pembayaran berjurnal Fase 2 memakai rumus sisa pembayaran x kurs pembayaran. */
    public function test_the_advance_of_a_phase_two_payment_keeps_the_payment_rate_formula(): void {
        app(PaymentSettlementSwitch::class)->disable();
        // Invoice yang belum diposting tidak ada di sub-ledger, jadi pembayarannya tampil sebagai uang muka (K-3).
        $invoice = $this->makeUnpaidSalesInvoice(1000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['customer_id' => $this->customerId, 'currency_code' => 'USD', 'exchange_rate' => 15500]);
        $this->approveLegacy($this->receipt($invoice->fresh(), 1000, '15800'));

        foreach ([false, true] as $enabled) {
            if ($enabled) {
                $this->enableSettlement();
            }
            $advance = collect($this->customerOpenItems())->sole();
            $this->assertSame(['advance', '1000.0000', '-15800000.0000'], [$advance['kind'], $advance['outstanding'], $advance['outstanding_base']]);
        }
    }

    public function test_a_payment_without_allocation_records_the_advance_account_it_was_posted_to(): void {
        $receipt = $this->approveWithAllocations($this->unlinkedReceipt(750_000), []);
        $payment = $this->approveWithAllocations($this->unlinkedReceipt(200, '15000', ['payment_type' => 'pay', 'partyable_type' => Supplier::class, 'partyable_id' => $this->supplierId, 'account_paid_from_id' => $this->cash->id]), []);

        $this->assertSame([$this->customerAdvance->id, $this->cash->id], [$receipt->account_paid_from_id, $receipt->account_paid_to_id]);
        $this->assertSame([$this->cash->id, $this->supplierAdvance->id], [$payment->account_paid_from_id, $payment->account_paid_to_id]);
    }

    public function test_only_the_journal_of_the_same_payment_can_be_attached_to_its_allocations(): void {
        $first  = $this->approve($this->receipt($this->bookedSalesInvoice(1000, '15500'), 400, '15800'));
        $second = $this->approve($this->receipt($this->bookedSalesInvoice(1000, '15500'), 400, '15800'));
        $own    = $this->journalOf($first)->id;
        $linked = fn () => DB::table('payment_allocations')->where('payment_entry_id', $first->id)->value('journal_id');
        DB::table('payment_allocations')->where('payment_entry_id', $first->id)->update(['journal_id' => null]);

        foreach ([$this->journalOf($second)->id, (string) Str::ulid()] as $journalId) {
            try {
                app(PaymentAllocationService::class)->attachJournal($first, $journalId);
                $this->fail('Jurnal pembayaran lain tidak boleh ditautkan.');
            } catch (LogicException) {
                $this->assertNull($linked());
            }
        }

        app(PaymentAllocationService::class)->attachJournal($first, $own);
        $this->assertSame($own, $linked());
    }

    // ------------------------------------------------------------------ idempotensi, pratinjau, sakelar mati

    public function test_p6_a_payment_is_journaled_once_whatever_the_switch_says(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->approve($this->receipt($invoice, 400, '15800'));

        foreach ([true, false] as $settlement) {
            try {
                DB::transaction(fn () => app(PaymentEntryLedgerPoster::class)->post($payment->fresh(), $settlement));
                $this->fail('Posting ulang harus ditolak.');
            } catch (DuplicatePostingException) {
                $this->assertSame(1, DB::table('journals')->where('source_id', $payment->id)->count());
            }
        }

        $this->approve($payment);
        $this->assertSame(1, DB::table('journals')->where('source_id', $payment->id)->count());
        $this->assertSame(PaymentEntry::class . ":{$payment->id}:settlement", $this->journalOf($payment)->posting_key);
    }

    public function test_p9_with_the_switch_off_the_journal_is_the_phase_two_journal(): void {
        app(PaymentSettlementSwitch::class)->disable();
        $invoice = $this->bookedSalesInvoice(1000, '15500');

        $payment = $this->approveLegacy($this->receipt($invoice, 1000, '15800'));

        // F-11 apa adanya: tanpa konversi, tanpa selisih kurs, tanpa kolom asing.
        $journal = $this->journalOf($payment, 'default');
        $this->assertJournalLines([
            [$this->cash, 1000, 0],
            [$this->receivable, 0, 1000],
        ], $journal);
        $this->assertSame($journal->id, PaymentAllocation::query()->sole()->journal_id);
        $this->assertNull(DB::table('general_ledgers')->where('journal_id', $journal->id)->whereNotNull('description')->value('description'));
    }

    public function test_p9_with_the_switch_off_the_final_settlement_check_does_not_apply(): void {
        app(PaymentSettlementSwitch::class)->disable();
        $invoice = $this->makeUnpaidSalesInvoice(1000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['customer_id' => $this->customerId, 'currency_code' => 'USD', 'exchange_rate' => 15500]);

        $this->approveLegacy($this->receipt($invoice->fresh(), 1000, '15800'));

        $this->assertSame('15500000.0000', PaymentAllocation::query()->sole()->base_at_invoice_rate);
    }

    public function test_the_account_panel_previews_the_settlement_of_a_draft_without_writing(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->receipt($invoice, 400, '15800', ['partyable_type' => null, 'partyable_id' => null]);

        $context = app(PaymentEntryPanelSource::class)->previewContext($payment->fresh());

        $this->assertTrue($context->flag('settlement', false));
        $this->assertSame(['6200000.0000', '6320000.0000', '120000.0000'], [$context->allocations[0]->baseAtInvoice, $context->allocations[0]->baseAtPayment, $context->allocations[0]->realizedFx]);
        $this->assertSame($this->customerId, $context->party['id'], 'Pihak pratinjau diambil dari pemilik invoice (K-2).');
        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertNull($payment->fresh()->partyable_id);
    }

    public function test_the_account_panel_shows_why_a_draft_would_be_rejected(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->receipt($invoice, 4000, '15800');

        $this->expectException(PanelPreviewUnavailableException::class);
        $this->expectExceptionMessage(__('finances/paymentEntry.errors.paid_amount_exceeds_outstanding'));

        app(PaymentEntryPanelSource::class)->previewContext($payment->fresh());
    }

    private function assertRejected(callable $action, string $field, string $error): void {
        try {
            $action();
        } catch (InvalidAllocationException $exception) {
            $this->assertSame([__("finances/paymentAllocation.errors.{$error}")], $exception->errors()[$field] ?? null, 'Galat: ' . json_encode($exception->errors()));

            return;
        }

        $this->fail("Seharusnya ditolak pada {$field}.");
    }

    private function assertNothingApplied(string $invoiceId): void {
        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame(0.0, (float) DB::table('sales_invoices')->where('id', $invoiceId)->value('paid_amount'));
        $this->assertSame(0, DB::table('journals')->where('source_type', PaymentEntry::class)->count());
    }
}
