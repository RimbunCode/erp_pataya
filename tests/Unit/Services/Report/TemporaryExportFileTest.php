<?php

namespace Tests\Unit\Services\Report;

use App\Services\Report\Export\TemporaryExportFile;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Berkas ekspor sementara dihapus saat proses PHP berakhir, termasuk bila berakhir karena galat fatal.
 */
class TemporaryExportFileTest extends TestCase {
    public function test_the_file_is_removed_when_the_process_dies_with_a_fatal_error(): void {
        $script = 'require $argv[1];'
            . '$path = ' . TemporaryExportFile::class . '::create();'
            . 'echo $path, PHP_EOL, is_file($path) ? "ada" : "tidak", PHP_EOL;'
            . 'tidak_ada_fungsi_ini();';
        $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script, '--', \dirname(__DIR__, 4) . '/vendor/autoload.php']);
        $process->run();

        [$path, $existed] = explode(PHP_EOL, $process->getOutput());

        $this->assertFalse($process->isSuccessful());
        $this->assertSame('ada', $existed);
        $this->assertFileDoesNotExist($path);
    }

    public function test_an_already_removed_file_is_ignored_at_shutdown(): void {
        $script  = 'require $argv[1]; unlink(' . TemporaryExportFile::class . '::create()); echo "selesai";';
        $process = new Process([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script, '--', \dirname(__DIR__, 4) . '/vendor/autoload.php']);
        $process->run();

        $this->assertTrue($process->isSuccessful());
        $this->assertSame('selesai', $process->getOutput());
        $this->assertSame('', $process->getErrorOutput());
    }
}
