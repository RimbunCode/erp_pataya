<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'gl_posting_statuses_status_created_index';

    /**
     * Indeks (status, created_at) untuk pemeriksaan antrean posting pra-penutupan periode (Finance Fase 6, Task 4):
     * `PostingQueueCheck` dan penanda kedaluwarsa putaran mencari baris `pending`/`failed` yang dibuat sesudah waktu tertentu
     * pada tabel yang terus bertambah. Aditif; tidak mengubah data.
     */
    public function up(): void {
        if (Schema::hasIndex('gl_posting_statuses', self::INDEX)) {
            return;
        }

        Schema::table('gl_posting_statuses', function (Blueprint $table) {
            $table->index(['status', 'created_at'], self::INDEX);
        });
    }

    public function down(): void {
        if (! Schema::hasIndex('gl_posting_statuses', self::INDEX)) {
            return;
        }

        Schema::table('gl_posting_statuses', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
        });
    }
};
