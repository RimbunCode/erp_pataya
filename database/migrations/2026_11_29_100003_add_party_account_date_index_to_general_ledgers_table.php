<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indeks pembaca buku besar pembantu per pihak (Finance Fase 4, Requirement 4.3 dan Task 5.1): saldo dan statement
     * per pihak menyaring `(partyable_type, partyable_id)`, `account_id` akun kontrol, lalu `transaction_date`. Nama
     * eksplisit wajib karena nama bawaan Laravel (77 karakter) melewati batas 64 karakter MySQL. Indeks `partyable_index`
     * lama dibiarkan. Dipisah dari migration lain karena `general_ledgers` adalah tabel terbesar.
     *
     * Deploy (keputusan pemilik produk 3 Desember 2026): skrip deploy menjalankan `migrate --force` otomatis. Di MySQL 8
     * penambahan indeks berjalan online (INPLACE) tetapi perlu metadata lock sesaat; bila ada transaksi panjang pada
     * `general_ledgers`, ALTER menunggu dan query lain pada tabel itu ikut antre. Perilaku deploy tidak diubah karena
     * produksi belum punya data saat keputusan ini; bila data sudah besar, jalankan pada jendela pemeliharaan.
     */
    public function up(): void {
        Schema::table('general_ledgers', function (Blueprint $table) {
            $table->index(['partyable_type', 'partyable_id', 'account_id', 'transaction_date'], 'gl_party_account_date_index');
        });
    }

    public function down(): void {
        Schema::table('general_ledgers', function (Blueprint $table) {
            $table->dropIndex('gl_party_account_date_index');
        });
    }
};
