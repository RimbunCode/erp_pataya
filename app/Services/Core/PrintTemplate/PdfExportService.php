<?php

namespace App\Services\Core\PrintTemplate;

use App\Models\Core\PrintTemplate;
use App\Models\User\User;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Converts rendered print-template HTML into a PDF file.
 *
 * Primary engine is wkhtmltopdf (external binary via Symfony Process),
 * chosen for its closer CSS/flexbox fidelity to the browser preview.
 * Falls back to dompdf (pure PHP) whenever the binary is missing, not
 * executable, or the process fails/times out — so PDF export keeps
 * working even if a shared-hosting provider revokes exec() later.
 */
class PdfExportService {
    protected string $unit;

    /**
     * Generate a PDF from already-rendered HTML.
     *
     * @param  string  $html  Full HTML document (including <head>/<style>) from
     *                        `PrintTemplateRenderService`.
     * @param  User|null  $user  pemicu cetak; menentukan gambar privat yang boleh disisipkan (cabang aktifnya: `$branchId`)
     */
    public function generate(string $html, PrintTemplate $template, ?User $user = null, ?string $branchId = null, ?Model $document = null): string {
        // Gambar unggahan hanya ditanam bila milik dokumen yang dicetak, template, atau kopnya (`OwnImageInliner`).
        $owners = [[PrintTemplate::class, $template->id], [PrintTemplate::class, $template->letter_head_id]];
        if ($document !== null) {
            $owners[] = [$document::class, $document->getKey()];
        }
        $html = $this->sanitizeRemoteUrls($html, new OwnImageInliner($user, $branchId, $owners));

        $pdf = $this->tryWkhtmltopdf($html, $template);

        if ($pdf !== null) {
            return $pdf;
        }

        Log::warning('PDF export: wkhtmltopdf unavailable or failed, falling back to dompdf', [
            'print_template_id' => $template->id,
        ]);

        return $this->fallbackDompdf($html, $template);
    }

