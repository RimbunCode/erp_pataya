<?php

use App\Models\Finances\PurchaseInvoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Perbaikan angka laporan (spec modul-laporan, 31 Desember 2026): nilai dalam mata uang dasar (kurs dokumen), retur faktur
 * bertanda negatif, kuantitas dalam satuan dasar barang, barang lewat tagih tidak dihitung sebagai mutasi stok, dan Work
 * Order perawatan memakai aset serta tanggal jadwalnya.
 *
 * SUMBER DEFINISI TERBARU view `report_sales`, `report_purchases`, `report_sales_invoices`, `report_purchase_invoices`,
 * `report_stock_mutations`, dan `report_work_orders` ada di sini. Definisi faktur membungkus definisi `2026_12_27_100020`.
 */
return new class extends Migration
{
    private const string IN_EFFECT   = '2026_12_24_100001_exclude_draft_and_canceled_from_report_views.php';
    private const string INVOICE_TAX = '2026_12_27_100020_show_unrecorded_tax_in_report_invoice_views.php';
    private const string MUTATIONS   = '2026_10_15_100100_create_report_stock_mutation_view.php';
    private const string WORK_ORDERS = '2026_12_27_100021_exclude_draft_work_orders_from_report_view.php';

    public function up(): void {
        $this->replaceView('report_sales', $this->salesView());
        $this->replaceView('report_purchases', $this->purchaseView());

        $this->wrapInvoiceView('report_sales_invoices', 'sales_invoices', [
            'id', 'code', 'transaction_date', 'customer_id', 'customer_name', 'sales_order_id', 'sales_order_code',
            'last_payment_date', 'item_count', 'payment_status', 'tax_unrecorded',
        ], ['dpp_value', 'tax_value', 'total_amount', 'paid_total', 'outstanding_amount']);
        $this->wrapInvoiceView('report_purchase_invoices', 'purchase_invoices', [
            'id', 'supplier_invoice', 'code', 'transaction_date', 'supplier_id', 'supplier_name', 'purchase_order_id',
            'purchase_order_code', 'last_payment_date', 'external_note', 'item_count', 'payment_status', 'tax_unrecorded',
        ], ['dpp_value', 'discount_value', 'tax_value', 'total_amount', 'paid_total', 'outstanding_amount']);

        $this->replaceView('report_stock_mutations', $this->stockMutationView());
        $this->replaceView('report_work_orders', $this->workOrderView());
    }

    public function down(): void {
        (require __DIR__ . '/' . self::IN_EFFECT)->up();
        (require __DIR__ . '/' . self::INVOICE_TAX)->up();
        (require __DIR__ . '/' . self::MUTATIONS)->up();
        (require __DIR__ . '/' . self::WORK_ORDERS)->up();
    }

    private function replaceView(string $view, string $definition): void {
        DB::statement("DROP VIEW IF EXISTS {$view}");
        DB::statement($definition);
    }

    private function countable(string $alias): string {
        $migration = require __DIR__ . '/' . self::IN_EFFECT;

        return (new ReflectionMethod($migration, 'countable'))->invoke($migration, $alias);
    }

    /** Kuantitas per satuan dasar barang; kosong bila barisnya bersatuan dasar berbeda. */
    private function quantityColumns(string $line): string {
        $unit = 'COALESCE(v.default_unit_id, i.default_unit_id)';

        return <<<SQL
            CASE WHEN COUNT(DISTINCT {$unit}) > 1 THEN NULL
                ELSE COALESCE(SUM({$line}.quantity * COALESCE(NULLIF({$line}.conversion_factor, 0), 1)), 0) END AS total_quantity,
            CASE WHEN COUNT(DISTINCT {$unit}) = 1 THEN MIN({$unit}) END AS base_unit_id,
            CASE WHEN COUNT(DISTINCT {$unit}) > 1 THEN 1 ELSE 0 END AS mixed_units
            SQL;
    }

    private function itemJoins(string $line): string {
        return "LEFT JOIN item_variants v ON v.id = {$line}.item_id LEFT JOIN items i ON i.id = v.item_id";
    }

    private function money(string $expression, string $document): string {
        return "ROUND(COALESCE({$expression}, 0) * COALESCE(NULLIF({$document}.exchange_rate, 0), 1), 2)";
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
                {$this->quantityColumns('soi')},
                {$this->money('SUM(soi.basic_amount - soi.discount_amount)', 'so')} AS sales_value,
                {$this->money('SUM(soi.tax_amount)', 'so')} AS tax_value,
                CASE
                    WHEN COALESCE(SUM(soi.quantity), 0) = 0 THEN 'belum'
                    WHEN SUM(soi.delivered_quantity) >= SUM(soi.quantity) THEN 'terkirim'
                    WHEN COALESCE(SUM(soi.delivered_quantity), 0) > 0 THEN 'sebagian'
                    ELSE 'belum'
                END AS delivery_status,
                (SELECT MIN(si.code) {$invoices}) AS invoice_code,
                (
                    SELECT CASE
                        WHEN COUNT(*) = 0 THEN 'belum_ada'
                        WHEN SUM(si.outstanding_amount) <= 0 THEN 'lunas'
                        ELSE 'belum_lunas'
                    END
                    {$invoices}
                ) AS invoice_status
            FROM sales_orders so
            LEFT JOIN sales_order_items soi ON soi.sales_order_id = so.id AND soi.deleted_at IS NULL
            {$this->itemJoins('soi')}
            WHERE so.deleted_at IS NULL AND {$so}
            GROUP BY so.id, so.code, so.date, so.customer_id, so.customer_name, so.exchange_rate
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
                {$this->money('SUM(poi.tax_amount)', 'po')} AS tax_value
            FROM purchase_orders po
            LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = po.id AND poi.deleted_at IS NULL
            {$this->itemJoins('poi')}
            WHERE po.deleted_at IS NULL AND {$po}
            GROUP BY po.id, po.code, po.date, po.supplier_id, po.supplier_name, po.exchange_rate
            SQL;
    }

    /**
     * @param  list<string>  $plain  kolom yang diteruskan apa adanya
     * @param  list<string>  $money  kolom uang: dikali kurs dokumen, retur dikurangkan
     */
    private function wrapInvoiceView(string $view, string $table, array $plain, array $money): void {
        $definition = $this->invoiceSelect($view);
        $columns    = [
            ...array_map(fn (string $column) => "b.{$column} AS {$column}", $plain),
            ...array_map(fn (string $column) => "CASE WHEN d.return_against_id IS NULL THEN 1 ELSE -1 END * {$this->money("b.{$column}", 'd')} AS {$column}", $money),
        ];

        $this->replaceView($view, "CREATE VIEW {$view} AS SELECT " . implode(', ', $columns)
            . " FROM ({$definition}) b INNER JOIN {$table} d ON d.id = b.id");
    }

    /** SELECT faktur dari definisi `2026_12_27_100020`, disusun dari migrasinya (bukan dibaca dari database). */
    private function invoiceSelect(string $view): string {
        $base                     = require __DIR__ . '/' . self::IN_EFFECT;
        $tax                      = require __DIR__ . '/' . self::INVOICE_TAX;
        [$method, $alias, $table] = $view === 'report_sales_invoices'
            ? ['salesInvoiceView', 'si', 'sales_invoice']
            : ['purchaseInvoiceView', 'pi', 'purchase_invoice'];

        $sql = (new ReflectionMethod($base, $method))->invoke($base);
        $sql = (new ReflectionMethod($tax, 'withInvoiceTax'))->invoke($tax, $sql, $alias, $table);
        $sql = str_replace('pi.supplier_invoice AS supplier_invoice,', "COALESCE(NULLIF(TRIM(pi.supplier_invoice), ''), pi.code) AS supplier_invoice,", $sql);

        return preg_replace('/^CREATE VIEW\s+\S+\s+AS\s+/', '', $sql);
    }

    private function stockMutationView(): string {
        // Faktur Pembelian hanya menulis kartu stok untuk barang lewat tagih, yang stoknya tidak bergerak.
        $invoice = DB::connection()->getPdo()->quote(PurchaseInvoice::class);

        return <<<SQL
            CREATE VIEW report_stock_mutations AS
            SELECT
                sle.id AS id,
                sle.transaction_date AS transaction_date,
                sle.item_id AS item_variant_id,
                sle.warehouse_id AS warehouse_id,
                w.branch_id AS branch_id,
                iv.code AS item_code,
                iv.item_name AS item_name,
                w.name AS warehouse_name,
                sle.referenceable_type AS referenceable_type,
                sle.referenceable_id AS referenceable_id,
                CASE WHEN sle.referenceable_type = {$invoice} THEN 0 ELSE sle.quantity_change END AS quantity_change,
                sle.quantity_after_transaction AS quantity_after_transaction
            FROM stock_ledger_entries sle
            INNER JOIN item_variants iv ON iv.id = sle.item_id
            INNER JOIN warehouses w ON w.id = sle.warehouse_id
            WHERE sle.deleted_at IS NULL
            SQL;
    }

    private function workOrderView(): string {
        $has = fn (string $status): string => DB::getDriverName() === 'sqlite'
            ? "EXISTS (SELECT 1 FROM json_each(svc.status) WHERE json_each.value = '{$status}')"
            : "JSON_CONTAINS(svc.status, '\"{$status}\"')";

        // Servis perawatan tidak punya `asset_id` dan tanggal kerusakan: aset dari jadwalnya, tanggal mulai atau dibuat.
        return <<<SQL
            CREATE VIEW report_work_orders AS
            SELECT
                svc.id AS id,
                svc.code AS code,
                svc.type AS service_type,
                a.id AS asset_id,
                a.asset_name AS asset_name,
                COALESCE(svc.failure_date, svc.start_date, svc.created_at) AS transaction_date,
                svc.start_date AS start_date,
                svc.completion_date AS completion_date,
                CASE WHEN svc.completion_date IS NULL THEN 'berjalan' ELSE 'selesai' END AS progress_status
            FROM asset_services svc
            LEFT JOIN asset_maintenance_tasks t ON t.id = svc.asset_maintenance_task_id
            LEFT JOIN asset_maintenances m ON m.id = t.asset_maintenance_id
            LEFT JOIN assets a ON a.id = COALESCE(svc.asset_id, m.asset_id)
            WHERE svc.deleted_at IS NULL
                AND (svc.status IS NULL OR NOT ({$has('draft')} OR (svc.completion_date IS NULL AND {$has('canceled')})))
            SQL;
    }
};
