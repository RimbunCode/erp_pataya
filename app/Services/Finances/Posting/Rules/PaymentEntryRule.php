<?php

namespace App\Services\Finances\Posting\Rules;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\RoleJournalDraft;
use App\Services\Finances\Posting\RoleLine;
use Brick\Math\BigDecimal;
use LogicException;

/**
 * Payment Entry (design.md, tabel arah): satu jurnal `default` sebesar `amounts['paid_amount']` (jumlah entri ini,
 * bukan kumulatif). Arah mengikuti `flags['payment_type']`; lawan `cash_or_bank` ditentukan `flags['paymentable_kind']`.
 *
 * - `receive`: debit `cash_or_bank`, kredit lawan.
 * - `pay`: debit lawan, kredit `cash_or_bank`.
 * - lawan: `sales_invoice` -> `receivable`, `purchase_invoice` -> `payable`.
 *
 * - `internal_transfer` (pemindahan dana antar rekening, T-4; keputusan pemilik produk 13 Desember 2026): debit akun
 *   tujuan, kredit akun asal sebesar `amounts['transfer_base']`; lihat `internalTransfer()`. Mengganti penolakan
 *   sementara R2-1 (3 Desember 2026).
 *
 * Pengembalian dana retur memakai tabel yang sama: lawan mengikuti jenis dokumen dan sisi mengikuti arah uang
 * (keputusan pemilik produk 4 Desember 2026, R2).
 *
 * Pihak (keputusan K1, 2 Desember 2026, di luar bunyi Requirement 4.1 semula): baris lawan (`receivable`/`payable`)
 * membawa `$ctx->party` dari `payment_entries.partyable_*`; baris `cash_or_bank` tidak.
 *
 * Konteks berbendera `settlement` (sakelar `finance_payment_allocation_enabled` nyala; Finance Fase 4, Requirement 7.1,
 * 12.1) diteruskan ke `PaymentSettlementRule`; konteks berbendera `reclass` (pemakaian uang muka dan selisih kurs nota
 * kredit, Requirement 5.8 dan 6.3) ke `AllocationReclassRule`; tanpa bendera, perilaku Fase 2 di atas tidak berubah.
 */
final class PaymentEntryRule extends BasePostingRule {
    /** Peran akun tujuan dan asal `internal_transfer`; selalu dipatok konteks, tidak pernah dipetakan profil. */
    public const TRANSFER_DESTINATION = 'transfer_destination';

    public const TRANSFER_SOURCE = 'transfer_source';

    public function documentType(): PostingDocumentType {
        return PostingDocumentType::PaymentEntry;
    }

    public function build(PostingContext $ctx): array {
        if ($ctx->flag('reclass') !== null) {
            return (new AllocationReclassRule)->build($ctx);
        }

        if ($ctx->flag('settlement', false)) {
            return (new PaymentSettlementRule)->build($ctx);
        }

        if ($ctx->flag('payment_type') === 'internal_transfer') {
            return $this->internalTransfer($ctx);
        }

        $counterpart = match ($ctx->flag('paymentable_kind')) {
            'sales_invoice'    => AccountRole::Receivable,
            'purchase_invoice' => AccountRole::Payable,
            default            => throw new LogicException('Unsupported paymentable_kind for payment entry posting: ' . json_encode($ctx->flag('paymentable_kind'))),
        };

        $amount = $ctx->amount('paid_amount');

        return match ($ctx->flag('payment_type')) {
            'receive' => self::compact([self::pair('default', AccountRole::CashOrBank, $counterpart, $amount, creditParty: $ctx->party)]),
            'pay'     => self::compact([self::pair('default', $counterpart, AccountRole::CashOrBank, $amount, debitParty: $ctx->party)]),
            default   => throw new LogicException('Unsupported payment_type for payment entry posting: ' . json_encode($ctx->flag('payment_type'))),
        };
    }

    /**
     * Pemindahan dana antar rekening kas/bank (keputusan pemilik produk 13 Desember 2026, T-4): satu jurnal `default`
     * sebesar `amounts['transfer_base']` (mata uang dasar): debit akun tujuan, kredit akun asal; tanpa pihak, pendapatan,
     * biaya, maupun selisih kurs bila kedua sisi memakai kurs entri yang sama. Kedua akun dipilih pengguna pada dokumen,
     * bukan dipetakan profil, sehingga konteks mematok keduanya lewat `pinnedAccounts` pada peran `transfer_destination`
     * dan `transfer_source` (peran khusus dokumen ini, bukan bagian `AccountRole`). Transfer valas membawa jumlah asing
     * (`controlForeign`) pada kedua baris. Transfer lintas mata uang (T-4a, bendera `transfer_cross_currency`): sisi debit memakai
     * `amounts['transfer_destination_base']` dan jumlah asing tujuan (`destinationForeign`); selisih nilai dasar kedua sisi
     * dibukukan ke `fx_gain`/`fx_loss`.
     *
     * @return list<RoleJournalDraft>
     */
    private function internalTransfer(PostingContext $ctx): array {
        $amount = BigDecimal::of((string) ($ctx->amounts['transfer_base'] ?? '0'));
        if (! $amount->isPositive()) {
            return [];
        }

        $cross       = (bool) $ctx->flag('transfer_cross_currency', false);
        $destination = $cross ? BigDecimal::of((string) ($ctx->amounts['transfer_destination_base'] ?? '0')) : $amount;
        $lines       = [
            RoleLine::debit(self::TRANSFER_DESTINATION, (string) $destination, foreign: $cross ? $ctx->destinationForeign : $ctx->controlForeign),
            RoleLine::credit(self::TRANSFER_SOURCE, (string) $amount, foreign: $ctx->controlForeign),
        ];

        // Selisih nilai dasar kedua sisi (transfer lintas mata uang, T-4a) adalah satu-satunya selisih kurs jurnal ini:
        // sisi debit lebih besar = untung (kredit `fx_gain`), lebih kecil = rugi (debit `fx_loss`).
        $difference = $destination->minus($amount);
        if ($difference->isPositive()) {
            $lines[] = RoleLine::credit(AccountRole::FxGain, (string) $difference);
        } elseif ($difference->isNegative()) {
            $lines[] = RoleLine::debit(AccountRole::FxLoss, (string) $difference->abs());
        }

        return [new RoleJournalDraft('default', $lines)];
    }
}
