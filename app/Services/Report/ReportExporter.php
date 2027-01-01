<?php

namespace App\Services\Report;

use App\Models\Model;
use App\Services\Core\LocaleNumberFormat;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Report\Export\ExportText;
use App\Services\Report\Export\ExportValue;
use App\Services\Report\Export\TemporaryExportFile;
use Carbon\CarbonImmutable;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Export laporan ke PDF dan CSV (spec modul-laporan, Req 7).
 *
 * PDF memakai dompdf, mesin yang sudah dipakai PdfExportService sebagai cadangan, tanpa
 * dependensi baru. CSV memakai fputcsv bawaan PHP. Kedua format memuat nama laporan, filter
 * aktif, dan waktu pembuatan di bagian atas (Req 7.3), serta seluruh baris hasil filter (Req 7.2).
 */
final class ReportExporter {
    /** dompdf menahan seluruh isi di memori: sekitar 0,3 sampai 0,45 MB per baris (diukur 1 Januari 2027). */
    private const string PDF_MEMORY = '512M';

    /** Detik. */
    private const int PDF_TIME_LIMIT = 120;

    /** Baris per tabel di PDF. Satu tabel besar disalin dompdf tiap ganti halaman, jadi memorinya naik jauh lebih cepat. */
    private const int PDF_TABLE_ROWS = 50;

    /** Lebar isi halaman A4 mendatar (margin 34 pt) dan ukuran huruf, dalam pt; sama dengan `reports/export.blade.php`. */
    private const float PDF_CONTENT_WIDTH = 773.0;

    private const float PDF_MARGIN        = 34.0;
    private const float PDF_FONT_SIZE     = 6.75;
    private const float PDF_MIN_FONT_SIZE = 4.0;

    /** Padding dan garis per sel. */
    private const float PDF_CELL_SPACING = 7.0;

    /** Kata yang lebih lebar dari ini (kelipatan ukuran huruf) boleh dipotong. */
    private const float PDF_LONGEST_WORD = 20.0;

    private ?string $companyTimezone = null;

    /**
     * @param  array<string, string>  $filterSummary
     * @param  array<string, int|float|ExportValue>  $kpi  label KPI => nilai
     * @param  Collection<int, Model>  $rows
     */
    public function csv(ReportDefinition $definition, array $filterSummary, array $kpi, Collection $rows): string {
        // Ditulis ke memori, bukan streamDownload: response streaming tidak mendukung withCookie()
        // yang dipakai LanguageMiddleware.
        $out = fopen('php://temp', 'w+');
        $this->writeCsv($out, $definition, $filterSummary, $kpi, $rows);

        rewind($out);
        $content = stream_get_contents($out);
        fclose($out);

        return $content;
    }

    /**
     * Sama dengan `csv()`, tetapi ditulis baris demi baris ke berkas sementara tanpa menahan isinya di memori; untuk
     * laporan yang barisnya dibaca per potongan. Pemanggil bertanggung jawab menghapus berkasnya.
     *
     * @param  array<string, string>  $filterSummary
     * @param  array<string, int|float|ExportValue>  $kpi
     * @param  iterable<object>  $rows
     * @param  list<string>  $notes  keterangan di bawah baris filter
     */
    public function csvFile(ReportDefinition $definition, array $filterSummary, array $kpi, iterable $rows, array $notes = []): string {
        $path = TemporaryExportFile::create();
        $out  = fopen($path, 'w');

        try {
            $this->writeCsv($out, $definition, $filterSummary, $kpi, $rows, $notes);
        } catch (\Throwable $e) {
            fclose($out);
            unlink($path);

            throw $e;
        }
        fclose($out);

        return $path;
    }

