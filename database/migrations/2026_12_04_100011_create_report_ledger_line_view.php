<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Satu sumber baris jurnal untuk semua laporan keuangan (Finance Fase 5, Task 2.1, Requirement 1.1-1.3).
 *
 * Satu baris per baris `general_ledgers` aktif milik jurnal `posted`/`reversed`. Baris tanpa jurnal (pra-backfill) tetap
 * muncul (`journal_missing` = 1) agar laporan tidak kehilangan data; jurnal `legacy_unbalanced` bertanda. Periode
 * berasal dari jurnal, cabang dari baris. Data contoh tidak disaring (sama dengan definisi saldo `PartyLedgerService`).
 *
 * Klausa WHERE view ini (baris belum dihapus; jurnal tidak ada, `posted`, atau `reversed`) disalin oleh
 * `GeneralLedgerReport::baseMovements`, yang menghitung ringkasan Buku Besar langsung dari `general_ledgers` tanpa
 * melewati view. Bila klausa ini berubah (di sini atau pada migration yang membuat ulang view), ubah juga
 * `baseMovements`; `GeneralLedgerPagingEquivalenceTest::test_the_base_table_conditions_still_mirror_the_view_definition`
 * gagal bila keduanya berbeda.
 *
 * Hanya kolom yang dibuat migration yang boleh dirujuk di sini: kolom runtime `DataTable::initPermissions()`
 * (mis. `is_example`, `lft`/`rgt`) belum ada saat migrasi dijalankan.
 */
return new class extends Migration
{
    public function up(): void {
        DB::statement('DROP VIEW IF EXISTS report_ledger_line_view');

        DB::statement(<<<'SQL'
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
                CASE WHEN j.legacy_unbalanced = 1 THEN 1 ELSE 0 END AS legacy_unbalanced
            FROM general_ledgers gl
            INNER JOIN accounts a ON a.id = gl.account_id
            LEFT JOIN journals j ON j.id = gl.journal_id
            WHERE gl.deleted_at IS NULL
                AND (j.id IS NULL OR j.status IN ('posted', 'reversed'))
            SQL);
    }

    public function down(): void {
        DB::statement('DROP VIEW IF EXISTS report_ledger_line_view');
    }
};
