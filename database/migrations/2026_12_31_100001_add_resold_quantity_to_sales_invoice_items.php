<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void {
        Schema::table('sales_invoice_items', function (Blueprint $table) {
            // Unit aset teretur yang ditandai terjual lagi oleh baris ini; dilepas persis sebesar ini saat dibatalkan.
            $table->double('resold_quantity')->default(0)->after('returned_quantity');
        });
    }

    public function down(): void {
        Schema::table('sales_invoice_items', function (Blueprint $table) {
            $table->dropColumn('resold_quantity');
        });
    }
};
