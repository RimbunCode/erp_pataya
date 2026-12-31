<?php

namespace App\Services\Core\PrintTemplate;
use Dom\HTMLDocument;

/**
 * Isi templat cetak yang ditolak saat simpan: skrip, handler event, elemen yang memuat konten lain, URL aktif, dan sumber
 * daya dari luar aplikasi. HTML, CSS, dan data proyek editor diperiksa. Isi tidak ditulis ulang, supaya templat yang sah
 * tersimpan persis (parser HTML memindahkan atau meng-encode sintaks Handlebars). Yang diperiksa adalah bentuk sesudah
 * komentar dan tag blok Handlebars hilang, seperti saat dirender.
 */
class PrintTemplateGuard {
    private const array ELEMENTS = [
        'script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'meta', 'link', 'form', 'portal',
        'animate', 'set',
    ];

    /** Atribut yang dimuat browser atau mesin PDF tanpa klik. */
    private const array RESOURCE_ATTRIBUTES = ['src', 'srcset', 'poster', 'background', 'data'];

    private const array LINK_ATTRIBUTES = ['href', 'xlink:href', 'action', 'formaction'];

    /** Elemen SVG yang memuat isi `href`-nya sendiri. */
    private const array HREF_RESOURCE_ELEMENTS = ['use', 'image', 'feimage'];

    private const string HANDLEBARS_COMMENT = '/\{\{~?!--.*?--~?\}\}|\{\{~?!.*?\}\}/s';
    private const string HANDLEBARS_BLOCK   = '/\{\{~?\s*(?:[#\/^]|else\b)[^{}]*\}\}/';

    /** Nama tag yang dirangkai Handlebars. */
    private const string SPLICED_TAG = '#</?\{\{|</?[a-z][a-z0-9:\-]*(?:\{\{\{?[^{}]*\}\}\}?)+[a-z0-9]#i';

    /** Kunci data proyek editor yang tidak pernah dirender. */
    private const array UNRENDERED_KEYS = ['assets'];

    /** @var array<string, true> */
    private array $found = [];

    public function __construct(private ?string $appHost = null) {}

    /**
     * @return list<string> nama elemen atau atribut yang ditolak; kosong berarti boleh disimpan
     */
    public function violations(?string $html, ?string $css = null, mixed $project = null): array {
        $this->found = [];
        $this->checkHtml((string) $html);
        $this->checkCss((string) $css);
        $this->checkProject($project);

        return array_keys($this->found);
    }

    /**
     * Komentar Handlebars hilang saat dirender; tag blok bisa menyambung (`''`) atau memisahkan (`"\f"`) teks di kiri dan
     * kanannya, jadi keduanya diperiksa. `\f` tetap spasi di antara atribut dan bertahan di dalam nilai atribut.
     *
     * @return list<string>
     */
    private function rendered(string $source): array {
        $source = (string) preg_replace(self::HANDLEBARS_COMMENT, '', $source);

        return array_values(array_unique([
            (string) preg_replace(self::HANDLEBARS_BLOCK, '', $source),
            (string) preg_replace(self::HANDLEBARS_BLOCK, "\f", $source),
        ]));
    }

    /**
     * Tiap cabang blok di dalam satu alamat dinilai sendiri.
     *
     * @return list<string>
     */
    private function urlSegments(string $value): array {
        return array_merge(...array_map(fn (string $variant): array => explode("\f", $variant), $this->rendered($value)));
    }

