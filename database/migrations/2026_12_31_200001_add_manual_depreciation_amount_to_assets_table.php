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

        // Aset dari pembelian yang dibuat tanpa kategori memegang default `false` walau kategorinya menyusut.
        DB::table('assets')->where('is_depreciable', false)->where('ownership_type', 'company')
            ->where(fn ($query) => $query->whereNotNull('purchase_receipt_id')->orWhereNotNull('purchase_invoice_id'))
            ->whereJsonContains('status', 'draft')
            ->whereIn('asset_category_id', DB::table('asset_categories')->where('non_depreciable_category', false)->select('id'))
            ->update(['is_depreciable' => true]);
    }

    public function down(): void {
        Schema::table('assets', function (Blueprint $table): void {
            $table->dropColumn('manual_depreciation_amount');
        });
    }
};
