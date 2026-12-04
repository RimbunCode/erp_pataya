<?php

namespace App\Services\Finances\Posting\Rules;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Services\Finances\Posting\Contexts\PostingContext;
use LogicException;

/**
 * Payment Entry (design.md, tabel arah): satu jurnal `default` sebesar `amounts['paid_amount']` (jumlah entri ini,
 * bukan kumulatif). Arah mengikuti `flags['payment_type']`; lawan `cash_or_bank` ditentukan `flags['paymentable_kind']`.
 *
 * - `receive`: debit `cash_or_bank`, kredit lawan.
 * - `pay`: debit lawan, kredit `cash_or_bank`.
 * - lawan: `sales_invoice` -> `receivable`, `purchase_invoice` -> `payable`.
 *
 * `internal_transfer` tidak didukung (T-4: butuh dua akun bank, di luar bentuk `masterAccounts[role]`). Pengajuan dan
 * persetujuannya sudah ditolak `PaymentEntryService` (keputusan 3 Desember 2026, R2-1); rule tetap gagal keras alih-alih
 * menebak. Pengembalian dana retur memakai tabel yang sama: lawan mengikuti jenis dokumen dan sisi mengikuti arah uang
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
}
