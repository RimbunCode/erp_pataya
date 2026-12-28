<?php

namespace Tests\Feature\Core;

use App\Models\Core\File;
use App\Models\Core\PrintTemplate;
use App\Models\User\User;
use App\Services\Core\PrintTemplate\PdfExportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Gambar unggahan disisipkan ke PDF server sebagai `data:`, dengan izin berkas; selain itu dibiarkan. */
class OwnImageInlinePdfTest extends TestCase {
    use RefreshDatabase;

    /** PNG 1x1. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';

    protected function setUp(): void {
        parent::setUp();
        Storage::fake();
        config(['app.url' => 'https://erp.test']);
        Schema::table('files', function (Blueprint $table): void {
            if (! Schema::hasColumn('files', 'is_example')) {
                $table->boolean('is_example')->default(false);
            }
            foreach (['created_by_id', 'parent_id', 'lft', 'rgt', 'depth'] as $column) {
                if (! Schema::hasColumn('files', $column)) {
                    \str_ends_with($column, '_id') ? $table->ulid($column)->nullable() : $table->unsignedBigInteger($column)->nullable();
                }
            }
        });
    }

    private function file(string $content, bool $public = false, ?User $owner = null): File {
        $path = 'files/' . Str::random(8) . '.png';
        Storage::put($path, $content);

        return File::create(['name' => 'gambar', 'path' => $path, 'extension' => 'png', 'mime_type' => 'image/png', 'is_public' => $public, 'created_by_id' => $owner?->id]);
    }

    /** HTML yang diterima kedua renderer. */
    private function rendered(string $src, ?User $user = null): string {
        $service = new class extends PdfExportService
        {
            public string $html = '';

            protected function tryWkhtmltopdf(string $html, PrintTemplate $template): ?string {
                $this->html = $html;

                return '%PDF-uji';
            }
        };
        $service->generate('<p><img src="' . htmlspecialchars($src) . '"></p>', new PrintTemplate, $user);

        return $service->html;
    }

    public function test_signed_in_user_gets_uploaded_images_embedded(): void {
        $user = User::factory()->create();
        $file = $this->file(base64_decode(self::PNG), owner: $user);

        foreach (["/files/{$file->id}/preview", "https://erp.test/files/{$file->id}/preview?v=1"] as $src) {
            $this->assertStringContainsString('src="data:image/png;base64,' . self::PNG, $this->rendered($src, $user), $src);
        }
    }

    public function test_only_uploaded_images_are_embedded(): void {
        $user  = User::factory()->create();
        $image = $this->file(base64_decode(self::PNG), owner: $user);
        $text  = $this->file('rahasia bukan gambar', owner: $user);
        foreach ([
            '/files/' . Str::ulid() . '/preview', "/files/{$text->id}/preview", '/files/../.env', "/files/{$image->id}/preview/../../.env",
            "https://luar.test/files/{$image->id}/preview", "//luar.test/files/{$image->id}/preview", '/' . $image->path,
        ] as $src) {
            $this->assertStringNotContainsString('data:', $this->rendered($src, $user), $src);
        }
    }

    public function test_without_a_user_only_public_files(): void {
        $private = $this->file(base64_decode(self::PNG), owner: User::factory()->create());
        $public  = $this->file(base64_decode(self::PNG), public: true);

        $this->assertStringContainsString('data:image/png', $this->rendered("/files/{$public->id}/preview"));
        $this->assertStringNotContainsString('data:', $this->rendered("/files/{$private->id}/preview"));
    }

    public function test_dompdf_output_contains_the_image(): void {
        config(['pdf.wkhtmltopdf_binary' => null]);
        $user     = User::factory()->create();
        $file     = $this->file(base64_decode(self::PNG), owner: $user);
        $template = (new PrintTemplate)->forceFill(['width' => 21, 'height' => 29.7, 'unit' => 'cm']);

        $pdf = (new PdfExportService)->generate('<p>x</p><img src="/files/' . $file->id . '/preview" width="10" height="10">', $template, $user);

        $this->assertStringContainsString('/Subtype /Image', $pdf);
    }
}
