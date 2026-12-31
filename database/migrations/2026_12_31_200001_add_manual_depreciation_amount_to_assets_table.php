<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void {
        Schema::table('assets', function (Blueprint $table): void {
            $table->decimal('manual_depreciation_amount', 15, 2)->nullable()->after('rate_of_depreciation');
        });

        // Tarif sekarang persen per tahun; sebelumnya per periode, dan bisa berupa pecahan (0.20 = 20%). Dikonversi supaya
        // hitungan berikutnya sama; jadwal yang sudah dibuat tidak diubah.
        foreach (DB::table('assets')->where('rate_of_depreciation', '>', 0)->orderBy('id')->get(['id', 'rate_of_depreciation', 'frequency_of_depreciation']) as $asset) {
            $rate      = (float) $asset->rate_of_depreciation;
            $perPeriod = $rate < 1 ? $rate * 100 : $rate;
            $frequency = (int) $asset->frequency_of_depreciation ?: 12;
            DB::table('assets')->where('id', $asset->id)->update(['rate_of_depreciation' => round(min(100, $perPeriod * 12 / $frequency), 2)]);
        }

        // `down` melebarkan kolomnya; kembalikan presisi semula.
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('assets', fn (Blueprint $table) => $table->decimal('rate_of_depreciation', 5, 2)->nullable()->change());
        }

        // Aset dari pembelian yang dibuat tanpa kategori memegang default `false` walau kategorinya menyusut.
        DB::table('assets')->where('is_depreciable', false)->where('ownership_type', 'company')
            ->where(fn ($query) => $query->whereNotNull('purchase_receipt_id')->orWhereNotNull('purchase_invoice_id'))
            ->whereJsonContains('status', 'draft')
            ->whereIn('asset_category_id', DB::table('asset_categories')->where('non_depreciable_category', false)->select('id'))
            ->update(['is_depreciable' => true]);
    }

    public function down(): void {
        // Balik ke tarif per periode dalam bentuk pecahan (arti lamanya), supaya `up` berikutnya tidak mengalikan lagi.
        // 100% tetap 100. Tarif yang dipotong di `up` tidak bisa dikembalikan. Kolom dilebarkan dulu (SQLite tidak membatasi
        // presisi, dan membangun ulang tabelnya merusak view laporan).
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('assets', fn (Blueprint $table) => $table->decimal('rate_of_depreciation', 11, 8)->nullable()->change());
        }
        foreach (DB::table('assets')->where('rate_of_depreciation', '>', 0)->orderBy('id')->get(['id', 'rate_of_depreciation', 'frequency_of_depreciation']) as $asset) {
            $perPeriod = min(100, (float) $asset->rate_of_depreciation * ((int) $asset->frequency_of_depreciation ?: 12) / 12);
            DB::table('assets')->where('id', $asset->id)->update(['rate_of_depreciation' => $perPeriod < 100 ? round($perPeriod / 100, 8) : 100]);
        }

        Schema::table('assets', function (Blueprint $table): void {
            $table->dropColumn('manual_depreciation_amount');
        });
    }
};
