<?php

namespace App\Services\Finances\Posting\Rules;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Services\Finances\Posting\Contexts\LineAttributes;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\RoleJournalDraft;
use App\Services\Finances\Posting\RoleLine;

/**
 * Purchase Receipt (design.md, peta rule): satu jurnal `default`, debit `stock`, kredit
 * `stock_received_but_not_billed` sebesar `amounts['total']` (nilai rate untuk GL); retur menukar sisi
 * (`flags['is_return']`). `stock` dipecah per baris (`lines[].amount`, Task 12.1) supaya akunnya peka-barang dan dicatat
 * per baris; `stock_received_but_not_billed` tetap satu baris tingkat dokumen. Bila `lines` kosong atau jumlahnya tidak
 * sama dengan `total` (mis. nilai hitung ulang jalur retry), jatuh ke satu baris `stock` tanpa line seperti semula.
 *
 * Koreksi harga (`flags['purpose']` selain `default`, pembatalan Purchase Invoice): `amounts['total']` = perubahan nilai
 * stok dan `amounts['cogs']` = perubahan HPP (positif = debit), lawannya `stock_received_but_not_billed`. Sisi mengikuti
 * tanda; bukan retur, sehingga aturan akun `variant=return` tidak terpakai.
 */
final class PurchaseReceiptRule extends BasePostingRule {
    public function documentType(): PostingDocumentType {
        return PostingDocumentType::PurchaseReceipt;
    }

    public function build(PostingContext $ctx): array {
        $purpose = (string) $ctx->flag('purpose', 'default');
        if ($purpose !== 'default') {
            return $this->correction($ctx, $purpose);
        }

        $total = $ctx->amount('total');
        if (self::isZero($total)) {
            return [];
        }

        $stockAmounts = [];
        foreach ($ctx->lines as $line) {
            if (! self::isZero($line->amount('amount'))) {
                $stockAmounts[] = [$line->amount('amount'), $line];
            }
        }
        $sum = array_sum(array_column($stockAmounts, 0));
        if ($stockAmounts === [] || abs($sum - $total) > 0.005) {
            $stockAmounts = [[$total, null]];
        }

        $isReturn = $ctx->isReturn();
        $stock    = [];
        foreach ($stockAmounts as [$amount, $line]) {
            $stock[] = $isReturn
                ? RoleLine::credit(AccountRole::Stock, $amount, line: $line)
                : RoleLine::debit(AccountRole::Stock, $amount, line: $line);
        }
        $srnb = $isReturn
            ? RoleLine::debit(AccountRole::StockReceivedButNotBilled, $total)
            : RoleLine::credit(AccountRole::StockReceivedButNotBilled, $total);
        $lines = $isReturn ? [$srnb, ...$stock] : [...$stock, $srnb];

        return self::compact([new RoleJournalDraft('default', $lines)]);
    }

    /** @return list<RoleJournalDraft> */
    private function correction(PostingContext $ctx, string $purpose): array {
        $signed = static fn (AccountRole $role, float $amount, ?LineAttributes $line = null): RoleLine => $amount >= 0
            ? RoleLine::debit($role, $amount, line: $line)
            : RoleLine::credit($role, -$amount, line: $line);

        $stock = $ctx->amount('total');
        $cogs  = $ctx->amount('cogs');
        $lines = [];
        if (abs(array_sum(array_map(static fn (LineAttributes $line): float => $line->amount('amount'), $ctx->lines)) - $stock) <= 0.005) {
            foreach ($ctx->lines as $line) {
                $lines[] = $signed(AccountRole::Stock, $line->amount('amount'), $line);
            }
        }
        if ($lines === []) {
            $lines[] = $signed(AccountRole::Stock, $stock);
        }
        $lines[] = $signed(AccountRole::CostOfGoodsSold, $cogs);
        $lines[] = $signed(AccountRole::StockReceivedButNotBilled, -($stock + $cogs));
        $lines   = array_values(array_filter($lines, static fn (RoleLine $line): bool => ! self::isZero((float) $line->amount)));

        return $lines === [] ? [] : [new RoleJournalDraft($purpose, $lines)];
    }
}
