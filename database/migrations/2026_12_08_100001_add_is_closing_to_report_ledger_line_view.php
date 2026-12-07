<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Kolom `is_closing` pada `report_ledger_line_view` (Finance Fase 6, Task 9.1, Requirement 6.7): laporan dapat
 * mengecualikan baris jurnal penutup tahun buku. Definisi lain sama dengan migration pembuatnya
 * (`2026_12_04_100011_create_report_ledger_line_view`); kolom baru ditambahkan di akhir. Jurnal tanpa baris `journals`
 * (pra-backfill) bukan jurnal penutup (`0`).
 *
 * Klausa WHERE view disalin oleh `GeneralLedgerReport::baseMovements` (ringkasan Buku Besar dari tabel dasar). Bila
 * klausa itu diubah di sini, ubah juga `baseMovements`; `GeneralLedgerPagingEquivalenceTest` gagal bila keduanya berbeda.
 */
return new class extends Migration
{
    public function up(): void {
        $this->recreate(withClosing: true);
    }

    public function down(): void {
        $this->recreate(withClosing: false);
    }

    private function recreate(bool $withClosing): void {
        DB::statement('DROP VIEW IF EXISTS report_ledger_line_view');

        $closing = $withClosing ? ",\n                CASE WHEN j.is_closing = 1 THEN 1 ELSE 0 END AS is_closing" : '';

        DB::statement(<<<SQL
            CREATE VIEW report_ledger_line_view AS
            SELECT
                gl.id AS id,
                gl.journal_id AS journal_id,
                j.code AS journal_code,
                j.status AS journal_status,
                j.posted_at AS journal_posted_at,
                gl.line_no AS line_no,
                gl.transaction_date AS transaction_date,
                j.fiscal_period_id AS fiscal_period_id,
                gl.branch_id AS branch_id,
                gl.account_id AS account_id,
                a.account_number AS account_number,
                a.account_name AS account_name,
                a.root_type AS root_type,
                a.report_type AS report_type,
                a.balance_type AS balance_type,
                a.account_type AS account_type,
                gl.debit AS debit,
                gl.credit AS credit,
                gl.partyable_type AS partyable_type,
                gl.partyable_id AS partyable_id,
                CASE WHEN j.id IS NULL THEN gl.referenceable_type ELSE j.source_type END AS source_type,
                CASE WHEN j.id IS NULL THEN gl.referenceable_id ELSE j.source_id END AS source_id,
                gl.tax_rule_version_id AS tax_rule_version_id,
                gl.foreign_currency_code AS foreign_currency_code,
                gl.foreign_debit AS foreign_debit,
                gl.foreign_credit AS foreign_credit,
                gl.exchange_rate AS exchange_rate,
                gl.description AS description,
                CASE WHEN j.id IS NULL THEN 1 ELSE 0 END AS journal_missing,
                CASE WHEN j.legacy_unbalanced = 1 THEN 1 ELSE 0 END AS legacy_unbalanced{$closing}
            FROM general_ledgers gl
            INNER JOIN accounts a ON a.id = gl.account_id
            LEFT JOIN journals j ON j.id = gl.journal_id
            WHERE gl.deleted_at IS NULL
                AND (j.id IS NULL OR j.status IN ('posted', 'reversed'))
            SQL);
    }
};
