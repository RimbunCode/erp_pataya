<?php

namespace App\Services\Asset;

use App\Contracts\SubmitableService;
use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Events\Asset\AssetServiceCompleted;
use App\Exceptions\Core\BusinessRuleException;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceActivity;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\FormatingSeries;
use App\Models\Core\ModelConnection;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Stock;
use App\Models\Model;
use App\Services\Asset\Depreciation\DepreciationScheduleGenerator;
use App\Services\Core\BranchAccess;
use App\Utils;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\Uid\Ulid;

class AssetServiceService implements SubmitableService {
    /**
     * Requirement 4.4: status Asset yang menghalangi repair submit.
     */
    private const TERMINAL_ASSET_STATUSES = [
        FormStatus::WORK_IN_PROGRESS,
        FormStatus::CAPITALIZED,
        FormStatus::FULLY_DEPRECIATED,
        FormStatus::SOLD,
        FormStatus::SCRAPPED,
        FormStatus::CANCELED,
    ];

    public function create(array $data): Model {
        return DB::transaction(function () use ($data) {
            $data = $this->flattenRelationFields($data);
            $this->assertMaintenanceAssetInBranch($data);
            $assetService = AssetService::create([
                'code' => FormatingSeries::generate(AssetService::class, $data, true),
                ...Arr::only($data, [
                    'type', 'asset_id', 'asset_maintenance_task_id', 'failure_date',
                    'capitalize_repair_cost', 'increase_in_asset_life', 'description', 'branch_id',
                ]),
            ]);

            $this->syncConsumedItems($assetService, $data['consumedItems'] ?? []);

            return $assetService;
        });
    }

    public function update(Model $model, array $data): Model {
        return DB::transaction(function () use ($model, $data) {
            $model->lockDraft('core/errors.update_not_draft');
            $data = $this->flattenRelationFields($data);
            $this->assertMaintenanceAssetInBranch($data + $model->only(['type', 'asset_maintenance_task_id', 'branch_id']));
            $model->update(Arr::only($data, [
                'type', 'asset_id', 'asset_maintenance_task_id', 'failure_date',
                'capitalize_repair_cost', 'increase_in_asset_life', 'description', 'branch_id',
            ]));

            if (array_key_exists('consumedItems', $data)) {
                $this->syncConsumedItems($model, $data['consumedItems']);
            }

            return $model;
        });
    }

    /**
     * Frontend mengirim relasi `asset` (repair only) sebagai objek LinkModel
     * utuh ({id, ...}), bukan string id flat. Ekstrak `.id` ke key `asset_id`
     * yang dikonsumsi Arr::only() di atas, sama seperti pola
     * PurchaseOrderService::fillItemRelations() / AssetService::flattenRelationFields().
     * `consumedItems.*.item`/`.unit` sudah di-flatten terpisah di syncConsumedItems().
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function flattenRelationFields(array $data): array {
        if (isset($data['asset']['id'])) {
            $data['asset_id'] = $data['asset']['id'];
        }

        return $data;
    }

    private function syncConsumedItems(AssetService $assetService, array $items): void {
        $itemIds = collect($items)
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();

        // Id yang bukan milik servis ini (mis. salinan dokumen lain) dibuat sebagai baris baru.
        $existingIds = $assetService->consumedItems()->pluck('id')->all();
        $assetService->consumedItems()->whereNotIn('id', $itemIds)->delete();

        foreach (Utils::numberRows($items) as $item) {
            $item['item_id']           = $item['item']['id'];
            $item['item_unit_id']      = $item['unit']['id'];
            $payload                   = Arr::only($item, ['item_id', 'item_unit_id', 'quantity', 'position']);
            $payload['valuation_rate'] = $this->stockRate($assetService, $item['item_id'], $item['item_unit_id']);

            if (\in_array($item['id'] ?? null, $existingIds, true)) {
                $assetService->consumedItems()->where('id', $item['id'])->update($payload);

                continue;
            }
            $assetService->consumedItems()->create($payload);
        }
    }

    /**
     * Harga suku cadang per satuan baris: rata-rata tertimbang valuation rate stok di gudang cabang servis; 0 bila belum
     * ada stoknya. shortcut: servis belum punya isian gudang, tambahkan bila harga per gudang perlu dibedakan.
     */
    private function stockRate(AssetService $service, string $itemVariantId, string $itemUnitId): float {
        $stocks = Stock::query()->where('item_variant_id', $itemVariantId)->where('actual_quantity', '>', 0)
            ->whereHas('warehouse', fn ($query) => $query->withoutGlobalScope('branch')->where('branch_id', $service->branch_id))
            ->get(['id', 'actual_quantity', 'valuation_rate', 'conversion_factor']);
        $baseQuantity = $stocks->sum(fn (Stock $stock) => $stock->actual_quantity * ($stock->conversion_factor ?: 1));
        if ($baseQuantity <= 0) {
            return 0.0;
        }
        $factor = (float) (ItemUnit::query()->find($itemUnitId)?->conversion_factor ?: 1);

        return round($stocks->sum(fn (Stock $stock) => $stock->valuation_rate * $stock->actual_quantity) / $baseQuantity * $factor, 2);
    }

