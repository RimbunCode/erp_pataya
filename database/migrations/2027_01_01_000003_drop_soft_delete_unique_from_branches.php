<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks unik ini tidak pernah mencegah nama ganda (`deleted_at` kosong tidak dianggap sama), tetapi menggagalkan
 * penghapusan dua cabang bernama sama pada detik yang sama.
 */
return new class extends Migration
{
    public function up(): void {
        Schema::table('branches', fn (Blueprint $table) => $table->dropUnique(['name', 'branchable_id', 'deleted_at']));
    }

    public function down(): void {
        Schema::table('branches', fn (Blueprint $table) => $table->unique(['name', 'branchable_id', 'deleted_at']));
    }
};
