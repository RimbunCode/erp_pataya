<?php

namespace App\Services\Asset;

use App\Models\Asset\Asset;
use App\Models\Inventory\ItemVariant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Dokumen lama (DN, SO, SI, servis, perpindahan) yang asetnya sudah pindah ke cabang lain tetap menampilkan kode dan
 * nama aset bagi pengguna cabang asal, tanpa field lain dan tanpa akses rincian (keputusan pemilik produk 29 Desember
 * 2026). Hanya untuk tampilan; proses tetap memakai relasi yang dibatasi cabang.
 *
 * Tanpa pengguna login (job antrean) tidak ada scope cabang, jadi patokannya cabang dokumen: aset cabang lain di
 * relasi mana pun yang sudah dimuat hanya tersisa kode dan namanya (keputusan pemilik produk 29 Desember 2026).
 */
class MovedAssetNames {
    public static function apply(Model $document): void {
        if (! Auth::check()) {
            $seen = new \SplObjectStorage;
            self::restrictToBranch($document, $document->getAttribute('branch_id'), $seen);

            return;
        }

        $holders = collect([$document]);
        if ($document->relationLoaded('items')) {
            $holders = $holders->concat($document->getRelation('items'));
        }
        if ($document->relationLoaded('assetMaintenanceTask') && $document->getRelation('assetMaintenanceTask')?->relationLoaded('assetMaintenance')) {
            $holders->push($document->getRelation('assetMaintenanceTask')->getRelation('assetMaintenance'));
        }
        $holders = $holders->filter(fn ($holder) => $holder instanceof Model && $holder->relationLoaded('asset') && $holder->getAttribute('asset_id') !== null);
        if ($holders->isEmpty()) {
            return;
        }

        $ids    = $holders->map(fn (Model $holder) => (string) $holder->getAttribute('asset_id'))->unique()->values();
        $hidden = $ids->diff(Asset::withTrashed()->whereKey($ids->all())->pluck('id'))->all();
        if ($hidden === []) {
            return;
        }

        $names = Asset::withoutGlobalScope('branch')->withTrashed()->whereKey($hidden)->get(['id', 'code', 'asset_name'])
            ->each(self::hideDetails(...))
            ->keyBy('id');

        foreach ($holders as $holder) {
            $assetId = (string) $holder->getAttribute('asset_id');
            if (\in_array($assetId, $hidden, true)) {
                $holder->setRelation('asset', $names->get($assetId));
            }
        }
    }

    /**
     * Cetakan saja: baris dokumen beraset tanpa barang (sewa/jual aset) mengisi `item` dengan kode dan nama asetnya,
     * karena template membaca `item.item_code`/`item.item_name`. Hanya kode dan nama, jadi aman juga untuk aset yang
     * sudah pindah cabang. Tidak disimpan ke database.
     */
    public static function fillAssetLineItems(Model $document): void {
        if (! $document->relationLoaded('items')) {
            return;
        }
        $lines = $document->getRelation('items')->filter(fn (Model $line) => $line->getAttribute('asset_id') !== null
            && $line->relationLoaded('item') && $line->getRelation('item') === null);
        if ($lines->isEmpty()) {
            return;
        }

        $assets = Asset::withoutGlobalScope('branch')->withTrashed()->whereKey($lines->pluck('asset_id')->all())
            ->get(['id', 'code', 'asset_name'])->keyBy('id');

        foreach ($lines as $line) {
            if ($asset = $assets->get($line->getAttribute('asset_id'))) {
                $line->setRelation('item', (new ItemVariant)->forceFill(['item_code' => $asset->code, 'item_name' => $asset->asset_name])->setVisible(['item_code', 'item_name']));
            }
        }
    }

    private static function restrictToBranch(Model $model, ?string $branchId, \SplObjectStorage $seen): void {
        if ($seen->contains($model)) {
            return;
        }
        $seen->attach($model);

        foreach ($model->getRelations() as $name => $related) {
            if ($related instanceof Collection) {
                $related->transform(function ($item) use ($branchId, $seen) {
                    if ($item instanceof Asset && $item->branch_id !== $branchId) {
                        return self::nameOnly($item);
                    }
                    if ($item instanceof Model) {
                        self::restrictToBranch($item, $branchId, $seen);
                    }

                    return $item;
                });
            } elseif ($related instanceof Asset && $related->branch_id !== $branchId) {
                $model->setRelation($name, self::nameOnly($related));
            } elseif ($related instanceof Model) {
                self::restrictToBranch($related, $branchId, $seen);
            }
        }
    }

    private static function nameOnly(Asset $asset): Asset {
        $copy = (new Asset)->newFromBuilder(array_intersect_key($asset->getAttributes(), array_flip(['id', 'code', 'asset_name'])));
        self::hideDetails($copy);

        return $copy;
    }

    private static function hideDetails(Asset $asset): void {
        $asset->isNameOnly = true;
        $asset->setRelations([]); // `$with` model (mis. createdBy) ikut termuat
        $asset->makeHidden(['route', 'canDelete', 'canUpdate', 'canCancel', 'disabledOn', 'appendStatus']);
    }
}
