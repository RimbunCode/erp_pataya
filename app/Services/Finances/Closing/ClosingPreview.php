<?php

namespace App\Services\Finances\Closing;

use App\Models\Finances\FiscalYear;
use Brick\Math\BigDecimal;

/**
 * Hasil `YearEndClosingService::preview()` (Finance Fase 6, Requirement 6.1): akun laba rugi tahun fiskal yang akan
 * dinolkan, laba bersih yang dipindahkan ke akun `retained_earnings`, dan penghalang penutupan. Tidak menulis apa pun.
 * Semua jumlah string desimal pada mata uang dasar.
 *
 * Bentuk satu baris: `account_id`, `account_number`, `account_name`, `debit`, `credit` (jumlah tahun itu tanpa jurnal
 * penutup), `balance` (debit - kredit, dibulatkan ke minor unit), `closing_debit`, `closing_credit` (sisi baris jurnal
 * penutup yang menolkannya). Bentuk satu penghalang: `code` (`finances/yearEndClosing.errors.{code}`) dan `replace`
 * (nilai pesan).
 */
final class ClosingPreview {
    /**
     * @param  list<array<string, string>>  $rows  akun laba rugi bersaldo tidak nol, urut nomor akun
     * @param  list<array{code: string, replace: array<string, scalar>}>  $blockers
     * @param  list<array{id: string, name: string, status: string}>  $periods  periode tahun itu, urut tanggal
     */
    public function __construct(
        public readonly FiscalYear $year,
        public readonly string $closingDate,
        public readonly int $minorUnit,
        public readonly array $rows,
        public readonly string $netProfit,
        public readonly ?string $retainedAccountId,
        public readonly ?string $retainedAccountLabel,
        public readonly array $blockers,
        public readonly array $periods,
        public readonly ?string $gateRunId,
        public readonly bool $alreadyClosed,
    ) {}

    /** Jumlah akun yang akan dinolkan (baris jurnal penutup selain baris laba ditahan). */
    public function accountCount(): int {
        return \count($this->rows);
    }

    /** Ada yang perlu dijurnal; tahun tanpa saldo laba rugi ditutup tanpa jurnal (usulan U-6-40). */
    public function needsJournal(): bool {
        return $this->rows !== [];
    }

    public function canClose(): bool {
        return ! $this->alreadyClosed && $this->blockers === [];
    }

    public function netProfitIsZero(): bool {
        return BigDecimal::of($this->netProfit)->isZero();
    }

    /**
     * Sidik jari isi pratinjau: yang dilihat operator adalah yang ditutup. Mencakup tahun, saldo per akun, laba bersih,
     * akun laba ditahan, dan status periode; berubah bila salah satunya berubah.
     */
    public function fingerprint(): string {
        return hash('sha256', json_encode([
            'year'     => $this->year->getKey(),
            'date'     => $this->closingDate,
            'rows'     => array_map(fn (array $row): array => [$row['account_id'], $row['balance']], $this->rows),
            'net'      => $this->netProfit,
            'retained' => $this->retainedAccountId,
            'periods'  => array_map(fn (array $period): array => [$period['id'], $period['status']], $this->periods),
            'blockers' => array_column($this->blockers, 'code'),
        ], JSON_THROW_ON_ERROR));
    }
}
