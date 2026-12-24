<?php

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan Penjualan, Pembelian, Faktur Penjualan, dan Faktur Pembelian hanya menghitung dokumen yang berlaku: draf, menunggu
 * persetujuan, ditolak, dan batal tidak dihitung (QA T-SERVICE-13, disetujui pemilik produk 24 Desember 2026). Faktur
 * berstatus itu juga tidak mengisi kolom faktur pada Laporan Penjualan. Dokumen lama tanpa status tetap tampil.
 *
 * Definisi lain sama dengan `2026_10_15_100200`, `2026_10_15_100300`, dan `2026_12_13_100001` (aturan `paid_total` dan
 * `last_payment_date` dijelaskan di sana); `down()` memulihkannya. SUMBER DEFINISI TERBARU keempat view ada di sini.
 */
return new class extends Migration
{
    private const array PREVIOUS = [
        '2026_10_15_100200_create_report_sales_view.php',
        '2026_10_15_100300_create_report_purchase_view.php',
        '2026_12_13_100001_count_paid_total_from_payment_allocations_in_report_invoice_views.php',
    ];
    private const array NOT_IN_EFFECT = ['draft', 'need_approval', 'rejected', 'canceled'];

    public function up(): void {
        // Kolom `status` biasanya baru dibuat saat izin model diinisialisasi (trait DataTable), sesudah migrasi; pada database
        // baru view tidak dapat dibuat tanpanya (pola yang sama dengan `2026_12_09_100001`).
        foreach (['sales_orders', 'purchase_orders', 'sales_invoices', 'purchase_invoices'] as $table) {
            if (! Schema::hasColumn($table, 'status')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->json('status')->nullable());
            }
        }

        foreach ([
            'report_sales'             => $this->salesView(),
            'report_purchases'         => $this->purchaseView(),
            'report_sales_invoices'    => $this->salesInvoiceView(),
            'report_purchase_invoices' => $this->purchaseInvoiceView(),
        ] as $view => $definition) {
            DB::statement("DROP VIEW IF EXISTS {$view}");
            DB::statement($definition);
        }
    }

    public function down(): void {
        foreach (self::PREVIOUS as $migration) {
            (require __DIR__ . '/' . $migration)->up();
        }
    }

    /** Sudah berlaku (bukan `NOT_IN_EFFECT`); status kosong (dokumen lama) dianggap berlaku. */
    private function countable(string $alias): string {
        $has = fn (string $status): string => DB::getDriverName() === 'sqlite'
            ? "EXISTS (SELECT 1 FROM json_each({$alias}.status) WHERE json_each.value = '{$status}')"
            : "JSON_CONTAINS({$alias}.status, '\"{$status}\"')";

        return "({$alias}.status IS NULL OR NOT (" . implode(' OR ', array_map($has, self::NOT_IN_EFFECT)) . '))';
    }

    private function salesView(): string {
        $so = $this->countable('so');
        $si = $this->countable('si');

        return <<<SQL
            CREATE VIEW report_sales AS
            SELECT
                so.id AS id,
                so.code AS code,
                so.date AS transaction_date,
                so.customer_id AS customer_id,
                so.customer_name AS customer_name,
                COALESCE(SUM(soi.quantity), 0) AS total_quantity,
                COALESCE(SUM(soi.basic_amount - soi.discount_amount), 0) AS sales_value,
                COALESCE(SUM(soi.tax_amount), 0) AS tax_value,
                CASE
                    WHEN COALESCE(SUM(soi.quantity), 0) = 0 THEN 'belum'
                    WHEN SUM(soi.delivered_quantity) >= SUM(soi.quantity) THEN 'terkirim'
                    WHEN COALESCE(SUM(soi.delivered_quantity), 0) > 0 THEN 'sebagian'
                    ELSE 'belum'
                END AS delivery_status,
                (
                    SELECT MIN(si.code)
                    FROM sales_invoices si
                    WHERE si.sales_order_id = so.id AND si.deleted_at IS NULL AND {$si}
                ) AS invoice_code,
                (
                    SELECT CASE
                        WHEN COUNT(*) = 0 THEN 'belum_ada'
                        WHEN SUM(si.outstanding_amount) <= 0 THEN 'lunas'
                        ELSE 'belum_lunas'
                    END
                    FROM sales_invoices si
                    WHERE si.sales_order_id = so.id AND si.deleted_at IS NULL AND {$si}
                ) AS invoice_status
            FROM sales_orders so
            LEFT JOIN sales_order_items soi ON soi.sales_order_id = so.id AND soi.deleted_at IS NULL
            WHERE so.deleted_at IS NULL AND {$so}
            GROUP BY so.id, so.code, so.date, so.customer_id, so.customer_name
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
                COALESCE(SUM(poi.quantity), 0) AS total_quantity,
                COALESCE(SUM(poi.basic_amount - poi.discount_amount), 0) AS purchase_value,
                COALESCE(SUM(poi.tax_amount), 0) AS tax_value
            FROM purchase_orders po
            LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = po.id AND poi.deleted_at IS NULL
            WHERE po.deleted_at IS NULL AND {$po}
            GROUP BY po.id, po.code, po.date, po.supplier_id, po.supplier_name
            SQL;
    }

    private function quoted(string $value): string {
        return DB::connection()->getPdo()->quote($value);
    }

    /** Status `paid` atau `approved` dan bukan `canceled`, dengan pembanding JSON tiap driver. */
    private function appliedCondition(): string {
        if (DB::getDriverName() === 'sqlite') {
            $has = fn (string $status): string => "EXISTS (SELECT 1 FROM json_each(pe.status) WHERE json_each.value = '{$status}')";

            return '(' . $has('paid') . ' OR ' . $has('approved') . ') AND NOT ' . $has('canceled');
        }

        return "(JSON_CONTAINS(pe.status, '\"paid\"') OR JSON_CONTAINS(pe.status, '\"approved\"')) AND NOT JSON_CONTAINS(pe.status, '\"canceled\"')";
    }

    /** @return array{0: string, 1: string} tabel turunan alokasi dan pembayaran lama, masing-masing per `document_id` */
    private function derivedTables(string $morphClass): array {
        $type    = $this->quoted($morphClass);
        $applied = $this->appliedCondition();

        $allocated = <<<SQL
            (
                SELECT pa.allocatable_id AS document_id,
                    SUM(pa.allocated_amount) AS total,
                    MAX(pe.date) AS last_date
                FROM payment_allocations pa
                INNER JOIN payment_entries pe ON pe.id = pa.payment_entry_id
                WHERE pa.allocatable_type = {$type}
                    AND pa.status = 'active'
                    AND pa.kind IN ('invoice', 'advance_application')
                GROUP BY pa.allocatable_id
            )
            SQL;

        $legacy = <<<SQL
            (
                SELECT pe.paymentable_id AS document_id,
                    SUM(pe.paid_amount) AS total,
                    MAX(pe.date) AS last_date
                FROM payment_entries pe
                WHERE pe.paymentable_type = {$type}
                    AND pe.deleted_at IS NULL
                    AND {$applied}
                    AND NOT EXISTS (SELECT 1 FROM payment_allocations px WHERE px.payment_entry_id = pe.id)
                GROUP BY pe.paymentable_id
            )
            SQL;

        return [$allocated, $legacy];
    }

    /** Tanggal terbaru dari dua sumber; NULL hanya bila keduanya kosong (`GREATEST` MySQL, `MAX(a, b)` skalar SQLite). */
    private function latest(string $first, string $second): string {
        $function = DB::getDriverName() === 'sqlite' ? 'MAX' : 'GREATEST';

        return "{$function}(COALESCE({$first}, {$second}), COALESCE({$second}, {$first}))";
    }

    private function salesInvoiceView(): string {
        [$allocated, $legacy] = $this->derivedTables(SalesInvoice::class);
        $lastPaymentDate      = $this->latest('al.last_date', 'lg.last_date');
        $countable            = $this->countable('si');

        return <<<SQL
            CREATE VIEW report_sales_invoices AS
            SELECT
                si.id AS id,
                si.code AS code,
                si.date AS transaction_date,
                si.customer_id AS customer_id,
                si.customer_name AS customer_name,
                si.sales_order_id AS sales_order_id,
                (SELECT so.code FROM sales_orders so WHERE so.id = si.sales_order_id) AS sales_order_code,
                COALESCE(si.tax_invoice_dpp_amount, 0) AS dpp_value,
                COALESCE(si.tax_invoice_ppn_amount, 0) AS tax_value,
                si.amount AS total_amount,
                (COALESCE(al.total, 0) + COALESCE(lg.total, 0)) AS paid_total,
                {$lastPaymentDate} AS last_payment_date,
                si.outstanding_amount AS outstanding_amount,
                (
                    SELECT COUNT(*)
                    FROM sales_invoice_items sii
                    WHERE sii.sales_invoice_id = si.id AND sii.deleted_at IS NULL
                ) AS item_count,
                CASE
                    WHEN si.outstanding_amount <= 0 THEN 'lunas'
                    WHEN si.paid_amount + si.credited_amount > 0 THEN 'sebagian'
                    ELSE 'belum'
                END AS payment_status
            FROM sales_invoices si
            LEFT JOIN {$allocated} al ON al.document_id = si.id
            LEFT JOIN {$legacy} lg ON lg.document_id = si.id
            WHERE si.deleted_at IS NULL AND {$countable}
            SQL;
    }

    private function purchaseInvoiceView(): string {
        [$allocated, $legacy] = $this->derivedTables(PurchaseInvoice::class);
        $lastPaymentDate      = $this->latest('al.last_date', 'lg.last_date');
        $countable            = $this->countable('pi');

        return <<<SQL
            CREATE VIEW report_purchase_invoices AS
            SELECT
                pi.id AS id,
                pi.supplier_invoice AS supplier_invoice,
                pi.code AS code,
                pi.date AS transaction_date,
                pi.supplier_id AS supplier_id,
                pi.supplier_name AS supplier_name,
                pi.purchase_order_id AS purchase_order_id,
                (SELECT po.code FROM purchase_orders po WHERE po.id = pi.purchase_order_id) AS purchase_order_code,
                COALESCE(pi.tax_invoice_dpp_amount, 0) AS dpp_value,
                COALESCE(pi.discount_amount, 0) AS discount_value,
                COALESCE(pi.tax_invoice_ppn_amount, 0) AS tax_value,
                pi.amount AS total_amount,
                (COALESCE(al.total, 0) + COALESCE(lg.total, 0)) AS paid_total,
                {$lastPaymentDate} AS last_payment_date,
                pi.outstanding_amount AS outstanding_amount,
                pi.external_note AS external_note,
                (
                    SELECT COUNT(*)
                    FROM purchase_invoice_items pii
                    WHERE pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL
                ) AS item_count,
                CASE
                    WHEN pi.outstanding_amount <= 0 THEN 'lunas'
                    WHEN pi.paid_amount + pi.credited_amount > 0 THEN 'sebagian'
                    ELSE 'belum'
                END AS payment_status
            FROM purchase_invoices pi
            LEFT JOIN {$allocated} al ON al.document_id = pi.id
            LEFT JOIN {$legacy} lg ON lg.document_id = pi.id
            WHERE pi.deleted_at IS NULL AND {$countable}
            SQL;
    }
};