    /**
     * @param  array<string, string>  $filterSummary
     * @param  array<string, int|float|ExportValue>  $kpi  label KPI => nilai
     * @param  Collection<int, Model>  $rows
     * @param  list<string>  $notes  banner dan hasil pemeriksaan konsistensi laporan
     */
    public function pdf(ReportDefinition $definition, array $filterSummary, array $kpi, Collection $rows, array $notes = []): string {
        $memory = ini_parse_quantity((string) \ini_get('memory_limit'));
        if ($memory > 0 && $memory < ini_parse_quantity(self::PDF_MEMORY)) {
            ini_set('memory_limit', self::PDF_MEMORY);
        }
        // Batas 0 (CLI, worker antrean) tetap tanpa batas.
        $timeLimit = (int) \ini_get('max_execution_time');
        if ($timeLimit > 0 && $timeLimit < self::PDF_TIME_LIMIT) {
            set_time_limit(self::PDF_TIME_LIMIT);
        }

        $instants = $this->columnsOfType($definition, 'datetime');
        $numbers  = $this->columnsOfType($definition, 'numeric', 'number', 'currency');
        $cells    = $rows->map(fn ($row) => $this->cells($definition, $row, csv: false, instants: $instants, numbers: $numbers))->all();
        $options  = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsHtml5ParserEnabled(true);

        $dompdf = new Dompdf($options);
        $layout = $this->pdfLayout($dompdf->getFontMetrics(), array_values($definition->columns), $cells);
        $dompdf->loadHtml(view('reports.export', [
            'title'       => $definition->title,
            'generatedAt' => $this->companyNow()->format('d-m-Y H:i'),
            'filter'      => $this->filterText($filterSummary),
            'notes'       => $notes,
            'kpi'         => collect($kpi)->map(fn ($value) => $value instanceof ExportValue ? $value->forExport(false) : (is_int($value) ? (string) $value : $this->number((float) $value)))->all(),
            'columns'     => array_values($definition->columns),
            'layout'      => $layout,
            'rows'        => $cells,
            'tableRows'   => self::PDF_TABLE_ROWS,
        ])->render());
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        $this->drawPdfHeader($dompdf->getCanvas(), $layout);

        return $dompdf->output();
    }

    /**
     * Lebar kolom (persen), ukuran huruf, dan tinggi judul tabel (pt). Lebarnya sama untuk semua potongan tabel, dan tiap
     * kolom memuat kata terpanjangnya supaya angka tidak terpotong; bila tidak cukup, hurufnya dikecilkan.
     *
     * @param  list<string>  $columns
     * @param  list<list<string|int|float|null>>  $rows
     * @return array{widths: list<float>, fontSize: float, lineHeight: float, headerHeight: float, header: list<list<string>>}
     */
    private function pdfLayout(FontMetrics $metrics, array $columns, array $rows): array {
        $regular = $metrics->getFont('DejaVu Sans');
        $bold    = $metrics->getFont('DejaVu Sans', 'bold');
        $words   = static fn (string $text): array => preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $minimum = $extra = [];
        foreach ($columns as $index => $label) {
            $texts = array_unique(array_map(strval(...), array_column($rows, $index)));
            $width = static fn (array $items, string $font): float => max([0.0, ...array_map(static fn (string $text): float => $metrics->getTextWidth($text, $font, 1), array_values($items))]);

            $minimum[] = min(self::PDF_LONGEST_WORD, max(1.0, $width($words($label), $bold), $width(array_unique(array_merge([], ...array_map($words, $texts))), $regular)));
            $extra[]   = max(0.0, min(self::PDF_LONGEST_WORD, max($width([$label], $bold), $width($texts, $regular))) - end($minimum));
        }

        $available = self::PDF_CONTENT_WIDTH - \count($columns) * self::PDF_CELL_SPACING;
        $fontSize  = max(self::PDF_MIN_FONT_SIZE, min(self::PDF_FONT_SIZE, $available / array_sum($minimum)));
        $spare     = max(0.0, $available / $fontSize - array_sum($minimum));
        // Sisa lebar untuk kolom yang isinya masih terlipat, atau dibagi menurut lebarnya bila semua sudah muat.
        $share  = array_sum($extra) > 0 ? $extra : $minimum;
        $widths = array_map(static fn (float $base, float $weight): float => $base + $spare * $weight / array_sum($share), $minimum, $share);

        $header = [];
        foreach ($columns as $index => $label) {
            $lines = [''];
            foreach ($words($label) as $word) {
                $joined = trim(end($lines) . ' ' . $word);
                if (end($lines) !== '' && $metrics->getTextWidth($joined, $bold, 1) > $widths[$index]) {
                    $lines[] = $word;
                } else {
                    $lines[array_key_last($lines)] = $joined;
                }
            }
            $header[] = $lines;
        }

        // dompdf mengalikan `line-height: 1.2` dengan tinggi huruf.
        $lineHeight = 1.2 * $metrics->getFontHeight($bold, $fontSize);
        $total      = array_sum($widths) * $fontSize + \count($columns) * self::PDF_CELL_SPACING;

        return [
            'widths'     => array_map(static fn (float $width): float => round(($width * $fontSize + self::PDF_CELL_SPACING) / $total * 100, 3), $widths),
            'fontSize'   => round($fontSize, 2),
            'lineHeight' => $lineHeight,
            // Ditambah padding atas bawah dan satu garis.
            'headerHeight' => round(max(array_map(\count(...), $header)) * $lineHeight + 5.25, 2),
            'header'       => $header,
        ];
    }

