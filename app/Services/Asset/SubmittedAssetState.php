<?php

namespace App\Services\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Keadaan aset saat dokumen diajukan, disimpan di `options` instance persetujuan. Persetujuan ditolak bila aset sudah
 * berubah sejak itu (keputusan pemilik produk 30 Desember 2026).
 */
class SubmittedAssetState {
    /**
     * @param  iterable<string>  $assetIds
     * @return array<string, array<string, mixed>>
     */
    public static function capture(iterable $assetIds, bool $withBookValue = false, bool $lock = false): array {
        $states = [];
        foreach (collect($assetIds)->unique()->sort() as $id) {
            $asset = Asset::withoutGlobalScope('branch')->when($lock, fn ($query) => $query->lockForUpdate())->find($id);
            if (! $asset) {
                continue;
            }

            // Status penyusutan digerakkan job berkala, bukan perubahan yang membatalkan dokumen.
            $statuses = array_diff(
                array_column($asset->status ?? [], 'value'),
                [FormStatus::PARTIALLY_DEPRECIATED->value, FormStatus::FULLY_DEPRECIATED->value],
            );
            sort($statuses);

            $states[$id] = [
                ...$asset->movementState(),
                'status' => $statuses,
                ...($withBookValue ? ['book_value' => round($asset->bookValue(), 2)] : []),
            ];
        }

        return $states;
    }

    /**
     * Dipanggil `onApproved()` di dalam transaksinya; aset dikunci. Dokumen tanpa instance persetujuan dilewati.
     *
     * @param  iterable<string>  $assetIds
     *
     * @throws ValidationException
     */
    public static function assertUnchanged(Model $document, iterable $assetIds, bool $withBookValue = false): void {
        // Kueri baru, bukan relasi yang mungkin sudah termuat. Instance `rejected` berarti pengajuan ini tanpa instance.
        $instance  = $document->approvalable()->first();
        $submitted = $instance?->status === FormStatus::REJECTED ? null : data_get($instance?->options, 'options.asset_state');
        if ($submitted === null) {
            return;
        }

        $current = self::capture($assetIds, $withBookValue, true);
        foreach ($assetIds as $id) {
            // `!=`: angka bulat kembali dari JSON sebagai integer.
            if (($current[$id] ?? null) != ($submitted[$id] ?? null)) {
                $code = Asset::withoutGlobalScope('branch')->withTrashed()->find($id)?->code;

                throw ValidationException::withMessages(['status' => __('asset/asset.changed_since_submit', ['code' => $code])]);
            }
        }
    }
}
