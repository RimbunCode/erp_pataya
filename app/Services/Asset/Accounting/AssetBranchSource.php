<?php

namespace App\Services\Asset\Accounting;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Ledger\Branch\BranchResolution;
use App\Services\Finances\Ledger\Branch\BranchSubject;
use App\Services\Finances\Ledger\Branch\CompanyBranchCheck;
use App\Services\Finances\Ledger\Branch\DocumentBranchReader;
use App\Services\Finances\Ledger\Branch\SourceBranchSource;
use App\Services\Finances\Posting\Rules\AssetDisposalRule;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cabang jurnal aset (U-G1b-5, U-G1b-6, U-G1b-11). Penyusutan (jadwal), scrap (aset), dan penyesuaian nilai memakai
 * cabang lokasi aset: `assets.asset_location_id` lalu `asset_locations.branch_id`, nilai yang sama dengan yang dipakai
 * listener untuk memilih `AssetCategoryAccount`. Kolom runtime `assets.branch_id` sengaja tidak dibaca (tidak pernah
 * diisi `AssetService`). Pelepasan lewat penjualan (kunci posting `{aset}:disposal:{id baris Sales Invoice}`) memakai
 * cabang Sales Invoice yang menjual; bila cabang lokasi aset berbeda, jurnal tetap bercabang faktur dan perbedaannya
 * dicatat `disposal_branch_differs`.
 *
 * Mode `historical` (backfill): lokasi aset pada tanggal jurnal direkonstruksi dari perpindahan aset yang benar-benar
 * menggeser lokasi, yaitu item `asset_movements` tidak terhapus berstatus `submitted` (listener
 * `UpdateAssetLocationFromMovement` hanya jalan sesudah disetujui) dan bertujuan terisi; perpindahan rental/jual otomatis
 * tidak punya lokasi dan tidak dihitung. Urutan: `transaction_date`, `created_at`, `id`. Lokasi pada tanggal `D` =
 * lokasi sekarang bila tidak ada pergeseran bertanggal sesudah `D`; selain itu lokasi asal pergeseran pertama sesudah `D`.
 * `ASSET_HISTORY_UNCLEAR` bila lokasi asal itu kosong, rantai tidak konsisten (tujuan sebelumnya tidak sama dengan asal
 * berikutnya), tujuan terakhir tidak sama dengan lokasi sekarang (lokasi diubah di luar perpindahan), atau ada perpindahan
 * `canceled` bertujuan terisi sesudah `D` (pembatalan tidak mengembalikan lokasi dan statusnya tidak menunjukkan apakah
 * pernah berlaku).
 */
final class AssetBranchSource implements SourceBranchSource {
    public function __construct(
        private readonly DocumentBranchReader $documents,
        private readonly CompanyBranchCheck $companyBranches,
    ) {}

    public function sourceTypes(): array {
        return [
            (new AssetDepreciationSchedule)->getMorphClass(),
            (new Asset)->getMorphClass(),
            (new AssetValueAdjustment)->getMorphClass(),
        ];
    }

    public function preload(array $subjects): void {}

    public function resolve(BranchSubject $subject): BranchResolution {
        if ($subject->sourceId === null || $subject->sourceId === '') {
            return BranchResolution::none(BranchResolution::DOCUMENT_MISSING);
        }

        $assetId = match ($subject->sourceType) {
            (new AssetDepreciationSchedule)->getMorphClass() => DB::table('asset_depreciation_schedules')->where('id', $subject->sourceId)->value('asset_id'),
            (new AssetValueAdjustment)->getMorphClass()      => DB::table('asset_value_adjustments')->where('id', $subject->sourceId)->value('asset_id'),
            (new Asset)->getMorphClass()                     => $subject->sourceId,
            default                                          => null,
        };
        if ($assetId === null) {
            return BranchResolution::none($subject->sourceType === null || ! \in_array($subject->sourceType, $this->sourceTypes(), true) ? BranchResolution::UNKNOWN_SOURCE : BranchResolution::DOCUMENT_MISSING);
        }

        $lineId = $subject->sourceType === (new Asset)->getMorphClass()
            ? AssetDisposalRule::lineIdFromPostingKey($subject->postingKey, (string) $subject->sourceType, $subject->sourceId)
            : null;

        return $lineId === null
            ? $this->locationBranch((string) $assetId, $subject)
            : $this->disposalBranch((string) $assetId, $lineId, $subject);
    }

    public function flush(): void {
        $this->documents->flush();
    }

    /**
     * Apakah `$sourceType` salah satu jenis sumber aset yang cabangnya diturunkan dari lokasi aset.
     */
    public function handles(mixed $sourceType): bool {
        return \is_string($sourceType) && \in_array($sourceType, $this->sourceTypes(), true);
    }

