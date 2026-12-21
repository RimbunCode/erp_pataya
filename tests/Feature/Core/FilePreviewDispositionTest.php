<?php

namespace Tests\Feature\Core;

use App\Http\Controllers\Core\FileController;
use App\Models\Core\File;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pratinjau berkas unggahan: hanya gambar raster dan PDF yang tampil inline; SVG berisi skrip, HTML, dan PHP selalu
 * diunduh supaya tidak jalan di origin aplikasi (stored XSS, temuan SEC5 20 Desember 2026).
 */
class FilePreviewDispositionTest extends TestCase {
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function uploads(): array {
        return [
            'svg dengan skrip' => ['xss.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'attachment'],
            'html'             => ['page.html', '<html><script>alert(1)</script></html>', 'attachment'],
            'php'              => ['shell.php', "<?php echo 'x';", 'attachment'],
            'png'              => ['pic.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/iZk9HQAAAABJRU5ErkJggg=='), 'inline'],
        ];
    }

    #[DataProvider('uploads')]
    public function test_preview_disposition_follows_mime_type(string $name, string $content, string $expected): void {
        Storage::fake();
        Storage::put("files/$name", $content);

        $file = (new File)->forceFill(['id' => 'file-' . md5($name), 'name' => $name, 'path' => "files/$name", 'is_public' => true]);

        $response = app(FileController::class)->preview(Request::create('/'), $file);

        $this->assertStringStartsWith($expected, $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function test_download_name_keeps_the_validated_extension(): void {
        Storage::fake();
        Storage::put('files/a.txt', 'halo');
        $file = (new File)->forceFill(['id' => 'file-nama', 'name' => 'INV/001.bat', 'path' => 'files/a.txt', 'extension' => 'txt', 'is_public' => true]);

        $disposition = app(FileController::class)->preview(Request::create('/'), $file)->headers->get('Content-Disposition');

        $this->assertStringContainsString('INV-001.bat.txt', $disposition);
    }

}