    public function delete(Model $model): void {
        $model->delete();
    }

    /** Status dibaca ulang berkunci: dokumen bisa sudah diajukan atau dibatalkan sejak dimuat. Urutan kunci: aset, lalu dokumen. */
    private function assertStillDraft(AssetService $model): void {
        $current = AssetService::withoutGlobalScope('branch')->whereKey($model->getKey())->lockForUpdate()->first();
        if (! $current || ! \in_array(FormStatus::DRAFT, (array) $current->status, true)) {
            throw ValidationException::withMessages(['status' => __('core/errors.submit_not_draft')]);
        }
    }

    public function submit(Model $model): mixed {
        /** @var AssetService $model */
        if ($model->type === AssetServiceType::REPAIR) {
            $asset = $this->assetOf($model)->first();
            $this->assertAssetInDocumentBranch($model, $asset);
            $this->validateAssetNotTerminal($asset);

            return DB::transaction(function () use ($model) {
                // Diperiksa ulang di bawah kunci: aset bisa dibatalkan sesudah pemeriksaan di atas.
                $this->validateAssetNotTerminal($this->assetOf($model)->lockForUpdate()->first());
                $this->assertStillDraft($model);
                $model->update([
                    'code' => FormatingSeries::generate(AssetService::class, $model),
                ]);
                $this->attachMaintenanceTaskConnection($model);

                // Harus terakhir: `checkApproval` melakukan commit sendiri.
                return $model->checkApproval();
            });
        }

        // type=maintenance_task: bypass checkApproval() sepenuhnya (Requirement 4.6)
        return DB::transaction(function () use ($model) {
            // Aset dikunci sebelum dokumen, urutan yang sama dengan cancel(), agar keduanya tidak saling menunggu.
            $this->assetOf($model)->lockForUpdate()->first();
            $this->assertStillDraft($model);
            $model->update([
                'code'   => FormatingSeries::generate(AssetService::class, $model),
                'status' => [FormStatus::NEED_CONFIRMATION],
            ]);
            $this->attachMaintenanceTaskConnection($model);

            $this->onApproved($model);

            return $model;
        });
    }

    /**
     * Requirement FR2 (spec document-connection-coverage): induk AssetService yang
     * ada di header (`asset_maintenance_task_id`) dicatat ke graf koneksi, supaya
     * tab Connections menampilkannya. Dicatat dari sisi induk, jadi
     * `model` = AssetMaintenanceTask dan `reference` = AssetService ini.
     */
    private function attachMaintenanceTaskConnection(AssetService $assetService): void {
        $maintenanceTask = $assetService->assetMaintenanceTask;
        if ($maintenanceTask === null) {
            return;
        }

        ModelConnection::createConnection([
            'model'     => $maintenanceTask,
            'reference' => $assetService,
        ]);
    }

