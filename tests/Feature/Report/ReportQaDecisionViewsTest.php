<?php

namespace Tests\Feature\Report;

use App\Models\Asset\Asset;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\SalesOrder;
use Database\Factories\Asset\AssetServiceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

/** Keputusan pemilik produk 26 Desember 2026 butir 5, 6, dan 39 pada view laporan. */
class ReportQaDecisionViewsTest extends TestCase {
    use InsertsReportData;
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        if (! Schema::hasColumn('units', 'is_example')) {
            Schema::table('units', fn ($t) => $t->boolean('is_example')->default(false));
        }
        // Kolom pembuat dan status ditambahkan initPermissions(), bukan migrasi.
        SalesOrder::initPermissions();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invoices(): array {
        return [
            'penjualan' => ['report_sales_invoices', 'sales_invoice'],
            'pembelian' => ['report_purchase_invoices', 'purchase_invoice'],
        ];
    }

    #[Test]
    #[DataProvider('invoices')]
    public function ppn_dan_dpp_memakai_nilai_faktur_sampai_faktur_pajak_dicatat(string $view, string $table): void {
        $component = fn (string $category, int $dpp, int $tax): array => ['category' => $category, 'dpp_amount' => (string) $dpp, 'tax_amount' => (string) $tax];
        $cases     = [
            'BELUM'  => [['components' => [$component('ppn_standard', 100, 11), $component('pph', 100, 2)]], null, 100.0, 11.0, 1],
            'UNCLAS' => [['components' => [$component('unclassified', 100, 11)]], null, 200.0, 13.0, 1],
            'LAMA'   => [null, null, 200.0, 13.0, 1],
            'PPH'    => [['components' => [$component('pph', 100, 2)]], null, 0.0, 0.0, 0],
            'CATAT'  => [['components' => [$component('ppn_standard', 100, 11)]], '0100002600000001', 90.0, 9.0, 0],
        ];
        foreach ($cases as $code => [$breakdown, $serial]) {
            $id = (string) Str::ulid();
            $this->reportInsertRow("{$table}s", [
                'id'                        => $id, 'code' => $code, 'date' => '2026-12-01 09:00:00', 'status' => null,
                'tax_breakdown'             => $breakdown === null ? null : json_encode($breakdown),
                'tax_invoice_serial_number' => $serial, 'tax_invoice_dpp_amount' => $serial ? 90 : 0, 'tax_invoice_ppn_amount' => $serial ? 9 : 0,
            ]);
            $variant = $this->reportItemVariant();
            $this->reportInsertRow("{$table}_items", [
                'id'        => (string) Str::ulid(), "{$table}_id" => $id, 'item_id' => $variant, 'item_unit_id' => $this->reportItemUnit($variant),
                'item_name' => 'Item', 'quantity' => 1, 'price' => 200, 'dpp_amount' => 200, 'tax_amount' => 13,
            ]);
        }

        $rows = DB::table($view)->get()->keyBy('code');
        foreach ($cases as $code => [, , $dpp, $ppn, $unrecorded]) {
            $this->assertSame([$dpp, $ppn, $unrecorded], [(float) $rows[$code]->dpp_value, (float) $rows[$code]->tax_value, (int) $rows[$code]->tax_unrecorded], $code);
        }
    }

    #[Test]
    public function faktur_pembelian_tanpa_nomor_pemasok_memakai_kodenya(): void {
        foreach (['PI-KOSONG' => null, 'PI-SPASI' => '  ', 'PI-ADA' => 'INV-9'] as $code => $supplierInvoice) {
            $this->reportInsertRow('purchase_invoices', ['id' => (string) Str::ulid(), 'code' => $code, 'supplier_invoice' => $supplierInvoice, 'date' => '2026-12-01 09:00:00', 'status' => null]);
        }

        $this->assertSame(
            ['PI-ADA' => 'INV-9', 'PI-KOSONG' => 'PI-KOSONG', 'PI-SPASI' => 'PI-SPASI'],
            DB::table('report_purchase_invoices')->orderBy('code')->pluck('supplier_invoice', 'code')->all(),
        );
    }

    #[Test]
    public function servis_belum_berlaku_tidak_masuk_pemakaian_sparepart(): void {
        foreach (['DRAF' => ['draft'], 'BATAL' => ['canceled'], 'JALAN' => ['in_progress'], 'LAMA' => null] as $code => $status) {
            $variant = $this->reportItemVariant();
            $this->reportInsertRow('asset_service_consumed_items', [
                'id'       => (string) Str::ulid(), 'asset_service_id' => $this->service($code, $status), 'item_id' => $variant, 'item_unit_id' => $this->reportItemUnit($variant),
                'quantity' => 1, 'valuation_rate' => 1, 'total_value' => 1,
            ]);
        }

        $migration = require database_path('migrations/2026_12_27_100022_exclude_inactive_services_from_sparepart_report_view.php');
        $this->assertSame(['JALAN', 'LAMA'], $this->codes('report_sparepart_usages'));
        $migration->down();
        $this->assertSame(['BATAL', 'DRAF', 'JALAN', 'LAMA'], $this->codes('report_sparepart_usages'));
        $migration->up();
        $this->assertSame(['JALAN', 'LAMA'], $this->codes('report_sparepart_usages'));
    }

