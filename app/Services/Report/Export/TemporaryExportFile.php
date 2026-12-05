<?php

namespace App\Services\Report\Export;

/**
 * Berkas sementara untuk ekspor. Respons unduhan menghapusnya sesudah terkirim; pendaftaran shutdown ini jaring
 * pengaman bila proses berakhir lebih dulu (batas waktu atau memori) atau permintaan gagal sesudah berkasnya jadi.
 * Proses yang dimatikan paksa (SIGKILL, server mati) tetap meninggalkan berkasnya.
 */
final class TemporaryExportFile {
    public static function create(): string {
        $path = tempnam(sys_get_temp_dir(), 'report');

        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });

        return $path;
    }
}
