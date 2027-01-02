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
        // Isinya dibaca berbeda oleh parser ini dan browser (`noscript`), atau tidak ikut ditelusuri (`template`).
        'noscript', 'template',
    ];

    /** Atribut yang dimuat browser atau mesin PDF tanpa klik. */
    private const array RESOURCE_ATTRIBUTES = ['src', 'srcset', 'poster', 'background', 'data'];

    private const array LINK_ATTRIBUTES = ['href', 'xlink:href', 'action', 'formaction'];

    /** Atribut SVG yang nilainya CSS. */
    private const array CSS_ATTRIBUTES = [
        'style', 'fill', 'stroke', 'filter', 'mask', 'clip-path', 'cursor', 'marker', 'marker-start', 'marker-mid', 'marker-end',
    ];

    /** Batas string literal dalam satu tag; lebih dari ini ditolak. */
    private const int MAX_LITERALS = 20;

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

    private const string AMBIGUOUS_ESCAPE = '/\\\\\\\\["\']|\\\\\]/';

    /** Pengganti tag nilai (`{{x}}`) dan tag blok selama pemeriksaan. */
    private const string VALUE_MARK = "\u{E000}";

    private const string BLOCK_MARK = "\u{E001}";

    /** Pengganti tag yang membawa string literal, hanya pada varian `marks`. */
    private const string LITERAL_MARK = "\u{E002}";

    /** Awal alamat yang dirangkai dari dua tag berliteral (`{{label "http"}}{{trans "://host"}}`). */
    private const string SPLICED_ADDRESS = '~^[a-z:/\s\x{E000}\x{E001}]*\x{E002}[a-z:/\s\x{E000}\x{E001}]*\x{E002}~iu';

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
     * ditulis seperti saat dicetak helper (`all`: semua argumen bersambung, `first`: argumen pertama saja, `each`: tiap
     * argumen sendiri tanpa kutip dan backslash, seperti format tanggal mencetak teks berkutip, angka: argumen ke sekian saja, juga
     * begitu, `marks`: penanda saja), supaya alamat, atribut, dan CSS yang datang dari literal diperiksa dengan aturan yang sama. Elemen HTML di literal pada keluaran tanpa
     * escape langsung ditolak: markup harus tertulis di templat.
     */
    private function marked(string $source, string|int|null $literals = null): string {
        if (! str_contains($source, '{{')) {
            return $source;
        }
        $marked = preg_replace_callback(
            self::HANDLEBARS,
            function (array $match) use ($literals): string {
                if (($match['comment'] ?? '') !== '') {
                    return '';
                }
                // `"a\\"` dan `[a\]`: akhir literalnya dibaca berbeda oleh Handlebars.js dan LightnCandy.
                if (preg_match(self::AMBIGUOUS_ESCAPE, $match[0]) === 1) {
                    $this->found['{{'] = true;
                }
                $block   = ($match['block'] ?? '') !== '';
                $strings = $this->literalsOf($match[0]);
                if (preg_match(self::RAW_TAG, $match[0]) === 1 && str_contains(implode('', $strings), '<')) {
                    $this->found['{{'] = true;
                }
                // Nilai blok (`{{#with "//host"}}`) dipakai di tempat lain di dalamnya, jadi alamatnya dinilai di sini.
                foreach ($block ? $strings : [] as $string) {
                    $address = $this->bare($string);
                    if ($this->isActiveUrl($address) || $this->isExternalUrl($address)) {
                        $this->found['{{'] = true;
                    }
                }
                if ($literals === null || $strings === []) {
                    return $block ? self::BLOCK_MARK : self::VALUE_MARK;
                }
                $text = match (true) {
                    $literals === 'marks' => $block ? '' : self::LITERAL_MARK,
                    \is_int($literals)    => $this->bare($strings[$literals] ?? ''),
                    $literals === 'first' => $strings[0],
                    $literals === 'each'  => $this->bare(implode("\f", $strings)),
                    default               => implode('', $strings),
                };

                return $block ? self::BLOCK_MARK . $text : $text;
            },
            $source,
        );
        if ($marked === null || str_contains((string) $marked, '{{') && $literals === null || preg_match(self::LITERAL_HANDLEBARS, $source) !== 0) {
            $this->found['{{'] = true;
        }

        return (string) $marked;
    }

    /** Teks seperti dicetak format tanggal: kutip (date-fns) dan backslash (PHP) penanda teks hilang. */
    private function bare(string $literal): string {
        return str_replace(['"', "'", '\\'], '', $literal);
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
        $count    = 0;
        preg_match_all(self::HANDLEBARS, $source, $tags);
        foreach ($tags[0] ?? [] as $tag) {
            $count = max($count, \count($this->literalsOf($tag)));
        }
        if ($count > self::MAX_LITERALS) {
            $this->found['{{'] = true;
        }
        $positions = $count === 0 ? [] : range(0, min($count, self::MAX_LITERALS) - 1);
        foreach ([null, 'marks', 'all', 'first', 'each', ...$positions] as $literals) {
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
        if (\in_array($name, self::CSS_ATTRIBUTES, true)) {
            $this->checkCss($value);

            return;
        }

        $isLink     = \in_array($name, self::LINK_ATTRIBUTES, true);
        $isResource = \in_array($name, self::RESOURCE_ATTRIBUTES, true)
            || ($isLink && \in_array($tag, self::HREF_RESOURCE_ELEMENTS, true));
        if (! $isResource && ! $isLink) {
            return;
        }
        if (preg_grep(self::SPLICED_ADDRESS, $this->rendered($value)) !== []) {
            $this->found[$name] = true;
        }
        $urls = $this->urlSegments($value);
        if ($name === 'srcset') {
            $urls = preg_split('/[\s,]+/', implode(' ', $urls)) ?: [];
        }
        foreach ($urls as $url) {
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
        $css       = str_replace(self::VALUE_MARK, '', $css);
        $addresses = ResourceAddress::inCss($css);
        if ($addresses === null) {
            $this->found['css'] = true;

            return;
        }
        // Dengan dan tanpa komentar: `</style` menutup elemen juga di dalam komentar, dan `/*` di dalam string bukan komentar.
        foreach ([$css, (string) preg_replace('#/\*.*?\*/#s', '', $css)] as $variant) {
            $plain = ResourceAddress::unescape($variant);
            if (stripos($plain, '</style') !== false) {
                $this->found['</style>'] = true;
            }
            if (preg_match('/expression\(|-moz-binding|(?<![a-z0-9-])behavior:/i', $plain) === 1) {
                $this->found['expression'] = true;
            }
        }
        foreach ($addresses as $address) {
            if ($this->isActiveUrl($address) || $this->isExternalUrl($address)) {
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
        return ResourceAddress::isExternal($url, $this->appHost);
    }
}