    /**
     * Pasangan SQL dari `resolve()` untuk batas akses (bukan jurnal): subquery `EXISTS` yang benar bila aset dari sumber
     * `$idColumn` berada di lokasi yang cabangnya termasuk `$allowedBranchIds`. Aset tanpa lokasi atau sumber yang tidak
     * ditemukan tidak lolos (gagal-tertutup). Definisinya sama dengan `locationBranch()` mode non-historis; ubah keduanya bersama.
     *
     * @param  list<string>  $allowedBranchIds
     */
    public function constrainToBranches(Builder $exists, string $sourceType, string $idColumn, array $allowedBranchIds): void {
        $exists->selectRaw('1')
            ->from('assets as src_asset')
            ->join('asset_locations as src_location', 'src_location.id', '=', 'src_asset.asset_location_id')
            ->whereIn('src_location.branch_id', $allowedBranchIds);

        match ($sourceType) {
            (new AssetDepreciationSchedule)->getMorphClass() => $exists
                ->join('asset_depreciation_schedules as src_row', 'src_row.asset_id', '=', 'src_asset.id')
                ->whereColumn('src_row.id', $idColumn),
            (new AssetValueAdjustment)->getMorphClass() => $exists
                ->join('asset_value_adjustments as src_row', 'src_row.asset_id', '=', 'src_asset.id')
                ->whereColumn('src_row.id', $idColumn),
            default => $exists->whereColumn('src_asset.id', $idColumn),
        };
    }

    /**
     * Pelepasan: cabang Sales Invoice baris penjualan (U-G1b-6).
     */
    private function disposalBranch(string $assetId, string $lineId, BranchSubject $subject): BranchResolution {
        $invoiceId = DB::table('sales_invoice_items')->where('id', $lineId)->value('sales_invoice_id');
        if ($invoiceId === null) {
            return BranchResolution::none(BranchResolution::DOCUMENT_MISSING);
        }

        $invoice = $this->documents->read((new SalesInvoice)->getTable(), (string) $invoiceId);
        if (! $invoice['exists']) {
            return BranchResolution::none(BranchResolution::DOCUMENT_MISSING);
        }

        $result = $this->companyBranches->resolve($invoice['branch']);
        if (! $result->isResolved()) {
            return $result;
        }

        $location = $this->locationBranch($assetId, $subject);
        if ($location->isResolved() && $location->branchId !== $result->branchId) {
            return $result->withNote(BranchResolution::NOTE_DISPOSAL_BRANCH_DIFFERS);
        }

        return $result;
    }

    private function locationBranch(string $assetId, BranchSubject $subject): BranchResolution {
        $asset = DB::table('assets')->where('id', $assetId)->first(['id', 'asset_location_id']);
        if ($asset === null) {
            return BranchResolution::none(BranchResolution::DOCUMENT_MISSING);
        }

        $locationId = $asset->asset_location_id === null ? null : (string) $asset->asset_location_id;
        if ($subject->historical) {
            [$locationId, $clear] = $this->locationAt($assetId, $locationId, $subject->date);
            if (! $clear) {
                return BranchResolution::none(BranchResolution::ASSET_HISTORY_UNCLEAR);
            }
        }
        if ($locationId === null) {
            return BranchResolution::none(BranchResolution::ASSET_WITHOUT_LOCATION);
        }

        $branchId = DB::table('asset_locations')->where('id', $locationId)->value('branch_id');

        return $branchId === null
            ? BranchResolution::none(BranchResolution::ASSET_WITHOUT_LOCATION)
            : $this->companyBranches->resolve((string) $branchId);
    }

    /**
     * Lokasi aset pada `$date` dari riwayat perpindahan (lihat dokumentasi kelas).
     *
     * @return array{0: string|null, 1: bool} [lokasi, jelas]; `jelas` false = riwayat tidak cukup atau tidak konsisten
     */
    private function locationAt(string $assetId, ?string $current, CarbonInterface $date): array {
        $day   = $date->toDateString();
        $moves = DB::table('asset_movement_items as i')
            ->join('asset_movements as m', 'm.id', '=', 'i.asset_movement_id')
            ->where('i.asset_id', $assetId)
            ->whereNull('m.deleted_at')
            ->whereNotNull('i.target_location_id')
            ->orderBy('m.transaction_date')
            ->orderBy('m.created_at')
            ->orderBy('i.id')
            ->get(['i.source_location_id', 'i.target_location_id', 'm.transaction_date', 'm.status']);

        $applied = [];
        foreach ($moves as $move) {
            $statuses = (array) json_decode((string) $move->status, true);
            if (\in_array(FormStatus::SUBMITTED->value, $statuses, true)) {
                $applied[] = $move;
            } elseif (\in_array(FormStatus::CANCELED->value, $statuses, true) && substr((string) $move->transaction_date, 0, 10) > $day) {
                return [null, false];
            }
        }
        if ($applied === []) {
            return [$current, true];
        }

        $previous = null;
        foreach ($applied as $move) {
            if ($previous !== null && $previous->target_location_id !== null && $move->source_location_id !== null && $previous->target_location_id !== $move->source_location_id) {
                return [null, false];
            }
            $previous = $move;
        }
        if ($previous->target_location_id !== $current) {
            return [null, false];
        }

        foreach ($applied as $move) {
            if (substr((string) $move->transaction_date, 0, 10) > $day) {
                return $move->source_location_id === null ? [null, false] : [(string) $move->source_location_id, true];
            }
        }

        return [$current, true];
    }
}
