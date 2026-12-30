<?php

namespace App\Services\Core\PrintTemplate;

use Illuminate\Database\Eloquent\Model;

/**
 * Membawa model ke helper tanda tangan tanpa membuat atributnya terbaca dari template. `ArrayAccess` kosong karena
 * template membaca nilai seperti array; tanpanya `{{documentRef.x}}` menggagalkan render.
 *
 * @implements \ArrayAccess<mixed, null>
 */
final class PrintDocumentRef implements \ArrayAccess {
    public function __construct(private readonly Model $model) {}

    public function model(): Model {
        return $this->model;
    }

    public function offsetExists(mixed $offset): bool {
        return false;
    }

    public function offsetGet(mixed $offset): mixed {
        return null;
    }

    public function offsetSet(mixed $offset, mixed $value): void {}

    public function offsetUnset(mixed $offset): void {}
}
