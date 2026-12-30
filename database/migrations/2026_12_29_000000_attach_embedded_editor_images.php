<?php

use App\Services\Core\EditorImages;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Isi ulang sekali jalan (keputusan pemilik produk 29 Desember 2026): gambar yang alamatnya sudah ada di isian editor
 * dilampirkan ke dokumennya, supaya tetap tampil setelah akses berkas mengikuti izin dokumen. Aman diulang.
 */
return new class extends Migration
{
    public function up(): void {
        Log::info('Isi ulang lampiran gambar editor', EditorImages::backfill());
    }

    public function down(): void {
        // Lampiran hasil isi ulang tidak bisa dibedakan dari yang dibuat pengguna; dibiarkan.
    }
};
