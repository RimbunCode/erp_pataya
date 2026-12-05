<?php

namespace App\Services\Report\Export;

/**
 * Teks apa adanya. Di CSV, teks yang diawali karakter rumus diberi tanda petik satu agar tidak dijalankan aplikasi
 * spreadsheet (isi seperti keterangan jurnal berasal dari pengguna).
 */
final class ExportText implements ExportValue {
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public function __construct(private readonly string $text) {}

    public function forExport(bool $csv): string {
        // Spasi indentasi diabaikan: sebagian aplikasi spreadsheet memangkasnya saat impor.
        $content = ltrim($this->text, ' ');

        return $csv && $content !== '' && \in_array($content[0], self::FORMULA_PREFIXES, true) ? "'" . $this->text : $this->text;
    }
}
