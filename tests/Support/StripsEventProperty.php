<?php

namespace Tests\Support;

use LogicException;

/**
 * Meniru event antrean yang diserialisasi sebelum sebuah properti ditambahkan: payload tanpa properti itu, sehingga
 * propertinya tidak terinisialisasi saat dibaca listener sesudah deploy.
 */
trait StripsEventProperty {
    protected function eventWithoutProperty(object $event, string $property): object {
        $payload = serialize($event);
        $entry   = 's:' . strlen($property) . ':"' . $property . '";';
        $at      = strpos($payload, $entry);
        if ($at === false) {
            throw new LogicException("Properti {$property} tidak ada pada payload.");
        }

        // Buang pasangan nama-nilai (nilai null `N;` atau string `s:n:"...";`), lalu kurangi jumlah properti objek terluar.
        $rest = substr($payload, $at + strlen($entry));
        if (preg_match('/^(N;|s:\d+:"[^"]*";)/', $rest, $value) !== 1) {
            throw new LogicException("Nilai properti {$property} tidak didukung oleh pembantu uji ini.");
        }
        $payload = substr($payload, 0, $at) . substr($rest, strlen($value[1]));
        $payload = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)(:\{)/', fn (array $m) => $m[1] . ((int) $m[2] - 1) . $m[3], $payload, 1);

        $copy = unserialize($payload);
        $this->assertFalse((new \ReflectionProperty($copy, $property))->isInitialized($copy), 'Properti harus tidak terinisialisasi.');

        return $copy;
    }
}
