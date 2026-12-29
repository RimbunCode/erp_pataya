<?php

namespace Tests\Feature\Core\PrintTemplate;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\PrintTemplate;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\PrintTemplate\PdfExportService;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AffiliatesWithMainBranch;
use Tests\TestCase;

class PrintPdfControllerTest extends TestCase {
    use AffiliatesWithMainBranch, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([
            AppMiddleware::class,
            EnsureUserIsOnboarded::class,
            HandleInertiaRequests::class,
            LanguageMiddleware::class,
        ]);

        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn (Blueprint $table) => $table->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, File::class, SalesOrder::class] as $model) {
            $model::initPermissions();
        }

        config(['pdf.wkhtmltopdf_binary' => storage_path('app/bin/does-not-exist-binary')]);
    }

    public function test_user_without_print_permission_is_forbidden(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $printTemplate = $this->createPrintTemplate();
        $salesOrder    = $this->createSalesOrder();

        $response = $this->actingAs($user)
            ->withSession(['permissions' => $this->makePermissions(canPrint: false)])
            ->postJson(route('salesOrders.print.pdf', ['salesOrder' => $salesOrder->id, 'printTemplate' => $printTemplate->id]));

        $response->assertForbidden();
    }

    public function test_user_with_print_permission_receives_pdf_binary(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $printTemplate = $this->createPrintTemplate();
        $salesOrder    = $this->createSalesOrder();

        $response = $this->actingAs($user)
            ->withSession(['permissions' => $this->makePermissions(canPrint: true)])
            ->postJson(route('salesOrders.print.pdf', ['salesOrder' => $salesOrder->id, 'printTemplate' => $printTemplate->id]));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_manual_download_also_attaches_pdf_to_document(): void {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);
        $printTemplate = $this->createPrintTemplate();
        $salesOrder    = $this->createSalesOrder();

        $response = $this->actingAs($user)
            ->withSession(['permissions' => $this->makePermissions(canPrint: true)])
            ->postJson(route('salesOrders.print.pdf', ['salesOrder' => $salesOrder->id, 'printTemplate' => $printTemplate->id]));

        $response->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->getContent());

        $fileable = Fileable::where('fileable_id', $salesOrder->id)
            ->where('fileable_type', SalesOrder::class)
            ->first();

        $this->assertNotNull($fileable, 'Expected the manual download to also attach a Fileable record');
        $this->assertSame('application/pdf', $fileable->file->mime_type);
        $this->assertTrue($fileable->is_generated_pdf);
    }

    /** Isi PDF berasal dari template dan data dokumen; `html` kiriman browser tidak pernah dipakai. */
    public function test_html_from_the_browser_is_ignored(): void {
        $html       = null;
        $salesOrder = $this->createSalesOrder();
        $template   = $this->createPrintTemplate(['html' => '<p>Nomor {{doc.code}}</p>', 'orientation' => 'portrait']);
        $this->mock(PdfExportService::class, function ($mock) use (&$html, $salesOrder): void {
            $mock->shouldReceive('generate')->once()->andReturnUsing(function (string $rendered, PrintTemplate $used, $user, $branch, $document) use (&$html, $salesOrder): string {
                $html = $rendered;
                $this->assertTrue($salesOrder->is($document));
                $this->assertSame('landscape', $used->orientation);

                return '%PDF-uji';
            });
        });

        $this->download($salesOrder, $template, ['html' => '<h1>FAKTUR PALSU</h1>', 'orientation' => 'landscape', 'name' => 'diganti'])->assertOk();

        $this->assertStringContainsString('SO-TEST-001', $html);
        $this->assertStringNotContainsString('PALSU', $html);
        $this->assertSame(['portrait', 'Test Print Template'], [$template->fresh()->orientation, $template->fresh()->name]);
    }

    public function test_template_of_another_model_is_not_found(): void {
        $this->download($this->createSalesOrder(), $this->createPrintTemplate(['model' => PurchaseOrder::class]))->assertNotFound();
        $this->assertSame(0, Fileable::count());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function invalidSettings(): array {
        return [
            'orientasi'       => [['orientation' => 'miring']],
            'ukuran'          => [['width' => -1]],
            'bahasa'          => [['default_language' => '../en']],
            'kop tidak ada'   => [['letter_head_id' => 'tidak-ada']],
        ];
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('invalidSettings')]
    public function test_invalid_display_settings_are_rejected(array $settings): void {
        $this->download($this->createSalesOrder(), $this->createPrintTemplate(), $settings)->assertUnprocessable();
    }

    /** Nilai yang sah di form template juga sah saat mencetak; karakter pemutus string CSS di-escape, bukan ditolak. */
    public function test_free_text_settings_are_accepted_and_escaped(): void {
        $html = '';
        $this->mock(PdfExportService::class, function ($mock) use (&$html): void {
            $mock->shouldReceive('generate')->once()->andReturnUsing(function (string $rendered) use (&$html): string {
                $html = $rendered;

                return '%PDF-uji';
            });
        });

        $this->download($this->createSalesOrder(), $this->createPrintTemplate(['page_number' => 'bottom_center']), [
            'page_number_format' => "Hal. \"a' </style> :page dari :total", 'default_language' => 'en_US', 'font_family' => '"Times New Roman", serif',
        ])->assertOk();

        $this->assertStringContainsString("content: 'Hal. \\22 a\\27  \\3c /style\\3e  ' counter(page) ' dari ' counter(pages) ''", $html);
    }

    /** @param  array<string, mixed>  $body */
    private function download(SalesOrder $salesOrder, PrintTemplate $template, array $body = []): TestResponse {
        $user = User::factory()->create();
        $this->affiliateWithMainBranch($user);

        return $this->actingAs($user)
            ->withSession(['permissions' => $this->makePermissions(canPrint: true)])
            ->postJson(route('salesOrders.print.pdf', ['salesOrder' => $salesOrder->id, 'printTemplate' => $template->id]), $body);
    }

    private function createPrintTemplate(array $overrides = []): PrintTemplate {
        return PrintTemplate::create(array_merge([
            'name'           => 'Test Print Template',
            'name_model'     => 'SalesOrders',
            'model'          => SalesOrder::class,
            'is_default'     => true,
            'orientation'    => 'portrait',
            'unit'           => 'cm',
            'width'          => 21,
            'height'         => 29.7,
            'used_relations' => ['_none'],
        ], $overrides));
    }

    private function createSalesOrder(): SalesOrder {
        return SalesOrderFactory::new()->create(['code' => 'SO-TEST-001']);
    }

    /**
     * @return array<string, mixed>
     */
    private function makePermissions(bool $canPrint): array {
        return [
            SalesOrder::class => [
                0 => [
                    [
                        'model'        => SalesOrder::class,
                        'level'        => 0,
                        'only_creator' => false,
                        'permissions'  => [
                            'select' => true,
                            'read'   => true,
                            'write'  => true,
                            'create' => true,
                            'delete' => true,
                            'print'  => $canPrint,
                        ],
                    ],
                ],
            ],
        ];
    }
}
