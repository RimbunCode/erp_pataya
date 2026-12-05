<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finance Fase 5, Task 6.1 (Requirement 6.1; D-20): kategori arus kas akun, diisi pengguna. Aditif dan reversible;
 * tidak ada akun yang diisi di sini. `report_ledger_line_view` tidak merujuk kolom ini, jadi view tidak dibuat ulang.
 *
 * SQLite (test): DDL tabel dijalankan dengan `legacy_alter_table` menyala agar perubahan tabel tidak gagal karena ada
 * view yang menunjuk tabel itu. Tidak berpengaruh pada MySQL.
 */
return new class extends Migration
{
    private const string TABLE  = 'accounts';
    private const string COLUMN = 'cash_flow_category';

    public function up(): void {
        if (Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        $this->withLegacyAlter(function () {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->string(self::COLUMN, 24)->nullable();
            });
        });
    }

    public function down(): void {
        if (! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        $this->withLegacyAlter(function () {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn(self::COLUMN);
            });
        });
    }

    private function withLegacyAlter(callable $callback): void {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        if ($sqlite) {
            DB::statement('PRAGMA legacy_alter_table = ON');
        }

        try {
            $callback();
        } finally {
            if ($sqlite) {
                DB::statement('PRAGMA legacy_alter_table = OFF');
            }
        }
    }
};