    /**
     * Judul tabel di atas halaman kedua dan seterusnya, di luar alur dokumen: `<thead>` berulang di tengah halaman karena
     * tabelnya dipecah, dan `position: fixed` disalin dompdf ke tiap halaman (1.000 baris: 36 detik, bukan 21).
     *
     * @param  array{widths: list<float>, fontSize: float, lineHeight: float, headerHeight: float, header: list<list<string>>}  $layout
     */
    private function drawPdfHeader(Canvas $canvas, array $layout): void {
        $canvas->page_script(static function (int $page, int $pages, Canvas $canvas, FontMetrics $metrics) use ($layout): void {
            if ($page === 1) {
                return;
            }
            $font  = $metrics->getFont('DejaVu Sans', 'bold');
            $left  = $top = self::PDF_MARGIN;
            $width = $canvas->get_width() - 2 * self::PDF_MARGIN;
            foreach ($layout['header'] as $index => $lines) {
                $cell = $width * $layout['widths'][$index] / 100;
                $canvas->filled_rectangle($left, $top, $cell, $layout['headerHeight'], [0.933, 0.933, 0.933]);
                $canvas->rectangle($left, $top, $cell, $layout['headerHeight'], [0.6, 0.6, 0.6], 0.75);
                foreach ($lines as $row => $line) {
                    $canvas->text($left + 3.4, $top + 2.6 + $row * $layout['lineHeight'], $line, $font, $layout['fontSize'], [0.067, 0.067, 0.067]);
                }
                $left += $cell;
            }
        });
    }

    public function filename(ReportDefinition $definition, string $extension): string {
        return Str::slug($definition->key) . '-' . $this->companyNow()->format('Ymd-His') . '.' . $extension;
    }

    /**
     * @param  resource  $out
     * @param  array<string, string>  $filterSummary
     * @param  array<string, int|float|ExportValue>  $kpi
     * @param  iterable<object>  $rows
     * @param  list<string>  $notes
     */
    private function writeCsv($out, ReportDefinition $definition, array $filterSummary, array $kpi, iterable $rows, array $notes = []): void {
        // BOM supaya Excel membaca UTF-8 dengan benar.
        fwrite($out, "\xEF\xBB\xBF");

        self::putCsv($out, [$definition->title]);
        self::putCsv($out, [__('report.export.generated_at'), $this->companyNow()->format('d-m-Y H:i')]);
        self::putCsv($out, [__('report.export.filter'), $this->filterText($filterSummary)]);
        foreach ($notes as $note) {
            self::putCsv($out, [$note]);
        }
        self::putCsv($out, []);

        // Baris KPI di atas header tabel (Req 7.6).
        foreach ($kpi as $label => $value) {
            self::putCsv($out, [$label, $value instanceof ExportValue ? $value->forExport(true) : (is_float($value) ? number_format($value, 2, '.', '') : $value)]);
        }
        self::putCsv($out, []);

        self::putCsv($out, array_values($definition->columns));
        $instants = $this->columnsOfType($definition, 'datetime');
        $numbers  = $this->columnsOfType($definition, 'numeric', 'number', 'currency');
        foreach ($rows as $row) {
            self::putCsv($out, $this->cells($definition, $row, csv: true, instants: $instants, numbers: $numbers));
        }
    }

