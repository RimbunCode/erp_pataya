<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `paid_total` dan `last_payment_date` pada `report_sales_invoices` dan `report_purchase_invoices` dibaca dari
 * `payment_allocations`, bukan dari `payment_entries.paymentable_*` (Finance Fase 4, tugas lanjutan "kolom dibayar";
 * disetujui pemilik produk 13 Desember 2026). Satu Payment Entry yang melunasi beberapa faktur kini muncul di tiap
 * faktur sebesar bagian yang dialokasikan, bukan hanya di faktur `paymentable_*`.
 *
 * Aturan (sama dengan sisa tagihan dan `SubledgerReconciliationService`): jumlah `allocated_amount` alokasi berstatus
 * `active` dengan `kind` `invoice` atau `advance_application` (mata uang dokumen). Nota kredit (`credit_note`) tidak
 * dihitung; ia sudah ada di `credited_amount`. Alokasi yang dibalik (Payment Entry dibatalkan) tidak dihitung.
 * `last_payment_date` adalah `allocated_at` terbaru (tanggal efektif, sama dengan tanggal Payment Entry).
 *
 * Pembayaran lama yang belum dipindahkan `AllocationBackfillService` (Payment Entry berstatus `paid` dengan
 * `paymentable_*` ke faktur ini dan belum punya satu pun baris alokasi) tetap dihitung dari `paid_amount`-nya seperti
 * sebelumnya; begitu dipindahkan, ia punya alokasi dan tidak dihitung dua kali.
 *
 * Definisi lain sama dengan `2026_12_09_100001`; `down()` memulihkan definisi itu. SUMBER DEFINISI TERBARU kedua view ada
 * di sini. DDL view hanya diuji di SQLite: uji naik/turun di MySQL 8 sebelum deploy (PRD 18.4.3 butir 3).
 */
return new class extends Migration
{
    private const PREVIOUS = '2026_12_09_100001_count_only_posted_payments_in_report_invoice_views.php';

    public function up(): void {
        $this->recreate($this->salesInvoiceView(), $this->purchaseInvoiceView());
    }

    public function down(): void {
        (require __DIR__ . '/' . self::PREVIOUS)->up();
    }

    private function recreate(string $salesInvoiceView, string $purchaseInvoiceView): void {
        DB::statement('DROP VIEW IF EXISTS report_sales_invoices');
        DB::statement($salesInvoiceView);

        DB::statement('DROP VIEW IF EXISTS report_purchase_invoices');
        DB::statement($purchaseInvoiceView);
    }

    private function postedCondition(): string {
        return DB::getDriverName() === 'sqlite'
            ? "AND EXISTS (SELECT 1 FROM json_each(pe.status) WHERE json_each.value = 'paid')"
            : "AND JSON_CONTAINS(pe.status, '\"paid\"')";
    }

    /** Jumlah alokasi aktif (invoice dan uang muka) ke dokumen. */
    private function allocatedTotal(string $morphSuffix, string $documentAlias): string {
        return <<<SQL
            (
                SELECT COALESCE(SUM(pa.allocated_amount), 0)
                FROM payment_allocations pa
                WHERE pa.allocatable_type LIKE '%{$morphSuffix}'
                    AND pa.allocatable_id = {$documentAlias}.id
                    AND pa.status = 'active'
                    AND pa.kind IN ('invoice', 'advance_application')
            )
            SQL;
    }

    private function latestAllocationDate(string $morphSuffix, string $documentAlias): string {
        return <<<SQL
            (
                SELECT MAX(pa.allocated_at)
                FROM payment_allocations pa
                WHERE pa.allocatable_type LIKE '%{$morphSuffix}'
                    AND pa.allocatable_id = {$documentAlias}.id
                    AND pa.status = 'active'
                    AND pa.kind IN ('invoice', 'advance_application')
            )
            SQL;
    }

    /** Payment Entry lama yang diposting, menunjuk dokumen lewat `paymentable_*`, dan belum punya baris alokasi. */
    private function legacyCondition(string $morphSuffix, string $documentAlias): string {
        $posting = $this->postedCondition();

        return <<<SQL
            pe.paymentable_type LIKE '%{$morphSuffix}'
                AND pe.paymentable_id = {$documentAlias}.id
                AND pe.deleted_at IS NULL
                {$posting}
                AND NOT EXISTS (SELECT 1 FROM payment_allocations px WHERE px.payment_entry_id = pe.id)
            SQL;
    }

    private function paidTotal(string $morphSuffix, string $documentAlias): string {
        $allocated = $this->allocatedTotal($morphSuffix, $documentAlias);
        $legacy    = $this->legacyCondition($morphSuffix, $documentAlias);

        return <<<SQL
            (
                {$allocated}
                + (
                    SELECT COALESCE(SUM(pe.paid_amount), 0)
                    FROM payment_entries pe
                    WHERE {$legacy}
                )
            )
            SQL;
    }

    /** Terbaru dari tanggal alokasi dan tanggal Payment Entry lama (tanpa `GREATEST`, agar sama di SQLite dan MySQL). */
    private function lastPaymentDate(string $morphSuffix, string $documentAlias): string {
        $allocated = $this->latestAllocationDate($morphSuffix, $documentAlias);
        $legacy    = $this->legacyCondition($morphSuffix, $documentAlias);
        $legacyMax = "(SELECT MAX(pe.date) FROM payment_entries pe WHERE {$legacy})";

        return <<<SQL
            CASE
                WHEN {$allocated} IS NULL THEN {$legacyMax}
                WHEN {$legacyMax} IS NULL THEN {$allocated}
                WHEN DATE({$legacyMax}) > {$allocated} THEN {$legacyMax}
                ELSE {$allocated}
            END
            SQL;
    }

    private function salesInvoiceView(): string {
        $paidTotal       = $this->paidTotal('SalesInvoice', 'si');
        $lastPaymentDate = $this->lastPaymentDate('SalesInvoice', 'si');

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
                {$paidTotal} AS paid_total,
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
            WHERE si.deleted_at IS NULL
            SQL;
    }

    private function purchaseInvoiceView(): string {
        $paidTotal       = $this->paidTotal('PurchaseInvoice', 'pi');
        $lastPaymentDate = $this->lastPaymentDate('PurchaseInvoice', 'pi');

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
                {$paidTotal} AS paid_total,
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
            WHERE pi.deleted_at IS NULL
            SQL;
    }
};
