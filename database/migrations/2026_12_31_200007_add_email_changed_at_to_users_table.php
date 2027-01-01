<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Penanda email yang diganti, supaya alamat baru diverifikasi ulang sebelum dipakai sebagai bukti identitas. */
return new class extends Migration
{
    public function up(): void {
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('email_changed_at')->nullable());
    }

    public function down(): void {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('email_changed_at'));
    }
};