    public function cancel(Model $model): mixed {
        /** @var AssetService $model */
        // Rollback status Asset yang di-set onApproved() (setOutOfOrder()/
        // setInMaintenance()) -- reactivate() melempar LogicException kalau
        // Asset sudah bukan di salah satu status itu lagi (mis. sudah
        // direaktivasi manual atau di-scrap sejak approval); tangkap supaya
        // cancel dokumen ini tetap sukses walau tidak ada yang perlu
        // di-rollback.
        // Servis yang belum disetujui belum pernah mengubah status Asset, jadi tidak ada yang di-rollback.
        // Aset dikunci supaya dua pembatalan bersamaan pada aset yang sama tidak saling menganggap yang lain masih
        // terbuka. Status servis dibaca ulang sesudahnya: persetujuan bisa selesai sejak `$model` dimuat.
        // Instance persetujuan dikunci lebih dulu, urutan yang sama dengan approve(), supaya keduanya tidak saling menunggu.
        ApprovalInstance::lockForDocument($model);
        $asset   = $this->assetOf($model)->lockForUpdate()->first();
        $current = AssetService::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($model->getKey());
        if (\in_array(FormStatus::CANCELED, $current->status ?? [], true)) {
            return $model->refresh();
        }
        abort_unless($current->canCancel(), 422, __('core/errors.cancel_not_allowed'));
        if ($asset && $this->holdsAsset($current)) {
            $this->releaseAsset($asset, $model);
        }

        $wasRunning = $this->holdsAsset($current);
        $model->update(['status' => [FormStatus::CANCELED]]);
        // Pembatalan tidak menghentikan jadwal: jatuh tempo digeser satu periode. Tidak ada pekerjaan yang selesai, jadi
        // `last_completion_date` tidak diubah (keputusan pemilik produk 28 Desember 2026).
        $task = $current->type === AssetServiceType::MAINTENANCE_TASK ? $current->assetMaintenanceTask : null;
        if ($wasRunning && $task) {
            $task->update(['next_due_date' => now(config('app.schedule_timezone'))->addDays($task->periodicityInDays())]);
        }

        return $model;
    }

    /**
     * Aset milik servis, tanpa scope cabang: cabang aset ikut lokasinya, bukan kolom sendiri.
     *
     * @return Builder<Asset>
     */
    private function assetOf(AssetService $service): Builder {
        return Asset::withoutGlobalScope('branch')->whereKey(
            $service->type === AssetServiceType::REPAIR ? $service->asset_id : $service->assetMaintenanceTask?->assetMaintenance?->asset_id,
        );
    }

    /**
     * Aturan status aset sesudah satu servis selesai atau dibatalkan: aktif, kecuali servis lain masih berjalan.
     * Pemanggil berada dalam transaksi.
     */
    public function releaseAssetOf(AssetService $service): void {
        $asset = $this->assetOf($service)->lockForUpdate()->first();
        if ($asset) {
            $this->releaseAsset($asset, $service);
        }
    }

    private function releaseAsset(Asset $asset, AssetService $finished): void {
        try {
            $asset->reactivate();
            $this->restoreStatusFromOpenServices($asset, $finished);
        } catch (LogicException) {
            // Asset sudah tidak di status yang di-set servis ini -- skip.
        }
    }

    /**
     * Aset yang masih punya servis lain yang berjalan tidak boleh menjadi aktif karena satu servisnya selesai atau batal.
     */
    private function restoreStatusFromOpenServices(Asset $asset, AssetService $except): void {
        // Tanpa scope cabang: servis perawatan tidak bercabang, dan status aset tidak bergantung pada cabang pengguna.
        $types = AssetService::withoutGlobalScope('branch')
            ->whereKeyNot($except->getKey())
            ->where(fn ($query) => $query
                ->where('asset_id', $asset->id)
                ->orWhereHas('assetMaintenanceTask.assetMaintenance', fn ($maintenance) => $maintenance->where('asset_id', $asset->id)))
            ->lockForUpdate()
            ->get()
            ->filter(fn (AssetService $service) => $this->holdsAsset($service))
            ->pluck('type');

        if ($types->contains(AssetServiceType::REPAIR)) {
            $asset->setOutOfOrder();
        } elseif ($types->isNotEmpty()) {
            $asset->setInMaintenance();
        }
    }

    /** Servis yang berjalan: sudah mengubah status Asset lewat `onApproved()` dan belum selesai atau dibatalkan. */
    private function holdsAsset(AssetService $service): bool {
        $idle = [FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED, FormStatus::COMPLETED];

        return ! array_any((array) $service->status, fn ($status) => \in_array($status, $idle, true));
    }

    /**
     * Baris yang dikunci `Controller::cancel` sebelum baris servis (urutan yang sama dengan jalur lain di sini: aset, lalu
     * dokumen). Dipanggil sebelum transaksi, supaya pembacaan relasi tidak membuat snapshot lama.
     *
     * @return Builder<Asset>
     */
    public function cancelLockQuery(AssetService $service): Builder {
        return $this->assetOf($service);
    }

