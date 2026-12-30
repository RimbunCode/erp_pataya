<?php

namespace App\Models\Asset;

use App\Models\Model;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AssetCategory extends Model {
    use DataTable, HasFactory, HasUlids, SoftDeletes;

    protected $guarded = ['id'];
    protected $casts   = [
        'non_depreciable_category' => 'boolean',
        'enable_cwip_accounting'   => 'boolean',
    ];
    public string $formComponent = 'Asset/Categories/Form';
    public string $translateKey  = 'asset.category';

    /** Hasil pemuatan per koleksi (null = belum dimuat). Bukan atribut database. */
    public ?bool $usedPreloaded = null;

    public static function templateLink() {
        return ':category_name';
    }

    protected array $configColumns = [
        'category_name' => [
            'isLink' => true,
            'show'   => true,
            'order'  => 0,
        ],
        'non_depreciable_category' => [
            'show'  => true,
            'order' => 1,
        ],
    ];

    protected static function loadRelationsOnShow() {
        return [
            'accounts.branch',
            'accounts.fixedAssetAccount',
            'accounts.accumulatedDepreciationAccount',
            'accounts.depreciationExpenseAccount',
            'accounts.capitalWorkInProgressAccount',
            'accounts.gainLossDisposalAccount',
        ];
    }

    /**
     * Kategori yang masih dipakai aset (termasuk aset terhapus lunak) tidak boleh dihapus.
     * Dipakai guard `deleting` dan accessor `canDelete` per baris daftar.
     */
    public function canDelete(): bool {
        return ! ($this->usedPreloaded ?? Asset::withoutGlobalScope('branch')->withTrashed()->where('asset_category_id', $this->id)->exists());
    }

    /**
     * Status "dipakai aset" dimuat sekali per koleksi agar daftar tidak N+1 (pola `ExchangeRate::newCollection`).
     *
     * @param  array<int, static>  $models
     */
    public function newCollection(array $models = []): Collection {
        $collection = parent::newCollection($models);
        // Eloquent memanggil ini dua kali per query (hydrate lalu get): yang sudah dimuat dilewati.
        $pending = array_filter($models, fn (self $category) => $category->usedPreloaded === null && $category->getKey() !== null);
        $ids     = array_map(fn (self $category) => $category->getKey(), $pending);
        if ($ids === []) {
            return $collection;
        }

        $used = Asset::withoutGlobalScope('branch')->withTrashed()->whereIn('asset_category_id', $ids)->distinct()->pluck('asset_category_id')->flip();
        foreach ($pending as $category) {
            $category->usedPreloaded = $used->has($category->getKey());
        }

        return $collection;
    }

    public function accounts(): HasMany {
        return $this->hasMany(AssetCategoryAccount::class);
    }
}
