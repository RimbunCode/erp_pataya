<?php

namespace App\Services\Core\PrintTemplate;

/**
 * Alamat sumber daya seperti dibaca browser dan mesin PDF. Dipakai bersama oleh penjaga saat simpan
 * (`PrintTemplateGuard`) dan filter saat PDF dibuat (`PdfExportService`) supaya keduanya menilai hal yang sama.
 */
final class ResourceAddress {
    /** Atribut yang nilainya CSS (`style` dan atribut gaya SVG). */
    public const array CSS_ATTRIBUTES = [
        'style', 'fill', 'stroke', 'filter', 'mask', 'clip-path', 'cursor', 'marker', 'marker-start', 'marker-mid', 'marker-end',
    ];

    private const string LOADER = 'url\(|@import|image-set\(';

    /** Isi `data:` tidak dinilai (base64 bisa memuat `//`), tetapi tidak boleh menutupi pemuat sesudahnya. */
    private const string DATA = '~(["\'])data:(?:(?!\1|' . self::LOADER . ')[^\f])*+|data:(?:(?!' . self::LOADER . ')[^"\')\f])*+~i';

    /** `data:` bertipe selain gambar atau font: isinya bisa dokumen atau stylesheet yang memuat alamat lain. */
    private const string ACTIVE_DATA = 'data:(?:text|message|multipart|application/(?!(?:x-)?font|vnd\.ms-fontobject))';

    /** Alamat berskema, atau `//host` di awal alamat (sesudah kutip, kurung, atau pemisah `\f`). */
    private const string ADDRESS = <<<'REGEX'
        ~(?:(?:^|(?<=["'(\f]))//+(?=[^/?\#"')\f;,])
        |(?<![a-z0-9+.\-])(?:(?:https?|ftp|wss?|file):/*+|(?:javascript|vbscript):|[a-z][a-z0-9+.\-]*+://+)
        )[^/?\#"')\f;,]*~ix
        REGEX;

    /**
     * Alamat yang bisa dimuat dari CSS, sesudah escape dibuka. Alamat relatif dan isi `data:` yang aman tidak disebut.
     * `\f` adalah pemisah cabang templat: tiap potongannya dinilai sebagai alamat sendiri.
     *
     * @return list<string>|null null bila CSS tidak bisa dibaca
     */
    public static function inCss(string $css): ?array {
        $uncommented = preg_replace('#/\*.*?\*/#s', '', $css);
        if ($uncommented === null) {
            return null;
        }
        $addresses = [];
        // Dengan dan tanpa komentar: `/*` di dalam string bukan komentar bagi browser.
        foreach (array_unique([$css, $uncommented]) as $variant) {
            $plain = self::unescape($variant);
            foreach (array_unique([$plain, str_replace("\f", '', $plain)]) as $text) {
                preg_match_all('~(?<=["\'(\f])' . self::ACTIVE_DATA . '~i', $text, $active);
                // Stylesheet di dalam `data:` dibaca apa pun tipenya.
                if (preg_match('~@import(?:url\()?["\']?data:~i', $text) === 1) {
                    $addresses[] = 'data:text/css';
                }
                $text = preg_replace(self::DATA, '', $text);
                if ($text === null || preg_match_all(self::ADDRESS, $text, $found) === false) {
                    return null;
                }
                $addresses = [...$addresses, ...$active[0], ...$found[0]];
            }
        }

        return array_values(array_unique($addresses));
    }

    /** Semua escape CSS dibuka untuk dinilai, bukan untuk ditulis: hasilnya tanpa spasi dan dengan `\` menjadi `/`. */
    public static function unescape(string $css): string {
        $plain = (string) preg_replace_callback(
            '/\\\\(?:([0-9a-f]{1,6})(?:\r\n|[ \t\r\n])?|(\r\n|.))/is',
            static function (array $match): string {
                $char = ($match[2] ?? '') !== '' ? $match[2] : (mb_chr((int) hexdec($match[1]), 'UTF-8') ?: '');

                // Spasi dan karakter kontrol diabaikan di alamat; kutip dan kurung ber-escape bukan batas string.
                return preg_replace(['/[\x00-\x20]/', '/["\'()]/'], ['', '_'], $char);
            },
            $css,
        );

        return str_replace('\\', '/', (string) preg_replace('/[\x00-\x0B\x0D-\x20]+/', '', $plain));
    }

    /** Host aplikasi beserta port-nya bila bukan port bawaan: port lain di mesin yang sama bukan aplikasi ini. */
    public static function appHost(): ?string {
        $parts = parse_url((string) config('app.url'));
        $host  = \is_array($parts) ? ($parts['host'] ?? '') : '';
        $port  = $parts['port'] ?? null;

        $default = strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80;

        return $host === '' ? null : $host . ($port === null || $port === $default ? '' : ":{$port}");
    }

    /** Alamat yang menjalankan atau memuat isi lain. Browser mengabaikan spasi dan karakter kontrol di nama skema. */
    public static function isActive(string $url): bool {
        $compact = (string) preg_replace('/[\x00-\x20]+/', '', $url);

        return preg_match('~^(?:(?:javascript|vbscript|file):|' . self::ACTIVE_DATA . ')~i', $compact) === 1;
    }

    public static function isData(string $url): bool {
        return stripos((string) preg_replace('/[\x00-\x20]+/', '', $url), 'data:') === 0;
    }

    public static function isExternal(string $url, ?string $appHost): bool {
        $compact = str_replace('\\', '/', (string) preg_replace('/[\x00-\x20]+/', '', $url));
        // Hanya http dan https yang bisa menuju aplikasi sendiri; `file://localhost/...` membaca berkas mesin.
        if (preg_match('#^(?!https?:)(?:(?:ftp|wss?|file):|[a-z][a-z0-9+.\-]*://)#i', $compact) === 1) {
            return true;
        }
        // `http:/host` dan `http:host` tetap menuju host itu bila halaman asalnya berskema lain.
        if (preg_match('#^(?:https?:/*|//+)([^/?\#]*)#i', $compact, $match) !== 1) {
            return false;
        }
        $default = stripos($compact, 'https:') === 0 ? 443 : 80;
        $host    = (string) preg_replace("/^.*@|:(?:{$default})?$/", '', $match[1]);

        return $appHost === null || $host === '' || strcasecmp($host, $appHost) !== 0;
    }
}
