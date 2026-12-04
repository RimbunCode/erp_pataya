<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Services\Finances\PaymentEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 9.1 dan 9.3 (Requirement 10.1-10.3; P-6, P-7): pemindahan pembayaran lama menjadi alokasi.
 */
class AllocationBackfillTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLegacySettlementData, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_legacy_payments_become_flagged_allocations_without_restatement(): void {
        $sale     = $this->bookedSalesInvoice(1000, null, null);
        $purchase = $this->bookedPurchaseInvoice(500, null, null);
        $payments = [
            '400.0000' => $this->legacyPayment($this->receipt($sale, 400)),
            '300.0000' => $this->legacyPayment($this->receipt($sale->fresh(), 300)),
            '500.0000' => $this->legacyPayment($this->disbursement($purchase, 500)),
        ];
        $before = $this->historySnapshot();

        $output = $this->backfill();

        $this->assertSame($before, $this->historySnapshot(), 'P-7: backfill tidak mengubah angka atau jurnal historis.');
        $this->assertSame(3, PaymentAllocation::query()->count());
        foreach ($payments as $amount => $payment) {
            $row     = PaymentAllocation::query()->where('payment_entry_id', $payment->id)->sole();
            $journal = $this->ownJournalOf($payment);
            $this->assertSame(PaymentAllocation::KIND_INVOICE, $row->kind);
            $this->assertSame(PaymentAllocation::STATUS_ACTIVE, $row->status);
            $this->assertTrue($row->legacy);
            $this->assertSame([$amount, $amount, '0.0000'], [$row->allocated_amount, $row->payment_amount, $row->realized_fx]);
            $this->assertSame([$amount, $amount], [$row->base_at_invoice_rate, $row->base_at_payment_rate]);
            $this->assertSame($journal->id, $row->journal_id);
            $this->assertSame(substr((string) $journal->transaction_date, 0, 10), substr((string) DB::table('payment_allocations')->where('id', $row->id)->value('allocated_at'), 0, 10));
        }
        $this->assertSummary('Pembayaran lama dipindahkan', 3, $output);
        $this->assertSummary('Pembayaran lama TIDAK dapat dipindahkan', 0, $output);
    }

    public function test_a_foreign_legacy_payment_keeps_both_rates_and_books_no_exchange_difference(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->legacyPayment($this->receipt($invoice, 1000, '15800'));
        $before = $this->historySnapshot();

        $this->backfill();

        $row = PaymentAllocation::query()->sole();
        $this->assertSame(['15500000.0000', '15800000.0000', '0.0000'], [$row->base_at_invoice_rate, $row->base_at_payment_rate, $row->realized_fx]);
        $this->assertSame([15500.0, 15800.0], [(float) $row->invoice_rate, (float) $row->payment_rate]);
        $this->assertSame($before, $this->historySnapshot());
    }

    public function test_a_dry_run_writes_nothing_and_a_rerun_adds_nothing(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->legacyPayment($this->receipt($invoice, 400));
        $before = $this->historySnapshot();

        $dryRun = $this->backfill(['--dry-run' => true]);

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame($before, $this->historySnapshot());
        $this->assertSummary('Pembayaran lama akan dipindahkan', 1, $dryRun);

        $this->backfill();
        $rows = DB::table('payment_allocations')->get()->toJson();
        $this->assertSame(1, PaymentAllocation::query()->count());

        $rerun = $this->backfill();

        $this->assertSame($rows, DB::table('payment_allocations')->get()->toJson(), 'P-6: jalan ulang tidak menggandakan atau mengubah baris.');
        $this->assertSummary('Pembayaran lama dipindahkan', 0, $rerun);
        $this->assertSame(400.0, $invoice->fresh()->paid_amount);
    }

    public function test_a_migrated_payment_releases_exactly_what_it_once_added_when_canceled(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->legacyPayment($this->receipt($invoice, 250));
        $payment = $this->legacyPayment($this->receipt($invoice->fresh(), 400));
        $this->backfill();

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame(250.0, $invoice->fresh()->paid_amount);
        $this->assertSame(PaymentAllocation::STATUS_REVERSED, PaymentAllocation::query()->where('payment_entry_id', $payment->id)->sole()->status);
    }

    public function test_a_document_paid_less_than_its_payments_is_left_alone_and_reported(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $first   = $this->legacyPayment($this->receipt($invoice, 400));
        $this->legacyPayment($this->receipt($invoice->fresh(), 300));
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 500]);

        $output = $this->backfill();

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSame(500.0, $invoice->fresh()->paid_amount, 'Selisih dilaporkan, tidak dipaksa.');
        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.problems.exceeds_paid', ['paid' => '500.0000', 'total' => '700.0000']), $output);
        $this->assertStringContainsString($first->code, $output);
        $this->assertSummary('Pembayaran lama TIDAK dapat dipindahkan', 2, $output);
    }

    public function test_a_paid_total_the_payments_do_not_explain_is_reported_and_kept(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->makeSchedule($invoice, 1000);
        $this->legacyPayment($this->receipt($invoice, 400));
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 900]);

        $output = $this->backfill();

        $this->assertSame('400.0000', PaymentAllocation::query()->sole()->allocated_amount);
        $this->assertSame(900.0, $invoice->fresh()->paid_amount);
        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.warnings.paid_unexplained', ['paid' => '900.0000', 'total' => '400.0000']), $output);
        $this->assertStringContainsString(__('finances/paymentAllocation.backfill.warnings.schedule_mismatch'), $output);
    }

    public function test_payments_that_cannot_be_moved_are_reported_with_their_reason(): void {
        $currency = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(100, null, null), 100));
        $deleted  = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(200, null, null), 200));
        $unknown  = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(300, null, null), 300));
        $missing  = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(400, null, null), 400));
        DB::table('payment_entries')->where('id', $currency->id)->update(['currency_code' => 'USD', 'exchange_rate' => 15000]);
        DB::table('payment_entries')->where('id', $deleted->id)->update(['deleted_at' => now()]);
        DB::table('payment_entries')->where('id', $unknown->id)->update(['paymentable_type' => 'App\\Models\\Unknown']);
        DB::table('payment_entries')->where('id', $missing->id)->update(['paymentable_id' => (string) Str::ulid()]);

        $output = $this->backfill();

        $this->assertSame(0, PaymentAllocation::query()->count());
        foreach (['currency_differs', 'payment_deleted', 'document_type', 'document_missing'] as $problem) {
            $this->assertStringContainsString(__("finances/paymentAllocation.backfill.problems.{$problem}"), $output, $problem);
        }
        $this->assertSummary('Pembayaran lama TIDAK dapat dipindahkan', 4, $output);
    }

    public function test_a_missing_rate_and_journal_are_reported_and_left_empty(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->legacyPayment($this->receipt($invoice, 1000, '15800'));
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['exchange_rate' => null]);
        DB::table('journals')->where('source_id', $payment->id)->update(['status' => 'voided']);

        $output = $this->backfill();

        $row = PaymentAllocation::query()->sole();
        $this->assertNull($row->invoice_rate);
        $this->assertNull($row->journal_id);
        $this->assertSame('1000.0000', $row->base_at_invoice_rate);
        foreach (['rate_missing', 'journal_missing'] as $warning) {
            $this->assertStringContainsString(__("finances/paymentAllocation.backfill.warnings.{$warning}"), $output);
        }
        $this->assertSummary('  di antaranya dengan peringatan', 1, $output);
    }

    public function test_the_journal_of_an_existing_allocation_is_linked(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->approve($this->receipt($invoice, 400));
        DB::table('payment_allocations')->update(['journal_id' => null]);

        $dryRun = $this->backfill(['--dry-run' => true]);

        $this->assertNull(PaymentAllocation::query()->sole()->journal_id);
        $this->assertSummary('Jurnal alokasi akan ditautkan', 1, $dryRun);

        $output = $this->backfill();

        $this->assertSame($this->ownJournalOf($payment)->id, PaymentAllocation::query()->sole()->journal_id);
        $this->assertFalse(PaymentAllocation::query()->sole()->legacy);
        $this->assertSummary('Jurnal alokasi ditautkan', 1, $output);
    }

    public function test_drafts_canceled_payments_and_advances_are_not_touched(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->receipt($invoice, 100);
        $canceled = $this->legacyPayment($this->receipt($invoice->fresh(), 200));
        app(PaymentEntryService::class)->cancel($canceled->fresh());
        $advance = $this->unlinkedReceipt(300);
        DB::table('payment_entries')->where('id', $advance->id)->update(['status' => json_encode([FormStatus::PAID->value])]);

        $output = $this->backfill();

        $this->assertSame(0, PaymentAllocation::query()->count());
        $this->assertSummary('Pembayaran lama dipindahkan', 0, $output);
        $this->assertSummary('Pembayaran lama TIDAK dapat dipindahkan', 0, $output);
    }

    public function test_example_data_is_moved_and_keeps_its_flag(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->legacyPayment($this->receipt($invoice, 400));
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['is_example' => true]);
        DB::table('payment_entries')->where('id', $payment->id)->update(['is_example' => true]);

        $this->backfill();

        $this->assertSame(1, (int) DB::table('payment_allocations')->where('payment_entry_id', $payment->id)->value('is_example'));
    }

    public function test_every_document_is_processed_when_read_one_at_a_time(): void {
        foreach ([100, 200, 300] as $amount) {
            $this->legacyPayment($this->receipt($this->bookedSalesInvoice($amount, null, null), $amount));
        }
        $this->legacyPayment($this->disbursement($this->bookedPurchaseInvoice(400, null, null), 400));

        $output = $this->backfill(['--chunk' => '1']);

        $this->assertSame(4, PaymentAllocation::query()->count());
        $this->assertSummary('Pembayaran lama dipindahkan', 4, $output);
    }

    public function test_a_failure_midway_keeps_finished_documents_and_a_rerun_completes(): void {
        $payments = [];
        foreach ([100, 200, 300] as $amount) {
            $payments[] = $this->legacyPayment($this->receipt($this->bookedSalesInvoice($amount, null, null), $amount));
        }
        usort($payments, fn (PaymentEntry $a, PaymentEntry $b): int => strcmp((string) $a->paymentable_id, (string) $b->paymentable_id));
        $broken = true;
        PaymentAllocation::creating(function (PaymentAllocation $row) use (&$broken, $payments): void {
            if ($broken && (string) $row->payment_entry_id === (string) $payments[1]->id) {
                throw new RuntimeException('putus di tengah');
            }
        });

        [$exit, $output] = $this->runConsole('finance:backfill-allocations');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('putus di tengah', $output);
        $this->assertSame([(string) $payments[0]->id], DB::table('payment_allocations')->pluck('payment_entry_id')->map(strval(...))->all());

        $broken = false;
        $this->backfill();

        $this->assertSame(3, PaymentAllocation::query()->count());
        $this->assertSame(3, DB::table('payment_allocations')->distinct()->count('payment_entry_id'));
    }

    public function test_an_invalid_chunk_is_rejected(): void {
        foreach (['0', '-1', 'abc', '10001'] as $chunk) {
            [$exit] = $this->runConsole('finance:backfill-allocations', ['--chunk' => $chunk]);
            $this->assertSame(2, $exit, $chunk);
        }
    }

    private function ownJournalOf(PaymentEntry $payment): object {
        $journals = DB::table('journals')->where('source_type', $payment->getMorphClass())->where('source_id', $payment->id)->where('status', 'posted')->get();
        $this->assertCount(1, $journals);

        return $journals->first();
    }
}
