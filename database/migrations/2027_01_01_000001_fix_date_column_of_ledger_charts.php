<?php

use App\Models\Finances\GeneralLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Grafik buku besar bawaan memakai kolom `date` yang tidak ada di `general_ledgers`, jadi selalu kosong. */
return new class extends Migration
{
    public function up(): void {
        DB::table('charts')->where('model_class', GeneralLedger::class)->where('based_on', 'date')
            ->update(['based_on' => 'transaction_date', 'updated_at' => now()]);
    }

    /** Tidak dikembalikan: nilai lama tidak pernah menghasilkan data. */
    public function down(): void {}
};
