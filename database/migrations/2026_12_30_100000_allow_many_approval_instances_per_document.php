<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Ajukan ulang dokumen yang ditolak membuat instance baru, riwayat penolakan tetap tersimpan (30 Desember 2026).
     * `open_marker` bernilai NULL untuk instance yang ditolak, dan NULL tidak dianggap kembar oleh unique index: jadi
     * satu dokumen tetap hanya boleh punya satu instance yang belum ditolak.
     */
    public function up(): void {
        Schema::table('approval_instances', function (Blueprint $table) {
            $table->dropUnique(['document_type', 'document_id']);
            $table->unsignedTinyInteger('open_marker')->nullable()->virtualAs("case when status = 'rejected' then null else 1 end");
            $table->unique(['document_type', 'document_id', 'open_marker'], 'approval_instances_open_document_unique');
        });
    }

    public function down(): void {
        Schema::table('approval_instances', function (Blueprint $table) {
            $table->dropUnique('approval_instances_open_document_unique');
            $table->dropColumn('open_marker');
            $table->unique(['document_type', 'document_id']);
        });
    }
};
