<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void {
        // Kolom ini belum pernah diisi aplikasi (W10A-9); hanya baris yang masih 0 yang diisi.
        DB::table('payment_entries')
            ->where('base_paid_amount', 0)
            ->where('paid_amount', '>', 0)
            ->update(['base_paid_amount' => DB::raw('ROUND(paid_amount * COALESCE(NULLIF(exchange_rate, 0), 1), 2)')]);
    }

    public function down(): void {
        // Nilai turunan; tidak dikembalikan ke 0.
    }
};