    /**
     * Aturan kutip standar (RFC 4180): tanda kutip digandakan dan tidak ada karakter escape, supaya Excel dan LibreOffice
     * membaca isi sel sama persis.
     *
     * @param  resource  $out
     * @param  list<mixed>  $fields
     */
    private static function putCsv($out, array $fields): void {
        fputcsv($out, $fields, escape: '');
    }

    /**
     * Kolom model baris menurut tipe. Baris view tidak ber-cast, jadi nilai instan dan desimal bisa tiba sebagai string.
     *
     * @return list<string>
     */
    private function columnsOfType(ReportDefinition $definition, string ...$types): array {
        return collect($definition->rowModel::getColumns(1))->whereIn('type', $types)->pluck('name')->values()->all();
    }

    /**
     * @param  object  $row
     * @param  list<string>  $instants
     * @param  list<string>  $numbers
     * @return list<string>
     */
    private function cells(ReportDefinition $definition, $row, bool $csv, array $instants, array $numbers): array {
        $cells = [];
        foreach (array_keys($definition->columns) as $field) {
            $value = $row->{$field};
            // Instan ditulis menurut zona waktu perusahaan; kolom tanggal saja (cast `date`) tidak digeser.
            if ($value instanceof \DateTimeInterface
                && ! (method_exists($row, 'getCasts') && \in_array($row->getCasts()[$field] ?? null, ['date', 'immutable_date'], true))) {
                $value = CarbonImmutable::instance($value)->setTimezone($this->companyTimezone());
            }
            // String instan (zona penyimpanan) dari view; string tanggal saja tidak cocok dan dibiarkan.
            if (\is_string($value) && \in_array($field, $instants, true) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1) {
                $value = CarbonImmutable::parse($value, (string) config('app.timezone'))->setTimezone($this->companyTimezone())->format('d-m-Y H:i');
            }
            $cells[] = $this->cell($value, $csv, \in_array($field, $numbers, true));
        }

        return $cells;
    }

    private function companyTimezone(): string {
        return $this->companyTimezone ??= app(FiscalPeriodService::class)->companyTimezone();
    }

    private function companyNow(): CarbonImmutable {
        return CarbonImmutable::now($this->companyTimezone());
    }

    private function cell(mixed $value, bool $csv, bool $numberColumn): string {
        if ($value instanceof ExportValue) {
            return $value->forExport($csv);
        }
        if ($value === null) {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d-m-Y H:i');
        }
        if (is_int($value)) {
            return (string) $value;
        }
        // String bertitik hanya angka bila kolomnya angka: kode barang `001.125` tetap teks.
        if (is_float($value) || ($numberColumn && is_string($value) && is_numeric($value) && str_contains($value, '.'))) {
            return $csv ? number_format((float) $value, 2, '.', '') : $this->number((float) $value);
        }

        $text = (string) $value;
        // CSV: teks bukan angka yang diawali karakter rumus dinetralkan (aturan sama dengan ExportText); angka (termasuk negatif) tetap.
        if ($csv && ! is_numeric($text)) {
            return (new ExportText($text))->forExport(true);
        }

        return $text;
    }

    private function number(float $value): string {
        return LocaleNumberFormat::format($value, 2);
    }

    /**
     * @param  array<string, string>  $filterSummary
     */
    private function filterText(array $filterSummary): string {
        if ($filterSummary === []) {
            return __('report.issue.no_filter');
        }

        $parts = [];
        foreach ($filterSummary as $label => $value) {
            $parts[] = "{$label}: {$value}";
        }

        return implode('; ', $parts);
    }
}
