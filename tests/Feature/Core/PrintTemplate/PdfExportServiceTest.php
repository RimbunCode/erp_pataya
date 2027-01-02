<?php

namespace Tests\Feature\Core\PrintTemplate;

use App\Models\Core\PrintTemplate;
use App\Services\Core\PrintTemplate\PdfExportService;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PdfExportServiceTest extends TestCase {
    protected function makeTemplate(): PrintTemplate {
        $template                = new PrintTemplate;
        $template->paper         = 'A4';
        $template->orientation   = 'portrait';
        $template->unit          = 'cm';
        $template->width         = 21;
        $template->height        = 29.7;
        $template->margin_top    = 1;
        $template->margin_bottom = 1;
        $template->margin_left   = 1;
        $template->margin_right  = 1;

        return $template;
    }

    /**
     * Test fallback to dompdf when the configured wkhtmltopdf binary path does not exist.
     *
     * **Validates: Requirements 2.1, 2.2, 2.3**
     */
    public function test_falls_back_to_dompdf_when_binary_missing(): void {
        config(['pdf.wkhtmltopdf_binary' => storage_path('app/bin/does-not-exist-binary')]);
        Log::spy();

        $service = new PdfExportService;
        $pdf     = $service->generate('<html><body><h1>Hello</h1></body></html>', $this->makeTemplate());

        $this->assertStringStartsWith('%PDF-', $pdf);
        Log::shouldHaveReceived('warning')->once();
    }

    /**
     * Test fallback to dompdf when the wkhtmltopdf binary path is empty/unset.
     *
     * **Validates: Requirements 2.1, 2.2, 2.3**
     */
    public function test_falls_back_to_dompdf_when_binary_path_empty(): void {
        config(['pdf.wkhtmltopdf_binary' => '']);

        $service = new PdfExportService;
        $pdf     = $service->generate('<html><body><p>Test</p></body></html>', $this->makeTemplate());

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    /**
     * Test that remote/internal URLs are stripped from src/href before the
     * HTML reaches the PDF engine, preventing SSRF via attacker-controlled
     * resource URLs (e.g. cloud metadata endpoints, internal services).
     *
     * **Validates: Requirements 3.4**
     */
    public function test_sanitizes_remote_urls_to_prevent_ssrf(): void {
        config(['app.url' => 'https://erp.example.com']);

        $service  = new PdfExportService;
        $sanitize = new \ReflectionMethod($service, 'sanitizeRemoteUrls');
        $html     = '<html><body>'
            . '<img src="http://169.254.169.254/latest/meta-data/" id="attack">'
            . '<img src="http://internal-service.local/secret" id="internal">'
            . '<img src="https://erp.example.com/storage/logo.png" id="same-origin">'
            . '<img src="data:image/png;base64,aGVsbG8=" id="inline">'
            . '<img src="/storage/relative-logo.png" id="relative">'
            . '</body></html>';

        $result = $sanitize->invoke($service, $html);

        $this->assertStringNotContainsString('169.254.169.254', $result);
        $this->assertStringNotContainsString('internal-service.local', $result);
        $this->assertStringContainsString('https://erp.example.com/storage/logo.png', $result);
        $this->assertStringContainsString('data:image/png;base64,aGVsbG8=', $result);
        $this->assertStringContainsString('/storage/relative-logo.png', $result);
    }

    /**
     * Test that remote URLs hidden inside CSS (background: url(...), inline
     * style attributes, and @import) are also stripped, not just DOM
     * src/href attributes — closing the bypass an attacker could otherwise
     * use to trigger the same SSRF via CSS instead of markup.
     *
     * **Validates: Requirements 3.4**
     */
    public function test_sanitizes_remote_urls_inside_css(): void {
        config(['app.url' => 'https://erp.example.com']);

        $service  = new PdfExportService;
        $sanitize = new \ReflectionMethod($service, 'sanitizeRemoteUrls');
        $html     = '<html><head><style>'
            . '.attack { background: url(http://169.254.169.254/latest/meta-data/) }'
            . '@import url("http://internal-service.local/evil.css");'
            . '.ok { background: url(https://erp.example.com/storage/bg.png) }'
            . '</style></head><body>'
            . '<div style="background-image:url(http://internal-service.local/secret.png)" id="inline-attack"></div>'
            . '<div style="color:red" id="inline-safe"></div>'
            . '<video poster="http://169.254.169.254/poster.jpg" id="video-attack"></video>'
            . '<img srcset="http://internal-service.local/a.png 1x" id="srcset-attack">'
            . '</body></html>';

        $result = $sanitize->invoke($service, $html);

        $this->assertStringNotContainsString('169.254.169.254', $result);
        $this->assertStringNotContainsString('internal-service.local', $result);
        $this->assertStringContainsString('https://erp.example.com/storage/bg.png', $result);
        $this->assertStringContainsString('color:red', $result);
    }

    public function test_sanitizes_css_imports_escapes_and_image_sets(): void {
        config(['app.url' => 'https://erp.example.com']);

        $service  = new PdfExportService;
        $sanitize = new \ReflectionMethod($service, 'sanitizeRemoteUrls');
        $html     = '<html><head><style>'
            . "@import 'http://internal.test/a.css';"
            . '.a { background: \75rl(http://internal.test/b) }'
            . '.b { background: image-set("http://internal.test/c" 1x) }'
            . '.d { background: url("http://internal.test/d\'e") }'
            . '@import"http://internal.test/f.css";'
            . '.e { background: image-set("http://internal.test/g)h" 1x) }'
            . '.c::before { content: "\201C" }'
            . '</style></head><body></body></html>';

        $result = $sanitize->invoke($service, $html);

        $this->assertStringNotContainsString('internal.test', $result);
        $this->assertStringContainsString('\201C', $result);
    }

    public function test_css_with_an_address_hidden_by_escapes_is_dropped(): void {
        $sanitize = new \ReflectionMethod(PdfExportService::class, 'sanitizeCssUrls');
        $service  = new PdfExportService;
        $hidden   = [
            '.a{background:url(http\:\/\/internal.test/a)}',
            '@import "http\:\/\/internal.test/a.css";',
            ".a{background:url(\"ht\\\ntp://internal.test/a\")}",
            '.a{background:url(http:/internal.test/a)}',
            '.a{background:image-set("http://internal.test/a" 1x',
            '.a{background:url(file:///internal.test)}',
        ];
        foreach ($hidden as $css) {
            $this->assertStringNotContainsString('internal.test', $sanitize->invoke($service, $css, 'erp.example.com'), $css);
        }

        $own = '.a{background:url("https://erp.example.com/a.png");color:red}';
        $this->assertSame($own, $sanitize->invoke($service, $own, 'erp.example.com'));
    }

    /** Penjaga saat simpan tidak melihat alamat yang datang dari data dokumen, jadi semua elemen disaring di sini. */
    public function test_remote_urls_are_removed_from_every_element(): void {
        config(['app.url' => 'https://erp.example.com']);
        $sanitize = new \ReflectionMethod(PdfExportService::class, 'sanitizeRemoteUrls');
        $clean    = fn (string $html): string => $sanitize->invoke(new PdfExportService, "<body>{$html}</body>");

        $unsafe = [
            '<table background="http://internal.test/a"><tr><td background="//internal.test/a">x</td></tr></table>',
            '<input type="image" src="http://internal.test/a">',
            '<svg><filter><feImage xlink:href="http://internal.test/a"/></filter></svg>',
            '<svg><rect fill="url(http://internal.test/a)" mask="url(//internal.test/a)"/></svg>',
            '<iframe src="data:text/html,%3Cimg src=http://internal.test/a%3E"></iframe>',
            '<iframe src="data:image/svg+xml,%3Cimage href=http://internal.test/a%3E"></iframe>',
            '<link rel="stylesheet" href="data:text/css,@import url(http://internal.test/a)">',
            '<link rel="stylesheet" href="data:image/png,@import url(http://internal.test/a)">',
            '<link rel="stylesheet" href="&#12;data:image/png,@import url(http://internal.test/a)">',
            '<svg><use xlink:href="data:image/svg+xml,%3Cimage href=http://internal.test/a%3E"></use></svg>',
            '<style>@import url("data:image/png,@import url(http://internal.test/a)");</style>',
            '<svg><image><set attributeName="xlink:href" to="http://internal.test/a"/></image></svg>',
            '<svg><rect><animate attributeName="fill" values="url(http://internal.test/a)"/></rect></svg>',
            '<base href="http://internal.test/">',
            '<div srcset="http://internal.test/a 1x"></div>',
            '<img src="http://erp.example.com:443/internal.test">',
        ];
        foreach ($unsafe as $html) {
            $this->assertStringNotContainsString('internal.test', $clean($html), $html);
        }
        $this->assertStringNotContainsStringIgnoringCase('refresh', $clean('<meta http-equiv="Refresh" content="0;url=http://internal.test/">'));

        $this->assertStringContainsString('isi', $clean('<embed src="/x"><p>isi</p>'));
        $this->assertStringContainsString('src="data:;base64,AA"', $clean('<img src="data:;base64,AA">'));
        $font = '<style>@font-face{font-family:x;src:url(data:application/font-woff;base64,AA)}</style>';
        $this->assertStringContainsString('data:application/font-woff;base64,AA', $clean($font));

        $kept = $clean('<p title="http://x.test" style="color:red">a</p><svg><rect fill="url(#g)"></rect></svg><img src="https://erp.example.com:443/a.png">');
        foreach (['title="http://x.test"', 'style="color:red"', 'fill="url(#g)"', 'src="https://erp.example.com:443/a.png"'] as $part) {
            $this->assertStringContainsString($part, $kept);
        }
    }

    public function test_column_widths_and_non_latin_text_are_adapted_for_dompdf(): void {
        $adapt = new \ReflectionMethod(PdfExportService::class, 'forDompdf');
        $adapt->setAccessible(true);
        $table = '<table><colgroup><col style="width:80%;"><col></colgroup><tr><th>A</th><th>B</th></tr></table>';

        $result = $adapt->invoke(new PdfExportService, "<body>{$table}<p>漢</p></body>");

        $this->assertStringContainsString('<th style="width:80%;">A</th><th>B</th>', $result);
        $this->assertStringContainsString('DejaVu Sans', $result);
        $this->assertStringNotContainsString('DejaVu Sans', $adapt->invoke(new PdfExportService, '<body><p>café</p></body>'));
    }
}
