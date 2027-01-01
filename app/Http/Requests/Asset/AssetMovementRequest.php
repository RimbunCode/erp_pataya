<?php

namespace App\Http\Requests\Asset;

use App\Http\Requests\Inventory\InputBounds;
use App\Models\Asset\Asset;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Rules\UsableCompanyBranch;
use App\Services\Core\BranchAccess;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AssetMovementRequest extends FormRequest {
    public function rules(): array {
        return [
            'purpose'          => ['required', 'string', 'in:issue,receipt,transfer,transfer_and_issue'],
            'transaction_date' => ['required', 'date', ...InputBounds::DATE],
            'branch_id'        => ['nullable', 'string', new ExistsExcludingTrashed('branches'), new UsableCompanyBranch($this->route('assetMovement')?->branch_id)],
            'reference_type'   => ['nullable', 'string', 'max:255'],
            'reference_id'     => ['nullable', 'string', 'max:26'],
            'items'            => ['required', 'array', 'min:1'],
            // Aset harus terjangkau cabang pengguna (scope cabang `Asset`); tanpa ini draft bisa menampilkan aset cabang lain.
            'items.*.asset.id'           => ['required', 'string', 'distinct', fn (string $attribute, mixed $value, Closure $fail) => Asset::whereKey($value)->exists() || $fail(__('asset/service.asset_not_in_branch'))],
            'items.*.asset.*'            => ['nullable'],
            'items.*.source_location'    => ['nullable', 'array', 'required_array_keys:id'],
            'items.*.source_location.id' => ['nullable', 'string', new ExistsExcludingTrashed('asset_locations')],
            'items.*.source_location.*'  => ['nullable'],
            'items.*.target_location'    => ['nullable', 'array', 'required_array_keys:id'],
            'items.*.target_location.id' => ['nullable', 'string', 'different:items.*.source_location.id', new ExistsExcludingTrashed('asset_locations'), $this->targetInUsableBranch()],
            'items.*.target_location.*'  => ['nullable'],
            'items.*.from_custodian_id'  => ['nullable', 'string', 'exists:users,id'],
            'items.*.to_custodian'       => ['nullable', 'array', 'required_array_keys:id'],
            'items.*.to_custodian.id'    => ['nullable', 'string', new ExistsExcludingTrashed('users'), new NotInactiveUser($this->route('assetMovement')?->items()->pluck('to_custodian_id')->all() ?? [])],
            'items.*.to_custodian.*'     => ['nullable'],
        ];
    }

    /**
     * Lokasi tujuan harus di cabang yang boleh dipakai pengguna; pengguna cabang utama bebas (keputusan pemilik produk
     * 29 Desember 2026).
     */
    private function targetInUsableBranch(): Closure {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $user = Auth::user();
            if ($user === null || BranchAccess::isMainBranchUser($user)) {
                return;
            }
            $branchId = DB::table('asset_locations')->where('id', $value)->value('branch_id');
            if ($branchId !== null && ! BranchAccess::canSwitchTo($user, $branchId)) {
                $fail(__('asset/movement.target_not_in_branch'));
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array {
        $attributes = ['purpose' => __('asset/movement.columns.purpose')];
        foreach (['asset' => 'asset_id', 'source_location' => 'source_location_id', 'target_location' => 'target_location_id', 'to_custodian' => 'to_custodian_id'] as $relation => $column) {
            $attributes["items.*.{$relation}.id"] = __("asset/movement.columns.{$column}");
        }

        return $attributes;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array {
        return [
            'items.*.asset.id.distinct'            => __('asset/movement.duplicate_asset'),
            'items.*.target_location.id.different' => __('asset/movement.same_location'),
        ];
    }
}
