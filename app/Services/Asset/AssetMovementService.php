<?php

namespace App\Services\Asset;

use App\Contracts\SubmitableService;
use App\Enums\AssetMovementPurpose;
use App\Enums\FormStatus;
use App\Events\Asset\AssetMovementApproved;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\FormatingSeries;
use App\Models\Core\ModelConnection;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssetMovementService implements SubmitableService {
    public function create(array $data): Model {
        DB::beginTransaction();

        try {
            $movement = AssetMovement::create([
                'code' => FormatingSeries::generate(AssetMovement::class, $data, true),
                ...Arr::only($data, ['purpose', 'transaction_date', 'branch_id', 'reference_type', 'reference_id']),
            ]);

            foreach ($data['items'] ?? [] as $item) {
                $movement->items()->create(Arr::only($this->flattenItemRelations($item), [
                    'asset_id', 'source_location_id', 'target_location_id',
                    'from_custodian_id', 'to_custodian_id',
                ]));
            }
            $movement->assertSingleSourceBranch();
            $movement->syncBranchFromAssets();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $movement;
    }

    public function update(Model $model, array $data): Model {
        DB::beginTransaction();

        try {
            $model->lockDraft('core/errors.update_not_draft');
            $model->update(Arr::only($data, ['purpose', 'transaction_date', 'branch_id', 'reference_type', 'reference_id']));

            if (array_key_exists('items', $data)) {
                $model->items()->delete();
                foreach ($data['items'] as $item) {
                    $model->items()->create(Arr::only($this->flattenItemRelations($item), [
                        'asset_id', 'source_location_id', 'target_location_id',
                        'from_custodian_id', 'to_custodian_id',
                    ]));
                }
            }
            $model->assertSingleSourceBranch();
            $model->syncBranchFromAssets();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $model;
    }

    public function delete(Model $model): void {
        $model->delete();
    }

    /**
     * Frontend mengirim relasi item (asset, source_location, target_location,
     * to_custodian) sebagai objek LinkModel utuh ({id, ...}), bukan string id
     * flat. Ekstrak `.id` ke key `_id` yang dikonsumsi Arr::only() di atas,
     * sama seperti pola PurchaseOrderService::fillItemRelations().
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function flattenItemRelations(array $item): array {
        if (isset($item['asset']['id'])) {
            $item['asset_id'] = $item['asset']['id'];
        }
        if (isset($item['source_location']['id'])) {
            $item['source_location_id'] = $item['source_location']['id'];
        }
        if (isset($item['target_location']['id'])) {
            $item['target_location_id'] = $item['target_location']['id'];
        }
        if (isset($item['to_custodian']['id'])) {
            $item['to_custodian_id'] = $item['to_custodian']['id'];
        }

        return $item;
    }

    public function submit(Model $model): mixed {
        return DB::transaction(function () use ($model) {
            $model->lockDraft();
            Asset::assertNoneCanceled($model->items->pluck('asset_id'));
            // Sebelum `validateItems`: di sana aset cabang lain tidak terlihat dan pesannya menjadi "harus aktif".
            $model->assertSingleSourceBranch();
            $this->validateItems($model);
            $model->update(['code' => FormatingSeries::generate(AssetMovement::class, $model)]);

            // Harus terakhir: `checkApproval` melakukan commit sendiri.
            return $model->checkApproval(['asset_state' => SubmittedAssetState::capture($model->items->pluck('asset_id'))]);
        });
    }

    /**
     * Mengembalikan lokasi, pemegang, dan status `issued` tiap aset seperti sebelum perpindahan (keputusan pemilik produk
     * 26 Desember 2026, no. 10). Ditolak bila aset sudah berubah lagi sesudahnya: keadaan lama akan menimpa yang lebih baru.
     *
     * @throws ValidationException
     */
    public function cancel(Model $model): mixed {
        return DB::transaction(function () use ($model) {
            ApprovalInstance::lockForDocument($model);
            $current = AssetMovement::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($model->getKey());
            if (\in_array(FormStatus::CANCELED, $current->status ?? [], true)) {
                return $model->refresh();
            }
            if (! $current->canCancel()) {
                throw ValidationException::withMessages(['status' => __('asset/movement.cancel_from_delivery_note')]);
            }

            foreach ($current->items()->whereNotNull('applied_state')->orderBy('asset_id')->get() as $item) {
                $asset = Asset::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($item->asset_id);
                // Aset yang sudah dibuang, dijual, disewakan, atau tidak lagi aktif/diserahkan tidak boleh dipindahkan balik.
                $statuses = $asset->status ?? [];
                if (array_intersect(array_column($statuses, 'value'), [FormStatus::SCRAPPED->value, FormStatus::SOLD->value, FormStatus::IN_RENT->value]) !== []
                    || ! (\in_array(FormStatus::ACTIVE, $statuses, true) || \in_array(FormStatus::ISSUED, $statuses, true))) {
                    throw ValidationException::withMessages(['status' => __('asset/movement.cancel_blocked_by_asset_status', ['code' => $asset->code])]);
                }
                // Keadaan sama belum berarti belum berubah (A-B-A): perpindahan lain yang diterapkan sesudahnya juga menolak.
                $movedSince = AssetMovementItem::where('asset_id', $item->asset_id)->whereKeyNot($item->id)->whereNotNull('applied_state')->get()
                    ->contains(fn (AssetMovementItem $other) => ($other->applied_state['sequence'] ?? 0) > ($item->applied_state['sequence'] ?? 0));
                if ($movedSince || $asset->movementState() != $item->applied_state['after']) {
                    throw ValidationException::withMessages(['status' => __('asset/movement.cancel_blocked_by_later_change', ['code' => $asset->code])]);
                }

                $before                   = $item->applied_state['before'];
                $asset->asset_location_id = $before['location_id'];
                $asset->custodian_id      = $before['custodian_id'];
                $asset->status            = [
                    ...array_filter($asset->status ?? [], static fn (FormStatus $status): bool => $status !== FormStatus::ISSUED),
                    ...($before['issued'] ? [FormStatus::ISSUED] : []),
                ];
                $asset->save();
                $item->forceFill(['applied_state' => null])->save();
            }

            $model->update(['status' => [FormStatus::CANCELED]]);

            return $model;
        });
    }

    public function amend(Model $model): mixed {
        return $model->amend();
    }

    public function onApproved(Model $model): mixed {
        // Status dokumen dan perubahan aset disimpan bersama; kunci aset di listener bertahan sampai selesai.
        return DB::transaction(function () use ($model) {
            SubmittedAssetState::assertUnchanged($model, $model->items->pluck('asset_id'));
            $this->approve($model);

            return null;
        });
    }

    private function approve(Model $model): void {
        $statusValues   = array_map(fn (FormStatus $s) => $s->value, $model->status ?? []);
        $statusValues   = array_values(array_diff($statusValues, [FormStatus::DRAFT->value, FormStatus::NEED_APPROVAL->value]));
        $statusValues[] = FormStatus::SUBMITTED->value;

        $model->update(['status' => array_map(fn (string $v) => FormStatus::from($v), $statusValues)]);

        event(new AssetMovementApproved($model));
    }

    public function onRejected(Model $model): mixed {
        $model->update(['status' => [FormStatus::REJECTED]]);

        return $model;
    }

    /**
     * Requirement 2, spec asset-service-billing: AssetMovement rental/sale dibuat
     * OTOMATIS (status APPROVED langsung, bypass approval chain) saat DeliveryNote
     * yang mengandung baris rental/sale di-approve — DeliveryNote adalah gate-nya,
     * bukan AssetMovement ini. Dipanggil dari listener Spec 6 (SetAssetInRent dst).
     */
    public function createFromRentalSale(DeliveryNoteItem $line, AssetMovementPurpose $purpose): AssetMovement {
        $deliveryNote = $line->deliveryNote;

        $movement = AssetMovement::create([
            'code'             => FormatingSeries::generate(AssetMovement::class, [], true),
            'purpose'          => $purpose,
            'transaction_date' => now(),
            'status'           => [FormStatus::APPROVED],
            'reference_type'   => DeliveryNote::class,
            'reference_id'     => $deliveryNote->id,
        ]);

        $movement->items()->create([
            'asset_id'           => $line->asset_id,
            'quantity'           => $line->quantity,
            'customer_id'        => $deliveryNote->customer_id,
            'customer_branch_id' => $deliveryNote->customer_branch_id,
        ]);
        $movement->syncBranchFromAssets();

        // Requirement FR2 (spec document-connection-coverage): jalur ini tidak lewat
        // submit() dan tidak memancarkan DocumentSubmitted, jadi induk DeliveryNote
        // dicatat langsung di sini.
        ModelConnection::createConnection([
            'model'     => $deliveryNote,
            'reference' => $movement,
        ]);

        return $movement;
    }

    /**
     * Requirement 2: validasi field lokasi wajib per purpose, konsistensi
     * source_location dengan lokasi Asset saat ini, dan status Asset ACTIVE.
     */
    private function validateItems(AssetMovement $model): void {
        $purpose = $model->purpose;

        if ($model->items->pluck('asset_id')->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['items' => __('asset/movement.duplicate_asset')]);
        }

        foreach ($model->items as $item) {
            // Sengaja bukan `$item->asset`: aset yang dipindahkan harus masih terjangkau cabang pengguna.
            $asset = Asset::find($item->asset_id);

            if (! $asset || ! in_array(FormStatus::ACTIVE, $asset->status ?? [], true)) {
                throw ValidationException::withMessages(['items' => __('asset/movement.asset_must_be_active', ['code' => $asset?->code])]);
            }

            if (in_array($purpose, [AssetMovementPurpose::TRANSFER, AssetMovementPurpose::TRANSFER_AND_ISSUE], true)) {
                if (! $item->source_location_id || ! $item->target_location_id) {
                    throw ValidationException::withMessages(['items' => __('asset/movement.transfer_requires_both_locations')]);
                }
            }

            if ($item->source_location_id && $item->source_location_id === $item->target_location_id) {
                throw ValidationException::withMessages(['items' => __('asset/movement.same_source_and_target', ['code' => $asset->code])]);
            }

            if ($purpose === AssetMovementPurpose::ISSUE && ! $item->target_location_id) {
                throw ValidationException::withMessages(['items' => __('asset/movement.issue_requires_target_location')]);
            }

            if ($purpose === AssetMovementPurpose::RECEIPT && ! $item->source_location_id) {
                throw ValidationException::withMessages(['items' => __('asset/movement.receipt_requires_source_location')]);
            }

            if ($item->source_location_id && $item->source_location_id !== $asset->asset_location_id) {
                throw ValidationException::withMessages(['items' => __('asset/movement.source_location_mismatch', ['code' => $asset->code])]);
            }
        }
    }
}
