<?php

namespace Tests\Feature\Core;

use App\Http\Requests\CRM\QuotationRequest;
use App\Http\Requests\CRM\QuotationSectionTemplateRequest;
use App\Http\Requests\Helpdesk\TicketRequest;
use App\Http\Requests\Helpdesk\TicketResponseRequest;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Gambar pada editor hanya dari alamat aplikasi sendiri, di keempat titik masuk (HTML dan JSON). */
class OwnImageContentTest extends TestCase {
    private const OWN     = '/files/01abc/preview';
    private const MENTION = ['type' => 'mention', 'attrs' => ['id' => '01usr', 'label' => 'Budi']];

    protected function setUp(): void {
        parent::setUp();
        config(['app.url' => 'https://erp.test']);
    }

    /** @return iterable<string, array{class-string<FormRequest>, bool}> */
    public static function requests(): iterable {
        yield 'tiket' => [TicketRequest::class, false];
        yield 'balasan tiket' => [TicketResponseRequest::class, false];
        yield 'template bagian' => [QuotationSectionTemplateRequest::class, false];
        yield 'bagian penawaran' => [QuotationRequest::class, true];
    }

    /**
     * Jalankan permintaan; kembalikan galat gambar (bila ada) dan isi sesudah disiapkan.
     *
     * @param  class-string<FormRequest>  $class
     * @param  array<string, mixed>  $body
     * @return array{bool, array<string, mixed>}
     */
    private function submit(string $class, bool $inSections, array $body): array {
        $request = $class::create('/uji', 'POST', $inSections ? ['sections' => [$body]] : $body);
        $request->setContainer($this->app)->setRedirector($this->app['redirect']);
        $errors = [];
        try {
            $request->validateResolved();
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
        }
        $rejected = \in_array(__('validation.own_image'), $errors[$inSections ? 'sections.0.content' : 'content'] ?? [], true);

        return [$rejected, $inSections ? $request->input('sections.0') : $request->all()];
    }

    /** @param  class-string<FormRequest>  $class */
    #[DataProvider('requests')]
    public function test_own_images_and_mentions_are_kept(string $class, bool $inSections): void {
        foreach ([self::OWN, 'https://erp.test/storage/a.png'] as $src) {
            $json               = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => $src]], self::MENTION]];
            [$rejected, $input] = $this->submit($class, $inSections, ['content' => '<p><img src="' . $src . '"></p>', 'content_json' => $json]);

            $this->assertFalse($rejected, $src);
            $this->assertStringContainsString($src, $input['content']);
            $this->assertSame($json, $input['content_json']);
        }
    }

    /** @param  class-string<FormRequest>  $class */
    #[DataProvider('requests')]
    public function test_foreign_images_are_rejected_in_html_and_json(string $class, bool $inSections): void {
        $foreign = [
            'https://luar.test/a.png', '//luar.test/a.png', '\\\\luar.test/a.png', '/\\luar.test/a.png', 'data:image/png;base64,AA',
            'https://erp.test.luar.test/a.png', 'https://erp.test@luar.test/a.png', 'https://erp.test:81/a.png',
        ];
        foreach ($foreign as $src) {
            $this->assertTrue($this->submit($class, $inSections, ['content' => '<p><img src="' . htmlspecialchars($src) . '"></p>'])[0], 'html ' . $src);
            $this->assertTrue($this->submit($class, $inSections, ['content_json' => ['content' => [['type' => 'image', 'attrs' => ['src' => $src]]]]])[0], 'json ' . $src);
        }
        $this->assertTrue($this->submit($class, $inSections, ['content_json' => ['attrs' => ['src' => [self::OWN]]]])[0], 'bukan string');
        $this->assertTrue($this->submit($class, $inSections, ['content' => '<img src="' . self::OWN . '" srcset="https://luar.test/a.png 2x">'])[0], 'srcset');
    }

    public function test_ticket_style_that_loads_a_resource_is_rejected(): void {
        $this->assertTrue($this->submit(TicketRequest::class, false, ['content' => '<p style="background:url(https://luar.test/a.png)">x</p>'])[0]);
    }

    public function test_external_sources_on_other_elements_are_rejected(): void {
        $rejected = [
            '<video poster="https://luar.test/a.png"></video>',
            '<input type="image" src="https://luar.test/a.png">',
            '<svg><image href="https://luar.test/a.png"/></svg>',
            '<svg><image xlink:href="https://luar.test/a.png"/></svg>',
            '<svg><use href="https://luar.test/a.svg#x"/></svg>',
            '<img srcset="https://luar.test/a.png 1x">',
            '<div style="background:url(https://luar.test/a.png)">x</div>',
            '<style>@import "https://luar.test/a.css";</style>',
            '<!--[if mso]><img src="https://luar.test/a.png"><![endif]-->',
            '<base href="https://luar.test/">',
            '<table background="https://luar.test/a.png"></table>',
            '<link rel="preload" as="image" imagesrcset="https://luar.test/a.png 1x">',
            '<svg><image href="/a.png"><set attributeName="href" to="https://luar.test/a.png"/></image></svg>',
            '<svg><image href="/a.png"><animate attributeName="xlink:href" values="https://luar.test/a.png"/></image></svg>',
            '<meta http-equiv="Refresh" content="0;url=https://luar.test/">',
            '<iframe srcdoc="&lt;img src=&quot;https://luar.test/a.png&quot;&gt;"></iframe>',
        ];
        foreach ($rejected as $html) {
            try {
                OwnImageGuard::assert('body', $html, null);
                $this->fail($html);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('body', $exception->errors());
            }
        }

        OwnImageGuard::assert('body', '<a href="https://luar.test/">x</a><svg><rect fill="url(#g)"/></svg><div style="color:rgb(0,0,0)">x</div>'
            . '<svg><rect><animate attributeName="x" to="1"/></rect></svg><iframe srcdoc="&lt;img src=&quot;/a.png&quot;&gt;"></iframe>', null);
    }
}
