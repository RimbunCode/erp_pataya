<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\SettlementReadiness;
use App\Services\Finances\Settlement\SubledgerReconciliationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 9 (temuan review I-1 dan I-2): data lama yang tidak punya jalan keluar dilaporkan dengan pesan yang
 * dapat ditindaklanjuti, dan pembayaran pindahan tanpa jurnal punya jalan keluar yang benar-benar berhasil.
 */
class BackfillDeadEndTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLegacySettlementData, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_a_paid_total_larger_than_the_payments_cannot_be_closed_by_canceling(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->legacyPayment($this->receipt($invoice, 400));
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 900]);

        $output = $this->backfill();

        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.warnings.paid_unexplained', ['paid' => '900.0000', 'total' => '400.0000']), $output);
        $this->assertTotalsLine($invoice->code, __('finances/paymentAllocation.reconciliation.totals_hint.unexplained'));

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame(500.0, $invoice->fresh()->paid_amount);
        $this->assertTotalsLine($invoice->code, __('finances/paymentAllocation.reconciliation.totals_hint.unexplained'));
    }

    public function test_a_paid_total_without_any_payment_is_reported_with_the_document_state(): void {
        $open     = $this->bookedSalesInvoice(1000, null, null);
        $canceled = $this->bookedSalesInvoice(900, null, null);
        $deleted  = $this->bookedPurchaseInvoice(800, null, null);
        DB::table('sales_invoices')->where('id', $open->id)->update(['paid_amount' => 100]);
        DB::table('sales_invoices')->where('id', $canceled->id)->update(['paid_amount' => 100, 'status' => json_encode([FormStatus::CANCELED->value])]);
        DB::table('purchase_invoices')->where('id', $deleted->id)->update(['paid_amount' => 100, 'deleted_at' => now()]);

        $this->backfill();

        $unexplained = __('finances/paymentAllocation.reconciliation.totals_hint.unexplained');
        $this->assertTotalsLine($open->code, $unexplained);
        $this->assertTotalsLine($canceled->code, __('finances/paymentAllocation.reconciliation.totals_hint.canceled') . $unexplained);
        $this->assertTotalsLine((string) ($deleted->code ?? $deleted->id), __('finances/paymentAllocation.reconciliation.totals_hint.deleted') . $unexplained);
    }

    public function test_old_payments_not_yet_moved_are_pointed_to_the_backfill(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->legacyPayment($this->receipt($invoice, 400));

        $this->assertTotalsLine($invoice->code, __('finances/paymentAllocation.reconciliation.totals_hint.pending'));
    }

    public function test_payments_that_add_up_to_more_than_the_paid_total_cannot_all_be_canceled(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $first   = $this->legacyPayment($this->receipt($invoice, 400));
        $second  = $this->legacyPayment($this->receipt($invoice->fresh(), 300));
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 500]);

        $output = $this->backfill();

        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.problems.exceeds_paid', ['paid' => '500.0000', 'total' => '700.0000']), $output);

        app(PaymentEntryService::class)->cancel($first->fresh());

        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.problems.exceeds_paid', ['paid' => '100.0000', 'total' => '300.0000']), $this->backfill());
        $this->assertCancelRejected($second, ValidationException::class);
    }

    public function test_a_deleted_payment_that_still_counts_cannot_be_canceled(): void {
        $payment = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(1000, null, null), 400));
        DB::table('payment_entries')->where('id', $payment->id)->update(['deleted_at' => now()]);

        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.problems.payment_deleted'), $this->backfill());
        $this->assertCancelRejected($payment, ModelNotFoundException::class);
    }

    public function test_a_payment_of_a_missing_document_cannot_be_canceled(): void {
        $payment = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(1000, null, null), 400));
        DB::table('payment_entries')->where('id', $payment->id)->update(['paymentable_id' => (string) Str::ulid()]);

        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.problems.document_missing'), $this->backfill());
        $this->assertCancelRejected($payment, ValidationException::class);
    }

    public function test_a_moved_payment_without_a_journal_blocks_until_it_is_canceled(): void {
        $payment = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(1000, null, null), 400));
        $this->voidJournals($payment->getMorphClass(), $payment->id);

        $output = $this->backfill();

        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.warnings.journal_missing'), $output);
        $this->assertJournalViolationClearedByCancelingThePayment($payment);
    }

    public function test_a_moved_payment_with_two_journals_blocks_until_it_is_canceled(): void {
        $payment = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(1000, null, null), 400));
        $journal = (array) DB::table('journals')->where('source_type', $payment->getMorphClass())->where('source_id', $payment->id)->first();
        DB::table('journals')->insert([...$journal, 'id' => (string) Str::ulid(), 'code' => 'JRN-DUPLIKAT', 'posting_key' => $journal['posting_key'] . ':duplikat']);

        $output = $this->backfill();

        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.warnings.journal_ambiguous'), $output);
        $this->assertJournalViolationClearedByCancelingThePayment($payment);
    }

    public function test_a_credit_note_with_a_broken_journal_is_cleared_by_canceling_the_return(): void {
        $return = $this->bookedSalesReturn($this->bookedSalesInvoice(1000, '15500'), 300, '15600');
        $this->backfill();
        $journalId = (string) PaymentAllocation::query()->sole()->journal_id;
        DB::table('journals')->where('id', $journalId)->update(['status' => 'voided']);
        DB::table('general_ledgers')->where('journal_id', $journalId)->update(['deleted_at' => now()]);

        $this->assertStringContainsString(__('finances/paymentAllocation.reconciliation.journal_way_out.credit_note'), $this->journalSample());

        app(SalesInvoiceService::class)->cancel($return->fresh());

        $this->assertSame(0, $this->report()['checks']['journals']['count']);
    }

    private function assertJournalViolationClearedByCancelingThePayment(PaymentEntry $payment): void {
        $this->assertNull(PaymentAllocation::query()->sole()->journal_id);
        $wayOut = __('finances/paymentAllocation.reconciliation.journal_way_out.payment');
        $this->assertStringContainsString($wayOut, $this->journalSample());
        $this->assertStringContainsString($wayOut, implode("\n", app(SettlementReadiness::class)->blockers()));

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertFalse($this->report()['failed'], (string) json_encode($this->report()['checks']));
        $this->assertSame([], app(SettlementReadiness::class)->blockers());
    }

    /**
     * @param  class-string<\Throwable>  $exception
     */
    private function assertCancelRejected(PaymentEntry $payment, string $exception): void {
        try {
            app(PaymentEntryService::class)->cancel(PaymentEntry::query()->withoutGlobalScopes()->findOrFail($payment->id));
            $this->fail('Pembatalan seharusnya ditolak.');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);
        }
    }

    private function assertTotalsLine(string $code, string $hint): void {
        $lines = array_values(array_filter($this->report()['checks']['totals']['samples'], fn (string $line): bool => str_contains($line, $code)));

        $this->assertCount(1, $lines, $code);
        $this->assertStringEndsWith($hint, $lines[0]);
    }

    private function journalSample(): string {
        $journals = $this->report()['checks']['journals'];
        $this->assertSame(1, $journals['count']);

        return $journals['samples'][0];
    }

    private function voidJournals(string $type, string $id): void {
        DB::table('journals')->where('source_type', $type)->where('source_id', $id)->update(['status' => 'voided']);
        DB::table('general_ledgers')->where('referenceable_type', $type)->where('referenceable_id', $id)->update(['deleted_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array {
        return app(SubledgerReconciliationService::class)->run();
    }
}
