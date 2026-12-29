<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Deklarasi yang tidak cocok (signature trait, interface, atau induk) baru fatal saat class dimuat; `php -l` tidak
 * menangkapnya. Test ini memuat semua class di `app/`.
 */
class AppClassesLoadTest extends TestCase {
    public function test_every_class_in_app_can_be_loaded(): void {
        $root  = dirname(__DIR__, 2) . '/app';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = 'App\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            $this->assertTrue(class_exists($class) || trait_exists($class) || interface_exists($class) || enum_exists($class), $class);
        }
    }
}
