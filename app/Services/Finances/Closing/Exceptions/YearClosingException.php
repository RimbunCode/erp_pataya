<?php

namespace App\Services\Finances\Closing\Exceptions;

use RuntimeException;

/**
 * Penutupan atau pembukaan kembali tahun buku tidak dapat dilanjutkan (Finance Fase 6, Requirement 6 dan 7): prasyarat
 * belum terpenuhi, peran `retained_earnings` belum dipetakan, pratinjau berubah, dan sejenisnya. Pesan berlokalisasi
 * lewat `finances/yearEndClosing.errors.{reason}`; `reason` adalah kode alasannya.
 */
class YearClosingException extends RuntimeException {
    /**
     * @param  array<string, scalar>  $replace
     */
    public function __construct(public readonly string $reason, array $replace = []) {
        parent::__construct(__("finances/yearEndClosing.errors.{$reason}", $replace));
    }

    /**
     * @param  array<string, scalar>  $replace
     */
    public static function because(string $reason, array $replace = []): self {
        return new self($reason, $replace);
    }
}
