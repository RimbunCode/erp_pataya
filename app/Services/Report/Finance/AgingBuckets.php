<?php

namespace App\Services\Report\Finance;

use InvalidArgumentException;

/**
 * Kelompok umur piutang/utang (Finance Fase 5, Requirement 7.1): belum jatuh tempo, tiga rentang hari lewat jatuh
 * tempo menurut tiga batas dari setting, dan di atas batas terakhir. Batas dihitung per hari: hari jatuh tempo itu
 * sendiri (0 hari) belum jatuh tempo, dan hari sama dengan batas masih masuk rentang yang berakhir di batas itu.
 */
final class AgingBuckets {
    public const DEFAULT = [30, 60, 90];

    /** Jumlah batas; menentukan lima kelompok. */
    public const COUNT = 3;

    public const MAX_DAYS = 3650;

    /** Kolom kelompok umur, urut dari yang termuda. */
    public const COLUMNS = ['not_due', 'bucket_1', 'bucket_2', 'bucket_3', 'bucket_over'];

    /** @var array{0: int, 1: int, 2: int} */
    public readonly array $limits;

    /**
     * @param  array<mixed>  $limits
     *
     * @throws InvalidArgumentException bila bukan tiga bilangan bulat positif yang naik
     */
    public function __construct(array $limits = self::DEFAULT) {
        if (! self::isValid($limits)) {
            throw new InvalidArgumentException('Aging bucket limits must be ' . self::COUNT . ' strictly increasing integers.');
        }
        $this->limits = array_map(intval(...), $limits);
    }

    public static function isValid(mixed $limits): bool {
        if (! \is_array($limits) || ! array_is_list($limits) || \count($limits) !== self::COUNT) {
            return false;
        }

        $previous = 0;
        foreach ($limits as $limit) {
            if (filter_var($limit, FILTER_VALIDATE_INT) === false || \is_bool($limit) || (int) $limit <= $previous || (int) $limit > self::MAX_DAYS) {
                return false;
            }
            $previous = (int) $limit;
        }

        return true;
    }

    /**
     * @param  int  $daysOverdue  tanggal laporan dikurangi jatuh tempo, dalam hari kalender
     * @return string salah satu `COLUMNS`
     */
    public function column(int $daysOverdue): string {
        if ($daysOverdue <= 0) {
            return 'not_due';
        }
        foreach ($this->limits as $index => $limit) {
            if ($daysOverdue <= $limit) {
                return self::COLUMNS[$index + 1];
            }
        }

        return 'bucket_over';
    }

    /**
     * @return array<string, string> kolom => judul
     */
    public function labels(): array {
        [$first, $second, $third] = $this->limits;
        $range                    = fn (int $from, int $to): string => __('report.finance.aging.bucket.range', ['from' => $from, 'to' => $to]);

        return [
            'not_due'     => __('report.finance.aging.bucket.not_due'),
            'bucket_1'    => $range(1, $first),
            'bucket_2'    => $range($first + 1, $second),
            'bucket_3'    => $range($second + 1, $third),
            'bucket_over' => __('report.finance.aging.bucket.over', ['days' => $third]),
        ];
    }
}