    /**
     * Elements that load another document or change how addresses resolve. Nothing printable needs them, and a `data:`
     * document inside them would fetch its own resources out of reach of this filter. SVG animations can rewrite an
     * address after it was checked.
     */
    protected const EMBEDDING_ELEMENTS = ['iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'set', 'animate'];

    /** Embedding elements without content: an older parser may nest what follows them, so their children are kept. */
    protected const EMPTY_ELEMENTS = ['embed', 'base', 'set', 'animate'];

    /** Elements that read a `data:` address as a stylesheet or document, whatever its type says. */
    protected const DOCUMENT_REFERENCES = ['link', 'use'];

    /**
     * Attributes that may carry a fetchable URL, on any element.
     */
    protected const URL_ATTRIBUTES = [
        'src', 'href', 'data', 'poster', 'formaction', 'background', 'xlink:href',
    ];

    /**
     * Strip any URL that resolves outside the app's own origin from the HTML.
     *
     * The HTML is rendered on the server, but it carries user-written template
     * markup and document text. Without this, an attacker could embed a
     * remote URL (e.g. `<img src="http://169.254.169.254/...">`, a CSS
     * `background: url(...)`, or an internal service address) and have the
     * PDF engine — which runs server-side with server-side network access —
     * fetch it (SSRF). Only `data:` URIs and URLs on the application's own
     * origin (where letter head logos / uploaded files are served from) are
     * allowed through.
     *
     * Covers DOM attributes (src/href/data/poster/...) on every element and
     * CSS `url(...)`/`@import` inside `<style>` elements, inline `style="..."`
     * and SVG style attributes. This is the last check before the engine
     * runs, so it must not rely on what the save-time guard already refused.
     */
    protected function sanitizeRemoteUrls(string $html, ?OwnImageInliner $inliner = null): string {
        if (trim($html) === '') {
            return $html;
        }

        $appHost = ResourceAddress::appHost();

        $dom = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        // Gambar unggahan disisipkan sebagai `data:` sebelum disaring (lihat `OwnImageInliner`), untuk kedua renderer.
        $inliner ??= new OwnImageInliner(null, null, []);
        foreach ($dom->getElementsByTagName('img') as $image) {
            $data = $inliner->dataUri($image->getAttribute('src'));
            if ($data !== null) {
                $image->setAttribute('src', $data);
            }
        }

        foreach (self::EMBEDDING_ELEMENTS as $tag) {
            foreach (iterator_to_array($dom->getElementsByTagName($tag)) as $node) {
                while (\in_array($tag, self::EMPTY_ELEMENTS, true) && $node->firstChild !== null) {
                    $node->parentNode?->insertBefore($node->firstChild, $node);
                }
                $node->parentNode?->removeChild($node);
            }
        }

        foreach (iterator_to_array($dom->getElementsByTagName('style')) as $node) {
            $node->textContent = $this->sanitizeCssUrls($node->textContent, $appHost);
        }

        foreach (iterator_to_array((new \DOMXPath($dom))->query('//@*')) as $attribute) {
            $node = $attribute->ownerElement;
            $name = strtolower($attribute->nodeName);
            if (\in_array($name, ResourceAddress::CSS_ATTRIBUTES, true)) {
                $node->setAttribute($attribute->nodeName, $this->sanitizeCssUrls($attribute->value, $appHost));
            } elseif ($name === 'srcset' || \in_array($node->nodeName, self::DOCUMENT_REFERENCES, true) && ResourceAddress::isData($attribute->value) || $name === 'http-equiv' && strtolower(trim($attribute->value)) === 'refresh'
                || \in_array($name, self::URL_ATTRIBUTES, true) && ! $this->isAllowedResourceUrl($attribute->value, $appHost)) {
                $node->removeAttributeNode($attribute);
            }
        }

        return $dom->saveHTML() ?: $html;
    }

    /**
     * Strip disallowed resource references (`url()`, `@import`, `image-set()`) from a block of CSS, e.g. from a
     * `<style>` element or an inline `style=` attribute. Anything not resolving to `data:` or the app's own origin is
     * dropped rather than rewritten, since the surrounding declaration is not needed for layout to still render.
     * Comments are removed and escapes that can spell a function name or an address are decoded first.
     */
    protected function sanitizeCssUrls(string $css, ?string $appHost): string {
        $css = (string) preg_replace('#/\*.*?\*/#s', ' ', $css);
        // Hanya huruf, angka, dan tanda pembentuk fungsi/alamat; escape lain (mis. `\201C` pada `content`) dibiarkan.
        $css = (string) preg_replace_callback(
            '/\\\\(?:([0-9a-f]{1,6})[ \t\r\n]?|([g-z]))/i',
            static function (array $match): string {
                $char = ($match[2] ?? '') !== '' ? $match[2] : (mb_chr((int) hexdec($match[1]), 'UTF-8') ?: '');

                return preg_match('#^[a-z0-9@():./\-]$#i', $char) === 1 ? $char : $match[0];
            },
            $css,
        );
        $allowed = fn (string $url): bool => $this->isAllowedResourceUrl(str_replace('\\', '/', trim($url)), $appHost);

        // Kutip dan kurung tutup boleh tidak ada: mesin CSS tetap memuat alamatnya di akhir blok.
        $css = (string) preg_replace_callback(
            '/url\(\s*(?:"([^"]*)"?|\'([^\']*)\'?|([^\'")]*))\s*\)?/i',
            static fn (array $match): string => $allowed(implode('', \array_slice($match, 1))) ? $match[0] : 'url()',
            $css,
        );
        $css = (string) preg_replace_callback(
            '/@import\s*(?:"([^"]*)"?|\'([^\']*)\'?)[^;]*;?/i',
            static fn (array $match): string => $allowed(implode('', \array_slice($match, 1))) ? $match[0] : '',
            $css,
        );

        // `image-set()` juga menerima alamat berupa string tanpa `url()`.
        $css = (string) preg_replace_callback(
            '/(?:-webkit-)?image-set\((?:"[^"]*"|\'[^\']*\'|[^()"\']|\((?:"[^"]*"|\'[^\']*\'|[^()"\'])*\))*\)/i',
            static function (array $match) use ($allowed): string {
                preg_match_all('/([\'"])(.*?)\1/s', $match[0], $strings);

                return array_filter($strings[2], static fn (string $url): bool => ! $allowed($url)) === [] ? $match[0] : 'none';
            },
            $css,
        );

        // Alamat yang masih tersisa ditulis dengan cara yang tidak dikenali di atas; seluruh blok CSS dibuang.
        $left = ResourceAddress::inCss($css);

        return $left === null || array_filter($left, static fn (string $url): bool => ! $allowed($url)) !== [] ? '' : $css;
    }

    /**
     * Determine whether a resource URL is safe to let the PDF engine fetch:
     * inline `data:` URIs, or absolute/relative URLs resolving to this
     * application's own host.
     */
    protected function isAllowedResourceUrl(string $url, ?string $appHost): bool {
        $url = trim($url);

        if ($url === '') {
            return true;
        }

        // Dokumen di dalam `data:` bisa memuat alamat lain; yang lain (gambar) boleh.
        if (ResourceAddress::isActive($url)) {
            return false;
        }

        // Relative URLs (no scheme/host) resolve against this app's own origin.
        return str_starts_with(strtolower($url), 'data:') || ! ResourceAddress::isExternal($url, $appHost);
    }

    /**
     * Attempt conversion via the wkhtmltopdf binary.
     *
     * @return string|null Raw PDF bytes, or null if the binary is unusable
     *                     or the process did not succeed (caller should
     *                     fall back to dompdf).
     */
    protected function tryWkhtmltopdf(string $html, PrintTemplate $template): ?string {
        $binary = config('pdf.wkhtmltopdf_binary');

        if (! is_string($binary) || $binary === '' || ! is_file($binary) || ! is_executable($binary)) {
            return null;
        }

        $htmlPath = storage_path('app/tmp/' . Str::uuid() . '.html');
        $pdfPath  = storage_path('app/tmp/' . Str::uuid() . '.pdf');

        file_put_contents($htmlPath, $html);

        try {
            $process = new Process([
                $binary,
                '--disable-local-file-access',
                '--disable-javascript',
                '--disable-external-links',
                '--page-width', $this->toMillimeters($template->width, $template) . 'mm',
                '--page-height', $this->toMillimeters($template->height, $template) . 'mm',
                '--margin-top', $this->toMillimeters($template->margin_top, $template) . 'mm',
                '--margin-bottom', $this->toMillimeters($template->margin_bottom, $template) . 'mm',
                '--margin-left', $this->toMillimeters($template->margin_left, $template) . 'mm',
                '--margin-right', $this->toMillimeters($template->margin_right, $template) . 'mm',
                $htmlPath,
                $pdfPath,
            ]);
            $process->setTimeout((int) config('pdf.wkhtmltopdf_timeout', 30));
            $process->run();

            if (! $process->isSuccessful() || ! is_file($pdfPath)) {
                return null;
            }

            return file_get_contents($pdfPath) ?: null;
        } catch (ProcessFailedException|Throwable) {
            return null;
        } finally {
            @unlink($htmlPath);
            @unlink($pdfPath);
        }
    }

    /**
     * Fallback conversion via dompdf (pure PHP, no external process).
     */
    protected function fallbackDompdf(string $html, PrintTemplate $template): string {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsHtml5ParserEnabled(true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->forDompdf($this->ensureBodyElement($html)));
        $dompdf->setPaper(
            [0, 0, $this->toPoints($template->width, $template), $this->toPoints($template->height, $template)],
        );
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * Penyesuaian untuk keterbatasan dompdf: font bawaannya hanya memuat huruf Latin Barat, dan lebar pada `<col>`
     * diabaikan sehingga disalin ke sel baris pertama.
     */
    protected function forDompdf(string $html): string {
        $html = preg_replace_callback('#<colgroup[^>]*>(.*?)</colgroup>(.*?<tr\b[^>]*>)(.*?)</tr>#is', static function (array $table): string {
            preg_match_all('#<col\b[^>]*>#i', $table[1], $columns);
            if (stripos($table[3], 'colspan') !== false) {
                return $table[0];
            }
            $index = 0;
            $row   = preg_replace_callback('#<(th|td)\b([^>]*)>#i', static function (array $cell) use ($columns, &$index): string {
                if (! preg_match('#(?<![-\w])width\s*:\s*([\d.]+(?:%|px|mm|cm|pt))#i', $columns[0][$index++] ?? '', $width)) {
                    return $cell[0];
                }
                $attributes = preg_replace('#\bstyle\s*=\s*(["\'])#i', "style=$1width:{$width[1]};", $cell[2], 1, $styled);

                return "<{$cell[1]}" . ($styled ? $attributes : "{$cell[2]} style=\"width:{$width[1]};\"") . '>';
            }, $table[3]);

            return "<colgroup>{$table[1]}</colgroup>{$table[2]}{$row}</tr>";
        }, $html) ?? $html;

        $latin = mb_convert_encoding(mb_convert_encoding($html, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252');

        // shortcut: DejaVu Sans tidak memuat aksara CJK; tambahkan font-nya bila dibutuhkan.
        return $latin === $html ? $html : str_ireplace('</body>', '<style>* { font-family: "DejaVu Sans" !important; }</style></body>', $html);
    }

    /**
     * Pastikan HTML punya elemen <body> sebelum diserahkan ke dompdf.
     *
     * Hasil PrintTemplateRenderService adalah fragmen (`<style>` lalu
     * `<html><section>...`) tanpa <body>. wkhtmltopdf memaafkan itu, tetapi
     * parser HTML5 dompdf menaruh <section> di luar <body> sehingga halaman
     * dirender KOSONG (teks dan gambar tanda tangan hilang, PDF hanya
     * ~900 byte). Jalur job server-side (lampiran PDF otomatis, email PDF)
     * memberi HTML itu langsung ke generate(), jadi tanpa pembungkus ini
     * cadangan dompdf menghasilkan PDF kosong.
     */
    protected function ensureBodyElement(string $html): string {
        if (preg_match('/<body[\s>]/i', $html) === 1) {
            return $html;
        }

        $content = preg_replace('/<\/?html\b[^>]*>/i', '', $html) ?? $html;

        return '<html><body>' . $content . '</body></html>';
    }

    /**
     * Convert a template dimension (stored in the template's own unit) to millimeters.
     */
    protected function toMillimeters(?float $value, PrintTemplate $template): string {
        $factor = match ($template->unit) {
            'in'    => 25.4,
            'cm'    => 10,
            default => 1,
        };

        return (string) round(($value ?? 0) * $factor, 2);
    }

    /**
     * Convert a template dimension (stored in the template's own unit) to points (1/72 inch).
     */
    protected function toPoints(?float $value, PrintTemplate $template): float {
        $mm = (float) $this->toMillimeters($value, $template);

        return $mm * 72 / 25.4;
    }
}
