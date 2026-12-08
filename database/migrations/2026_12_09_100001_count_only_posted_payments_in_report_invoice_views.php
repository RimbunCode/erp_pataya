<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `paid_total` dan `last_payment_date` pada `report_sales_invoices` dan `report_purchase_invoices` hanya menghitung
 * Payment Entry yang sudah diposting (status `paid`), bukan draft, menunggu persetujuan, ditolak, atau dibatalkan
 * (perbaikan bug lama, disetujui pemilik produk 4-5 Desember 2026). Pembayaran yang belum diposting tidak mengubah
 * saldo, sehingga laporan dan jurnal kini sama-sama hanya memuat pembayaran yang berlaku.
 *
 * `payment_entries.status` (JSON, kolom Submitable) semula hanya dibentuk `DataTable::initPermissions()` pada saat jalan.
 * View yang membacanya harus dapat dibuat dan di-query tepat setelah migrasi (lihat `ReportViewSchemaTest`), jadi kolomnya
 * dideklarasikan di sini bila belum ada, dengan bentuk yang sama persis dengan yang dibentuk `initPermissions()`; pada
 * basis data yang sudah punya kolom itu, langkah ini dilewati. `down()` tidak menghapus kolom (kolom itu milik model).
 *
 * Status disimpan sebagai array JSON (`["paid"]`); pencocokan memakai pembanding JSON tiap driver (MySQL `JSON_CONTAINS`,
 * SQLite `json_each`), bukan LIKE, sehingga `"partially_paid"` tidak ikut cocok.
 *
 * Definisi lain (kolom, `payment_status` yang menghitung `credited_amount`) sama dengan view sebelumnya, yaitu definisi
 * migrasi 2026-10-15 yang ditambal `2026_12_04_100003`; `down()` memulihkan definisi itu. SUMBER DEFINISI TERBARU kedua view
 * ada di sini (bukan di migrasi 2026-10-15, 2026_11_27_100001, atau 2026_12_04_100003). DDL view dan `JSON_CONTAINS` hanya diuji di
 * SQLite: uji naik/turun migrasi ini di MySQL 8 sebelum deploy. `report_ledger_line_view` tidak
 * merujuk kedua view ini dan tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void {
        $this->ensureStatusColumn();
        $this->recreate($this->salesInvoiceView(posted: true), $this->purchaseInvoiceView(posted: true));
    }

    public function down(): void {
        $this->recreate($this->salesInvoiceView(posted: false), $this->purchaseInvoiceView(posted: false));
    }

    private function ensureStatusColumn(): void {
        if (Schema::hasColumn('payment_entries', 'status')) {
            return;
        }

        DB::statement('DROP VIEW IF EXISTS report_sales_invoices');
        DB::statement('DROP VIEW IF EXISTS report_purchase_invoices');

        Schema::table('payment_entries', function (Blueprint $table): void {
            $table->json('status')->nullable();
        });
    }

    private function recreate(string $salesInvoiceView, string $purchaseInvoiceView): void {
        DB::statement('DROP VIEW IF EXISTS report_sales_invoices');
        DB::statement($salesInvoiceView);

        DB::statement('DROP VIEW IF EXISTS report_purchase_invoices');
        DB::statement($purchaseInvoiceView);
    }

    /**
     * Syarat tambahan pada subquery Payment Entry; kosong pada definisi lama. Status adalah array JSON (`["paid"]`),
     * dibandingkan dengan pembanding JSON milik tiap driver (MySQL `JSON_CONTAINS`, SQLite `json_each`) supaya
     * `"partially_paid"` tidak ikut cocok dan hasilnya sama.
     */
    private function postedCondition(bool $posted): string {
        if (! $posted) {
            return '';
        }

        return DB::getDriverName() === 'sqlite'
            ? "AND EXISTS (SELECT 1 FROM json_each(pe.status) WHERE json_each.value = 'paid')"
            : "AND JSON_CONTAINS(pe.status, '\"paid\"')";
    }

    private function salesInvoiceView(bool $posted): string {
        $posting = $this->postedCondition($posted);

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
                (
                    SELECT COALESCE(SUM(pe.paid_amount), 0)
                    FROM payment_entries pe
                    WHERE pe.paymentable_type LIKE '%SalesInvoice'
                        AND pe.paymentable_id = si.id
                        AND pe.deleted_at IS NULL
                        {$posting}
                ) AS paid_total,
                (
                    SELECT MAX(pe.date)
                    FROM payment_entries pe
                    WHERE pe.paymentable_type LIKE '%SalesInvoice'
                        AND pe.paymentable_id = si.id
                        AND pe.deleted_at IS NULL
                        {$posting}
                ) AS last_payment_date,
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
            WHERE si.deleted_at IS NULL
            SQL;
    }

    private function purchaseInvoiceView(bool $posted): string {
        $posting = $this->postedCondition($posted);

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
                (
                    SELECT COALESCE(SUM(pe.paid_amount), 0)
                    FROM payment_entries pe
                    WHERE pe.paymentable_type LIKE '%PurchaseInvoice'
                        AND pe.paymentable_id = pi.id
                        AND pe.deleted_at IS NULL
                        {$posting}
                ) AS paid_total,
                (
                    SELECT MAX(pe.date)
                    FROM payment_entries pe
                    WHERE pe.paymentable_type LIKE '%PurchaseInvoice'
                        AND pe.paymentable_id = pi.id
                        AND pe.deleted_at IS NULL
                        {$posting}
                ) AS last_payment_date,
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
            WHERE pi.deleted_at IS NULL
            SQL;
    }
};
