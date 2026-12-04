<?php

namespace App\Services\Finances\Posting\Rules;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Services\Finances\Posting\Contexts\AllocationLine;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\RoleJournalDraft;
use App\Services\Finances\Posting\RoleLine;
use Brick\Math\BigDecimal;
use LogicException;

/**
 * Jurnal satu alokasi yang tidak membawa uang (Finance Fase 4, Requirement 5.8 dan 6.3). Dipakai `PaymentEntryRule` bila
 * konteks berbendera `reclass`; `purpose` datang dari `flags['purpose']` (unik per alokasi) dan konteks memuat tepat
 * satu `AllocationLine`.
 *
 * - `advance_application`: reklasifikasi uang muka. Faktur penjualan: debit `customer_advance`, kredit `receivable`;
 *   faktur pembelian: debit `payable`, kredit `supplier_advance`. Sisi uang muka bernilai `baseAtPayment` (kurs
 *   pembayaran), sisi faktur `baseAtInvoice`; selisihnya `fx_gain`/`fx_loss`. Bagian penyerapan pembulatan berada pada
 *   baris tersendiri tanpa kolom asing (`amounts['advance_rounding']` untuk sisi uang muka).
 * - `credit_note`: hanya selisih kurs antara faktur asal dan retur (Requirement 6.3). Untung mendebit akun kontrol
 *   dan mengkredit `fx_gain`; rugi sebaliknya. Tidak ada baris bila selisihnya nol.
 */
final class AllocationReclassRule extends BasePostingRule {
    public const CREDIT_NOTE         = 'credit_note';
    public const ADVANCE_APPLICATION = 'advance_application';

    public function documentType(): PostingDocumentType {
        return PostingDocumentType::PaymentEntry;
    }

    public function build(PostingContext $ctx): array {
        $allocation = $ctx->allocations[0] ?? null;
        $purpose    = $ctx->flag('purpose');
        if (! $allocation instanceof AllocationLine || \count($ctx->allocations) !== 1 || ! \is_string($purpose) || $purpose === '') {
            throw new LogicException('Allocation reclass posting needs exactly one allocation and a purpose.');
        }

        $realized = BigDecimal::of($allocation->realizedFx);
        $lines    = match ($ctx->flag('reclass')) {
            self::CREDIT_NOTE         => $this->creditNoteLines($allocation, $realized),
            self::ADVANCE_APPLICATION => $this->advanceLines($ctx, $allocation),
            default                   => throw new LogicException('Unsupported reclass posting: ' . json_encode($ctx->flag('reclass'))),
        };

        if ($realized->isPositive()) {
            $lines[] = RoleLine::credit(AccountRole::FxGain, (string) $realized);
        } elseif ($realized->isNegative()) {
            $lines[] = RoleLine::debit(AccountRole::FxLoss, (string) $realized->abs());
        }

        return $lines === [] ? [] : [new RoleJournalDraft($purpose, $lines)];
    }

    /**
     * @return list<RoleLine>
     */
    private function creditNoteLines(AllocationLine $allocation, BigDecimal $realized): array {
        if ($realized->isZero()) {
            return [];
        }

        $side = $realized->isPositive() ? RoleLine::DEBIT : RoleLine::CREDIT;

        return [new RoleLine($allocation->controlRole, $side, (string) $realized->abs(), $allocation->reference, party: $allocation->party, groupKey: 'control')];
    }

    /**
     * @return list<RoleLine>
     */
    private function advanceLines(PostingContext $ctx, AllocationLine $allocation): array {
        [$advanceRole, $advanceSide, $controlSide] = match ($allocation->controlRole) {
            AccountRole::Receivable => [AccountRole::CustomerAdvance, RoleLine::DEBIT, RoleLine::CREDIT],
            AccountRole::Payable    => [AccountRole::SupplierAdvance, RoleLine::CREDIT, RoleLine::DEBIT],
            default                 => throw new LogicException("Unsupported control role for advance application: {$allocation->controlRole->value}"),
        };

        $lines = [];
        $sides = [
            ['advance', $advanceRole, $advanceSide, $controlSide, $allocation->baseAtPayment, (string) ($ctx->amounts['advance_rounding'] ?? '0'), $ctx->controlForeign],
            ['control', $allocation->controlRole, $controlSide, $advanceSide, $allocation->baseAtInvoice, $allocation->roundingAdjustment, $allocation->foreign],
        ];
        foreach ($sides as [$group, $role, $side, $opposite, $base, $rounding, $foreign]) {
            $adjustment = BigDecimal::of($rounding);
            $atRate     = BigDecimal::of($base)->minus($adjustment);
            if (! $atRate->isZero()) {
                $lines[] = new RoleLine($role, $side, (string) $atRate, $allocation->reference, foreign: $foreign, party: $allocation->party, groupKey: $group);
            }
            if (! $adjustment->isZero()) {
                $lines[] = new RoleLine($role, $adjustment->isPositive() ? $side : $opposite, (string) $adjustment->abs(), $allocation->reference, party: $allocation->party, groupKey: "{$group}:rounding");
            }
        }

        return $lines;
    }
}
