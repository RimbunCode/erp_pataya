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
            'handler event'  => ['<img src="x" onerror="a()">', '', null],
            'skrip'          => ['<script>a()</script>', '', null],
            'URL aktif'      => ['<a href=" java&#9;script:a()">x</a>', '', null],
            'gambar luar'    => ['<img src="//luar.test/x.png">', '', null],
            'url() luar'     => ['', '.a{background:url(http://luar.test/a)}', null],
            '@import luar'   => ['', "@import 'http://luar.test/a.css';", null],
            'data editor'    => ['', '', ['pages' => [['component' => ['components' => [['tagName' => 'img', 'attributes' => ['onload' => 'a()']]]]]]]],
            'skrip komponen' => ['', '', ['pages' => [['component' => ['script' => 'a()']]]]],
        ];
    }

    #[DataProvider('rejected')]
    public function test_rejects_unsafe_content(string $html, string $css, ?array $project): void {
        $this->assertNotSame([], (new PrintTemplateGuard('localhost'))->violations($html, $css, $project));
    }

    public function test_keeps_handlebars_and_own_resources(): void {
        $html = '<table><tbody><!--{{#each doc.items}}--><tr><td>{{qty}}</td></tr><!--{{/each}}--></tbody></table>'
            . '<img src="{{company.logo}}"><img src="http://localhost/files/1"><a href="https://contoh.test">x</a>';

        $this->assertSame([], (new PrintTemplateGuard('localhost'))->violations($html));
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
