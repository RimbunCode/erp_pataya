<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Penjualan dan Pembelian selaras dengan dokumennya (spec modul-laporan, 2 Januari 2027, perbaikan temuan
 * review): kuantitas dalam satuan bawaan barang (dibagi faktor satuan itu), baris aset tidak digabung dengan satuan
 * barang, dan status kirim dinilai per baris yang bisa dikirim, sama dengan `SalesOrderService::deliveryStatus()`.
 *
 * SUMBER DEFINISI TERBARU view `report_sales` dan `report_purchases` ada di sini.
 */
return new class extends Migration
{
    private const string PREVIOUS  = '2026_12_31_200003_report_views_base_currency_returns_and_units.php';
    private const string IN_EFFECT = '2026_12_24_100001_exclude_draft_and_canceled_from_report_views.php';

    /** View => tabel dokumen yang membawa cabangnya. */
    private const array VIEWS = ['report_sales' => 'sales_orders', 'report_purchases' => 'purchase_orders'];

    public function up(): void {
        $this->replaceView('report_sales', $this->salesView());
        $this->replaceView('report_purchases', $this->purchaseView());
    }

    public function down(): void {
        // `migrate --pretend`: perekaman di bawah tidak bisa bersarang (sesudahnya pernyataan benar-benar dijalankan).
        if (DB::connection()->pretending()) {
            return;
        }

        $statements = array_column(DB::pretend(fn () => (require __DIR__ . '/' . self::PREVIOUS)->up()), 'query');
        foreach (self::VIEWS as $view => $table) {
            $create = collect($statements)->first(fn (string $sql): bool => preg_match("/^\s*CREATE VIEW\s+{$view}\s/i", $sql) === 1);
            $select = preg_replace('/^\s*CREATE VIEW\s+\S+\s+AS\s+/i', '', $create);
            // Cabang baris = cabang dokumennya (migrasi 2026_12_31_200006).
            $this->replaceView($view, "CREATE VIEW {$view} AS SELECT b.*, d.branch_id AS branch_id FROM ({$select}) b INNER JOIN {$table} d ON d.id = b.id");
        }
    }

    private function replaceView(string $view, string $definition): void {
        DB::statement("DROP VIEW IF EXISTS {$view}");
        DB::statement($definition);
    }

    private function countable(string $alias): string {
        $migration = require __DIR__ . '/' . self::IN_EFFECT;

        return (new ReflectionMethod($migration, 'countable'))->invoke($migration, $alias);
    }

    /**
     * Kuantitas dalam satuan bawaan barang; kosong bila barisnya bersatuan berbeda. Baris aset (`$asset`) dihitung sebagai
     * satuan tersendiri. `quantity_unit`: id satuan, `asset`, atau `none`, supaya KPI dan ekspor membedakannya antar pesanan.
     */
    private function quantityColumns(string $line, ?string $asset = null): string {
        $unit = 'COALESCE(v.default_unit_id, i.default_unit_id)';
        // Barang tanpa satuan bawaan (data lama) juga satuan tersendiri: COUNT(DISTINCT) mengabaikan NULL.
        $kind = "COALESCE({$unit}, 'none')";
        $kind = $asset === null ? $kind : "CASE WHEN {$asset} IS NOT NULL THEN 'asset' ELSE {$kind} END";

        return <<<SQL
            CASE WHEN COUNT(DISTINCT {$kind}) > 1 THEN NULL
                ELSE COALESCE(SUM({$line}.quantity * COALESCE(NULLIF({$line}.conversion_factor, 0), 1) / COALESCE(NULLIF(du.conversion_factor, 0), 1)), 0) END AS total_quantity,
            CASE WHEN COUNT(DISTINCT {$kind}) = 1 THEN MIN({$kind}) END AS quantity_unit,
            CASE WHEN COUNT(DISTINCT {$kind}) > 1 THEN 1 ELSE 0 END AS mixed_units
            SQL;
    }

    private function itemJoins(string $line): string {
        return "LEFT JOIN item_variants v ON v.id = {$line}.item_id LEFT JOIN items i ON i.id = v.item_id "
            . 'LEFT JOIN item_units du ON du.id = (SELECT MIN(u.id) FROM item_units u WHERE u.item_id = i.id '
            . 'AND u.unit_id = COALESCE(v.default_unit_id, i.default_unit_id) AND u.deleted_at IS NULL)';
    }

    private function money(string $expression, string $document): string {
        return "ROUND(COALESCE({$expression}, 0) * COALESCE(NULLIF({$document}.exchange_rate, 0), 1), 2)";
    }

    private function returnedJoin(): string {
        return 'LEFT JOIN (SELECT dni.referenceable_id, SUM(dni.returned_quantity) AS quantity FROM delivery_note_items dni '
            . 'WHERE dni.returned_quantity > 0 AND dni.deleted_at IS NULL GROUP BY dni.referenceable_id) ret ON ret.referenceable_id = soi.id';
    }

    /** `tanpa` (tidak ada baris barang stok atau aset), `belum`, `sebagian`, atau `terkirim`. */
    private function deliveryStatus(): string {
        $deliverable = '(soi.asset_id IS NOT NULL OR v.is_stock_item = 1)';
        // Retur sewa juga menaikkan `delivered_quantity`, jadi baris aset SO sewa dinilai dari yang pernah dikirim. Id baris
        // cukup sebagai kunci (ULID), tanpa membandingkan nama kelas yang backslash-nya dibaca berbeda antar database.
        // Jumlah retur lewat join (`returnedJoin`): subquery di dalam SUM ditolak MariaDB (ONLY_FULL_GROUP_BY).
        $net       = '(soi.delivered_quantity - COALESCE(ret.quantity, 0))';
        $delivered = "(CASE WHEN so.is_rent = 1 AND soi.asset_id IS NOT NULL THEN (CASE WHEN {$net} < soi.quantity THEN {$net} ELSE soi.quantity END) ELSE soi.delivered_quantity END)";

        return <<<SQL
            CASE
                WHEN COUNT(CASE WHEN {$deliverable} THEN soi.id END) = 0 THEN 'tanpa'
                WHEN SUM(CASE WHEN {$deliverable} AND {$delivered} >= 0.0001 THEN 1 ELSE 0 END) = 0 THEN 'belum'
                WHEN SUM(CASE WHEN {$deliverable} AND {$delivered} - soi.quantity <= -0.0001 THEN 1 ELSE 0 END) > 0 THEN 'sebagian'
                ELSE 'terkirim'
            END AS delivery_status
            SQL;
    }

    private function salesView(): string {
        $so = $this->countable('so');
        $si = $this->countable('si');
        // Retur bukan tagihan atas pesanan: kreditnya sudah mengurangi sisa faktur asal.
        $invoices = "FROM sales_invoices si WHERE si.sales_order_id = so.id AND si.return_against_id IS NULL AND si.deleted_at IS NULL AND {$si}";

        return <<<SQL
            CREATE VIEW report_sales AS
            SELECT
                so.id AS id,
                so.code AS code,
                so.date AS transaction_date,
                so.customer_id AS customer_id,
                so.customer_name AS customer_name,
                {$this->quantityColumns('soi', 'soi.asset_id')},
                {$this->money('SUM(soi.basic_amount - soi.discount_amount)', 'so')} AS sales_value,
                {$this->money('SUM(soi.tax_amount)', 'so')} AS tax_value,
                {$this->deliveryStatus()},
                (SELECT MIN(si.code) {$invoices}) AS invoice_code,
                (
                    SELECT CASE
                        WHEN COUNT(*) = 0 THEN 'belum_ada'
                        WHEN SUM(si.outstanding_amount) <= 0 THEN 'lunas'
                        ELSE 'belum_lunas'
                    END
                    {$invoices}
                ) AS invoice_status,
                so.branch_id AS branch_id
            FROM sales_orders so
            LEFT JOIN sales_order_items soi ON soi.sales_order_id = so.id AND soi.deleted_at IS NULL
            {$this->itemJoins('soi')}
            {$this->returnedJoin()}
            WHERE so.deleted_at IS NULL AND {$so}
            GROUP BY so.id, so.code, so.date, so.customer_id, so.customer_name, so.exchange_rate, so.is_rent, so.branch_id
            SQL;
    }

    private function purchaseView(): string {
        $po = $this->countable('po');

        return <<<SQL
            CREATE VIEW report_purchases AS
            SELECT
                po.id AS id,
                po.code AS code,
                po.date AS transaction_date,
                po.supplier_id AS supplier_id,
                po.supplier_name AS supplier_name,
                {$this->quantityColumns('poi')},
                {$this->money('SUM(poi.basic_amount - poi.discount_amount)', 'po')} AS purchase_value,
                {$this->money('SUM(poi.tax_amount)', 'po')} AS tax_value,
                po.branch_id AS branch_id
            FROM purchase_orders po
            LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = po.id AND poi.deleted_at IS NULL
            {$this->itemJoins('poi')}
            WHERE po.deleted_at IS NULL AND {$po}
            GROUP BY po.id, po.code, po.date, po.supplier_id, po.supplier_name, po.exchange_rate, po.branch_id
            SQL;
    }
};
