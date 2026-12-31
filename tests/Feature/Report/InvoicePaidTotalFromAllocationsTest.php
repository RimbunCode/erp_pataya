<?php

namespace Tests\Feature\Report;

use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Kolom "dibayar" (`paid_total`) dan `last_payment_date` laporan faktur dibaca dari `payment_allocations`
 * (migrasi `count_paid_total_from_payment_allocations_in_report_invoice_views`; disetujui pemilik produk 13 Desember 2026):
 * satu Payment Entry yang melunasi banyak faktur muncul di tiap faktur, alokasi yang dibalik tidak dihitung, dan
 * pembayaran lama tanpa alokasi tetap dihitung satu kali.
 */
class InvoicePaidTotalFromAllocationsTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const string MIGRATION = '2026_12_13_100001_count_paid_total_from_payment_allocations_in_report_invoice_views.php';

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
    }

    private function salesRow(string $id): object {
        return DB::table('report_sales_invoices')->where('id', $id)->first();
    }

    #[Test]
    public function one_payment_entry_that_settles_several_invoices_shows_on_each_of_them(): void {
        $first  = $this->bookedSalesInvoice(1000, null, null);
        $second = $this->bookedSalesInvoice(1000, null, null);
        $this->approveWithAllocations($this->unlinkedReceipt(1000, null, ['date' => CarbonImmutable::parse('2026-11-20', 'UTC')]), [[$first, '600'], [$second, '400']]);

        $this->assertSame(600.0, (float) $this->salesRow($first->id)->paid_total);
        $this->assertSame(400.0, (float) $this->salesRow($second->id)->paid_total);
        $this->assertStringStartsWith('2026-11-20', (string) $this->salesRow($second->id)->last_payment_date);
    }

    #[Test]
    public function partial_payments_add_up_and_a_single_linked_payment_is_not_counted_twice(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($invoice, 300, null, ['date' => CarbonImmutable::parse('2026-11-10', 'UTC')]));
        $this->approve($this->receipt($invoice, 200, null, ['date' => CarbonImmutable::parse('2026-11-15', 'UTC')]));

        $row = $this->salesRow($invoice->id);

        $this->assertSame(500.0, (float) $row->paid_total);
        $this->assertSame(500.0, (float) $invoice->fresh()->paid_amount);
        $this->assertStringStartsWith('2026-11-15', (string) $row->last_payment_date);
        $this->assertSame('sebagian', $row->payment_status);
    }

    #[Test]
    public function a_canceled_payment_no_longer_counts_on_any_of_its_invoices(): void {
        $first   = $this->bookedSalesInvoice(1000, null, null);
        $second  = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->approveWithAllocations($this->unlinkedReceipt(1000, null, ['date' => CarbonImmutable::parse('2026-11-20', 'UTC')]), [[$first, '600'], [$second, '400']]);
        $other   = $this->approve($this->receipt($second, 100, null, ['date' => CarbonImmutable::parse('2026-11-05', 'UTC')]));

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame(0.0, (float) $this->salesRow($first->id)->paid_total);
        $this->assertNull($this->salesRow($first->id)->last_payment_date);
        $this->assertSame(100.0, (float) $this->salesRow($second->id)->paid_total);
        $this->assertStringStartsWith('2026-11-05', (string) $this->salesRow($second->id)->last_payment_date);
        $this->assertSame('active', DB::table('payment_allocations')->where('payment_entry_id', $other->id)->value('status'));
    }

    #[Test]
    public function a_foreign_currency_invoice_shows_the_allocated_amount_in_the_base_currency(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500', 'USD');
        $this->approve($this->receipt($invoice, 400, '15800'));

        // Laporan memakai mata uang dasar pada kurs faktur: 400 x 15.500.
        $this->assertSame(6_200_000.0, (float) $this->salesRow($invoice->id)->paid_total);
    }

    #[Test]
    public function a_foreign_invoice_paid_in_base_currency_shows_the_invoice_part_not_the_payment_amount(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500', 'USD');
        $this->approveWithAllocations($this->unlinkedReceipt(1_580_000), [[$invoice, '100', '1580000']]);

        $this->assertSame(1_550_000.0, (float) $this->salesRow($invoice->id)->paid_total);
    }

    #[Test]
    public function a_purchase_invoice_shows_only_its_own_allocated_payment(): void {
        $first  = $this->bookedPurchaseInvoice(1000, null, null);
        $second = $this->bookedPurchaseInvoice(1000, null, null);
        $this->approve($this->disbursement($first, 250));

        $this->assertSame(250.0, (float) DB::table('report_purchase_invoices')->where('id', $first->id)->value('paid_total'));
        $this->assertSame(0.0, (float) DB::table('report_purchase_invoices')->where('id', $second->id)->value('paid_total'));
    }

    #[Test]
    public function a_posted_legacy_payment_without_allocation_rows_is_still_counted_once(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->approve($this->receipt($invoice, 300, null, ['date' => CarbonImmutable::parse('2026-11-10', 'UTC')]));
        $this->assertSame(1, DB::table('payment_allocations')->where('payment_entry_id', $payment->id)->count());

        // Pembayaran lama: Payment Entry terposting yang belum dipindahkan backfill (tanpa baris alokasi).
        $legacy = $this->receipt($invoice, 120, null, ['date' => CarbonImmutable::parse('2026-11-25', 'UTC')]);
        DB::table('payment_entries')->where('id', $legacy->id)->update(['status' => json_encode(['paid'])]);

        $row = $this->salesRow($invoice->id);

        $this->assertSame(420.0, (float) $row->paid_total);
        $this->assertStringStartsWith('2026-11-25', (string) $row->last_payment_date);
    }

    #[Test]
    public function a_credit_note_from_a_return_is_not_counted_as_paid(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($invoice, 300));
        $this->bookedSalesReturn($invoice, 200);

        $row = $this->salesRow($invoice->id);

        $this->assertSame(300.0, (float) $row->paid_total);
        $this->assertSame(1, DB::table('payment_allocations')->where('kind', 'credit_note')->count());
        $this->assertPaidMatchesOutstanding($invoice);
    }

    #[Test]
    public function an_applied_advance_counts_as_paid_and_matches_the_outstanding_amount(): void {
        $advance = $this->approveWithAllocations($this->unlinkedReceipt(1000), []);
        $invoice = $this->bookedSalesInvoice(700, null, null);
        app(PaymentAllocationService::class)->applyAdvance($advance->fresh(), [AllocationInput::for($invoice, 600)]);

        $this->assertSame(600.0, (float) $this->salesRow($invoice->id)->paid_total);
        $this->assertPaidMatchesOutstanding($invoice);
    }

    #[Test]
    public function an_applied_advance_shows_the_date_of_the_advance_payment_entry(): void {
        $advance = $this->approveWithAllocations($this->unlinkedReceipt(1000, null, ['date' => CarbonImmutable::parse('2026-10-01', 'UTC')]), []);
        $invoice = $this->bookedSalesInvoice(700, null, null);
        app(PaymentAllocationService::class)->applyAdvance($advance->fresh(), [AllocationInput::for($invoice, 600)]);

        $this->assertStringStartsWith('2026-10-01', (string) $this->salesRow($invoice->id)->last_payment_date);
    }

    #[Test]
    public function the_allocation_date_wins_when_it_is_newer_than_the_legacy_payment_date(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($invoice, 300, null, ['date' => CarbonImmutable::parse('2026-11-25', 'UTC')]));
        $legacy = $this->receipt($invoice, 120, null, ['date' => CarbonImmutable::parse('2026-11-10', 'UTC')]);
        DB::table('payment_entries')->where('id', $legacy->id)->update(['status' => json_encode(['paid'])]);

        $row = $this->salesRow($invoice->id);

        $this->assertSame(420.0, (float) $row->paid_total);
        $this->assertStringStartsWith('2026-11-25', (string) $row->last_payment_date);
    }

    #[Test]
    public function a_legacy_purchase_payment_is_counted_once_and_not_again_after_it_is_moved(): void {
        $invoice = $this->bookedPurchaseInvoice(1000, null, null);
        $payment = $this->disbursement($invoice, 400, null, ['date' => CarbonImmutable::parse('2026-11-10', 'UTC')]);
        DB::table('payment_entries')->where('id', $payment->id)->update(['status' => json_encode(['approved'])]);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['paid_amount' => 400]);
        $paid = fn (): float => (float) DB::table('report_purchase_invoices')->where('id', $invoice->id)->value('paid_total');

        $lastDate = fn (): string => substr((string) DB::table('report_purchase_invoices')->where('id', $invoice->id)->value('last_payment_date'), 0, 10);

        $this->assertSame(400.0, $paid(), 'Pembayaran lama berstatus approved dihitung seperti kriteria backfill.');
        $this->assertSame('2026-11-10', $lastDate(), 'Hanya pembayaran lama: tanggal dari Payment Entry-nya.');

        app(PaymentAllocationService::class)->backfillLegacyPayments($invoice->getMorphClass(), $invoice->id);

        $this->assertSame(1, DB::table('payment_allocations')->where('payment_entry_id', $payment->id)->count());
        $this->assertSame(400.0, $paid(), 'Sesudah dipindahkan angka tidak berubah dan tidak dihitung dua kali.');
        $this->assertSame('2026-11-10', $lastDate());
    }

    private function assertPaidMatchesOutstanding(SalesInvoice $invoice): void {
        $fresh = $invoice->fresh();
        $row   = $this->salesRow($invoice->id);

        $this->assertEqualsWithDelta((float) $fresh->amount - (float) $fresh->credited_amount - (float) $fresh->outstanding_amount, (float) $row->paid_total, 0.0001);
    }

    #[Test]
    public function down_restores_the_previous_definition_and_up_reapplies_the_allocation_based_one(): void {
        $first  = $this->bookedSalesInvoice(1000, null, null);
        $second = $this->bookedSalesInvoice(1000, null, null);
        $this->approveWithAllocations($this->unlinkedReceipt(1000), [[$first, '600'], [$second, '400']]);
        $migration = require database_path('migrations/' . self::MIGRATION);

        $migration->down();
        $this->assertSame(0.0, (float) $this->salesRow($first->id)->paid_total, 'Definisi lama hanya melihat paymentable_*.');
        $this->assertIsArray(DB::select('SELECT * FROM report_purchase_invoices LIMIT 0'));

        $migration->up();
        $this->assertSame(600.0, (float) $this->salesRow($first->id)->paid_total);
    }
}
