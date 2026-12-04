<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Settlement\ReturnCreditAssessment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 9.1 dan 9.3 (Requirement 10.5; keputusan pemilik produk 4 Desember 2026, R1, J1, J2): retur yang
 * disetujui sebelum sakelar nyala dipindahkan menjadi nota kredit.
 */
class ReturnCreditBackfillTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLegacySettlementData, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_a_return_approved_before_activation_becomes_a_credit_note_once(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $return  = $this->bookedSalesReturn($invoice, 300);
        $this->assertSame(0, PaymentAllocation::query()->count());

        $output = $this->backfill();

        $row = PaymentAllocation::query()->sole();
        $this->assertSame([PaymentAllocation::KIND_CREDIT_NOTE, '300.0000', '0.0000'], [$row->kind, $row->allocated_amount, $row->realized_fx]);
        $this->assertSame([(string) $invoice->id, (string) $return->id], [(string) $row->allocatable_id, (string) $row->source_id]);
        $this->assertNull($row->journal_id);
        $this->assertSame([300.0, 300.0], [(float) $invoice->fresh()->credited_amount, (float) $return->fresh()->credited_amount]);
        $this->assertSummary('Retur dipindahkan menjadi nota kredit', 1, $output);

        $rerun = $this->backfill();

        $this->assertSame(1, PaymentAllocation::query()->count());
        $this->assertSummary('Retur dipindahkan menjadi nota kredit', 0, $rerun);
    }

    public function test_a_purchase_return_becomes_a_credit_note(): void {
        $invoice = $this->bookedPurchaseInvoice(1000, null, null);
        $return  = $this->bookedPurchaseReturn($invoice, 200);

        $this->backfill();

        $row = PaymentAllocation::query()->sole();
        $this->assertSame([(string) $invoice->id, (string) $return->id, '200.0000'], [(string) $row->allocatable_id, (string) $row->source_id, $row->allocated_amount]);
    }

    public function test_a_foreign_return_at_another_rate_books_the_exchange_difference_once(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->bookedSalesReturn($invoice, 300, '15600');
        $before = $this->historySnapshot();

        $this->backfill(['--dry-run' => true]);

        $this->assertSame($before, $this->historySnapshot());
        $this->assertSame(0, PaymentAllocation::query()->count());
        $journals = DB::table('journals')->count();

        $this->backfill();

        $row = PaymentAllocation::query()->sole();
        $this->assertSame(30000.0, abs((float) $row->realized_fx));
        $this->assertNotNull($row->journal_id);
        $this->assertSame($journals + 1, DB::table('journals')->count());

        $this->backfill();

        $this->assertSame($journals + 1, DB::table('journals')->count());
    }

    public function test_old_payments_are_moved_before_returns_so_the_open_amount_is_right(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->legacyPayment($this->receipt($invoice, 600));
        $return = $this->bookedSalesReturn($invoice->fresh(), 500);

        $pending = app(PaymentAllocationService::class)->assessReturnCredit($return);

        $this->assertSame([ReturnCreditAssessment::BLOCKED, 'legacy_payments_pending'], [$pending->status, $pending->reason]);

        $dryRun = $this->backfill(['--dry-run' => true]);

        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.return.movable', ['amount' => '400.0000']), $dryRun);

        $this->backfill();

        $this->assertSame('400.0000', PaymentAllocation::query()->where('kind', PaymentAllocation::KIND_CREDIT_NOTE)->sole()->allocated_amount);
    }

    public function test_a_return_on_a_foreign_invoice_with_old_payments_moves_after_they_are_canceled(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->legacyPayment($this->receipt($invoice, 600, '15800'));
        $return  = $this->bookedSalesReturn($invoice->fresh(), 300);

        $first = $this->backfill();

        $this->assertSame(0, $this->activeCredits());
        $this->assertStringContainsString(__('finances/paymentAllocation.errors.settlement_history_mixed', ['payments' => $payment->code]), $first);
        $this->assertSame([ReturnCreditAssessment::BLOCKED, 'rejected'], [$this->assess($return)->status, $this->assess($return)->reason]);

        app(PaymentEntryService::class)->cancel($payment->fresh());
        $this->backfill();

        $this->assertSame(1, $this->activeCredits());
        $this->assertSame(300.0, (float) $invoice->fresh()->credited_amount);
        $this->assertSame([], $this->realReadiness()->blockers());
    }

    public function test_a_dry_run_does_not_plan_more_than_the_open_amount_of_an_invoice(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($invoice, 400));
        $this->bookedSalesReturn($invoice->fresh(), 400);
        $this->bookedSalesReturn($invoice->fresh(), 400);

        $dryRun = $this->backfill(['--dry-run' => true]);

        foreach (['400.0000', '200.0000'] as $amount) {
            $this->assertStringContainsString(__('finances/paymentAllocation.backfill.return.movable', ['amount' => $amount]), $dryRun);
        }

        $this->backfill();

        $this->assertSame(600.0, (float) $invoice->fresh()->credited_amount);
        $this->assertEqualsCanonicalizing(['400.0000', '200.0000'], PaymentAllocation::query()->where('kind', PaymentAllocation::KIND_CREDIT_NOTE)->pluck('allocated_amount')->all());
    }

    public function test_a_reversed_credit_is_put_back_only_when_the_operator_asks(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->bookedSalesReturn($invoice, 300);
        $this->backfill();
        app(PaymentAllocationService::class)->reverseAllocation(PaymentAllocation::query()->sole());

        $plain = $this->backfill();

        $this->assertSame(0, $this->activeCredits());
        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.return.reversed'), $plain);
        $this->assertSummary('Retur belum dapat dipindahkan (menghalangi aktivasi)', 1, $plain);

        $this->backfill(['--restore-reversed-credits' => true, '--dry-run' => true]);

        $this->assertSame(0, $this->activeCredits());

        $this->backfill(['--restore-reversed-credits' => true]);

        $this->assertSame(1, $this->activeCredits());
        $this->assertSame(2, PaymentAllocation::query()->count());
        $this->assertSame(300.0, (float) $invoice->fresh()->credited_amount);
        $this->assertFalse(app(PaymentSettlementSwitch::class)->isEnabled(), 'J1: boleh selagi sakelar mati.');
    }

    public function test_a_reversed_credit_can_also_be_put_back_while_the_switch_is_on(): void {
        $this->enableSettlement();
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->bookedSalesReturn($invoice, 300);
        app(PaymentAllocationService::class)->reverseAllocation(PaymentAllocation::query()->sole());

        $this->backfill();

        $this->assertSame(0, $this->activeCredits(), 'Tanpa opsi, kredit yang dibalik tidak dibuat ulang (U-8-5).');

        $this->backfill(['--restore-reversed-credits' => true]);

        $this->assertSame(1, $this->activeCredits());
        $this->assertSame(300.0, (float) $invoice->fresh()->credited_amount);
    }

    public function test_returns_that_can_never_reduce_their_invoice_are_reported_without_blocking(): void {
        $refunded = $this->bookedSalesReturn($this->bookedSalesInvoice(1000, null, null), 300);
        $this->approve($this->salesRefund($refunded, 300));
        $currency = $this->bookedSalesReturn($this->bookedSalesInvoice(900, null, null), 100);
        DB::table('sales_invoices')->where('id', $currency->id)->update(['currency_code' => 'USD', 'exchange_rate' => 15000]);
        $party = $this->bookedSalesReturn($this->bookedSalesInvoice(800, null, null), 100);
        DB::table('sales_invoices')->where('id', $party->id)->update(['customer_id' => $this->makeCustomerId()]);

        foreach ([[$refunded, 'fully_refunded'], [$currency, 'currency_differs'], [$party, 'party_differs']] as [$return, $reason]) {
            $assessment = $this->assess($return);
            $this->assertSame([ReturnCreditAssessment::IMPOSSIBLE, $reason], [$assessment->status, $assessment->reason]);
            $this->assertFalse($assessment->blocksActivation());
        }

        $output = $this->backfill();

        $this->assertSame(0, $this->activeCredits());
        $this->assertSummary('Retur tidak mungkin mengurangi faktur asal (tidak menghalangi)', 3, $output);
        $this->assertSummary('Retur belum dapat dipindahkan (menghalangi aktivasi)', 0, $output);
        foreach (['fully_refunded', 'currency_differs', 'party_differs'] as $reason) {
            $this->assertStringContainsString(__("finances/paymentAllocation.backfill.return.{$reason}"), $output);
        }
        $readiness = $this->realReadiness();
        $this->assertStringNotContainsString(__('finances/paymentAllocation.activation.returns', ['count' => 3]), implode("\n", $readiness->blockers()));
        $notices = implode("\n", $readiness->notices());
        $this->assertStringContainsString(__('finances/paymentAllocation.activation.impossible_returns', ['count' => 3]), $notices);
        $this->assertStringContainsString($refunded->code, $notices);
    }

    public function test_a_refunded_return_stops_blocking_only_while_the_refund_is_proven(): void {
        $return = $this->bookedSalesReturn($this->bookedSalesInvoice(1000, null, null), 300);
        DB::table('sales_invoices')->where('id', $return->id)->update(['paid_amount' => 300]);

        $assessment = $this->assess($return);

        $this->assertSame([ReturnCreditAssessment::BLOCKED, 'no_open_credit'], [$assessment->status, $assessment->reason]);
    }

    public function test_other_obstacles_still_block(): void {
        $canceledOriginal = $this->bookedSalesInvoice(1000, null, null);
        $first            = $this->bookedSalesReturn($canceledOriginal, 100);
        DB::table('sales_invoices')->where('id', $canceledOriginal->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);
        $second = $this->bookedSalesReturn($this->bookedSalesInvoice(900, null, null), 100);
        DB::table('sales_invoices')->where('id', $second->id)->update(['customer_id' => null]);
        $deletedOriginal = $this->bookedSalesInvoice(800, null, null);
        $third           = $this->bookedSalesReturn($deletedOriginal, 100);
        DB::table('sales_invoices')->where('id', $deletedOriginal->id)->update(['deleted_at' => now()]);

        foreach ([[$first, 'original_not_payable'], [$second, 'party_missing'], [$third, 'original_missing']] as [$return, $reason]) {
            $assessment = $this->assess($return);
            $this->assertSame([ReturnCreditAssessment::BLOCKED, $reason], [$assessment->status, $assessment->reason]);
        }

        $output = $this->backfill();

        $this->assertSame(0, $this->activeCredits());
        $this->assertSummary('Retur belum dapat dipindahkan (menghalangi aktivasi)', 3, $output);
    }

    public function test_a_return_whose_invoice_is_fully_paid_needs_nothing(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($invoice, 1000));
        $this->bookedSalesReturn($invoice->fresh(), 300);

        $output = $this->backfill();

        $this->assertSame(0, $this->activeCredits());
        $this->assertSummary('Retur yang faktur asalnya tidak bersisa', 1, $output);
        $this->assertSame([], $this->realReadiness()->blockers());
    }

    private function assess(SalesInvoice $return): ReturnCreditAssessment {
        return app(PaymentAllocationService::class)->assessReturnCredit($return->fresh());
    }

    private function activeCredits(): int {
        return PaymentAllocation::query()->where('kind', PaymentAllocation::KIND_CREDIT_NOTE)->where('status', PaymentAllocation::STATUS_ACTIVE)->count();
    }
}
