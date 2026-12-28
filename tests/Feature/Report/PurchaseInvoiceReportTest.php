<?php

namespace Tests\Feature\Report;

use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\Account;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Report\PurchaseInvoiceReportRow;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Report\PurchaseInvoice\PurchaseInvoiceFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

class PurchaseInvoiceReportTest extends TestCase {
    use InsertsReportData;
    use RefreshDatabase;

    private User $user;
    private Account $account;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        // Kolom runtime dibentuk initPermissions(); view membaca purchase_orders.code juga.
        foreach ([User::class, FormatingSeries::class, Account::class, PurchaseOrder::class, PurchaseInvoice::class] as $model) {
            $model::initPermissions();
        }

        $this->withoutVite();

        // Pengguna cabang utama: laporan invoice dibatasi menurut cabang milik pengguna (P3), pengguna tanpa cabang tidak melihat apa pun.
        $this->user = User::factory()->create();
        $this->user->branches()->attach(Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true])->id);
        $this->account = Account::create(['account_name' => 'Hutang', 'account_number' => '2100', 'root_type' => 'liability', 'report_type' => 'balance_sheet']);
        $this->withCookie('lang', 'id');
    }

    /**
     * Invoice pembelian lewat DB. Outstanding dihitung DB (amount - paid).
     */
    private function reportPurchaseInvoice(float $amount, float $paid, float $dpp = 0, float $ppn = 0, string $date = '2026-10-10 10:00:00'): string {
        $id = (string) Str::ulid();

        $this->reportInsertRow('purchase_invoices', [
            'id'                      => $id,
            'code'                    => 'PI-' . Str::upper(Str::random(8)),
            'supplier_invoice'        => 'INV-' . Str::upper(Str::random(6)),
            'date'                    => $date,
            'supplier_name'           => 'Supplier Uji',
            'credit_account_id'       => $this->account->id,
            'expanse_head_account_id' => $this->account->id,
            'amount'                  => $amount,
            'paid_amount'             => $paid,
            'discount_amount'         => 0,
            'tax_invoice_dpp_amount'  => $dpp,
            'tax_invoice_ppn_amount'  => $ppn,
            // PPN/DPP kolom Faktur Pajak hanya berlaku bila nomornya sudah dicatat (keputusan 6, 26 Desember 2026).
            'tax_invoice_serial_number' => $dpp || $ppn ? $id : null,
            'exchange_rate'             => 1,
            'status'                    => '["unpaid"]',
            'submitted_format'          => 'PI',
            'created_by_id'             => $this->user->id,
            'created_at'                => now(),
            'updated_at'                => now(),
        ]);

        return $id;
    }

    /**
     * Payment Entry sisi bayar yang menunjuk invoice pembelian.
     */
    /**
     * @param  list<string>  $status  status Payment Entry; hanya `paid` yang sudah diposting
     */
    private function reportPayment(string $invoiceId, float $amount, string $date, array $status = ['paid']): void {
        $this->reportInsertRow('payment_entries', [
            'id'                   => (string) Str::ulid(),
            'code'                 => 'PE-' . Str::upper(Str::random(8)),
            'date'                 => $date,
            'payment_type'         => 'pay',
            'party_type'           => 'supplier',
            'paymentable_type'     => PurchaseInvoice::class,
            'paymentable_id'       => $invoiceId,
            'status'               => json_encode($status),
            'paid_amount'          => $amount,
            'base_paid_amount'     => $amount,
            'exchange_rate'        => 1,
            'account_paid_to_id'   => $this->account->id,
            'account_paid_from_id' => $this->account->id,
            'created_at'           => now(),
            'updated_at'           => now(),
        ]);
    }

    #[Test]
    public function kpi_cocok_dengan_hitungan_manual_seluruh_invoice(): void {
        $this->reportPurchaseInvoice(1000, 400, 900, 100);
        $this->reportPurchaseInvoice(500, 0);
        $this->reportPurchaseInvoice(200, 200);

        $response = $this->actingAs($this->user)->withModelAccess(PurchaseInvoice::class)->get(route('reports.purchaseInvoice'));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Report/PurchaseInvoice')
            ->where('kpi.0.value', 3)
            ->where('kpi.2.value', 900)
            ->where('kpi.3.value', 100)
            ->where('kpi.4.value', 1100)
            ->where('consistency', null));
    }

    #[Test]
    public function sisa_hutang_cocok_dengan_outstanding_amount_tabel_invoice(): void {
        $this->reportPurchaseInvoice(1000, 400);
        $this->reportPurchaseInvoice(500, 100);

        // Hitungan manual atas tabel: (1000 - 400) + (500 - 100) = 1000.
        $manualOutstanding = (float) DB::table('purchase_invoices')->sum('outstanding_amount');

        $response = $this->actingAs($this->user)->withModelAccess(PurchaseInvoice::class)->get(route('reports.purchaseInvoice'));

        $response->assertOk();
        $props = $response->viewData('page')['props'];
        $this->assertEqualsWithDelta($manualOutstanding, $props['kpi'][4]['value'], 0.001);
        $this->assertEqualsWithDelta(1000.0, $props['kpi'][4]['value'], 0.001);
    }

    #[Test]
    public function total_pelunasan_menjumlahkan_payment_entry_terkait(): void {
        $invoiceId = $this->reportPurchaseInvoice(1000, 0);
        $this->reportPayment($invoiceId, 300, '2026-10-05 09:00:00');
        $this->reportPayment($invoiceId, 200, '2026-10-12 09:00:00');

        $row = PurchaseInvoiceReportRow::query()->whereKey($invoiceId)->firstOrFail();

        $this->assertSame(500.0, (float) $row->paid_total);
        $this->assertStringStartsWith('2026-10-12', (string) $row->last_payment_date);
    }

    #[Test]
    public function total_pelunasan_hanya_menghitung_payment_entry_yang_sudah_diposting(): void {
        $invoice = $this->reportPurchaseInvoice(1000, 0);
        $this->reportPayment($invoice, 300, '2026-10-05 09:00:00');
        $this->reportPayment($invoice, 111, '2026-10-20 09:00:00', ['draft']);
        $this->reportPayment($invoice, 222, '2026-10-21 09:00:00', ['need_approval']);
        $this->reportPayment($invoice, 333, '2026-10-22 09:00:00', ['rejected']);
        $this->reportPayment($invoice, 444, '2026-10-23 09:00:00', ['canceled']);
        $this->reportPayment($invoice, 555, '2026-10-24 09:00:00', ['partially_paid']);

        $row = PurchaseInvoiceReportRow::query()->whereKey($invoice)->firstOrFail();

        $this->assertSame(300.0, (float) $row->paid_total);
        $this->assertStringStartsWith('2026-10-05', (string) $row->last_payment_date);
    }

    #[Test]
    public function faktur_tanpa_payment_entry_terposting_berjumlah_nol_dan_tanpa_tanggal_pelunasan(): void {
        $invoice = $this->reportPurchaseInvoice(1000, 0);
        $this->reportPayment($invoice, 400, '2026-10-20 09:00:00', ['draft']);

        $row = PurchaseInvoiceReportRow::query()->whereKey($invoice)->firstOrFail();

        $this->assertSame(0.0, (float) $row->paid_total);
        $this->assertNull($row->last_payment_date);
    }

    #[Test]
    public function filter_status_pembayaran_menyaring_tabel_dan_kpi(): void {
        $this->reportPurchaseInvoice(1000, 400);
        $this->reportPurchaseInvoice(500, 0);
        $this->reportPurchaseInvoice(200, 200);

        $response = $this->actingAs($this->user)->withModelAccess(PurchaseInvoice::class)
            ->get(route('reports.purchaseInvoice', ['payment_status' => 'belum']));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('kpi.0.value', 1)
            ->where('kpi.4.value', 500)
            ->where('consistency', null));
    }

    #[Test]
    public function pengguna_berbatas_hanya_melihat_invoice_cabang_miliknya_di_tabel_kpi_dan_ekspor(): void {
        $own    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $other  = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $mine   = $this->reportPurchaseInvoice(1000, 0);
        $theirs = $this->reportPurchaseInvoice(500, 0);
        DB::table('purchase_invoices')->where('id', $mine)->update(['branch_id' => $own->id]);
        DB::table('purchase_invoices')->where('id', $theirs)->update(['branch_id' => $other->id]);
        $limited = User::factory()->create();
        $limited->branches()->attach($own->id);
        $limited->forceFill(['default_branch_id' => $own->id])->save();
        BranchScopeCache::forget();

        $response = $this->actingAs($limited)->withSession(['currentBranch' => $own->id])->withModelAccess(PurchaseInvoice::class)->get(route('reports.purchaseInvoice'));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Report/PurchaseInvoice')
            ->where('kpi.0.value', 1)
            ->where('kpi.4.value', 1000)
            ->where('consistency', null));

        // Ekspor memakai filter yang sama dengan tabel dan KPI.
        $exported = PurchaseInvoiceFilter::fromValues([])->applyTo(PurchaseInvoiceReportRow::query())->pluck('id')->all();
        $this->assertSame([$mine], $exported);

        // Rute ekspor sungguhan (CSV): hanya baris faktur cabang pengguna.
        $csv = $this->actingAs($limited)->withSession(['currentBranch' => $own->id])->withModelAccess(PurchaseInvoice::class)
            ->get(route('reports.export', ['report' => 'purchase_invoice', 'format' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString(DB::table('purchase_invoices')->where('id', $mine)->value('supplier_invoice'), $csv->getContent());
        $this->assertStringNotContainsString(DB::table('purchase_invoices')->where('id', $theirs)->value('supplier_invoice'), $csv->getContent());
    }

    #[Test]
    public function populasi_kosong_menampilkan_kpi_nol_tanpa_error(): void {
        $response = $this->actingAs($this->user)->withModelAccess(PurchaseInvoice::class)->get(route('reports.purchaseInvoice'));

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('kpi.0.value', 0)
            ->where('kpi.4.value', 0));
    }

    #[Test]
    public function pengguna_tanpa_izin_finances_ditolak(): void {
        $this->reportPurchaseInvoice(1, 0);

        $this->actingAs($this->user)->get(route('reports.purchaseInvoice'))->assertForbidden();
    }

    #[Test]
    public function csv_memuat_status_pembayaran_dan_tanda_belum_dicatat(): void {
        $this->reportPurchaseInvoice(1000, 0);
        $recorded = $this->reportPurchaseInvoice(500, 500, 450, 50);
        $lines    = fn (): string => $this->actingAs($this->user)->withModelAccess(PurchaseInvoice::class)
            ->get(route('reports.export', ['report' => 'purchase_invoice', 'format' => 'csv']))->assertOk()->getContent();

        $csv = $lines();
        $this->assertStringContainsString(__('report.columns.payment'), $csv);
        $this->assertStringContainsString(__('report.purchase_invoice.payment.lunas'), $csv);
        $this->assertStringNotContainsString(__('report.tax_unrecorded'), $csv);

        DB::table('purchase_invoices')->where('id', $recorded)->update([
            'tax_invoice_serial_number' => null,
            'tax_breakdown'             => json_encode(['components' => [['category' => 'ppn_standard', 'dpp_amount' => '450', 'tax_amount' => '50']]]),
        ]);
        $this->assertStringContainsString(__('report.tax_unrecorded'), $lines());
    }
}