    public function amend(Model $model): mixed {
        return $model->amend();
    }

    public function onApproved(Model $model): mixed {
        // Satu transaksi supaya kunci aset bertahan sampai status aset dan dokumen tersimpan.
        return DB::transaction(function () use ($model) {
            /** @var AssetService $model */
            $asset = $this->assetOf($model)->lockForUpdate()->firstOrFail();

            if ($model->type === AssetServiceType::REPAIR) {
                // Aset bisa terjual atau dibuang selagi dokumen menunggu persetujuan.
                if (array_intersect(array_column($asset->status ?? [], 'value'), array_column(self::TERMINAL_ASSET_STATUSES, 'value')) !== []) {
                    throw ValidationException::withMessages(['status' => __('asset/service.asset_status_terminal')]);
                }
                try {
                    $asset->setOutOfOrder();
                } catch (LogicException $e) {
                    // Aset belum/bukan siap pakai: galat untuk pengguna, bukan 500.
                    throw ValidationException::withMessages(['status' => $e->getMessage()]);
                }
            } elseif (! array_intersect([FormStatus::IN_MAINTENANCE->value, FormStatus::OUT_OF_ORDER->value], array_column($asset->status ?? [], 'value'))) {
                // Satu aset boleh punya beberapa servis berjalan: tugas perawatan tidak mengubah status aset yang sudah
                // dirawat atau sedang diperbaiki. Selesainya perbaikan mengembalikan `in_maintenance`.
                $asset->setInMaintenance();
            }

            // Repair: checkApproval() (lewat ApprovalService::check(), saat tidak ada
            // ApprovalScheme aktif) memanggil onApproved() LANGSUNG tanpa pernah
            // meng-update status $model sendiri -- beda dari cabang maintenance_task
            // di submit() yang sudah eksplisit set status NEED_CONFIRMATION sebelum
            // onApproved() dipanggil. Tanpa baris ini, dokumen AssetService type
            // repair tetap "draft" walau submit()-nya sukses. NEED_CONFIRMATION
            // (Requirement 1 AC2, bukan APPROVED lagi) supaya konsisten dengan
            // status yang sudah di-set cabang maintenance_task -- onApproved()
            // dipanggil kedua cabang, jadi baris ini idempoten untuk
            // maintenance_task (status sudah NEED_CONFIRMATION).
            $model->update(['status' => [FormStatus::NEED_CONFIRMATION]]);

            return $model;
        });
    }

    public function onRejected(Model $model): mixed {
        $model->update(['status' => [FormStatus::REJECTED]]);

        return $model;
    }

    /**
     * Requirement 5 AC1-4, 9 AC3: mulai pekerjaan dari status NEED_CONFIRMATION.
     * Validasi stok server-side (jangan percaya gate FE), set start_date,
     * lalu buat 1 activity awal -- AssetServiceActivity::booted() yang
     * menyinkronkan status AssetService ke IN_PROGRESS, method ini TIDAK
     * menulis status secara terpisah (Requirement 9 AC3: "SATU-SATUNYA
     * mekanisme").
     */
    public function startWork(AssetService $assetService): AssetService {
        if (! $this->hasStockAvailable($assetService)) {
            throw new BusinessRuleException(__('asset/service.no_stock_available'));
        }

        return DB::transaction(function () use ($assetService) {
            // Hanya dari NEED_CONFIRMATION, dibaca ulang di bawah kunci: tanpa suku cadang tidak ada gerbang stok, dan
            // aktivitas baru pada servis yang sudah selesai akan membukanya lagi.
            $current = AssetService::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($assetService->getKey());
            if (! \in_array(FormStatus::NEED_CONFIRMATION, $current->status ?? [], true)) {
                throw new BusinessRuleException(__('asset/service.start_work_not_allowed'));
            }

            $assetService->update(['start_date' => now()]);
            $assetService->activities()->create([
                'status'      => FormStatus::IN_PROGRESS,
                'action_date' => now(),
                'pic_id'      => Auth::id(),
                'description' => '',
            ]);

            return $assetService->fresh();
        });
    }

