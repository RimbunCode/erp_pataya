<?php

namespace App\Services\Report\Export;

/**
 * Nilai sel ekspor yang sudah tahu cara menuliskan dirinya, sehingga `ReportExporter` tidak menebaknya dari isi string
 * (nomor akun `1251.1` bukan angka) dan uang tidak lewat `float`.
 */
interface ExportValue {
    public function forExport(bool $csv): string;
}