    #[Test]
    public function work_order_draf_tidak_masuk_monitoring(): void {
        foreach (['DRAF' => ['draft'], 'JALAN' => ['in_progress'], 'LAMA' => null] as $code => $status) {
            $this->service($code, $status);
        }

        // Batal tanpa tanggal selesai tidak boleh terhitung Berjalan; yang sudah punya tanggal selesai tetap tampil.
        $this->service('BATAL', ['canceled']);
        DB::table('asset_services')->where('id', $this->service('BATAL-SELESAI', ['canceled']))->update(['completion_date' => '2026-12-02']);

        $migration = require database_path('migrations/2026_12_27_100021_exclude_draft_work_orders_from_report_view.php');
        $this->assertSame(['BATAL-SELESAI', 'JALAN', 'LAMA'], $this->codes('report_work_orders'));
        $migration->down();
        $this->assertSame(['BATAL', 'BATAL-SELESAI', 'DRAF', 'JALAN', 'LAMA'], $this->codes('report_work_orders'));
        $migration->up();
        $this->assertSame(['BATAL-SELESAI', 'JALAN', 'LAMA'], $this->codes('report_work_orders'));
    }

    /** @param  list<string>|null  $status */
    private function service(string $code, ?array $status): string {
        $id = AssetServiceFactory::new()->create(['code' => $code])->id;
        DB::table('asset_services')->where('id', $id)->update(['status' => $status === null ? null : json_encode($status)]);

        return $id;
    }

    /** @return list<string> */
    private function codes(string $view): array {
        return DB::table($view)->orderBy('code')->pluck('code')->all();
    }

    #[Test]
    public function status_kirim_laporan_penjualan_dinilai_per_baris_tanpa_jasa(): void {
        $service = ItemVariant::factory()->create(['is_stock_item' => false])->id;
        $done    = $this->reportSalesOrder([], [['quantity' => 5, 'delivered_quantity' => 5], ['item_id' => $service, 'quantity' => 1]]);
        $short   = $this->reportSalesOrder([], [['quantity' => 10, 'delivered_quantity' => 12], ['quantity' => 10, 'delivered_quantity' => 8]]);
        $none    = $this->reportSalesOrder([], [['item_id' => $service, 'quantity' => 1]]);

        $status = DB::table('report_sales')->pluck('delivery_status', 'id');

        $this->assertSame(['terkirim', 'sebagian', 'tanpa'], [$status[$done], $status[$short], $status[$none]]);
    }

    #[Test]
    public function kuantitas_laporan_memakai_satuan_bawaan_barang_dan_memisahkan_aset(): void {
        $variant = $this->reportItemVariant();
        $box     = $this->reportItemUnit($variant);
        DB::table('item_units')->where('id', $box)->update(['conversion_factor' => 12]);
        DB::table('item_variants')->where('id', $variant)->update(['default_unit_id' => DB::table('item_units')->where('id', $box)->value('unit_id')]);
        $boxed = $this->reportSalesOrder([], [['item_id' => $variant, 'quantity' => 2, 'conversion_factor' => 12]]);
        $mixed = $this->reportSalesOrder([], [['item_id' => $variant, 'quantity' => 1, 'conversion_factor' => 12], ['quantity' => 1]]);
        DB::table('sales_order_items')->where('sales_order_id', $mixed)->where('item_id', '!=', $variant)
            ->update(['item_id' => null, 'asset_id' => Asset::factory()->create()->id]);

        $rows = DB::table('report_sales')->get()->keyBy('id');

        $this->assertEqualsWithDelta(2.0, (float) $rows[$boxed]->total_quantity, 0.0001);
        $this->assertNull($rows[$mixed]->total_quantity);
        $this->assertSame(1, (int) $rows[$mixed]->mixed_units);
        $this->assertNull($rows[$mixed]->quantity_unit);
        $this->assertSame(DB::table('item_units')->where('id', $box)->value('unit_id'), $rows[$boxed]->quantity_unit);

        // Pesanan yang seluruhnya aset dan yang seluruhnya tanpa satuan tidak dianggap bersatuan sama.
        $assets = $this->reportSalesOrder([], [['quantity' => 2]]);
        DB::table('sales_order_items')->where('sales_order_id', $assets)->update(['item_id' => null, 'asset_id' => Asset::factory()->create()->id]);
        $unitless = $this->reportSalesOrder([], [['quantity' => 3]]);
        DB::table('sales_order_items')->where('sales_order_id', $unitless)->update(['item_id' => null]);
        $units = DB::table('report_sales')->pluck('quantity_unit', 'id');
        $this->assertSame(['asset', 'none'], [$units[$assets], $units[$unitless]]);
    }
}
