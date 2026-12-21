<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void {
        // Instalasi lama mungkin sudah punya nama ganda: jangan gagalkan deploy atau menghapus data. Aturan `unique` di
        // TaxRequest tetap berlaku; indeks dibuat setelah nama ganda dirapikan.
        $duplicates = DB::table('taxes')->select('name')->groupBy('name')->havingRaw('count(*) > 1')->pluck('name');
        if ($duplicates->isNotEmpty()) {
            Log::warning('Indeks unik taxes.name tidak dibuat karena ada nama ganda.', ['names' => $duplicates->all()]);

            return;
        }

        Schema::table('taxes', fn (Blueprint $table) => $table->unique('name', 'taxes_name_unique'));
    }

    public function down(): void {
        if (Schema::hasIndex('taxes', 'taxes_name_unique')) {
            Schema::table('taxes', fn (Blueprint $table) => $table->dropUnique('taxes_name_unique'));
        }
    }
};
