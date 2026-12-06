<?php

namespace App\Services\Finances\Ledger;

/**
 * Hasil `AccountBalanceProjector::rebuild()`.
 */
final class RebuildReport {
    public function __construct(
        public readonly bool $dryRun,
        /** Jumlah akun yang diperiksa. */
        public readonly int $accounts,
        /** Jumlah kelompok (akun, periode, cabang) yang nilainya berbeda dari ledger sebelum dibangun ulang. */
        public readonly int $differences,
        /** Jumlah kelompok yang ditulis ulang (nol pada dry-run). */
        public readonly int $written,
        /** Jumlah kelompok proyeksi tanpa baris ledger yang dibuang (nol pada dry-run). */
        public readonly int $removed,
        /** Baris ledger tanpa periode fiskal (periode sintetis null), seluruh ledger. */
        public readonly int $linesWithoutPeriod,
        /** Jumlah akun yang cermin `accounts.balance_amount`-nya berbeda dari ledger sebelum dibangun ulang (Task 10.1). */
        public readonly int $mirrorDifferences = 0,
        /** Jumlah akun yang cermin `balance_amount`-nya ditulis ulang (nol pada dry-run). */
        public readonly int $mirrorWritten = 0,
    ) {}
}
