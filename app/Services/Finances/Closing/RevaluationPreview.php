<?php

namespace App\Services\Finances\Closing;

use App\Models\Finances\FiscalPeriod;
use Brick\Math\BigDecimal;

/**
 * Hasil `FxRevaluationService::preview()` (Finance Fase 6, Requirement 4.1): rincian per pos moneter, mata uang tanpa
 * kurs `closing`, pos yang tidak dapat direvaluasi, dan penghalang posting. Tidak menulis apa pun. Semua jumlah string
 * desimal bertanda debit - kredit pada mata uang dasar (kecuali `foreign_amount`: mata uang pos).
 *
 * Bentuk satu pos: `key`, `kind` (`receivable`, `payable`, `cash_bank`), `account_id`, `party_type`, `party_id`,
 * `document_type`, `document_id`, `document_code`, `currency`, `foreign_amount`, `carrying_base`, `target_base`,
 * `adjustment`, `rate`, `rate_date`. Penyesuaian positif = didebit pada akun posnya (untung unrealized), negatif =
 * dikredit (rugi unrealized).
 *
 * Bentuk satu pos tak dapat direvaluasi: `kind`, `account_id`, `reason`, `count`, `party_type`, `party_id`,
 * `document_type`, `document_id`, `document_code`, `currency`.
 */
final class RevaluationPreview {
    /**
     * @param  list<array<string, string|null>>  $positions  hanya pos yang punya saldo asing atau nilai dasar tercatat
     * @param  list<string>  $missingCurrencies  mata uang pos yang tidak punya kurs `closing` pada atau sebelum akhir periode dalam batas umur
     * @param  list<array<string, mixed>>  $nonRevaluable
     * @param  list<string>  $blockers  kode penghalang posting (`finances/fxRevaluation.errors.{kode}`)
     * @param  list<string>  $unmappedRoles
     * @param  array<string, string>  $rateDates  mata uang => tanggal kurs `closing` yang dipakai pos (pada atau sebelum `$asOf`)
     * @param  int  $rateMaxAgeDays  batas umur kurs (`fx_max_age_days`) saat pratinjau
     */
    public function __construct(
        public readonly FiscalPeriod $period,
        public readonly string $asOf,
        public readonly string $rateType,
        public readonly ?string $baseCurrency,
        public readonly int $minorUnit,
        public readonly array $positions,
        public readonly array $missingCurrencies,
        public readonly array $nonRevaluable,
        public readonly array $blockers,
        public readonly array $unmappedRoles,
        public readonly int $skippedAdvances,
        public readonly ?string $reverseOn,
        public readonly ?string $nextPeriodName,
        public readonly array $rateDates = [],
        public readonly int $rateMaxAgeDays = 0,
    ) {}

    /**
     * Mata uang yang kursnya tidak bertanggal tepat akhir periode (kurs terbaru sebelumnya dipakai, U-6-28): mata uang =>
     * tanggal kurs yang dipakai.
     *
     * @return array<string, string>
     */
    public function staleRates(): array {
        return array_filter($this->rateDates, fn (string $date): bool => $date !== $this->asOf);
    }

    /**
     * Pos yang masih perlu disesuaikan (penyesuaian tidak nol pada minor unit).
     *
     * @return list<array<string, string|null>>
     */
    public function pending(): array {
        return array_values(array_filter($this->positions, fn (array $position): bool => ! BigDecimal::of((string) $position['adjustment'])->isZero()));
    }

    public function totalGain(): string {
        return $this->sum(fn (BigDecimal $adjustment): bool => $adjustment->isPositive(), false);
    }

    public function totalLoss(): string {
        return $this->sum(fn (BigDecimal $adjustment): bool => $adjustment->isNegative(), true);
    }

    /** Bisa diposting: tidak ada penghalang, tidak ada mata uang tanpa kurs, dan ada penyesuaian. */
    public function canPost(): bool {
        return $this->blockers === [] && $this->missingCurrencies === [] && $this->pending() !== [];
    }

    /** Lengkap: tidak ada pos yang menunggu penyesuaian dan tidak ada mata uang tanpa kurs. */
    public function isComplete(): bool {
        return $this->missingCurrencies === [] && $this->pending() === [];
    }

    /** Sidik jari isi penyesuaian: dikirim kembali saat posting agar yang diposting sama dengan yang dilihat operator. */
    public function fingerprint(): string {
        $rows = array_map(fn (array $position): array => [$position['key'], $position['adjustment'], $position['target_base']], $this->pending());

        return hash('sha256', json_encode([$this->period->getKey(), $this->asOf, $this->rateType, $rows, $this->rateDates], JSON_THROW_ON_ERROR));
    }

    private function sum(callable $filter, bool $negate): string {
        $total = BigDecimal::zero();
        foreach ($this->positions as $position) {
            $adjustment = BigDecimal::of((string) $position['adjustment']);
            if ($filter($adjustment)) {
                $total = $total->plus($negate ? $adjustment->negated() : $adjustment);
            }
        }

        return (string) $total->toScale($this->minorUnit);
    }
}
