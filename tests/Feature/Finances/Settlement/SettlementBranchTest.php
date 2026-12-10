<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Core\Branch;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Cabang pada jurnal pelunasan Fase 4 (Finance G1b, U-G1b-3 dan U-G1b-4) dengan sakelar pelunasan menyala: pelunasan dan
 * reklasifikasi uang muka mengikuti cabang Payment Entry walau menyentuh akun kontrol faktur cabang lain, dan selisih kurs
 * nota kredit mengikuti cabang dokumen retur, bukan cabang faktur asal.
 */
class SettlementBranchTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private Branch $other;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->other = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
    }

    /** Faktur penjualan yang dibukukan oleh cabang `$branch` (dokumen dan jurnal fakturnya bercabang itu). */
    private function invoiceOf(Branch $branch, float $amount, ?string $rate = '15500', ?string $currency = 'USD'): SalesInvoice {
        $main         = $this->branch;
        $this->branch = $branch;
        try {
            return $this->bookedSalesInvoice($amount, $rate, $currency);
        } finally {
            $this->branch = $main;
        }
    }

    /**
     * @return array{0: list<string|null>, 1: list<string|null>} cabang header, cabang tiap baris
     */
    private function branchesOf(Journal $journal): array {
        return [
            [$journal->branch_id],
            DB::table('general_ledgers')->where('journal_id', $journal->id)->pluck('branch_id')->unique()->values()->all(),
        ];
    }

    public function test_a_settlement_receipt_of_one_branch_for_an_invoice_of_another_posts_everything_to_the_receipt_branch(): void {
        $invoice = $this->invoiceOf($this->other, 1000, null, null);
        $this->assertSame($this->other->id, DB::table('sales_invoices')->where('id', $invoice->id)->value('branch_id'));
        $payment = $this->receipt($invoice, 400);
        $this->assertSame($this->branch->id, DB::table('payment_entries')->where('id', $payment->id)->value('branch_id'));

        $payment = $this->approve($payment);

        $journal = $this->journalOf($payment);
        // Jurnal pelunasan Fase 4 benar-benar jalur pelunasan (menyentuh akun kontrol piutang faktur cabang lain).
        $this->assertJournalLines([[$this->cash, 400, 0], [$this->receivable, 0, 400]], $journal);
        $this->assertSame([[$this->branch->id], [$this->branch->id]], $this->branchesOf($journal));
        // Jurnal faktur sendiri tetap di cabang fakturnya.
        $invoiceJournal = Journal::query()->withoutGlobalScopes()->where('source_id', $invoice->id)->firstOrFail();
        $this->assertSame([[$this->other->id], [$this->other->id]], $this->branchesOf($invoiceJournal));
    }

    public function test_applying_an_advance_to_an_invoice_of_another_branch_reclassifies_in_the_payment_branch(): void {
        $payment = $this->approveWithAllocations($this->unlinkedReceipt(1000), []);
        $invoice = $this->invoiceOf($this->other, 700, null, null);
        $this->assertSame($this->branch->id, DB::table('payment_entries')->where('id', $payment->id)->value('branch_id'));

        $allocation = app(PaymentAllocationService::class)->applyAdvance($payment->fresh(), [AllocationInput::for($invoice, 600)])->sole();

        $journal = $this->journalOf($payment, "advance_application:{$allocation->id}");
        $this->assertJournalLines([[$this->customerAdvance, 600, 0], [$this->receivable, 0, 600]], $journal);
        $this->assertSame([[$this->branch->id], [$this->branch->id]], $this->branchesOf($journal), 'Cabang Payment Entry, bukan cabang faktur.');
    }

    public function test_the_credit_note_exchange_difference_follows_the_return_branch_not_the_original_invoice_branch(): void {
        $original = $this->invoiceOf($this->other, 1000, '15500');

        $return = $this->bookedSalesReturn($original, 300, '15600');

        $this->assertSame(
            [$this->other->id, $this->branch->id],
            [DB::table('sales_invoices')->where('id', $original->id)->value('branch_id'), DB::table('sales_invoices')->where('id', $return->id)->value('branch_id')],
        );
        $allocation = PaymentAllocation::query()->sole();
        $journal    = Journal::query()->withoutGlobalScopes()->findOrFail($allocation->journal_id);
        $this->assertJournalLines([[$this->receivable, 30_000, 0], [$this->fxGain, 0, 30_000]], $journal);
        $this->assertSame([[$this->branch->id], [$this->branch->id]], $this->branchesOf($journal), 'Cabang dokumen retur, bukan cabang faktur asal.');
    }
}
