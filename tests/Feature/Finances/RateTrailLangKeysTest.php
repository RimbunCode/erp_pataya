<?php

namespace Tests\Feature\Finances;

use App\Models\Finances\ExchangeRate;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Kunci terjemahan yang dipakai `RateTrail` (kotak Nilai Tukar Payment Entry) harus ada di id dan en; tes RTL
 * memakai `t` tiruan sehingga salah ketik kunci tidak ketahuan di sana.
 */
class RateTrailLangKeysTest extends TestCase {
    /**
     * @return array<string, array{string}>
     */
    public static function locales(): array {
        return ['id' => ['id'], 'en' => ['en']];
    }

    #[DataProvider('locales')]
    public function test_rate_trail_keys_exist(string $locale): void {
        $has = function (string $file, string $path) use ($locale): bool {
            $lines = require lang_path("{$locale}/finances/{$file}.php");

            return \array_key_exists($path, Arr::dot($lines));
        };

        $this->assertTrue($has('paymentAllocation', 'ui.rate.source_options.manual_input'));
        foreach (ExchangeRate::SOURCES as $source) {
            $this->assertTrue($has('exchangeRate', "columns.source.options.{$source}"), "source {$source}");
        }
        foreach (['spot', 'transaction', 'closing', 'contract', 'historical'] as $type) {
            $this->assertTrue($has('exchangeRate', "columns.rate_type.options.{$type}"), "type {$type}");
        }
    }
}
