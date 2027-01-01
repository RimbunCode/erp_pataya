<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void {
        // Form menerima tempo sampai 3650 hari; tinyint hanya muat 255 (FIN-8).
        foreach (['payment_term_template_items', 'payment_terms'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedSmallInteger('credit_period')->default(0)->change();
            });
        }
    }

    public function down(): void {
        // Tidak disempitkan lagi: nilai di atas 255 akan terpotong.
    }
};
