<?php

use App\Models\Finances\Tax;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Keputusan pemilik produk 26 Desember 2026 pada view faktur:
 *  - butir 6: PPN dan DPP faktur yang Faktur Pajaknya belum dicatat memakai nilai faktur (aturan `TaxInvoiceAmounts`),
 *    ditandai `tax_unrecorded`;
 *  - butir 39: Faktur Pembelian tanpa nomor faktur pemasok memakai kodenya.
 * Diturunkan dari definisi `2026_12_24_100001` (migrasi lama tidak diubah). SUMBER DEFINISI TERBARU kedua view ini ada di sini.
 */
return new class extends Migration
{
    private const string INVOICES = '2026_12_24_100001_exclude_draft_and_canceled_from_report_views.php';

    public function up(): void {
        $previous = require __DIR__ . '/' . self::INVOICES;
        $sql      = fn (string $method, mixed ...$args): string => (new ReflectionMethod($previous, $method))->invoke($previous, ...$args);

        $this->replaceView('report_sales_invoices', $this->withInvoiceTax($sql('salesInvoiceView'), 'si', 'sales_invoice'));
        $this->replaceView('report_purchase_invoices', str_replace(
            'pi.supplier_invoice AS supplier_invoice,',
            "COALESCE(NULLIF(TRIM(pi.supplier_invoice), ''), pi.code) AS supplier_invoice,",
            $this->withInvoiceTax($sql('purchaseInvoiceView'), 'pi', 'purchase_invoice'),
        ));
    }

    public function down(): void {
        (require __DIR__ . '/' . self::INVOICES)->up();
    }

    private function replaceView(string $view, string $definition): void {
        DB::statement("DROP VIEW IF EXISTS {$view}");
        DB::statement($definition);
    }

    private function withInvoiceTax(string $view, string $alias, string $table): string {
        $recorded = "({$alias}.tax_invoice_serial_number IS NOT NULL AND {$alias}.tax_invoice_serial_number <> '')";
        $dpp      = "CASE WHEN {$recorded} THEN COALESCE({$alias}.tax_invoice_dpp_amount, 0) ELSE {$this->documentTax($alias, $table, 'dpp_amount')} END";
        $ppn      = "CASE WHEN {$recorded} THEN COALESCE({$alias}.tax_invoice_ppn_amount, 0) ELSE {$this->documentTax($alias, $table, 'tax_amount')} END";

        return strtr($view, [
            "COALESCE({$alias}.tax_invoice_dpp_amount, 0) AS dpp_value," => "{$dpp} AS dpp_value,",
            "COALESCE({$alias}.tax_invoice_ppn_amount, 0) AS tax_value," => "{$ppn} AS tax_value,\n"
                . "    CASE WHEN NOT {$recorded} AND {$this->documentTax($alias, $table, 'tax_amount')} <> 0 THEN 1 ELSE 0 END AS tax_unrecorded,",
        ]);
    }

    /**
     * Cermin SQL `TaxInvoiceAmounts::fromBreakdown`: komponen PPN pada `tax_breakdown` bila semua komponennya
     * terklasifikasi, selain itu jumlah kolom baris faktur.
     */
    private function documentTax(string $alias, string $table, string $column): string {
        $ppn          = "'" . implode("', '", Tax::PPN_CATEGORIES) . "'";
        $unclassified = "'" . Tax::CATEGORY_UNCLASSIFIED . "'";

        if (DB::getDriverName() === 'sqlite') {
            $from     = "json_each({$alias}.tax_breakdown, '$.components') c";
            $category = "COALESCE(json_extract(c.value, '$.category'), {$unclassified})";
            $amount   = "json_extract(c.value, '$.{$column}')";
        } else {
            $from = "JSON_TABLE({$alias}.tax_breakdown, '$.components[*]' COLUMNS(category VARCHAR(40) PATH '$.category', "
                . "amount DECIMAL(24,6) PATH '$.{$column}')) c";
            $category = "COALESCE(c.category, {$unclassified})";
            $amount   = 'c.amount';
        }

        return "CASE WHEN EXISTS (SELECT 1 FROM {$from}) AND NOT EXISTS (SELECT 1 FROM {$from} WHERE {$category} = {$unclassified})"
            . " THEN COALESCE((SELECT SUM({$amount}) FROM {$from} WHERE {$category} IN ({$ppn})), 0)"
            . " ELSE COALESCE((SELECT SUM(l.{$column}) FROM {$table}_items l WHERE l.{$table}_id = {$alias}.id AND l.deleted_at IS NULL), 0) END";
    }
};
