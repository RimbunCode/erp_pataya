<?php

namespace App\Services\Report\Export;

/**
 * Teks apa adanya. Di CSV, teks yang diawali karakter rumus diberi tanda petik satu agar tidak dijalankan aplikasi
 * spreadsheet (isi seperti keterangan jurnal berasal dari pengguna).
 *
 * `$indent` adalah tingkat hierarki: CSV memakai dua spasi per tingkat; PDF memakai spasi tak terpisah, karena spasi
 * biasa dilipat di HTML.
 */
final class ExportText implements ExportValue {
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];
    private const NO_BREAK_SPACE   = "\u{00A0}";

    public function __construct(private readonly string $text, private readonly int $indent = 0) {}

    public function forExport(bool $csv): string {
        if (! $csv) {
            return str_repeat(self::NO_BREAK_SPACE, $this->indent * 4) . $this->text;
        }

        $text = str_repeat('  ', $this->indent) . $this->text;
        // Spasi indentasi diabaikan: sebagian aplikasi spreadsheet memangkasnya saat impor.
        $content = ltrim($text, ' ');

        return $content !== '' && \in_array($content[0], self::FORMULA_PREFIXES, true) ? "'" . $text : $text;
    }
}
