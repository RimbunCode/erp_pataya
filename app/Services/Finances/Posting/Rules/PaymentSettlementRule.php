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
 * Jurnal pelunasan `payment_settlement` (Finance Fase 4, Requirement 7.1-7.6, 7.9; design.md "Konteks dan rule
 * `payment_settlement`"): satu jurnal `purpose = settlement` yang dibentuk dari alokasi pembayaran INI, bukan dari total
 * dokumen. Dipakai `PaymentEntryRule` bila konteks berbendera `settlement` (sakelar `finance_payment_allocation_enabled`).
 *
 * - Sisi kas: `receive` mendebit, `pay` mengkredit `cash_or_bank` sebesar Σ `baseAtPayment` + uang muka + selisih kecil.
 * - Sisi lawan (kebalikannya): satu baris `receivable`/`payable` per alokasi sebesar nilai pada kurs invoice, berpihak,
 *   berkolom asing untuk invoice valas, dan berketerangan kode dokumen; `customer_advance` (`receive`) atau
 *   `supplier_advance` (`pay`) untuk bagian tak teralokasi (`amounts['advance_base']`, kolom asing `controlForeign`);
 *   `payment_difference` untuk selisih dalam toleransi (`amounts['difference_base']`, tanpa pihak).
 * - Penyerapan pembulatan pelunasan terakhir (Requirement 7.9) pada baris tersendiri akun yang sama tanpa kolom asing,
 *   sehingga baris berkolom asing tetap = jumlah asing x kurs (Requirement 3.4). KONTRAK: inilah satu-satunya baris akun
 *   kontrol tanpa kolom asing pada jurnal ini; revaluasi unrealized FX (`FxRevaluationService::attachControlLines()`)
 *   mengecualikannya dari aturan "baris tanpa jumlah asing" lewat akhiran `posting_key` `:settlement` (dan
 *   `:settlement:reversal`), jadi ubah keduanya bersama.
 * - Selisih kurs: Σ untung dikredit pada `fx_gain`, Σ rugi didebit pada `fx_loss`; keduanya tidak saling dihapuskan.
 *
 * Peran lawan mengikuti dokumen yang dilunasi dan sisi mengikuti `payment_type`, sama dengan tabel Fase 2. Pada
 * pengembalian dana retur arahnya terbalik, jadi jurnalnya membalik akun kontrol retur (keputusan pemilik produk
 * 4 Desember 2026, R2). Seimbang karena `realizedFx` tiap alokasi adalah selisih eksak kedua nilai.
 */
final class PaymentSettlementRule extends BasePostingRule {
    public const PURPOSE = 'settlement';

    public function documentType(): PostingDocumentType {
        return PostingDocumentType::PaymentEntry;
    }

    public function build(PostingContext $ctx): array {
        [$cashSide, $controlSide, $advanceRole] = match ($ctx->flag('payment_type')) {
            'receive' => [RoleLine::DEBIT, RoleLine::CREDIT, AccountRole::CustomerAdvance],
            'pay'     => [RoleLine::CREDIT, RoleLine::DEBIT, AccountRole::SupplierAdvance],
            default   => throw new LogicException('Unsupported payment_type for payment settlement posting: ' . json_encode($ctx->flag('payment_type'))),
        };

        $money = BigDecimal::zero();
        $gain  = BigDecimal::zero();
        $loss  = BigDecimal::zero();
        $lines = [];

        foreach ($ctx->allocations as $allocation) {
            $money      = $money->plus($allocation->baseAtPayment);
            $adjustment = BigDecimal::of($allocation->roundingAdjustment);
            $atRate     = BigDecimal::of($allocation->baseAtInvoice)->minus($adjustment);
            // Baris per alokasi tidak digabung walau akunnya sama (Requirement 7.2-7.3).
            $group = "{$allocation->documentType}:{$allocation->documentId}";

            if (! $atRate->isZero()) {
                $lines[] = new RoleLine($allocation->controlRole, $controlSide, (string) $atRate, $allocation->reference, foreign: $allocation->foreign, party: $allocation->party, groupKey: $group);
            }
            if (! $adjustment->isZero()) {
                $side    = $adjustment->isPositive() ? $controlSide : $cashSide;
                $lines[] = new RoleLine($allocation->controlRole, $side, (string) $adjustment->abs(), $allocation->reference, party: $allocation->party, groupKey: "{$group}:rounding");
            }

            $realized = BigDecimal::of($allocation->realizedFx);
            if ($realized->isPositive()) {
                $gain = $gain->plus($realized);
            } else {
                $loss = $loss->plus($realized->abs());
            }
        }

        $advance = BigDecimal::of((string) ($ctx->amounts['advance_base'] ?? '0'));
        if ($advance->isPositive()) {
            $money   = $money->plus($advance);
            $lines[] = new RoleLine($advanceRole, $controlSide, (string) $advance, foreign: $ctx->controlForeign, party: $ctx->party, groupKey: 'advance');
        }

        $difference = BigDecimal::of((string) ($ctx->amounts['difference_base'] ?? '0'));
        if ($difference->isPositive()) {
            $money   = $money->plus($difference);
            $lines[] = new RoleLine(AccountRole::PaymentDifference, $controlSide, (string) $difference);
        }

        if (! $money->isZero()) {
            array_unshift($lines, new RoleLine(AccountRole::CashOrBank, $cashSide, (string) $money));
        }
        if ($gain->isPositive()) {
            $lines[] = RoleLine::credit(AccountRole::FxGain, (string) $gain);
        }
        if ($loss->isPositive()) {
            $lines[] = RoleLine::debit(AccountRole::FxLoss, (string) $loss);
        }

        return $lines === [] ? [] : [new RoleJournalDraft(self::PURPOSE, $lines)];
    }
}
