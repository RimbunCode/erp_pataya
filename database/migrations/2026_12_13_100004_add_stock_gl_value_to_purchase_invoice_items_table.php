<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nilai jurnal stok per baris Purchase Invoice disimpan saat approve (keputusan pemilik produk, 13 Desember 2026), agar
 * retry posting memakai nilai yang benar-benar dinilai faktur ini (ALUR-1, baris receipt di luar PO, item bebas), bukan
 * dihitung ulang dari jumlah baris faktur. Kolom nullable: faktur yang disetujui sebelum perbaikan ini tidak di-backfill.
 * Tipe `double` mengikuti kolom nilai lain di proyek.
 *
 * Aman dijalankan ulang: kolom yang sudah ada dilewati; `down()` hanya menghapus bila kolomnya ada.
 */
return new class extends Migration
{
    private const string TABLE  = 'purchase_invoice_items';
    private const string COLUMN = 'stock_gl_value';

    public function up(): void {
        if (Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->double(self::COLUMN)->nullable();
        });
    }

    public function down(): void {
        if (! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropColumn(self::COLUMN);
        });
    }
};
