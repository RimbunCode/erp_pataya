<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indeks (status, created_at) untuk pemeriksaan antrean posting pra-penutupan periode (Finance Fase 6, Task 4):
     * `PostingQueueCheck` dan penanda kedaluwarsa putaran mencari baris `pending`/`failed` yang dibuat sesudah waktu tertentu
     * pada tabel yang terus bertambah. Aditif; tidak mengubah data.
     */
    public function up(): void {
        Schema::table('gl_posting_statuses', function (Blueprint $table) {
            $table->index(['status', 'created_at'], 'gl_posting_statuses_status_created_index');
        });
    }

    public function down(): void {
        Schema::table('gl_posting_statuses', function (Blueprint $table) {
            $table->dropIndex('gl_posting_statuses_status_created_index');
        });
    }
};
