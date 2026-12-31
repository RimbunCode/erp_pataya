<?php

use App\Services\Core\HaveTransactionsSyncService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Penanda `items.have_transactions` dulu ikut terisi oleh baris milik barang itu sendiri (INV-5). Aman diulang. */
return new class extends Migration
{
    public function up(): void {
        // Database baru (CI) tidak punya apa pun untuk dihitung.
        if (! Schema::hasColumn('items', 'have_transactions') || ! DB::table('items')->exists()) {
            return;
        }

        // Metadata skema di cache bisa basi (kolom baru ditambah migrasi sebelumnya).
        $cached = config('have_transactions.metadata_cache_enabled');
        config(['have_transactions.metadata_cache_enabled' => false]);
        try {
            // Semua penanda di-reset dulu; kegagalan di tengah tidak boleh meninggalkan barang terpakai tanpa penanda.
            DB::transaction(fn () => (new HaveTransactionsSyncService)->recalculate('items'));
        } finally {
            config(['have_transactions.metadata_cache_enabled' => $cached]);
        }
    }

    public function down(): void {
        // Hitung ulang penanda: tidak ada keadaan lama yang perlu dikembalikan.
    }
};
