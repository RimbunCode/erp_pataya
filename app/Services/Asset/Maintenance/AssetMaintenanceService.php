<?php

namespace App\Services\Asset\Maintenance;

use App\Contracts\CrudService;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Model;
use App\Services\Asset\AssetServiceService;
use App\Services\Core\BranchAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssetMaintenanceService implements CrudService {
    /**
     * Satu jadwal per aset: membuat yang kedua ditolak (keputusan pemilik produk 1 Januari 2027).
     */
    public function create(array $data): Model {
        $this->assertAssetInBranch(AssetMaintenance::branchIdOfAsset($data['asset_id']));

        return DB::transaction(function () use ($data) {
            $maintenance = $this->findOrRevive($data['asset_id'], $data);
            if (! $maintenance->wasRecentlyCreated) {
                throw ValidationException::withMessages(['asset.id' => __('asset/maintenance.already_exists')]);
            }

            return $maintenance;
        });
    }

    /**
     * Tanpa scope cabang: satu jadwal per aset, juga bila cabangnya tidak terlihat oleh pengguna. `asset_id` unik di
     * database, jadi jadwal yang pernah dihapus dipulihkan sebagai jadwal baru (tugas lamanya tidak ikut kembali).
     */
    private function findOrRevive(string $assetId, array $data): AssetMaintenance {
        $this->lockAsset($assetId);
        $maintenance = AssetMaintenance::withoutGlobalScope('branch')->withTrashed()->where('asset_id', $assetId)->first();

        if (! $maintenance) {
            return AssetMaintenance::withoutGlobalScope('branch')->create(['asset_id' => $assetId, ...Arr::only($data, ['maintenance_team_id'])]);
        }
        if ($maintenance->trashed()) {
            $maintenance->tasks()->delete();
            $maintenance->restore();
            $maintenance->update(['maintenance_team_id' => $data['maintenance_team_id'] ?? null]);
            $maintenance->wasRecentlyCreated = true;
        }

        return $maintenance;
    }

    /**
     * Bila key `tasks` dikirim (form rincian), tabel tugas disinkronkan: baris berid milik maintenance ini diperbarui,
     * sisanya dibuat baru, dan tugas yang tidak dikirim lagi dihapus.
     */
    public function update(Model $model, array $data): Model {
        DB::transaction(function () use ($model, $data) {
            $model->update(Arr::only($data, ['maintenance_team_id']));

            if (! \array_key_exists('tasks', $data)) {
                return;
            }

            $existing = $model->tasks()->get()->keyBy('id');
            foreach ($data['tasks'] ?? [] as $taskData) {
                $task = $existing->pull($taskData['id'] ?? '');
                $task ? $this->updateTask($task, $taskData) : $this->createTask($model, $taskData);
            }
            $existing->each(fn (AssetMaintenanceTask $task) => $this->deleteTask($task));
        });

        return $model;
    }

    public function delete(Model $model): void {
        DB::transaction(function () use ($model): void {
            $this->lockAsset($model->asset_id);
            $model->delete();
        });
    }

    /** Kunci yang sama dengan `generateDueTask`, supaya servis tidak lahir di antara pemeriksaan dan penghapusan. */
    private function lockAsset(?string $assetId): void {
        Asset::withoutGlobalScope('branch')->lockForUpdate()->whereKey($assetId)->first();
    }

    /**
     * Get-or-create AssetMaintenance for the given asset, then create a
     * nested AssetMaintenanceTask and immediately generate its first
     * AssetService (Requirement 3.4).
     */
    public function createTaskForAsset(string $assetId, array $data): AssetMaintenanceTask {
        return DB::transaction(fn () => $this->createTask($this->findOrRevive($assetId, $data), $data));
    }

    public function createTask(AssetMaintenance $assetMaintenance, array $data): AssetMaintenanceTask {
        return DB::transaction(function () use ($assetMaintenance, $data) {
            $task = $assetMaintenance->tasks()->create(Arr::only($data, [
                'task_name', 'maintenance_type', 'periodicity', 'next_due_date',
                'assign_to_id', 'certificate_required', 'description',
            ]));

            // Menambah tugas untuk aset cabang lain ditolak (keputusan pemilik produk 29 Desember 2026); baris tugas ikut
            // dibatalkan transaksi. Aset tanpa lokasi: servis pertama memakai cabang aktif.
            $this->assertAssetInBranch(AssetService::assetBranchIdOfTask($task->id));

            app(AssetServiceService::class)->generateForTask($task, branchId: session('currentBranch'));

            return $task;
        });
    }

    private function assertAssetInBranch(?string $assetBranch): void {
        $user = Auth::user();
        if ($assetBranch !== null && $assetBranch !== session('currentBranch') && $user && ! BranchAccess::isMainBranchUser($user)) {
            throw ValidationException::withMessages(['asset.id' => __('asset/service.asset_not_in_branch')]);
        }
    }

    public function updateTask(AssetMaintenanceTask $task, array $data): AssetMaintenanceTask {
        $task->update(Arr::only($data, [
            'task_name', 'maintenance_type', 'periodicity', 'next_due_date',
            'assign_to_id', 'certificate_required', 'description',
        ]));

        return $task;
    }

    public function deleteTask(AssetMaintenanceTask $task): void {
        DB::transaction(function () use ($task): void {
            $this->lockAsset($task->assetMaintenance?->asset_id);
            $task->delete();
        });
    }
}
