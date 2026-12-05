<?php

namespace App\Services\Report\Finance;

use InvalidArgumentException;

/**
 * Rentang hari kalender (zona perusahaan) untuk laporan keuangan; kedua ujungnya inklusif. Null = tidak dibatasi.
 */
final class DateRange {
    /**
     * @throws InvalidArgumentException bila bukan `Y-m-d` yang sah atau `from` sesudah `to`
     */
    public function __construct(
        public readonly ?string $from = null,
        public readonly ?string $to = null,
    ) {
        foreach ([$from, $to] as $day) {
            if ($day !== null && ! self::isDay($day)) {
                throw new InvalidArgumentException("Date must be Y-m-d: {$day}");
            }
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException("Date range is reversed: {$from} > {$to}");
        }
    }

    public static function isDay(string $day): bool {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
