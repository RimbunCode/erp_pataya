<?php

namespace App\Services\Finances\Ledger;

use App\Services\Finances\Currency\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Total debit/kredit satu kelompok proyeksi (akun, periode fiskal, cabang). Dihitung dengan `BigDecimal` pada skala
 * kolom (4 desimal), tidak pernah dengan `float`.
 */
final class AccountBalanceBucket {
    public const SCALE = 4;

    public BigDecimal $debit;
    public BigDecimal $credit;

    public function __construct(
        public readonly string $accountId,
        public readonly ?string $fiscalPeriodId,
        public readonly ?string $branchId,
    ) {
        $this->debit  = BigDecimal::zero()->toScale(self::SCALE);
        $this->credit = BigDecimal::zero()->toScale(self::SCALE);
    }

    /** Kunci unik kelompok; `-` mewakili NULL (periode tak terdefinisi atau tanpa cabang). */
    public static function keyFor(string $accountId, ?string $fiscalPeriodId, ?string $branchId): string {
        return $accountId . '|' . ($fiscalPeriodId ?? '-') . '|' . ($branchId ?? '-');
    }

    /**
     * Saldo normal kredit? Seragam dengan SQL cermin (`LOWER(TRIM(balance_type)) = 'credit'`): huruf besar dan spasi
     * di tepi tidak membedakan; selain `credit` (termasuk kosong) dianggap debit.
     */
    public static function isCreditNormal(?string $balanceType): bool {
        return strtolower(trim((string) $balanceType)) === 'credit';
    }

    public function key(): string {
        return self::keyFor($this->accountId, $this->fiscalPeriodId, $this->branchId);
    }

    /**
     * Nilai kolom/`SUM` (string di MySQL, `float` di SQLite) menjadi desimal 4 digit; null = nol.
     */
    public static function amount(float|int|string|null $value): BigDecimal {
        return BigDecimal::of(Decimal::normalize($value ?? 0))->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    public function add(float|int|string|null $debit, float|int|string|null $credit): void {
        $this->debit  = $this->debit->plus(self::amount($debit));
        $this->credit = $this->credit->plus(self::amount($credit));
    }
}
