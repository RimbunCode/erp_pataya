<?php

namespace Tests\Feature\Core;

use FilesystemIterator;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Kunci terjemahan: lang/id dan lang/en sejajar, dan setiap kunci literal di kode ada. Kunci yang dirangkai dengan
 * variabel tidak diperiksa.
 */
class LangKeysTest extends TestCase {
    /** Berkas yang kuncinya dirangkai lewat pembungkus `t` sendiri, atau komponen yang tidak dipakai halaman mana pun. */
    private const SKIPPED = ['DefaultRulesSettings.jsx', 'FilterItem.jsx'];

    /** @return array<string, mixed> */
    private function keys(string $locale): array {
        $out  = [];
        $base = lang_path($locale) . '/';
        foreach ($this->files(rtrim($base, '/')) as $path) {
            $prefix = str_replace('/', '.', substr($path, \strlen($base), -4));
            foreach (Arr::dot(require $path) as $key => $value) {
                $out["{$prefix}.{$key}"] = $value;
            }
        }

        return $out;
    }

    /** @return iterable<string> */
    private function files(string $dir): iterable {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            yield $file->getPathname();
        }
    }

    #[Test]
    public function lang_id_dan_en_punya_kunci_yang_sama(): void {
        $id = $this->keys('id');
        $en = $this->keys('en');

        $this->assertSame([], array_keys(array_diff_key($en, $id)), 'Kunci hilang di lang/id');
        $this->assertSame([], array_keys(array_diff_key($id, $en)), 'Kunci hilang di lang/en');
    }

    #[Test]
    public function kunci_literal_di_kode_ada_di_lang(): void {
        // Semua awalan kunci, supaya `t()` yang mengambil satu grup juga dianggap ada.
        $known = [];
        foreach (array_keys($this->keys('id')) as $key) {
            $parts = explode('.', $key);
            for ($i = \count($parts); $i > 1; $i--) {
                $known[implode('.', \array_slice($parts, 0, $i))] = true;
            }
        }

        $patterns = [
            resource_path('js') => "/(?:(?<![a-zA-Z0-9_.])(?:t|trans)\\(\\s*|titleTrans:\\s*)[\"'`]([a-zA-Z0-9_]+(?:\\.[a-zA-Z0-9_]+)+)[\"'`]\\s*[,)}]/",
            app_path()          => "/(?:'titleTrans'\\s*=>\\s*|\\b__\\()'([a-zA-Z0-9_]+(?:[.\\/][a-zA-Z0-9_]+)+)'/",
        ];
        $missing = [];
        foreach ($patterns as $dir => $pattern) {
            foreach ($this->files($dir) as $path) {
                if (! preg_match('/\.(jsx?|php)$/', $path) || str_contains($path, '.test.') || \in_array(basename($path), self::SKIPPED, true)) {
                    continue;
                }
                preg_match_all($pattern, file_get_contents($path), $matches);
                foreach ($matches[1] as $key) {
                    if (! isset($known[str_replace('/', '.', $key)])) {
                        $missing[$key] = basename($path);
                    }
                }
            }
        }

        $this->assertSame([], $missing);
    }

    /** Di server, folder lang harus ditulis dengan garis miring (`core/form.system`); dengan titik kuncinya tampil mentah. */
    #[Test]
    public function kunci_di_server_menghasilkan_teks(): void {
        $missing = [];
        foreach ($this->files(app_path()) as $path) {
            preg_match_all("/\\b(?:__|trans|trans_choice)\\(\\s*'([a-zA-Z0-9_\\/]+(?:\\.[a-zA-Z0-9_]+)+)'\\s*[,)]/", file_get_contents($path), $matches);
            foreach ($matches[1] as $key) {
                if (! trans()->hasForLocale($key, 'id')) {
                    $missing[$key] = basename($path);
                }
            }
        }

        $this->assertSame([], $missing);
    }
}
