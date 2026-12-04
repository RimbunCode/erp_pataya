<?php

namespace App\Exceptions\Finances;

use RuntimeException;

/**
 * Upaya mengubah atau menghapus alokasi pembayaran lewat model (Finance Fase 4, Requirement 5.7). Satu-satunya
 * perubahan yang diterima adalah `active` menjadi `reversed` beserta tanggal efektif pembalikannya. Guard ini
 * melindungi dari penggunaan ORM yang tidak disengaja, bukan dari query builder atau SQL langsung.
 */
class ImmutableAllocationException extends RuntimeException {
    public static function update(): self {
        return new self(__('finances/paymentAllocation.errors.immutable_update'));
    }

    public static function delete(): self {
        return new self(__('finances/paymentAllocation.errors.immutable_delete'));
    }
}
