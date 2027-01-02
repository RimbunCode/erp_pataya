<?php

namespace App\Services\Asset;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Asset\AssetValueAdjustmentApproved;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Model;
use App\Services\Asset\Depreciation\DepreciationScheduleGenerator;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssetValueAdjustmentService implements SubmitableService {
    public function create(array $data): Model {
        DB::beginTransaction();

        try {
            $data       = $this->flattenRelationFields($data);
            $asset      = Asset::findOrFail($data['asset_id']);
            $adjustment = AssetValueAdjustment::create([
                'code'                => FormatingSeries::generate(AssetValueAdjustment::class, $data, true),
                'current_asset_value' => $asset->bookValue(),
                ...Arr::only($data, ['asset_id', 'date', 'new_asset_value', 'branch_id']),
                // Akun selisih tidak diterima dari input; engine yang menentukan (Q-P2-23, 2026-11-22).
                'difference_account_id' => null,
            ]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $adjustment;
    }

    public function update(Model $model, array $data): Model {
        DB::beginTransaction();

        try {
            $model->lockDraft('core/errors.update_not_draft');
            $data = $this->flattenRelationFields($data);
            // Ganti aset pada draft: snapshot nilai saat ini mengikuti aset baru.
            if (isset($data['asset_id']) && $data['asset_id'] !== $model->asset_id) {
                $model->current_asset_value = Asset::findOrFail($data['asset_id'])->bookValue();
            }
            $model->update([
                ...Arr::only($data, ['asset_id', 'date', 'new_asset_value', 'branch_id']),
                // Update draft mengosongkan akun lama; engine mengisinya (Q-P2-23, 2026-11-22).
                'difference_account_id' => null,
            ]);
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
     * Frontend mengirim relasi (asset) sebagai objek
     * LinkModel utuh ({id, ...}), bukan string id flat. Ekstrak `.id` ke key
     * `_id` yang dikonsumsi Arr::only() di atas, sama seperti pola
     * PurchaseOrderService::fillItemRelations() / AssetService::flattenRelationFields().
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

    public function submit(Model $model): mixed {
        return DB::transaction(function () use ($model) {
            $model->lockDraft();
            Asset::assertNoneCanceled([$model->asset_id]);
            Asset::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($model->asset_id)->assertStatusNotIn([
                FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::SCRAPPED, FormStatus::SOLD,
            ]);
            // Draft bisa berumur lama atau diajukan ulang sesudah ditolak: selisih dihitung dari nilai buku saat ini.
            $model->update(['current_asset_value' => Asset::withoutGlobalScope('branch')->findOrFail($model->asset_id)->bookValue()]);
            $this->assertAccounts($model);
            $model->update(['code' => FormatingSeries::generate(AssetValueAdjustment::class, $model)]);

            // Harus terakhir: `checkApproval` melakukan commit sendiri.
            return $model->checkApproval(['asset_state' => SubmittedAssetState::capture([$model->asset_id], true)]);
        });
    }

    /**
     * Jurnalnya di-void oleh `Submitable`; nilai aset yang dulu ditambahkan `PostValueAdjustmentEntry` dikurangi lagi di
     * sini supaya register aset tetap sama dengan buku besar. Hanya bila benar-benar pernah diterapkan (status posting
     * `posted`), dan dokumen dikunci supaya dua pembatalan bersamaan tidak menguranginya dua kali.
     */
    public function cancel(Model $model): mixed {
        return DB::transaction(function () use ($model) {
            $current = AssetValueAdjustment::query()->lockForUpdate()->findOrFail($model->getKey());
            if (\in_array(FormStatus::CANCELED, $current->status ?? [], true)) {
                return $model->refresh();
            }

            if ($current->glPostingStatus()->where('status', FormStatus::POSTED->value)->exists()) {
                $asset = Asset::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($current->asset_id);
                $this->assertMayRevert($asset, (float) $current->difference_amount);
                $asset->update(['gross_purchase_amount' => (float) $asset->gross_purchase_amount - (float) $current->difference_amount]);
                app(DepreciationScheduleGenerator::class)->recalculate($asset);
            }
            $model->update(['status' => [FormStatus::CANCELED]]);

            return $model;
        });
    }

    /**
     * Nilai yang sudah diterapkan hanya ditarik lagi selagi asetnya masih utuh, dan nilai bukunya sesudah ditarik tidak
     * di bawah nilai sisa.
     *
     * @throws ValidationException
     */
    private function assertMayRevert(Asset $asset, float $difference): void {
        $disposed = [FormStatus::SCRAPPED->value, FormStatus::SOLD->value, FormStatus::PARTIALLY_SOLD->value];
        if ($asset->isCanceled() || array_intersect(array_column((array) $asset->status, 'value'), $disposed) !== []
            || (float) $asset->sold_quantity > 0 || $asset->postedDisposalQuantity() > 0) {
            throw ValidationException::withMessages(['status' => __('asset/valueAdjustment.cancel_blocked_disposed', ['code' => $asset->code])]);
        }
        if ($difference > 0 && round($asset->bookValue() - $difference - (float) $asset->expected_value_after_useful_life, 2) < 0) {
            throw ValidationException::withMessages(['status' => __('asset/valueAdjustment.cancel_blocked_below_salvage', ['code' => $asset->code])]);
        }
    }

    public function amend(Model $model): mixed {
        return $model->amend();
    }

    /**
     * Seluruh perubahan status, `GlPostingStatus`, dan posting inline berjalan dalam satu transaksi dokumen (pola
     * `SalesInvoiceService`/`PaymentEntryService`): kegagalan posting inline (mis. peran akun belum dipetakan di
     * Posting Profile) menggulung status dokumen dan exception-nya, yang pesannya menyebut peran dan halaman
     * konfigurasi, sampai ke pengguna (Requirement 9.3 dan 13.7), bukan ditelan `PostingExecutionRouter`.
     */
    public function onApproved(Model $model): mixed {
        // Tanggal pembukuan = tanggal dokumen penyesuaian (Task 11.2, 12 Desember 2026); periode tertutup atau tak
        // terdefinisi menolak approve sebelum efek apa pun (hanya bila penegakan periode aktif).
        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate($model->date ?? now());
        if ((float) $model->difference_amount !== 0.0) {
            $periods->assertDocumentDateCanBePosted($bookingDate, Auth::user());
        }
        $this->assertAccounts($model);

        try {
            DB::transaction(function () use ($model, $bookingDate) {
                // Selisih dihitung dari nilai buku saat diajukan; nilai atau status yang berubah membuatnya basi.
                SubmittedAssetState::assertUnchanged($model, [$model->asset_id], true);
                $statusValues   = array_map(fn (FormStatus $s) => $s->value, $model->status ?? []);
                $statusValues   = array_values(array_diff($statusValues, [FormStatus::DRAFT->value, FormStatus::NEED_APPROVAL->value]));
                $statusValues[] = FormStatus::SUBMITTED->value;

                $model->update(['status' => array_map(fn (string $v) => FormStatus::from($v), $statusValues)]);

                if ((float) $model->difference_amount !== 0.0) {
                    GlPostingStatus::create([
                        'referenceable_type' => AssetValueAdjustment::class,
                        'referenceable_id'   => $model->id,
                        'status'             => 'pending',
                    ]);
                    event(new AssetValueAdjustmentApproved($model, $bookingDate, Auth::id() === null ? null : (string) Auth::id()));
                }
            });
        } catch (UnresolvedAccountRoleException $e) {
            throw $e->toValidationException();
        }

        return null;
    }

    private function assertAccounts(Model $model): void {
        if ((float) $model->difference_amount !== 0.0) {
            $model->asset->assertCategoryAccounts('fixed_asset_account_id');
        }
    }

    public function onRejected(Model $model): mixed {
        $model->update(['status' => [FormStatus::REJECTED]]);

        return $model;
    }
}
