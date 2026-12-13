<?php

namespace App\Services\Report\Finance;

use App\Enums\AccountRole;
use App\Services\Finances\Settlement\ControlAccountSet;
use Illuminate\Support\Facades\DB;

/**
 * Akun yang disentuh jurnal pelepasan aset pada Arus Kas (Finance Fase 5, Task 6.4; keputusan pemilik produk 14
 * Desember 2026): harga perolehan (`fixed_asset`), akumulasi penyusutan (`accumulated_depreciation`), dan laba atau rugi
 * pelepasan (`gain_loss_disposal`). Ketiganya peran master pada kategori aset (`asset_category_accounts`, semua
 * cabang), ditambah akun peran yang sama pada Posting Profile aktif dan pensiun. Akun pendapatan dan diskon baris aset
 * (yang dibalik jurnal pelepasan) bukan bagiannya: keduanya saling meniadakan dengan jurnal Sales Invoice.
 */
final class DisposalAccountSet {
    public function __construct(private readonly ControlAccountSet $profiles) {}

    /**
     * @return list<string> id akun unik, terurut menaik
     */
    public function ids(): array {
        $ids = $this->profiles->profileAccountIdsFor(AccountRole::FixedAsset, AccountRole::AccumulatedDepreciation, AccountRole::GainLossDisposal);

        foreach (['fixed_asset_account_id', 'accumulated_depreciation_account_id', 'gain_loss_disposal_account_id'] as $column) {
            $ids = [...$ids, ...DB::table('asset_category_accounts')->whereNotNull($column)->distinct()->pluck($column)->map(fn ($id): string => (string) $id)->all()];
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }
}
