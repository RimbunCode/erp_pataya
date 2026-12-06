<?php

use App\Models\Finances\Account;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Menghapus kartu dasbor "Total Saldo Account" (Finance Fase 5, Task 10.1, keputusan U-5-39, 6 Desember 2026):
     * kartu itu menjumlahkan `accounts.balance_amount`, yang kini memuat saldo buku besar semua akun dan tidak boleh
     * terbaca tanpa izin Buku Besar. Hanya kartu yang cocok persis (nama, model Akun, jumlahkan `balance_amount`) yang
     * dihapus, berikut widget dasbor yang menunjuknya. Idempoten dan aman bila kartu tidak ada.
     */
    public function up(): void {
        if (! Schema::hasTable('number_cards')) {
            return;
        }

        $ids = DB::table('number_cards')
            ->where('label', 'Total Saldo Account')
            ->where('model_class', Account::class)
            ->where('function', 'sum')
            ->where('aggregate_function_based_on', 'balance_amount')
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return;
        }

        if (Schema::hasTable('dashboard_widgets')) {
            DB::table('dashboard_widgets')->whereIn('number_card_id', $ids)->delete();
        }
        if (Schema::hasTable('number_card_assignables')) {
            DB::table('number_card_assignables')->whereIn('number_card_id', $ids)->delete();
        }
        DB::table('number_cards')->whereIn('id', $ids)->delete();
    }

    /** Kartu yang dihapus tidak dipulihkan (sengaja). */
    public function down(): void {}
};