    private function checkHtml(string $html): void {
        if (! str_contains($html, '<')) {
            return;
        }
        $source = (string) preg_replace(self::HANDLEBARS_COMMENT, '', $html);
        if (preg_match(self::SPLICED_TAG, $source) === 1) {
            $this->found['{{'] = true;
        }

        // Tiap potongan antar tag blok juga sendiri: cabang blok tidak boleh tertutup komentar HTML milik cabang lain.
        foreach ([...$this->rendered($html), ...(preg_split(self::HANDLEBARS_BLOCK, $source) ?: [])] as $variant) {
            $document = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $variant, \LIBXML_NOERROR, 'UTF-8');
            foreach ($document->getElementsByTagName('*') as $element) {
                $tag = strtolower($element->localName);
                if (\in_array($tag, self::ELEMENTS, true)) {
                    $this->found[$tag] = true;
                }
                if (str_contains($tag, '{{')) {
                    $this->found['{{'] = true;
                }
                if ($tag === 'style') {
                    $this->checkCss((string) $element->textContent);
                }
                foreach ($element->attributes as $attribute) {
                    $this->checkAttribute(strtolower($attribute->name), $attribute->value, $tag);
                }
            }
        }
    }

    private function checkAttribute(string $name, mixed $value, string $tag = ''): void {
        if (str_contains($name, '{{') || str_contains($name, '}}')) {
            $this->found['{{'] = true;

            return;
        }
        if (str_starts_with($name, 'on') || $name === 'srcdoc') {
            $this->found[$name] = true;

            return;
        }
        if (! \is_string($value)) {
            return;
        }
        if ($name === 'style') {
            $this->checkCss($value);

            return;
        }

        $isLink     = \in_array($name, self::LINK_ATTRIBUTES, true);
        $isResource = \in_array($name, self::RESOURCE_ATTRIBUTES, true)
            || ($isLink && \in_array($tag, self::HREF_RESOURCE_ELEMENTS, true));
        if (! $isResource && ! $isLink) {
            return;
        }
        foreach ($this->urlSegments($value) as $url) {
            if ($this->isActiveUrl($url) || ($isResource && $this->isExternalUrl($url))) {
                $this->found[$name] = true;
            }
        }
    }

    private function checkCss(string $css): void {
        if ($css === '') {
            return;
        }
        foreach ($this->rendered($css) as $variant) {
            $this->checkRenderedCss($variant);
        }
    }

    private function checkRenderedCss(string $css): void {
        // Escape CSS (`\75rl(`) dibuka dulu supaya nama fungsi terbaca.
        $plain = (string) preg_replace_callback(
            '/\\\\([0-9a-f]{1,6})\s?/i',
            static fn (array $match) => mb_chr((int) hexdec($match[1]), 'UTF-8') ?: '',
            (string) preg_replace('#/\*.*?\*/#s', '', $css),
        );
        if (stripos($plain, '</style') !== false) {
            $this->found['</style>'] = true;
        }
        if (preg_match('/expression\s*\(|-moz-binding|behavior\s*:/i', $plain) === 1) {
            $this->found['expression'] = true;
        }
        preg_match_all('/(?:url\(\s*|@import\s+)([\'"]?)([^\'") \t\r\n;]*)\1/i', $plain, $matches);
        $urls = $matches[2];
        // `image-set()` juga menerima alamat berupa string tanpa `url()`.
        preg_match_all('/image-set\((?:[^()]|\([^()]*\))*\)/i', $plain, $sets);
        foreach ($sets[0] as $set) {
            preg_match_all('/([\'"])(.*?)\1/s', $set, $strings);
            $urls = [...$urls, ...$strings[2]];
        }
        foreach (array_merge([], ...array_map(fn (string $url): array => explode("\f", $url), $urls)) as $url) {
            if ($url !== 'url(' && ($this->isActiveUrl($url) || $this->isExternalUrl($url))) {
                $this->found['url()'] = true;
            }
        }
    }

    /** Data proyek editor (GrapesJS): komponen, atribut, dan gaya yang dirender ulang di kanvas editor. */
    private function checkProject(mixed $node, string $key = ''): void {
        if (\is_string($node)) {
            if ($key === 'styles' || $key === 'style') {
                $this->checkCss($node);
            }
            $this->checkHtml($node);

            return;
        }
        if (! \is_array($node)) {
            return;
        }

        $tag = $node['tagName'] ?? $node['type'] ?? '';
        $tag = \is_string($tag) ? strtolower($tag) : '';
        foreach ($node as $childKey => $child) {
            $childKey = (string) $childKey;
            if (\in_array($childKey, self::UNRENDERED_KEYS, true)) {
                continue;
            }
            // `type: link` di editor adalah komponen tautan `<a>`, bukan elemen `<link>`.
            if (($childKey === 'tagName' || ($childKey === 'type' && $child !== 'link')) && \is_string($child) && \in_array(strtolower($child), self::ELEMENTS, true)) {
                $this->found[strtolower($child)] = true;
            }
            if (($childKey === 'script' || $childKey === 'script-export') && ! empty($child)) {
                $this->found['script'] = true;
            }
            if ($childKey === 'attributes' && \is_array($child)) {
                foreach ($child as $name => $value) {
                    $this->checkAttribute(strtolower((string) $name), $value, $tag);
                }
            }
            // `style` objek: nilai tiap properti.
            if ($childKey === 'style' && \is_array($child)) {
                array_walk_recursive($child, fn (mixed $value) => $this->checkCss((string) $value));

                continue;
            }
            if (\in_array($childKey, ['src', 'href'], true)) {
                $this->checkAttribute($childKey, $child, $tag);
            }
            $this->checkProject($child, \is_int($node) || is_numeric($childKey) ? $key : $childKey);
        }
    }

    private function isActiveUrl(string $url): bool {
        // Browser mengabaikan spasi dan karakter kontrol di dalam nama skema.
        $compact = (string) preg_replace('/[\x00-\x20]+/', '', $url);

        return preg_match('/^(javascript|vbscript|file):|^data:(text|application)/i', $compact) === 1;
    }

    private function isExternalUrl(string $url): bool {
        $compact = str_replace('\\', '/', (string) preg_replace('/[\x00-\x20]+/', '', $url));
        if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:)?//([^/?\#]*)#i', $compact, $match) !== 1) {
            return false;
        }
        $host = (string) preg_replace('/^.*@|:\d*$/', '', $match[1]);

        return $this->appHost === null || strcasecmp($host, $this->appHost) !== 0;
    }
}
