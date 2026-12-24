<?php

namespace Tests\Feature\Report;

use App\Enums\FormStatus;
use App\Models\Finances\Account;
use App\Models\Finances\SalesInvoice;
use Database\Factories\Finances\SalesInvoiceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

/**
 * Migrasi `count_only_posted_payments_in_report_invoice_views`: naik memfilter Payment Entry yang belum diposting dari
 * `paid_total`, turun memulihkan definisi lama, dan view lain yang bergantung (`report_ledger_line_view`) tetap utuh.
 */
class ReportInvoicePaidTotalMigrationTest extends TestCase {
    use InsertsReportData;
    use RefreshDatabase;

    private const string MIGRATION = '2026_12_09_100001_count_only_posted_payments_in_report_invoice_views.php';

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([Account::class, SalesInvoice::class] as $model) {
            $model::initPermissions();
        }
    }

    private function migration(): object {
        return require database_path('migrations/' . self::MIGRATION);
    }

    private function invoiceWithPayments(): SalesInvoice {
        $invoice = SalesInvoiceFactory::new()->create([
            'status'                 => [FormStatus::UNPAID],
            'date'                   => '2026-10-10 10:00:00',
            'amount'                 => 1000,
            'paid_amount'            => 0,
            'tax_invoice_dpp_amount' => 0,
            'tax_invoice_ppn_amount' => 0,
        ]);
        $account = Account::create(['account_name' => 'Kas', 'account_number' => '1100', 'root_type' => 'asset', 'report_type' => 'balance_sheet']);

        foreach ([['paid', 300, '2026-10-05'], ['draft', 700, '2026-10-20'], ['canceled', 50, '2026-10-21']] as [$status, $amount, $date]) {
            $this->reportInsertRow('payment_entries', [
                'id'                   => (string) Str::ulid(),
                'code'                 => 'PE-' . Str::upper(Str::random(8)),
                'date'                 => $date . ' 09:00:00',
                'payment_type'         => 'receive',
                'party_type'           => 'customer',
                'paymentable_type'     => SalesInvoice::class,
                'paymentable_id'       => $invoice->id,
                'status'               => json_encode([$status]),
                'paid_amount'          => $amount,
                'base_paid_amount'     => $amount,
                'exchange_rate'        => 1,
                'account_paid_to_id'   => $account->id,
                'account_paid_from_id' => $account->id,
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);
        }

        return $invoice;
    }

    #[Test]
    public function the_status_column_exists_right_after_migrations_without_runtime_setup(): void {
        $this->assertTrue(Schema::hasColumn('payment_entries', 'status'));
        $this->assertIsArray(DB::select('SELECT * FROM report_sales_invoices LIMIT 0'));
        $this->assertIsArray(DB::select('SELECT * FROM report_purchase_invoices LIMIT 0'));
    }

    #[Test]
    public function up_counts_only_posted_payments_and_down_restores_the_old_definition(): void {
        $invoice = $this->invoiceWithPayments();
        $paid    = fn (): float => (float) DB::table('report_sales_invoices')->where('id', $invoice->id)->value('paid_total');

        $this->assertSame(300.0, $paid());

        $this->migration()->down();
        $this->assertSame(1050.0, $paid(), 'Definisi lama menjumlahkan semua Payment Entry.');
        $this->assertIsArray(DB::select('SELECT * FROM report_purchase_invoices LIMIT 0'));

        $this->migration()->up();
        $this->assertSame(300.0, $paid());
        $this->assertStringStartsWith('2026-10-05', (string) DB::table('report_sales_invoices')->where('id', $invoice->id)->value('last_payment_date'));
    }

    #[Test]
    public function the_ledger_line_view_and_payment_status_survive_the_round_trip(): void {
        $invoice = $this->invoiceWithPayments();
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['credited_amount' => 100]);

        $migration = $this->migration();
        $migration->down();
        $migration->up();

        $this->assertIsArray(DB::select('SELECT * FROM report_ledger_line_view LIMIT 0'));
        $this->assertSame('sebagian', DB::table('report_sales_invoices')->where('id', $invoice->id)->value('payment_status'));
    }
}
