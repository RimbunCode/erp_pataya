<?php

namespace App\Exceptions\Finances;

use RuntimeException;

/**
 * Posting ke periode fiskal yang tertutup (`soft_closed` tanpa izin, atau `hard_closed`) atau tidak terdefinisi saat
 * penegakan aktif (Finance Fase 1, Requirement 6.5; Fase 6, Requirement 1.4-1.5).
 */
class ClosedPeriodException extends RuntimeException {
    public static function closed(string $periodName, string $date): self {
        return new self(__('finances/journal.errors.period_closed', ['period' => $periodName, 'date' => $date]));
    }

    /**
     * Periode `soft_closed`: hanya pengguna ber-izin `post_in_soft_closed` (atau draft `allowSoftClosed`) yang boleh memposting.
     */
    public static function softClosed(string $periodName, string $date): self {
        return new self(__('finances/journal.errors.period_soft_closed', ['period' => $periodName, 'date' => $date]));
    }

    /**
     * Periode `hard_closed`: tidak ada posting sama sekali; satu-satunya jalan adalah membukanya kembali.
     */
    public static function hardClosed(string $periodName, string $date): self {
        return new self(__('finances/journal.errors.period_hard_closed', ['period' => $periodName, 'date' => $date]));
    }

    public static function notDefined(string $date): self {
        return new self(__('finances/journal.errors.period_not_defined', ['date' => $date]));
    }
}