    /** Jalankan perubahan lampiran aktivitas di bawah kunci dokumen, ditolak bila servisnya sudah selesai. */
    public function whileActivitiesEditable(AssetService $assetService, Closure $change): void {
        DB::transaction(function () use ($assetService, $change) {
            if (AssetService::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($assetService->getKey())->isActivityLocked()) {
                throw new BusinessRuleException(__('asset/service.activity_locked_after_completed'));
            }
            $change();
        });
    }

    /**
     * Tambah atau ubah aktivitas. Servis yang sudah selesai terkunci (keputusan 19); aktivitas berstatus `completed` dari
     * dialog mana pun menjalankan `complete()` dalam transaksi yang sama, termasuk pemeriksaannya (keputusan 37).
     *
     * @param  array<string, mixed>  $data
     */
    public function saveActivity(AssetService $assetService, array $data, ?AssetServiceActivity $activity = null): AssetServiceActivity {
        return DB::transaction(function () use ($assetService, $data, $activity) {
            // Aset dikunci sebelum dokumen, urutan yang sama dengan complete() dan cancel().
            $this->assetOf($assetService)->lockForUpdate()->first();
            $current = AssetService::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($assetService->getKey());
            if ($current->isActivityLocked()) {
                throw new BusinessRuleException(__('asset/service.activity_locked_after_completed'));
            }
            // Pembatalan bisa selesai sesudah pemeriksaan controller; aktivitas baru akan menimpa status `canceled`.
            if (! $current->hasPassedApproval()) {
                throw new BusinessRuleException(__('asset/service.activity_requires_approval'));
            }

            if ($activity) {
                $activity->update($data);
            } else {
                // Kiriman ganda (klik dua kali, koneksi lambat) menghasilkan aktivitas yang sama persis.
                $stored = (new AssetServiceActivity($data))->getAttributes();
                if ($current->activities()->where(Arr::only($stored, ['action_date', 'status', 'description']))->exists()) {
                    throw new BusinessRuleException(__('asset/service.duplicate_activity'));
                }
                $activity = $current->activities()->create($data);
            }

            if ($activity->status === FormStatus::IN_PROGRESS && $current->start_date === null) {
                $current->update(['start_date' => $activity->action_date]);
            }

            if ($activity->status === FormStatus::COMPLETED) {
                $this->complete($current->refresh());
            }

            return $activity;
        });
    }

    /**
     * Requirement 5 AC1/AC2: dipakai server-side (gate startWork()) DAN
     * dikirim sebagai computed prop `has_available_stock` di
     * AssetServiceController::show() (FE, gating visibilitas tombol "Mulai
     * pekerjaan" -- UX saja, bukan sumber kebenaran).
     *
     * Pakai model Stock (balance resmi yang sudah di-maintain), field
     * ready_quantity (BUKAN quantity/actual_quantity -- keputusan user,
     * konsisten dengan AssetServiceController::stockAvailability()).
     */
    public function hasStockAvailable(AssetService $assetService): bool {
        $itemVariantIds = $assetService->consumedItems()
            ->whereHas('item', fn ($q) => $q->where('is_stock_item', true))
            ->pluck('item_id');

        // Tanpa suku cadang tidak ada stok yang ditunggu (keputusan 42).
        if ($itemVariantIds->isEmpty()) {
            return true;
        }

        return Stock::whereIn('item_variant_id', $itemVariantIds)
            ->where('ready_quantity', '>', 0)
            ->whereHas('warehouse', fn ($q) => $q->where('branch_id', $assetService->branch_id))
            ->exists();
    }

    /**
     * Requirement 4 AC3/AC4: dipanggil dari PurchaseRequestController/
     * PurchaseOrderController::store() SETELAH item PR/PO berhasil disimpan.
     * TIDAK lewat mekanisme AssetServiceActivity (WAITING_PARTS bukan hasil
     * activity) -- lihat Correctness Property 5: hanya AssetService yang
     * SAAT DIPANGGIL berstatus NEED_CONFIRMATION yang diubah, mencegah PR/PO
     * susulan menimpa balik status yang sudah maju.
     *
     * @param  array<int, string>  $consumedItemIds  id AssetServiceConsumedItem yang jadi referenceable baris PR/PO baru
     */
    public function markWaitingPartsForConsumedItems(array $consumedItemIds): void {
        if ($consumedItemIds === []) {
            return;
        }

        // Status dinilai di bawah kunci dokumen: selesai atau batal yang bersamaan tidak boleh tertimpa.
        DB::transaction(function () use ($consumedItemIds): void {
            // Scope cabang tetap berlaku: rujukan dari klien tidak mengubah servis aset cabang lain.
            AssetService::query()
                ->whereKey(AssetServiceConsumedItem::whereIn('id', $consumedItemIds)->pluck('asset_service_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(function (AssetService $assetService): void {
                    if (in_array(FormStatus::NEED_CONFIRMATION, $assetService->status ?? [], true)) {
                        $assetService->update(['status' => [FormStatus::WAITING_PARTS]]);
                    }
                });
        });
    }

