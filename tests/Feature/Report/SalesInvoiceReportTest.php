<?php

namespace Tests\Feature\Report;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\Currency;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\Account;
use App\Models\Finances\SalesInvoice;
use App\Models\Report\SalesInvoiceReportRow;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Report\SalesInvoice\SalesInvoiceFilter;
use Database\Factories\Finances\SalesInvoiceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

class SalesInvoiceReportTest extends TestCase {
    use InsertsReportData;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        // SalesOrder ikut karena view report_sales_invoices membaca sales_orders.code (kolom runtime).
        foreach ([User::class, FormatingSeries::class, Account::class, SalesOrder::class, SalesInvoice::class] as $model) {
            $model::initPermissions();
        }

        $this->withoutVite();

        // Pengguna cabang utama: laporan invoice dibatasi menurut cabang milik pengguna (P3), pengguna tanpa cabang tidak melihat apa pun.
        $this->user = User::factory()->create();
        $this->user->branches()->attach(Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true])->id);
        $this->withCookie('lang', 'id');
    }

    /**
     * Invoice dengan total, pelunasan, dan kolom DPP/PPN. Outstanding dihitung DB (amount - paid).
     */
    private function reportSalesInvoice(float $amount, float $paid, float $dpp = 0, float $ppn = 0, string $date = '2026-10-10 10:00:00'): SalesInvoice {
        // Kolom DPP dan PPN NOT NULL di skema tes, jadi invoice tanpa data pajak diisi 0.
        return SalesInvoiceFactory::new()->create([
            'status'                 => [FormStatus::UNPAID],
            'date'                   => $date,
            'amount'                 => $amount,
            'paid_amount'            => $paid,
            'tax_invoice_dpp_amount' => $dpp,
            'tax_invoice_ppn_amount' => $ppn,
            // PPN/DPP kolom Faktur Pajak hanya berlaku bila nomornya sudah dicatat (keputusan 6, 26 Desember 2026).
            'tax_invoice_serial_number' => $dpp || $ppn ? (string) Str::ulid() : null,
        ]);
    }

    /**
     * Payment Entry yang menunjuk invoice penjualan (paymentable seperti PaymentEntryService).
     */
    /**
     * @param  list<string>  $status  status Payment Entry; hanya `paid` yang sudah diposting
     */
    private function reportReceipt(SalesInvoice $invoice, float $amount, string $date, array $status = ['paid']): void {
        $account = Account::create(['account_name' => 'Kas', 'account_number' => '1100', 'root_type' => 'asset', 'report_type' => 'balance_sheet']);

        $this->reportInsertRow('payment_entries', [
            'id'                   => (string) Str::ulid(),
            'code'                 => 'PE-' . Str::upper(Str::random(8)),
            'date'                 => $date,
            'payment_type'         => 'receive',
            'party_type'           => 'customer',
            'paymentable_type'     => SalesInvoice::class,
            'paymentable_id'       => $invoice->id,
            'status'               => json_encode($status),
            'paid_amount'          => $amount,
            'base_paid_amount'     => $amount,
            'exchange_rate'        => 1,
            'account_paid_to_id'   => $account->id,
            'account_paid_from_id' => $account->id,
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);
    }

    #[Test]
    public function nilai_valas_memakai_kurs_dan_nota_kredit_mengurangi_total(): void {
        Currency::query()->withoutGlobalScopes()->updateOrCreate(['code' => 'USD'], ['name' => 'USD', 'symbol' => '$', 'minor_unit' => 2]);
        $usd = $this->reportSalesInvoice(20, 0);
        DB::table('sales_invoices')->where('id', $usd->id)->update(['exchange_rate' => 16000, 'currency_code' => 'USD']);
        $original = $this->reportSalesInvoice(500000, 0);
        $credit   = $this->reportSalesInvoice(100000, 0);
        DB::table('sales_invoices')->where('id', $credit->id)->update(['return_against_id' => $original->id]);

        $totals = DB::table('report_sales_invoices')->pluck('total_amount', 'id')->map(fn ($value) => (float) $value);

        $this->assertSame(320000.0, $totals[$usd->id]);
        $this->assertSame(-100000.0, $totals[$credit->id]);
        $this->assertSame(720000.0, (float) DB::table('report_sales_invoices')->sum('total_amount'));
    }

    #[Test]
    public function kpi_cocok_dengan_hitungan_manual_seluruh_invoice(): void {
        $this->reportSalesInvoice(1000, 400, 900, 100);
        $this->reportSalesInvoice(500, 0);
        $this->reportSalesInvoice(200, 200);

        $response = $this->actingAs($this->user)->withModelAccess(SalesInvoice::class)->get(route('reports.salesInvoice'));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Report/SalesInvoice')
            ->where('kpi.0.value', 3)
            ->where('kpi.2.value', 1700)
            ->where('kpi.3.value', 100)
            ->where('kpi.4.value', 1100)
            ->where('consistency', null));
    }

    #[Test]
    public function sisa_piutang_cocok_dengan_outstanding_amount_tabel_invoice(): void {
        $this->reportSalesInvoice(1000, 400);
        $this->reportSalesInvoice(500, 100);

        // Hitungan manual atas tabel: (1000 - 400) + (500 - 100) = 1000.
        $manualOutstanding = (float) DB::table('sales_invoices')->sum('outstanding_amount');

        $response = $this->actingAs($this->user)->withModelAccess(SalesInvoice::class)->get(route('reports.salesInvoice'));

        $response->assertOk();
        $props = $response->viewData('page')['props'];
        $this->assertEqualsWithDelta($manualOutstanding, $props['kpi'][4]['value'], 0.001);
        $this->assertEqualsWithDelta(1000.0, $props['kpi'][4]['value'], 0.001);
    }

    #[Test]
    public function total_pelunasan_menjumlahkan_payment_entry_terkait(): void {
        $invoice = $this->reportSalesInvoice(1000, 0);
        $this->reportReceipt($invoice, 300, '2026-10-05 09:00:00');
        $this->reportReceipt($invoice, 200, '2026-10-12 09:00:00');

        $row = SalesInvoiceReportRow::query()->whereKey($invoice->id)->firstOrFail();

        $this->assertSame(500.0, (float) $row->paid_total);
        $this->assertStringStartsWith('2026-10-12', (string) $row->last_payment_date);
    }

    #[Test]
    public function total_pelunasan_hanya_menghitung_payment_entry_yang_sudah_diposting(): void {
        $invoice = $this->reportSalesInvoice(1000, 0);
        $this->reportReceipt($invoice, 300, '2026-10-05 09:00:00');
        $this->reportReceipt($invoice, 111, '2026-10-20 09:00:00', ['draft']);
        $this->reportReceipt($invoice, 222, '2026-10-21 09:00:00', ['need_approval']);
        $this->reportReceipt($invoice, 333, '2026-10-22 09:00:00', ['rejected']);
        $this->reportReceipt($invoice, 444, '2026-10-23 09:00:00', ['canceled']);
        $this->reportReceipt($invoice, 555, '2026-10-24 09:00:00', ['partially_paid']);

        $row = SalesInvoiceReportRow::query()->whereKey($invoice->id)->firstOrFail();

        $this->assertSame(300.0, (float) $row->paid_total);
        $this->assertStringStartsWith('2026-10-05', (string) $row->last_payment_date);
    }

    #[Test]
    public function faktur_tanpa_payment_entry_terposting_berjumlah_nol_dan_tanpa_tanggal_pelunasan(): void {
        $invoice = $this->reportSalesInvoice(1000, 0);
        $this->reportReceipt($invoice, 400, '2026-10-20 09:00:00', ['draft']);

        $row = SalesInvoiceReportRow::query()->whereKey($invoice->id)->firstOrFail();

        $this->assertSame(0.0, (float) $row->paid_total);
        $this->assertNull($row->last_payment_date);
    }

    #[Test]
    public function filter_status_pembayaran_menyaring_tabel_dan_kpi(): void {
        $this->reportSalesInvoice(1000, 400);
        $this->reportSalesInvoice(500, 0);
        $this->reportSalesInvoice(200, 200);

        $response = $this->actingAs($this->user)->withModelAccess(SalesInvoice::class)
            ->get(route('reports.salesInvoice', ['payment_status' => 'lunas']));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('kpi.0.value', 1)
            ->where('kpi.2.value', 200)
            ->where('consistency', null));
    }

    #[Test]
    public function pengguna_berbatas_hanya_melihat_invoice_cabang_miliknya_di_tabel_kpi_dan_ekspor(): void {
        $own    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $other  = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $mine   = $this->reportSalesInvoice(1000, 0)->id;
        $theirs = $this->reportSalesInvoice(500, 0)->id;
        DB::table('sales_invoices')->where('id', $mine)->update(['branch_id' => $own->id]);
        DB::table('sales_invoices')->where('id', $theirs)->update(['branch_id' => $other->id]);
        $limited = User::factory()->create();
        $limited->branches()->attach($own->id);
        $limited->forceFill(['default_branch_id' => $own->id])->save();
        BranchScopeCache::forget();

        $response = $this->actingAs($limited)->withSession(['currentBranch' => $own->id])->withModelAccess(SalesInvoice::class)->get(route('reports.salesInvoice'));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Report/SalesInvoice')
            ->where('kpi.0.value', 1)
            ->where('kpi.2.value', 1000)
            ->where('consistency', null));

        // Ekspor memakai filter yang sama dengan tabel dan KPI.
        $exported = SalesInvoiceFilter::fromValues([])->applyTo(SalesInvoiceReportRow::query())->pluck('id')->all();
        $this->assertSame([$mine], $exported);

        // Rute ekspor sungguhan (CSV): hanya baris faktur cabang pengguna.
        $csv = $this->actingAs($limited)->withSession(['currentBranch' => $own->id])->withModelAccess(SalesInvoice::class)
            ->get(route('reports.export', ['report' => 'sales_invoice', 'format' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString(SalesInvoice::withoutGlobalScopes()->findOrFail($mine)->code, $csv->getContent());
        $this->assertStringNotContainsString(SalesInvoice::withoutGlobalScopes()->findOrFail($theirs)->code, $csv->getContent());
    }

    #[Test]
    public function populasi_kosong_menampilkan_kpi_nol_tanpa_error(): void {
        $response = $this->actingAs($this->user)->withModelAccess(SalesInvoice::class)->get(route('reports.salesInvoice'));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('kpi.0.value', 0)
            ->where('kpi.4.value', 0));
    }

    #[Test]
    public function pengguna_tanpa_izin_finances_ditolak(): void {
        $this->reportSalesInvoice(1, 0);

        $this->actingAs($this->user)->get(route('reports.salesInvoice'))->assertForbidden();
    }
}
