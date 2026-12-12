<?php

namespace Tests\Unit\Core;

use App\Services\Core\BranchAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tujuan pengalihan setelah konfirmasi pindah cabang hanya boleh path internal (SEC-10).
 */
class InternalRedirectTest extends TestCase {
    /**
     * @return array<string, array{0: mixed}>
     */
    public static function rejected(): array {
        return [
            'null'              => [null],
            'array'             => [['/a']],
            'empty'             => [''],
            'absolute url'      => ['https://evil.example/a'],
            'protocol-relative' => ['//evil.example/a'],
            'backslash'         => ['/\evil.example'],
            'backslash in path' => ['/a\b'],
            'no leading slash'  => ['evil.example/a'],
            'javascript scheme' => ['javascript:alert(1)'],
            'tab inside'        => ["/\t/evil.example"],
            'newline inside'    => ["/a\nb"],
            'carriage return'   => ["/a\rb"],
            'null byte'         => ["/a\0b"],
            'too long'          => ['/' . str_repeat('a', 2000)],
        ];
    }

    #[DataProvider('rejected')]
    public function test_unsafe_targets_are_rejected(mixed $target): void {
        $this->assertNull(BranchAccess::internalRedirect($target));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function accepted(): array {
        return [
            'path'              => ['/salesOrders/01abc'],
            'path with query'   => ['/salesOrders/01abc?tab=detail&x=1'],
            'encoded slashes'   => ['/%2f%2fevil.example'],
            'encoded backslash' => ['/%5cevil.example'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_internal_paths_are_kept_and_encoded_slashes_stay_inside_the_path(string $target): void {
        $this->assertSame($target, BranchAccess::internalRedirect($target));
        $this->assertNull(parse_url($target, \PHP_URL_HOST));
    }
}
