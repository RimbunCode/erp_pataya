<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Keputusan 32: urutan baris barang. Baris lama bernilai 0 sehingga tetap terurut menurut id. */
    private const TABLES = [
        'sales_order_items',
        'internal_order_items',
        'quotation_items',
        'sales_invoice_items',
        'delivery_note_items',
        'purchase_request_items',
        'purchase_order_items',
        'purchase_receipt_items',
        'purchase_invoice_items',
        'stock_entry_items',
        'work_order_items',
        'asset_service_consumed_items',
    ];

    public function up(): void {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unsignedInteger('position')->default(0));
        }
    }

    public function down(): void {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('position'));
        }
    }
};
