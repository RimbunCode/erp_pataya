<?php

namespace Tests\Feature\Core;

use App\Rules\SafeUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SafeUploadTest extends TestCase {
    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function files(): array {
        return [
            'php'                   => ['shell.php', '<?php echo 1;', false],
            'php bertitik di ujung' => ['shell.php.', '<?php echo 1;', false],
            'isi php bernama txt'   => ['note.txt', '<?php echo 1;', false],
            'svg'                   => ['a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>', false],
            'html bernama png'      => ['a.png', '<!DOCTYPE html><html><body>x</body></html>', false],
            'kosong'                => ['a.pdf', '', false],
            'teks biasa'            => ['catatan.txt', 'halo', true],
            'csv'                   => ['data.csv', "a,b\n1,2\n", true],
        ];
    }

    #[DataProvider('files')]
    public function test_dangerous_and_empty_files_are_rejected(string $name, string $content, bool $passes): void {
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, $content);
        $file = new UploadedFile($path, $name, null, null, true);

        $this->assertSame($passes, Validator::make(['file' => $file], ['file' => ['file', new SafeUpload]])->passes());

        unlink($path);
    }
}
