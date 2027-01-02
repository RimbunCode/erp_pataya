<?php

namespace Tests\Feature\Core;

use App\Models\Core\PrintTemplate;
use App\Services\Core\PrintTemplate\PrintTemplateGuard;
use Database\Seeders\StandardPrintTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrintTemplateGuardTest extends TestCase {
    use RefreshDatabase;

    public static function rejected(): array {
        return [
            'handler event'              => ['<img src="x" onerror="a()">', '', null],
            'komentar tertutup sendiri'  => ['<p>{{!--}} <img src="//luar.test/x"> --}}</p>', '', null],
            'komentar tilde di depan'    => ['<p>{{~!--}} <script>a()</script> --}}</p>', '', null],
            'komentar tilde, pendek'     => ['<p>{{~!-- }} <img src="//luar.test/x"> --}}</p>', '', null],
            'komentar tilde di akhir'    => ['<p>{{!-- }} <img src="//luar.test/x"> --~}}</p>', '', null],
            'komentar tiga strip'        => ['<p>{{!---}} <img src="//luar.test/x"> --}}</p>', '', null],
            'skrip'                      => ['<script>a()</script>', '', null],
            'URL aktif'                  => ['<a href=" java&#9;script:a()">x</a>', '', null],
            'gambar luar'                => ['<img src="//luar.test/x.png">', '', null],
            'url() luar'                 => ['', '.a{background:url(http://luar.test/a)}', null],
            '@import luar'               => ['', "@import 'http://luar.test/a.css';", null],
            'data editor'                => ['', '', ['pages' => [['component' => ['components' => [['tagName' => 'img', 'attributes' => ['onload' => 'a()']]]]]]]],
            'skrip komponen'             => ['', '', ['pages' => [['component' => ['script' => 'a()']]]]],
            'nama tag terpecah'          => ['<scr{{!}}ipt>a()</scr{{!-- x --}}ipt>', '', null],
            'nama atribut terpecah'      => ['<img src="x" o{{!}}nerror="a()">', '', null],
            'URL terpecah'               => ['<img src="{{!}}//luar.test/x">', '', null],
            'URL di dalam blok'          => ['<img src="{{#if a}}{{else}}//luar.test/x{{/if}}">', '', null],
            'atribut di dalam blok'      => ['<img {{#if a}}x{{else}}onerror="a()"{{/if}}>', '', null],
            'tag dari variabel'          => ['<{{doc.tag}} src="x">', '', null],
            'atribut dari variabel'      => ['<img {{doc.attr}}="x">', '', null],
            'use SVG luar'               => ['<svg><use href="//luar.test/a.svg#b"></use></svg>', '', null],
            'image SVG luar'             => ['<svg><image xlink:href="http://luar.test/a.png"></image></svg>', '', null],
            'image-set luar'             => ['', '.a{background:image-set("//luar.test/a.png" 1x)}', null],
            'URL di cabang else'         => ['<img src="{{#if a}}x{{else}}//luar.test/x{{/if}}">', '', null],
            'URL aktif di cabang'        => ['<a href="{{#if a}}x{{else}}javascript:a(){{/if}}">x</a>', '', null],
            'url() di cabang else'       => ['', '.a{background:url({{#if a}}x{{else}}//luar.test/a{{/if}})}', null],
            'komentar sangat besar'      => [str_repeat('{{!--x', 200000) . '--}}<script>a()</script>', '', null],
            'komentar CSS besar'         => ['', '/*' . str_repeat('a', 3000000) . '*/@import "//luar.test/a.css";', null],
            'kurung di argumen'          => ["<img src=\"http:/{{#if '{'}}{{/if}}/luar.test/x\">", '', null],
            'penutup di argumen'         => ["<img src=\"http:/{{#if '}}'}}{{/if}}/luar.test/x\">", '', null],
            'nilai kosong di URL'        => ['<img src="http:{{x}}//luar.test/x?d={{doc.name}}">', '', null],
            'nilai kosong di CSS'        => ['', '.a{background:url(http:{{x}}//luar.test/a)}', null],
            'nilai sebelum kutip'        => ['<img src={{x}}"//luar.test/x">', '', null],
            'elemen di literal mentah'   => ['{{{trans "<b>x</b>"}}}', '', null],
            'elemen di literal blok'     => ['{{#uppercase "<b>"}}{{/uppercase}}', '', null],
            'elemen di literal with'     => ['{{#with "<b>"}}{{{this}}}{{/with}}', '', null],
            'alamat dari literal'        => ['<img src="{{trans "//luar.test/x"}}">', '', null],
            'alamat literal bersambung'  => ['<img src="{{trans "htt" "x"}}{{trans "p://luar.test/x"}}">', '', null],
            'alamat CSS dari literal'    => ['', '.a{background:{{{trans "url(//luar.test/a)"}}}}', null],
            'atribut dari literal'       => ['<img title={{{trans "x onerror=a"}}}>', '', null],
            'literal sesudah backslash'  => ['{{{trans "a\\\\" <img src=//luar.test/x> "}}}', '', null],
            'kutip di dalam segmen'      => ['{{{trans [x"] "<img src=//luar.test/x>"}}}', '', null],
            'kutip lain di dalam url'    => ['', '.a{background:url("//luar.test/a\'b")}', null],
            'import tanpa spasi'         => ['', '@import"//luar.test/a.css";', null],
            'import url berkutip'        => ['', '@import url("//luar.test/a.css");', null],
            'url tidak ditutup'          => ['', '.a{background:url("//luar.test/a', null],
            'kurung di image-set'        => ['', '.a{background:image-set("//luar.test/a)b" 1x)}', null],
            'escape pada tanda baca'     => ['', '.a{background:url(http\:\/\/luar.test/a)}', null],
            'escape di dalam kutip'      => ['', '@import "http\:\/\/luar.test/a.css";', null],
            'escape baris baru'          => ['', ".a{background:url(\"ht\\\ntp://luar.test/a\")}", null],
            'escape tab di skema'        => ['', '.a{background:url(ht\9 tp://luar.test/a)}', null],
            'escape kutip menutupi'      => ['', '.a{background:url(\"a)}.b{background:url(http://luar.test/a)}', null],
            'komentar di dalam string'   => ['', '.a{content:"/*"}.b{background:url(http://luar.test/a)}.c{content:"*/"}', null],
            'satu garis miring'          => ['', '.a{background:url(http:/luar.test/a)}', null],
            'satu garis miring di src'   => ['<img src="http:/luar.test/a">', '', null],
            'image-set tidak ditutup'    => ['', '.a{background:image-set("http://luar.test/a" 1x', null],
            'kutip di dalam cabang'      => ['', '.a{background:url({{#if a}}"x{{else}}"//luar.test/a{{/if}}")}', null],
            'data menutupi url'          => ['', '.a{content:"a"data:}.b{background:url(http://luar.test/a)}', null],
            'alamat di argumen kedua'    => ["<img src=\"{{formatCurrency '1' '//luar.test/x?'}}\">", '', null],
            'URL aktif argumen kedua'    => ["<a href=\"{{formatCurrency '1' 'javascript:a()//'}}\">x</a>", '', null],
            'alamat berkutip di format'  => ['<img src="{{formatDate "2027-01-01" "\'http://luar.test/x\'"}}">', '', null],
            'argumen kedua di CSS'       => ['', ".a{background:url(\"{{formatCurrency '1' 'http:/luar.test/x?'}}\")}", null],
            'penutup style di komentar'  => ['', '/* </style><b>x</b> */', null],
            'penutup style di string'    => ['', '.a{content:"/*"}</style><b>x</b>.b{content:"*/"}', null],
            'expression di string'       => ['', '.a{content:"/*";width:expression(a())}.b{content:"*/"}', null],
            'berkas lokal di CSS'        => ['', '.a{background:url(file://localhost/etc/passwd)}', null],
            'skema lain di host sendiri' => ['<img src="ftp://localhost/x">', '', null],
            'noscript'                   => ['<noscript><p title="</noscript><img src=x onerror=a()>"></p></noscript>', '', null],
            'template'                   => ['<template><img src="x" onerror="a()"></template>', '', null],
            'literal menyambung teks'    => ['<img src="http{{formatDate "2027-01-01" "\'://luar.test/x\'"}}">', '', null],
            'alamat di with'             => ['{{#with "//luar.test/x"}}<img src="{{this}}">{{/with}}', '', null],
            'alamat di with bernama'     => ['{{#with "http://luar.test/x" as |u|}}<img src="{{u}}">{{/with}}', '', null],
            'skema menyambung teks'      => ['<a href="java{{formatDate "2027-01-01" "\'script:a()//\'"}}">x</a>', '', null],
            'garis miring bersambung'    => ["<img src=\"/{{formatCurrency '1' '/luar.test/x?'}}\">", '', null],
            'escape format tanggal PHP'  => ['<img src="{{formatDate "2027-01-01" "\h\t\t\p://\l\u\a\r.\t\e\s\t/\x"}}">', '', null],
            'backslash di akhir literal' => ['{{#if "a\\\\"}}<script>a()</script>{{! "}}{{/if}}', '', null],
            'port lain di host sendiri'  => ['<img src="http://localhost:6379/">', '', null],
            'skema menyambung with'      => ['{{#with "://luar.test/x"}}<img src="http{{this}}">{{/with}}', '', null],
            'garis miring di with'       => ['{{#with "/luar.test/x"}}<img src="/{{this}}">{{/with}}', '', null],
            'skema aktif di with'        => ['{{#with "script:a()"}}<a href="java{{this}}">x</a>{{/with}}', '', null],
            'kutip atribut di with'      => ['{{#with \'x" onerror="a()\'}}<img src="/x.png" alt="{{{this}}}">{{/with}}', '', null],
            'teks sesudah nilai with'    => ['{{#with "http"}}<img src="{{this}}://luar.test/x">{{/with}}', '', null],
            'skema sesudah nilai with'   => ['{{#with "java"}}<a href="{{this}}script:a()">x</a>{{/with}}', '', null],
            'entitas di nilai with'      => ['{{#with "&#47;&#47;luar.test/x"}}<img src="{{{this}}}">{{/with}}', '', null],
            'entitas skema di with'      => ['{{#with "script&#58;a()"}}<a href="java{{{this}}}">x</a>{{/with}}', '', null],
            'garis miring terbalik with' => ['{{#with "\\\\luar.test\x"}}<img src="{{this}}">{{/with}}', '', null],
            'dua tag di srcset'          => ['<img srcset="/a.png 1x, {{label "http"}}{{formatDate "2027-01-01" "\'://luar.test/b\'"}} 2x">', '', null],
            'nilai with di CSS'          => ['{{#with "://luar.test/x"}}<svg><rect fill="url(http{{this}})"></rect></svg>{{/with}}', '', null],
            'nilai with di data editor'  => ['', '', ['pages' => ['{{#with "://luar.test/x"}}', ['type' => 'image', 'attributes' => ['src' => 'http{{this}}']]]]],
            'stylesheet di data'         => ['', '@import url("data:,%40import%20%75rl(http%3A//luar.test/a)");', null],
            'stylesheet di data gambar'  => ['', '@import "data:image/png,@import url(http://luar.test/a)";', null],
            'host sesudah http'          => ['{{#with ".luar.test/x"}}<img src="http:localhost{{this}}">{{/with}}', '', null],
            'image-set dari with'        => ['', '{{#with "://luar.test/x"}}.a{background:image-set("http{{this}}" 1x)}{{/with}}', null],
            'escape CSS dari with'       => ['', '{{#with "://luar.test/x"}}.a{background:u\\72l(\\68ttp{{this}})}{{/with}}', null],
            'CSS utuh di with'           => ['{{#with "url(//luar.test/x)"}}<div style="background:{{this}}"></div>{{/with}}', '', null],
            'atribut terpotong di with'  => ['{{#with \'x" onerror\'}}<img src="/x.png" alt="{{{this}}}="a()" title="b">{{/with}}', '', null],
            'port skema lain'            => ['<img src="http://localhost:443/x">', '', null],
            'alamat dari dua tag'        => ['<img src="{{label "http"}}{{formatDate "2027-01-01" "\'://luar.test/x\'"}}">', '', null],
            'skema dari dua tag'         => ['<a href="{{label "java"}}{{formatDate "2027-01-01" "\'script:a()//\'"}}">x</a>', '', null],
            'srcset kandidat kedua'      => ['<img srcset="/a.png 1x, //luar.test/b.png 2x">', '', null],
            'atribut gaya SVG'           => ['<svg><rect fill="url(//luar.test/a.svg#b)"></rect></svg>', '', null],
            'behavior'                   => ['', '.a{color:red;behavior:url(/x.htc)}', null],
            'tag dicetak harfiah'        => ['\{{!--<script>a()</script>--}}', '', null],
            'blok mentah'                => ['{{{{doc}}}}{{!--<script>a()</script>--}}{{{{/doc}}}}', '', null],
            'tag tidak ditutup'          => ['<img src="x" {{#if a>', '', null],
            'di balik komentar'          => ['{{#if a}}<!--{{/if}}<img src="//luar.test/x">{{#if a}}-->{{/if}}', '', null],
        ];
    }

    #[DataProvider('rejected')]
    public function test_rejects_unsafe_content(string $html, string $css, ?array $project): void {
        $this->assertNotSame([], (new PrintTemplateGuard('localhost'))->violations($html, $css, $project));
    }

    public function test_external_images_are_dropped_from_the_asset_library(): void {
        $guard   = new PrintTemplateGuard('erp.test');
        $project = $guard->withoutExternalAssets(['assets' => ['https://luar.example/a.png', ['src' => '//luar.example/b.png'], ['src' => '/files/1/view'], 'data:image/png;base64,AA'], 'pages' => []]);

        $this->assertSame(['assets' => [['src' => '/files/1/view'], 'data:image/png;base64,AA'], 'pages' => []], $project);
    }

    public function test_keeps_handlebars_and_own_resources(): void {
        $html = '<table><tbody><!--{{#each doc.items}}--><tr><td>{{qty}}</td></tr><!--{{/each}}--></tbody></table>'
            . '<img src="{{company.logo}}"><img src="http://localhost/files/1"><a href="https://contoh.test">x</a>';

        $this->assertSame([], (new PrintTemplateGuard('localhost'))->violations($html));
    }

    public function test_keeps_handlebars_blocks_around_attributes(): void {
        $html = '<td {{#if doc.bold}}class="b"{{else}}class="n"{{/if}} {{!-- catatan --}}><img src="{{logo}}">{{! pendek }}</td>'
            . '<div{{#if a}} hidden{{/if}}>{{{doc.note}}}</div>'
            . '<img src="{{#if logo}}{{logo}}{{else}}/img/x.png{{/if}}">'
            . '<img src="{{lookup company "logo"}}" title="{{#if (eq a "}")}}x{{/if}}">';

        $this->assertSame([], (new PrintTemplateGuard('localhost'))->violations($html));
    }

    public function test_keeps_plain_literals_in_helpers(): void {
        $html = '<th>{{label "items.qty"}}</th><td>{{formatDate doc.date "DD/MM/YYYY"}}</td>'
            . '{{{approvalSignature role="creator" showName=true}}}'
            . '<div {{#if (eq doc.kind "<")}}hidden{{/if}}><img src="{{lookup company "logo"}}"></div>'
            . '<img srcset="/a.png 1x, /b.png 2x"><img srcset="data:image/jpeg;base64,//8AAA= 1x, /b.png 2x"><svg><rect fill="url(#a)" title="a (http://x)"></rect></svg>';

        $this->assertSame([], (new PrintTemplateGuard('localhost'))->violations($html));
    }

    /** Potongan yang tidak pernah membentuk alamat luar tetap boleh. */
    public function test_keeps_addresses_built_from_several_tags(): void {
        $html = '<img src="{{#if doc.logo}}{{lookup doc "logo"}}{{else}}{{companyDetail "logo"}}{{/if}}">'
            . '<img src="/files/{{lookup doc "file_id"}}/{{lookup doc "size"}}"><a href="/salesOrders/{{lookup doc "id"}}/{{label "x"}}">a</a>'
            . '<a href="tel:{{companyDetail "phone_code"}}{{companyDetail "phone"}}">b</a>'
            . '{{#with (formatDate doc.date "HH:mm")}}<td>{{this}}</td>{{/with}}'
            . '{{#each (infoColumns type="a" key="b" from="c" to="d")}}<img src="http://localhost/{{x}}/{{y}}/{{z}}/{{w}}/{{v}}">{{/each}}';

        $html .= '{{#with "Total ="}}<b>{{this}}</b>{{/with}}<img src="data:{{doc.mime}};base64,{{doc.data}}">';
        foreach (range(1, 60) as $column) {
            $html .= "{{#infoColumns columns key=\"kolom{$column}\" title=\"Judul {$column}\"}}{{title}}{{/infoColumns}}";
        }
        $html .= '<img src="{{#if doc.logo}}{{doc.logo}}{{else if doc.company}}{{doc.company.logo}}{{else}}{{company.logo}}{{/if}}">';

        $this->assertSame([], (new PrintTemplateGuard('localhost'))->violations($html));
    }

    /** Merangkai alamat punya batas kerja, supaya kiriman kecil tidak menahan server. */
    public function test_a_template_with_too_many_address_parts_is_refused_quickly(): void {
        $html = '';
        foreach (range(1, 2000) as $part) {
            $html .= "{{#with \"http://a{$part}/\"}}{{/with}}";
        }
        $start = microtime(true);

        $this->assertContains('{{', (new PrintTemplateGuard('localhost'))->violations($html . str_repeat('<img src="{{x}}{{x}}">', 50)));
        $this->assertLessThan(10, microtime(true) - $start);
    }

    public function test_keeps_own_addresses_and_data_in_css(): void {
        $css = '.a{background:url("data:image/svg+xml,<svg xmlns=\'http://www.w3.org/2000/svg\'/>")}'
            . '.b{background:url(data:image/png;base64,AA//BB==)}'
            . '.c{background:url(/files/{{id}}/view)}.d{background:url("http://localhost/x.png")}'
            . '.e::before{content:"\201C a / b"}.f{scroll-behavior:smooth;overscroll-behavior:none}'
            . '@font-face{font-family:x;src:url(data:application/font-woff;base64,AA)}@font-face{font-family:y;src:url(data:font/woff2;base64,AA)}';

        $this->assertSame([], (new PrintTemplateGuard('localhost'))->violations('', $css));
    }

    public function test_seeded_templates_pass(): void {
        $this->seed(StandardPrintTemplateSeeder::class);
        $guard = new PrintTemplateGuard('localhost');

        $templates = PrintTemplate::query()->get();
        $this->assertNotEmpty($templates);
        foreach ($templates as $template) {
            $project = \is_string($template->template) ? json_decode($template->template, true) : $template->template;
            $this->assertSame([], $guard->violations($template->html, $template->css, $project), $template->name);
        }
    }
}
