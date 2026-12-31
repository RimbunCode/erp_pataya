<?php

use App\Services\Core\HaveTransactionsSyncService;
use Illuminate\Database\Migrations\Migration;

/** Penanda `items.have_transactions` dulu ikut terisi oleh baris milik barang itu sendiri (INV-5). Aman diulang. */
return new class extends Migration
{
    public function up(): void {
        app(HaveTransactionsSyncService::class)->recalculate('items');
    }

    public function down(): void {
        // Hitung ulang penanda: tidak ada keadaan lama yang perlu dikembalikan.
    }
};
