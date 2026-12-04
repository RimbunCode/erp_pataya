<?php

namespace App\Services\Finances\Ledger;

use Illuminate\Support\Facades\Cache;

/**
 * Hasil `finance:reconcile-balances` terakhir (Finance Fase 5, Requirement 3.6-3.7), disimpan di cache. Proyeksi saldo
 * hanya dipakai pembaca bila hasil terakhir hijau; tanpa catatan (belum pernah direkonsiliasi, cache dibersihkan)
 * dianggap belum terbukti, sehingga pembaca jatuh ke agregasi langsung.
 */
final class BalanceProjectionStatus {
    public const CACHE_KEY = 'finance.balance_projection.status';

    /** Rekonsiliasi terakhir hijau. */
    public const STATE_OK = 'ok';

    /** Rekonsiliasi terakhir menemukan selisih. */
    public const STATE_FAILED = 'failed';

    /** Belum ada hasil rekonsiliasi. */
    public const STATE_UNKNOWN = 'unknown';

    /** Zona waktu perusahaan berubah sejak rekonsiliasi: batas periode terhadap tanggal tidak lagi terbukti. */
    public const STATE_STALE_TIMEZONE = 'stale_timezone';

    /**
     * @param  list<string>  $misalignedPeriodIds  periode yang memuat baris bertanggal di luar rentangnya
     */
    public function record(bool $failed, int $mismatches, array $misalignedPeriodIds, string $timezone): void {
        Cache::forever(self::CACHE_KEY, [
            'failed'             => $failed,
            'mismatches'         => $mismatches,
            'misaligned_periods' => array_values($misalignedPeriodIds),
            'timezone'           => $timezone,
            'checked_at'         => now()->toIso8601String(),
        ]);
    }

    /**
     * @return array{failed: bool, mismatches: int, misaligned_periods: list<string>, timezone: string, checked_at: string}|null
     */
    public function current(): ?array {
        $status = Cache::get(self::CACHE_KEY);

        return \is_array($status) ? $status : null;
    }

    public function state(string $companyTimezone): string {
        $status = $this->current();

        return match (true) {
            $status === null                         => self::STATE_UNKNOWN,
            $status['failed']                        => self::STATE_FAILED,
            $status['timezone'] !== $companyTimezone => self::STATE_STALE_TIMEZONE,
            default                                  => self::STATE_OK,
        };
    }

    public function forget(): void {
        Cache::forget(self::CACHE_KEY);
    }
}
