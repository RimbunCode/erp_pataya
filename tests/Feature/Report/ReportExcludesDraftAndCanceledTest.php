<?php

namespace Tests\Feature\Report;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InsertsReportData;
use Tests\TestCase;

/** Laporan tidak menghitung dokumen draf, menunggu persetujuan, ditolak, dan batal; dokumen lama tanpa status tetap dihitung (QA T-SERVICE-13). */
class ReportExcludesDraftAndCanceledTest extends TestCase {
    use InsertsReportData;
    use RefreshDatabase;

    private const string MIGRATION = '2026_12_24_100001_exclude_draft_and_canceled_from_report_views.php';

    /** @return array<string, array{0: string, 1: string}> */
    public static function views(): array {
        return [
            'penjualan'        => ['report_sales', 'sales_orders'],
            'pembelian'        => ['report_purchases', 'purchase_orders'],
            'faktur penjualan' => ['report_sales_invoices', 'sales_invoices'],
            'faktur pembelian' => ['report_purchase_invoices', 'purchase_invoices'],
        ];
    }

    #[Test]
    #[DataProvider('views')]
    public function dokumen_yang_belum_berlaku_tidak_masuk_laporan(string $view, string $table): void {
        foreach (['DRAF' => ['draft'], 'BATAL' => ['canceled'], 'TOLAK' => ['rejected'], 'TUNGGU' => ['need_approval'], 'AKTIF' => ['to_deliver', 'to_bill'], 'LAMA' => null] as $code => $status) {
            $this->document($table, $code, $status);
        }

        $codes = fn (): array => DB::table($view)->orderBy('code')->pluck('code')->all();
        $this->assertSame(['AKTIF', 'LAMA'], $codes());

        $migration = require database_path('migrations/' . self::MIGRATION);
        $migration->down();
        $this->assertSame(['AKTIF', 'BATAL', 'DRAF', 'LAMA', 'TOLAK', 'TUNGGU'], $codes());
        $migration->up();
        $this->assertSame(['AKTIF', 'LAMA'], $codes());
    }

    #[Test]
    public function faktur_batal_tidak_mengisi_kolom_faktur_laporan_penjualan(): void {
        $orderId = $this->document('sales_orders', 'SO', ['to_bill']);
        $this->document('sales_invoices', 'SI-BATAL', ['canceled'], ['sales_order_id' => $orderId]);

        $row = DB::table('report_sales')->where('id', $orderId)->first();
        $this->assertNull($row->invoice_code);
        $this->assertSame('belum_ada', $row->invoice_status);
    }

    /**
     * @param  list<string>|null  $status
     * @param  array<string, mixed>  $extra
     */
    private function document(string $table, string $code, ?array $status, array $extra = []): string {
        $id = (string) Str::ulid();
        $this->reportInsertRow($table, ['id' => $id, 'code' => $code, 'date' => '2026-12-01 09:00:00', 'status' => $status === null ? null : json_encode($status), ...$extra]);

        return $id;
    }
}