    /**
     * Requirement 5.3/5.4, 6.1-6.4: tandai AssetService selesai. Ditolak
     * (LogicException) jika checklist belum lengkap (Correctness Property 3).
     */
    public function complete(AssetService $assetService): AssetService {
        if (! $assetService->isFullyChecked()) {
            throw new BusinessRuleException(__('asset/service.checklist_not_complete'));
        }

        return DB::transaction(function () use ($assetService) {
            // Aset dikunci sebelum dokumen (urutan yang sama dengan cancel()), lalu dokumen dibaca ulang: selesai dua
            // kali akan mengapitalisasi biaya dan membuat siklus berikutnya dua kali.
            $asset   = $this->assetOf($assetService)->lockForUpdate()->first();
            $current = AssetService::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($assetService->getKey());
            abort_if(
                $current->completion_date !== null || \in_array(FormStatus::CANCELED, $current->status ?? [], true),
                422,
                __('asset/service.already_closed'),
            );

            // Requirement 9 AC5 (revisi): completion_date dari action_date
            // activity COMPLETED, BUKAN now() (waktu klik/submit).
            // reorder() WAJIB -- lihat catatan AssetServiceActivity::booted().
            $completedActivity = $assetService->activities()
                ->where('status', FormStatus::COMPLETED)
                ->reorder('action_date', 'desc')
                ->first();

            // Servis lama `COMPLETED` tanpa aktivitas selesai (keputusan 37a) memakai waktu sekarang.
            $assetService->update(['completion_date' => $completedActivity?->action_date ?? now()]);

            if ($assetService->type === AssetServiceType::REPAIR && $assetService->capitalize_repair_cost) {
                $asset->additional_asset_cost = (float) $asset->additional_asset_cost + $assetService->totalRepairCost();
                if ($assetService->increase_in_asset_life) {
                    $asset->increase_in_asset_life = (int) $asset->increase_in_asset_life + (int) $assetService->increase_in_asset_life;
                }
                $asset->save();
                app(DepreciationScheduleGenerator::class)->recalculate($asset);
            }

            event(new AssetServiceCompleted($assetService));

            // Tugas yang sudah dihapus tidak punya siklus berikutnya.
            if ($assetService->type === AssetServiceType::MAINTENANCE_TASK && $assetService->assetMaintenanceTask) {
                $this->scheduleNextCycle($assetService->assetMaintenanceTask);
            }

            return $assetService;
        });
    }

    /**
     * Requirement 6.3: hanya jadwal tugas yang diperbarui. Servis berikutnya dibuat `assets:activate-maintenance` saat
     * jatuh tempo (keputusan pemilik produk 28 Desember 2026).
     */
    private function scheduleNextCycle(AssetMaintenanceTask $task): void {
        // Tanggal menurut zona jadwal, sama dengan yang dipakai assets:activate-maintenance.
        $lastCompletion = now(config('app.schedule_timezone'));
        $task->update([
            'last_completion_date' => $lastCompletion,
            'next_due_date'        => $lastCompletion->clone()->addDays($task->periodicityInDays()),
        ]);
    }

