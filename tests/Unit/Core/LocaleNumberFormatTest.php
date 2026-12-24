<?php

namespace Tests\Unit\Core;

use App\Services\Core\LocaleNumberFormat;
use App\Services\Report\Export\ExportAmount;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Pemisah angka mengikuti bahasa pengguna, desimal mengikuti perusahaan (T-LANG-14). */
class LocaleNumberFormatTest extends TestCase {
    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function patterns(): array {
        return [
            'dua desimal'   => ['#.###,##', '#,###.##', '#.###,##'],
            'tanpa desimal' => ['#,###', '#,###', '#.###'],
            'pemisah Swiss' => ["#'###.##", '#,###.##', '#.###,##'],
            'tanpa ribuan'  => ['#.##', '#,###.##', '#.###,##'],
            'tiga desimal'  => ['#.###,###', '#,###.###', '#.###,###'],
            'tanpa pemisah' => ['####', '#,###', '#.###'],
        ];
    }

    #[DataProvider('patterns')]
    public function test_pattern_follows_the_language_and_keeps_the_company_decimals(string $company, string $en, string $id): void {
        $this->assertSame($en, LocaleNumberFormat::pattern($company, 'en'));
        $this->assertSame($id, LocaleNumberFormat::pattern($company, 'id'));
    }

    public function test_pdf_amounts_follow_the_language_and_csv_does_not(): void {
        foreach (['id' => '-1.234.567,50', 'en' => '-1,234,567.50'] as $locale => $expected) {
            app()->setLocale($locale);
            $this->assertSame($expected, (new ExportAmount('-1234567.5'))->forExport(false));
            $this->assertSame('-1234567.50', (new ExportAmount('-1234567.5'))->forExport(true));
            $this->assertSame($expected, LocaleNumberFormat::format(-1234567.5, 2));
        }
    }
}
