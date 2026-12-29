<?php

namespace App\Services\Asset;

use App\Models\Asset\Asset;
use Illuminate\Database\Eloquent\Model;

/**
 * Dokumen lama (DN, SO, SI, servis, perpindahan) yang asetnya sudah pindah ke cabang lain tetap menampilkan kode dan
 * nama aset bagi pengguna cabang asal, tanpa field lain dan tanpa akses rincian (keputusan pemilik produk 29 Desember
 * 2026). Hanya untuk tampilan; proses tetap memakai relasi yang dibatasi cabang.
 */
class MovedAssetNames {
    public static function apply(Model $document): void {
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
            ->each(function (Asset $asset): void {
                $asset->isNameOnly = true;
                $asset->setRelations([]); // `$with` model (mis. createdBy) ikut termuat
                $asset->makeHidden(['route', 'canDelete', 'canUpdate', 'canCancel', 'disabledOn', 'appendStatus']);
            })
            ->keyBy('id');

        foreach ($holders as $holder) {
            $assetId = (string) $holder->getAttribute('asset_id');
            if (\in_array($assetId, $hidden, true)) {
                $holder->setRelation('asset', $names->get($assetId));
            }
        }
    }
}
