<?php

namespace App\Services\Core\PrintTemplate;

/**
 * Penyaring isi atribut `style`: semua properti boleh kecuali `font-family` dan shorthand `font`; deklarasi yang memuat
 * `url()`, fungsi pemuat gambar atau sumber lain (`image-set()`, `image()`, `cross-fade()`, `element()`, `src()`),
 * `expression()`, `@import`, atau `-moz-binding` dibuang. Pemeriksaan dilakukan atas bentuk yang sudah dibuang
 * komentarnya dan di-decode escape-nya, jadi penyamaran lewat `\75 rl(` atau komentar tidak lolos.
 */
final class InlineStyleFilter {
    private const FORBIDDEN = ['url(', 'image-set(', 'image(', 'cross-fade(', 'element(', 'src(', 'expression(', '@import', '-moz-binding'];

    public static function filter(string $style): string {
        // Baris baru mentah memutus string CSS di browser; jadikan spasi supaya scanner membaca hal yang sama.
        $style = str_replace(["\r", "\n", "\f"], ' ', $style);
        $kept  = [];
        foreach (self::declarations($style) as $declaration) {
            $plain = self::normalize($declaration);
            if (! str_contains($plain, ':') || preg_match('/[{}<>]/', $plain)) {
                continue;
            }
            if (\in_array(trim(strstr($plain, ':', true)), ['font', 'font-family'], true)) {
                continue;
            }
            // Diperiksa dengan dan tanpa komentar: `/*` di dalam string bukan komentar bagi browser.
            $withComments = self::normalize($declaration, stripComments: false);
            foreach (self::FORBIDDEN as $forbidden) {
                if (str_contains($plain, $forbidden) || str_contains($withComments, $forbidden)) {
                    continue 2;
                }
            }
            $kept[] = trim($declaration);
        }

        return implode('; ', $kept);
    }

    /**
     * Pisahkan di `;` yang berada di luar string, kurung, dan komentar. Bila ada string, kurung, atau komentar yang tidak
     * tertutup, potongan terakhirnya dibuang karena batasnya tidak bisa dipastikan.
     *
     * @return list<string>
     */
    private static function declarations(string $style): array {
        $parts  = [''];
        $quote  = null;
        $depth  = 0;
        $length = \strlen($style);
        for ($i = 0; $i < $length; $i++) {
            $char = $style[$i];
            if ($char === '\\') {
                $char .= $style[++$i] ?? '';
            } elseif ($quote !== null) {
                $quote = $char === $quote ? null : $quote;
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '/' && ($style[$i + 1] ?? '') === '*') {
                $end = strpos($style, '*/', $i + 2);
                if ($end === false) {
                    $depth++;
                    break;
                }
                $char = substr($style, $i, $end + 2 - $i);
                $i    = $end + 1;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === ';' && $depth === 0) {
                $parts[] = '';

                continue;
            }
            $parts[\count($parts) - 1] .= $char;
        }
        if ($quote !== null || $depth !== 0) {
            array_pop($parts);
        }

        return array_values(array_filter($parts, fn (string $part) => trim($part) !== ''));
    }

    private static function normalize(string $css, bool $stripComments = true): string {
        if ($stripComments) {
            $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        }
        $css = (string) preg_replace_callback(
            '/\\\\(?:([0-9a-f]{1,6})\s?|(.))/is',
            fn (array $match) => isset($match[2]) ? $match[2] : (string) mb_chr(min(hexdec($match[1]), 0x10FFFF), 'UTF-8'),
            $css,
        );

        return strtolower((string) preg_replace('/[\x00-\x1F]/', '', $css));
    }
}
