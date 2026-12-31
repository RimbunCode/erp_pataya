<?php

namespace App\Services\Core\PrintTemplate;
use Dom\HTMLDocument;

/**
 * Isi templat cetak yang ditolak saat simpan: skrip, handler event, elemen yang memuat konten lain, URL aktif, dan sumber
 * daya dari luar aplikasi. HTML, CSS, dan data proyek editor diperiksa. Isi tidak ditulis ulang, supaya templat yang sah
 * tersimpan persis (parser HTML memindahkan atau meng-encode sintaks Handlebars).
 */
class PrintTemplateGuard {
    private const array ELEMENTS = [
        'script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'meta', 'link', 'form', 'portal',
        'animate', 'set',
    ];

    /** Atribut yang dimuat browser atau mesin PDF tanpa klik. */
    private const array RESOURCE_ATTRIBUTES = ['src', 'srcset', 'poster', 'background', 'data'];

    private const array LINK_ATTRIBUTES = ['href', 'xlink:href', 'action', 'formaction'];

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

    private function checkHtml(string $html): void {
        if (! str_contains($html, '<')) {
            return;
        }

        $document = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, \LIBXML_NOERROR, 'UTF-8');
        foreach ($document->getElementsByTagName('*') as $element) {
            $tag = strtolower($element->localName);
            if (\in_array($tag, self::ELEMENTS, true)) {
                $this->found[$tag] = true;
            }
            if ($tag === 'style') {
                $this->checkCss((string) $element->textContent);
            }
            foreach ($element->attributes as $attribute) {
                $this->checkAttribute(strtolower($attribute->name), $attribute->value);
            }
        }
    }

    private function checkAttribute(string $name, mixed $value): void {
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

        $isResource = \in_array($name, self::RESOURCE_ATTRIBUTES, true);
        if (! $isResource && ! \in_array($name, self::LINK_ATTRIBUTES, true)) {
            return;
        }
        if ($this->isActiveUrl($value) || ($isResource && $this->isExternalUrl($value))) {
            $this->found[$name] = true;
        }
    }

    private function checkCss(string $css): void {
        if ($css === '') {
            return;
        }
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
        preg_match_all('/(?:url\(\s*|@import\s+)([\'"]?)([^\'")\s;]*)\1/i', $plain, $matches);
        foreach ($matches[2] as $url) {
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
                    $this->checkAttribute(strtolower((string) $name), $value);
                }
            }
            // `style` objek: nilai tiap properti.
            if ($childKey === 'style' && \is_array($child)) {
                array_walk_recursive($child, fn (mixed $value) => $this->checkCss((string) $value));

                continue;
            }
            if (\in_array($childKey, ['src', 'href'], true)) {
                $this->checkAttribute($childKey, $child);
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
