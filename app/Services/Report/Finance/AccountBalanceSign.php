<?php

namespace App\Services\Report\Finance;

use App\Services\Finances\Ledger\AccountBalanceBucket;
use Brick\Math\BigDecimal;

/**
 * Tanda penyajian saldo menurut saldo normal akun (Finance Fase 5, Requirement 4.2 dan 5.4): akun bersaldo normal
 * debit disajikan debit - kredit, akun bersaldo normal kredit kredit - debit. Tanpa saldo normal dianggap debit. Huruf besar dan spasi di tepi tidak membedakan ('Credit' dan 'credit ' setara 'credit'), seragam dengan cermin `accounts.balance_amount`.
 */
final class AccountBalanceSign {
    public const DEBIT  = 'debit';
    public const CREDIT = 'credit';

    /**
     * @param  BigDecimal  $raw  saldo mentah debit - kredit
     */
    public static function present(BigDecimal $raw, ?string $balanceType): BigDecimal {
        return AccountBalanceBucket::isCreditNormal($balanceType) ? $raw->negated() : $raw;
    }
}
