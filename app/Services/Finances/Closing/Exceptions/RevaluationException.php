<?php

namespace App\Services\Finances\Closing\Exceptions;

use RuntimeException;

/**
 * Revaluasi unrealized FX tidak dapat dilanjutkan (Finance Fase 6, Requirement 4): kurs `closing` kurang, periode tujuan
 * pembalikan tidak ada atau tidak terbuka, peran akun belum dipetakan, revaluasi ganda, dan sejenisnya. Pesan
 * berlokalisasi lewat `finances/fxRevaluation.errors.{reason}`; `reason` adalah kode alasannya.
 */
class RevaluationException extends RuntimeException {
    /**
     * @param  array<string, scalar>  $replace
     */
    public function __construct(public readonly string $reason, array $replace = []) {
        parent::__construct(__("finances/fxRevaluation.errors.{$reason}", $replace));
    }

    /**
     * @param  array<string, scalar>  $replace
     */
    public static function because(string $reason, array $replace = []): self {
        return new self($reason, $replace);
    }
}