    /**
     * Buat dan ajukan servis untuk tugas yang jatuh tempo, atau null bila tidak berlaku: tugas atau jadwalnya sudah
     * dihapus, belum jatuh tempo, masih punya servis terbuka (draft buatan pengguna termasuk), atau asetnya sudah dibuang
     * atau dijual. Satu transaksi berkunci aset: dua jalan bersamaan tidak membuat dobel, dan pengajuan yang gagal tidak
     * menyisakan draft.
     */
    public function generateDueTask(AssetMaintenanceTask $task, string $today): ?AssetService {
        $assetId = $task->assetMaintenance?->asset_id;

        return DB::transaction(function () use ($task, $assetId, $today) {
            $asset = $assetId ? Asset::withoutGlobalScope('branch')->lockForUpdate()->find($assetId) : null;
            if (! $asset || array_intersect([FormStatus::SCRAPPED->value, FormStatus::SOLD->value, FormStatus::CANCELED->value], array_column($asset->status ?? [], 'value'))) {
                return null;
            }

            $due = AssetMaintenanceTask::whereHas('assetMaintenance')
                ->whereDate('next_due_date', '<=', $today)
                ->lockForUpdate()
                ->find($task->getKey());
            if (! $due) {
                return null;
            }

            $hasOpen = AssetService::withoutGlobalScope('branch')
                ->open()
                ->where('asset_maintenance_task_id', $due->id)
                ->lockForUpdate()
                ->exists();

            if ($hasOpen) {
                return null;
            }

            // Di console tidak ada pengguna login: penanggung jawab tugas, bila kosong pembuat servis terakhirnya.
            $creatorId = $due->assign_to_id ?? AssetService::withoutGlobalScope('branch')
                ->where('asset_maintenance_task_id', $due->id)
                ->whereNotNull('created_by_id')
                ->latest()
                ->latest('id')
                ->value('created_by_id');

            return $this->generateForTask($due, $creatorId);
        });
    }

    /**
     * Requirement 3.4, 6.3: buat AssetService type=maintenance_task baru
     * tertaut ke $task, lalu langsung submit() (auto-approve, bypass
     * checkApproval()) — AssetService type=maintenance_task tidak pernah
     * terlihat user dalam status draft.
     */
    public function generateForTask(AssetMaintenanceTask $task, ?string $creatorId = null, ?string $branchId = null): AssetService {
        $newService = AssetService::create([
            'code'                      => FormatingSeries::generate(AssetService::class, [], true),
            'type'                      => AssetServiceType::MAINTENANCE_TASK,
            'asset_maintenance_task_id' => $task->id,
            'created_by_id'             => $creatorId,
            'branch_id'                 => $branchId,
        ]);

        $this->submit($newService);

        return $newService->fresh();
    }

    /**
     * Mengajukan perbaikan mengubah status aset, jadi cabang aset (`assets.branch_id`) harus sama dengan cabang dokumen
     * (Requirement 6b). Pengguna cabang utama dikecualikan.
     */
    private function assertAssetInDocumentBranch(AssetService $service, ?Asset $asset): void {
        $user = Auth::user();
        if (! $user || BranchAccess::isMainBranchUser($user)) {
            return;
        }

        if ($asset?->branch_id === null || $asset->branch_id !== $service->branch_id) {
            throw ValidationException::withMessages(['asset.id' => __('asset/service.asset_not_in_branch')]);
        }
    }

    /**
     * Menyimpan servis perawatan aset cabang lain ditolak, sama dengan aturan repair (keputusan pemilik produk 29 Desember
     * 2026): dokumennya mengikuti cabang aset sehingga tidak bisa dibuka lagi. Pengguna cabang utama dikecualikan.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertMaintenanceAssetInBranch(array $data): void {
        $user = Auth::user();
        $type = $data['type'] instanceof AssetServiceType ? $data['type'] : AssetServiceType::tryFrom((string) ($data['type'] ?? ''));
        if ($type !== AssetServiceType::MAINTENANCE_TASK || ! $user || BranchAccess::isMainBranchUser($user)) {
            return;
        }

        $assetBranchId = AssetService::assetBranchIdOfTask($data['asset_maintenance_task_id'] ?? null);
        if ($assetBranchId !== null && $assetBranchId !== ($data['branch_id'] ?? null)) {
            throw ValidationException::withMessages(['asset_maintenance_task_id' => __('asset/service.asset_not_in_branch')]);
        }
    }

    private function validateAssetNotTerminal(?Asset $asset): void {
        if (! $asset) {
            return;
        }

        $statusValues = array_map(fn (FormStatus $s) => $s->value, $asset->status ?? []);
        $terminal     = array_map(fn (FormStatus $s) => $s->value, self::TERMINAL_ASSET_STATUSES);

        if (array_intersect($statusValues, $terminal) !== []) {
            throw ValidationException::withMessages(['status' => __('asset/service.asset_status_terminal')]);
        }
    }
}
