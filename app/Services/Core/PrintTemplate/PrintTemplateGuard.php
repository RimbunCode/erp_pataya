<?php

namespace App\Services\Core\PrintTemplate;
use Dom\HTMLDocument;

/**
 * Isi templat cetak yang ditolak saat simpan: skrip, handler event, elemen yang memuat konten lain, URL aktif, dan sumber
 * daya dari luar aplikasi. HTML, CSS, dan data proyek editor diperiksa. Isi tidak ditulis ulang, supaya templat yang sah
 * tersimpan persis (parser HTML memindahkan atau meng-encode sintaks Handlebars). Yang diperiksa adalah bentuk sesudah
 * komentar dan tag blok Handlebars hilang, seperti saat dirender. Yang tidak bisa dibaca penjaga ini ditolak.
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

    /**
     * Aturan string dan `[...]` sama dengan lexer Handlebars, jadi kurung kurawal dan `}}` di dalamnya ikut terbaca.
     * Komentar yang akhirnya dibaca berbeda oleh Handlebars.js dan LightnCandy (`{{~!--`, `--~}}`, `{{!--}}`) tidak cocok
     * dengan pola ini, jadi `{{`-nya tertinggal dan isinya ditolak.
     */
    private const string HANDLEBARS = <<<'REGEX'
        ~(?<comment>\{\{!--(?!-?\~?\}\})(?>.*?--\~?\}\})(?<!\~\}\})|\{\{\~?!(?!--).*?\}\})
        |\{\{\~?\{(?&body)\}\~?\}\}
        |(?<block>\{\{\~?\s*(?:[#/^]|else\b)(?&body)\}\})
        |\{\{(?!\~?!)(?&body)\}\}
        (?(DEFINE)(?<body>(?:"(?:\\"|[^"])*+"|'(?:\\'|[^'])*+'|\[(?:\\\]|[^\]])*+\]|[^"'\[{}])*+))~xs
        REGEX;

    /** Tag Handlebars yang dicetak apa adanya (`\{{`) atau blok mentah (`{{{{`). */
    private const string LITERAL_HANDLEBARS = '/\\\\\{\{|\{{4}/';

    /** Pengganti tag nilai (`{{x}}`) dan tag blok selama pemeriksaan. */
    private const string VALUE_MARK = "\u{E000}";

    private const string BLOCK_MARK = "\u{E001}";

    /** Nama tag yang dirangkai Handlebars. */
    private const string SPLICED_TAG = '#</?\x{E000}|</?[a-z][a-z0-9:\-]*(?:\x{E000}|\x{E001})*\x{E000}(?:\x{E000}|\x{E001})*[a-z0-9]#iu';

    /** Tag yang keluarannya tidak di-escape: `{{{x}}}`, `{{&x}}`, dan helper yang dipanggil sebagai blok. */
    private const string RAW_TAG = '~^\{\{\~?\s*(?:[{&]|[#^](?!(?:if|unless)\b)|else\s+(?!(?:if|unless)\b))~';

    /** Blok yang hanya menguji argumennya, jadi literalnya tidak pernah tercetak. */
    private const string CONDITION_TAG = '~^\{\{\~?\s*(?:[#^]\s*|else\s+)(?:if|unless)\b~';

    /** Aturan string dan `[...]` sama dengan `HANDLEBARS`, supaya awal dan akhir literal terbaca seperti oleh mesinnya. */
    private const string STRING_LITERAL = <<<'REGEX'
        ~\[(?:\\\]|[^\]])*+\](*SKIP)(*FAIL)|"((?:\\"|[^"])*+)"|'((?:\\'|[^'])*+)'~s
        REGEX;

    /** `image-set()` dengan string yang boleh memuat kurung. */
    private const string IMAGE_SET = <<<'REGEX'
        ~image-set\((?:"[^"]*"|'[^']*'|[^()"']|\((?:"[^"]*"|'[^']*'|[^()"'])*\))*\)~i
        REGEX;

    /** Alamat `url()` dan `@import`: berkutip ganda, berkutip tunggal, atau tanpa kutip. */
    private const string CSS_URL = <<<'REGEX'
        ~(?:url\(|@import(?!\s*url\())\s*(?:"([^"]*)"?|'([^']*)'?|([^'") \t\r\n;]*))~i
        REGEX;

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
     * Pustaka gambar editor ikut dikirim bersama templat; alamat luar yang ditolak tidak ikut disimpan.
     *
     * @param  array<string, mixed>  $project
     * @return array<string, mixed>
     */
    public function withoutExternalAssets(array $project): array {
        if (\is_array($project['assets'] ?? null)) {
            $project['assets'] = array_values(array_filter($project['assets'], function (mixed $asset): bool {
                $url = \is_array($asset) ? ($asset['src'] ?? '') : $asset;

                return \is_string($url) && ! $this->isActiveUrl($url) && ! $this->isExternalUrl($url);
            }));
        }

        return $project;
    }

    /**
     * Komentar hilang, tag nilai dan tag blok diganti penanda. Dengan `$literals`, string literal di dalam tag ikut
     * ditulis seperti saat dicetak helper (`all`: semua argumen, `first`: argumen pertama saja), supaya alamat, atribut,
     * dan CSS yang datang dari literal diperiksa dengan aturan yang sama. Elemen HTML di literal pada keluaran tanpa
     * escape langsung ditolak: markup harus tertulis di templat.
     */
    private function marked(string $source, ?string $literals = null): string {
        if (! str_contains($source, '{{')) {
            return $source;
        }
        $marked = preg_replace_callback(
            self::HANDLEBARS,
            function (array $match) use ($literals): string {
                if (($match['comment'] ?? '') !== '') {
                    return '';
                }
                $block   = ($match['block'] ?? '') !== '';
                $strings = $this->literalsOf($match[0]);
                if (preg_match(self::RAW_TAG, $match[0]) === 1 && str_contains(implode('', $strings), '<')) {
                    $this->found['{{'] = true;
                }
                if ($literals === null || $strings === []) {
                    return $block ? self::BLOCK_MARK : self::VALUE_MARK;
                }
                $text = $literals === 'first' ? $strings[0] : implode('', $strings);

                return $block ? self::BLOCK_MARK . $text : $text;
            },
            $source,
        );
        if ($marked === null || str_contains((string) $marked, '{{') && $literals === null || preg_match(self::LITERAL_HANDLEBARS, $source) !== 0) {
            $this->found['{{'] = true;
        }

        return (string) $marked;
    }

    /** @return list<string> string literal di dalam satu tag, kecuali tag kondisi */
    private function literalsOf(string $tag): array {
        if (preg_match(self::CONDITION_TAG, $tag) === 1) {
            return [];
        }
        preg_match_all(self::STRING_LITERAL, $tag, $matches, \PREG_SET_ORDER);

        return array_map(static fn (array $match): string => str_replace(['\\"', "\\'"], ['"', "'"], $match[2] ?? $match[1]), $matches);
    }

    /**
     * Tag blok bisa menyambung (`''`) atau memisahkan (`"\f"`) teks di kiri dan kanannya, jadi keduanya diperiksa. `\f`
     * tetap spasi di antara atribut dan bertahan di dalam nilai atribut.
     *
     * @return list<string>
     */
    private function rendered(string $source): array {
        $variants = [];
        foreach ([null, 'all', 'first'] as $literals) {
            $marked   = $this->marked($source, $literals);
            $variants = [...$variants, str_replace(self::BLOCK_MARK, '', $marked), str_replace(self::BLOCK_MARK, "\f", $marked)];
        }

        return array_values(array_unique($variants));
    }

    /**
     * Tiap cabang blok di dalam satu alamat dinilai sendiri, dengan tag nilai dianggap kosong.
     *
     * @return list<string>
     */
    private function urlSegments(string $value): array {
        return array_merge(...array_map(
            static fn (string $variant): array => explode("\f", str_replace(self::VALUE_MARK, '', $variant)),
            $this->rendered($value),
        ));
    }

    private function checkHtml(string $html): void {
        if (! str_contains($html, '<')) {
            return;
        }
        $marked = $this->marked($html);
        if (preg_match(self::SPLICED_TAG, $marked) !== 0) {
            $this->found['{{'] = true;
        }

        // Tiap potongan antar tag blok juga sendiri: cabang blok tidak boleh tertutup komentar HTML milik cabang lain.
        $variants = [...$this->rendered($html), ...explode(self::BLOCK_MARK, $marked)];
        // Tag nilai yang kosong saat dirender bisa mengubah letak kutip atribut (`src={{x}}"..."`).
        $variants = [...$variants, ...str_replace(self::VALUE_MARK, '', $variants)];
        foreach (array_unique($variants) as $variant) {
            $document = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $variant, \LIBXML_NOERROR, 'UTF-8');
            foreach ($document->getElementsByTagName('*') as $element) {
                $tag = strtolower($element->localName);
                if (\in_array($tag, self::ELEMENTS, true)) {
                    $this->found[$tag] = true;
                }
                if (str_contains($tag, self::VALUE_MARK)) {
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
        if (str_contains($name, '{{') || str_contains($name, '}}') || str_contains($name, self::VALUE_MARK)) {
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
        $uncommented = preg_replace('#/\*.*?\*/#s', '', str_replace(self::VALUE_MARK, '', $css));
        // Escape CSS (`\75rl(`) dibuka dulu supaya nama fungsi terbaca.
        $plain = preg_replace_callback(
            '/\\\\([0-9a-f]{1,6})\s?/i',
            static fn (array $match) => mb_chr((int) hexdec($match[1]), 'UTF-8') ?: '',
            (string) $uncommented,
        );
        if ($uncommented === null || $plain === null) {
            $this->found['css'] = true;

            return;
        }
        if (stripos($plain, '</style') !== false) {
            $this->found['</style>'] = true;
        }
        if (preg_match('/expression\s*\(|-moz-binding|behavior\s*:/i', $plain) === 1) {
            $this->found['expression'] = true;
        }
        preg_match_all(self::CSS_URL, $plain, $matches, \PREG_SET_ORDER);
        $urls = array_map(static fn (array $match): string => implode('', \array_slice($match, 1)), $matches);
        // `image-set()` juga menerima alamat berupa string tanpa `url()`.
        if (preg_match_all(self::IMAGE_SET, $plain, $sets) === false) {
            $this->found['css'] = true;
        }
        foreach ($sets[0] as $set) {
            preg_match_all('/([\'"])(.*?)\1/s', $set, $strings);
            $urls = [...$urls, ...$strings[2]];
        }
        foreach (array_merge([], ...array_map(fn (string $url): array => explode("\f", $url), $urls)) as $url) {
            if ($this->isActiveUrl($url) || $this->isExternalUrl($url)) {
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
