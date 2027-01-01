<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menyimpan cara isi diskon dokumen (`percentage`/`amount`, sama dengan termin pembayaran), 1 Januari 2027.
 */
return new class extends Migration
{
    private const array TABLES = ['sales_orders', 'purchase_orders', 'sales_invoices', 'purchase_invoices'];

    public function up(): void {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'discount_type')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->string('discount_type')->nullable()->after('discount_on');
                });
            }

            // Form membatasi ketikan persen 2 desimal, jadi persen yang lebih panjang adalah turunan dari nominal.
            DB::table($name)
                ->whereNotNull('discount_on')
                ->whereNull('discount_type')
                ->update(['discount_type' => DB::raw("CASE WHEN discount_rate > 0 AND ABS(discount_rate - ROUND(discount_rate, 2)) < 0.0000001 THEN 'percentage' ELSE 'amount' END")]);
        }
    }

    public function down(): void {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'discount_type')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropColumn('discount_type');
                });
            }
        }
    }
};
