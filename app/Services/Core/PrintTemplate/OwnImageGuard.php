<?php

namespace App\Services\Core\PrintTemplate;

use Illuminate\Validation\ValidationException;

/**
 * Gambar pada isian editor hanya boleh dari alamat aplikasi sendiri (`APP_URL` atau path relatif, termasuk unggahan).
 * Ditolak dengan galat validasi, bukan dibuang diam-diam (keputusan pemilik produk 28 Desember 2026). Diperiksa atas
 * isian mentah, sebelum sanitizer. Pasangan di browser: `resources/js/lib/imageSource.js`.
 */
final class OwnImageGuard {
    /** Fungsi CSS yang memuat gambar atau sumber lain. */
    private const CSS_LOADERS = '/url\(|image-set\(|image\(|cross-fade\(|src\(|@import/';

    /**
     * @param  mixed  $html  isi HTML mentah
     * @param  mixed  $json  JSON editor mentah (array atau string JSON)
     * @param  bool  $checkStyle  tolak juga `style` yang memuat sumber; false bila sanitizer profil itu sudah membuangnya
     *
     * @throws ValidationException
     */
    public static function assert(string $field, mixed $html, mixed $json, bool $checkStyle = true): void {
        $json = \is_string($json) ? json_decode($json, true) : $json;
        if ((\is_string($html) && ! self::htmlAllowed($html, $checkStyle)) || (\is_array($json) && ! self::jsonAllowed($json))) {
            throw ValidationException::withMessages([$field => __('validation.own_image')]);
        }
    }

    public static function allows(mixed $src): bool {
        if ($src === null || $src === '') {
            return true;
        }
        if (! \is_string($src)) {
            return false;
        }
        $src = trim($src);
        // Browser membaca `\` sebagai `/` dan membuang tab/baris baru, jadi keduanya tidak diterima.
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $src) || str_starts_with($src, '//')) {
            return false;
        }
        if (! preg_match('/^[a-z][a-z0-9+.\-]*:/i', $src)) {
            return true;
        }
        // Host dicocokkan utuh dengan `APP_URL`, bukan header Host yang bisa dikirim sembarang.
        $app = parse_url((string) config('app.url'));
        $own = strtolower(($app['host'] ?? '') . (isset($app['port']) ? ':' . $app['port'] : ''));

        return $own !== '' && preg_match('~^https?://([^/?#]*)~i', $src, $match) === 1 && strtolower($match[1]) === $own;
    }

    private static function htmlAllowed(string $html, bool $checkStyle): bool {
        if (trim($html) === '') {
            return true;
        }
        // Isi komentar ikut diperiksa: klien surel tertentu merender komentar bersyarat.
        $html = str_replace(['<!--', '-->'], ' ', $html);
        $dom  = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        foreach ($dom->getElementsByTagName('*') as $element) {
            $tag = strtolower($element->nodeName);
            if ($tag === 'base' || ($checkStyle && $tag === 'style' && self::loads($element->textContent))) {
                return false;
            }
            // Pengalihan otomatis, dan animasi SVG yang mengganti `href` sesudah halaman tampil.
            if (($tag === 'meta' && strtolower(trim($element->getAttribute('http-equiv'))) === 'refresh')
                || (\in_array($tag, ['set', 'animate'], true) && \in_array(strtolower(trim($element->getAttribute('attributename'))), ['href', 'xlink:href'], true))
                || ($element->hasAttribute('srcdoc') && ! self::htmlAllowed($element->getAttribute('srcdoc'), $checkStyle))) {
                return false;
            }
            foreach ($element->attributes as $attribute) {
                $name  = strtolower($attribute->nodeName);
                $value = (string) $attribute->nodeValue;
                $isUrl = \in_array($name, ['src', 'poster', 'background', 'data', 'lowsrc', 'dynsrc'], true)
                    || (\in_array($name, ['href', 'xlink:href'], true) && ! \in_array($tag, ['a', 'area'], true));
                if (($isUrl && ! self::allows($value)) || (\in_array($name, ['srcset', 'imagesrcset'], true) && $value !== '')) {
                    return false;
                }
                // `style` dan atribut SVG (`fill`, `filter`, ...) yang memuat sumber.
                if ($checkStyle && ! $isUrl && ($name === 'style' || str_contains($value, '(')) && ! \in_array($name, ['href', 'alt', 'title'], true) && self::loads($value)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function loads(string $css): bool {
        // `url(#id)` menunjuk bagian dokumen yang sama.
        return preg_match(self::CSS_LOADERS, (string) preg_replace('/url\(\s*["\']?#[^)]*\)/', '', self::plainCss($css))) === 1;
    }

    /** @param  array<mixed>  $node */
    private static function jsonAllowed(array $node): bool {
        foreach ($node as $key => $value) {
            if (($key === 'src' || $key === 'poster') && ! self::allows($value)) {
                return false;
            }
            if (\in_array($key, ['srcset', 'imagesrcset'], true) && $value !== null && $value !== '') {
                return false;
            }
            if (\is_array($value) && ! self::jsonAllowed($value)) {
                return false;
            }
        }

        return true;
    }

    private static function plainCss(string $css): string {
        $css = (string) preg_replace_callback(
            '/\\\\(?:([0-9a-f]{1,6})\s?|(.))/is',
            fn (array $match) => isset($match[2]) ? $match[2] : (string) mb_chr(min(hexdec($match[1]), 0x10FFFF), 'UTF-8'),
            $css,
        );

        return strtolower($css);
    }
}
