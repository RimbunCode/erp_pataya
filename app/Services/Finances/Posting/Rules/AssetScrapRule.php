<?php

namespace App\Services\Finances\Posting\Rules;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\RoleJournalDraft;
use App\Services\Finances\Posting\RoleLine;

/**
 * Scrap aset (design.md, peta rule; T-1, diubah 26 Desember 2026 atas keputusan pemilik produk no. 11): jurnal
 * `write_off` mengeluarkan aset seperti jurnal pelepasan lewat penjualan (`AssetDisposalRule`) tanpa hasil penjualan:
 * debit `accumulated_depreciation` sebesar akumulasinya, debit `gain_loss_disposal` sebesar nilai buku (rugi), kredit
 * `fixed_asset` sebesar harga perolehan. Dilewati bila `flags['is_depreciable']` eksplisit false atau nilai bukunya tidak
 * positif (Requirement 4.4).
 */
final class AssetScrapRule extends BasePostingRule {
    public function documentType(): PostingDocumentType {
        return PostingDocumentType::AssetScrap;
    }

    public function build(PostingContext $ctx): array {
        $cost        = $ctx->amount('cost');
        $accumulated = $ctx->amount('accumulated_depreciation');
        $loss        = $cost - $accumulated;
        if ($ctx->flag('is_depreciable', true) === false || $loss <= 0 || self::isZero($loss)) {
            return [];
        }

        $lines = [RoleLine::debit(AccountRole::GainLossDisposal, $loss)];
        if ($accumulated > 0 && ! self::isZero($accumulated)) {
            array_unshift($lines, RoleLine::debit(AccountRole::AccumulatedDepreciation, $accumulated));
        }
        $lines[] = RoleLine::credit(AccountRole::FixedAsset, $cost);

        return [new RoleJournalDraft('write_off', $lines)];
    }
}
