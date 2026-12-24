<?php

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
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
 * `last_payment_date` adalah `payment_entries.date` terbaru dari Payment Entry milik alokasi itu (tipe dan zona sama
 * dengan sebelumnya, juga dengan sumber pembayaran lama di bawah; pada uang muka itu tanggal Payment Entry uang muka,
 * bukan tanggal penerapannya).
 *
 * Pembayaran lama yang belum dipindahkan `AllocationBackfillService` (kriteria mengikuti
 * `PaymentAllocationService::legacyPaymentsQuery`: status `paid` atau `approved`, bukan `canceled`, menunjuk faktur lewat
 * `paymentable_*`, dan belum punya satu pun baris alokasi) tetap dihitung dari `paid_amount`-nya; begitu dipindahkan, ia
 * punya alokasi sehingga tidak terhitung dua kali dan angkanya tidak berubah. Satu beda yang disengaja: view tidak
 * menghitung Payment Entry lama yang soft-deleted, sedangkan `legacyPaymentsQuery` tidak menyaring `deleted_at`, jadi
 * backfill dapat memindahkan Payment Entry soft-deleted menjadi alokasi aktif dan `paid_total` naik saat itu (dicatat di
 * PRD 18.3 butir 19; periksa saat uji pascadeploy).
 *
 * Kinerja: jumlah dan tanggal dihitung sekali per faktur lewat tabel turunan `GROUP BY` yang di-LEFT JOIN (bukan
 * subquery berkorelasi per baris), dengan `allocatable_type` dibandingkan persis sehingga indeks
 * `payment_allocations_allocatable_status_index` terpakai. Uji naik/turun dan EXPLAIN di MySQL 8 sebelum deploy.
 *
 * Definisi lain sama dengan `2026_12_09_100001`; `down()` memulihkan definisi itu. Definisi view
 * terbaru ada di `2026_12_24_100001` (menyaring draf dan batal).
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
            WHERE si.deleted_at IS NULL
            SQL;
    }

    private function purchaseInvoiceView(): string {
        [$allocated, $legacy] = $this->derivedTables(PurchaseInvoice::class);
        $lastPaymentDate      = $this->latest('al.last_date', 'lg.last_date');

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
            WHERE pi.deleted_at IS NULL
            SQL;
    }
};
