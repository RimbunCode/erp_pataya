<?php

namespace App\Http\Requests\Asset;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Rules\RowUnitRules;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\Str;

class AssetServiceRequest extends BaseFormRequest {
    protected function prepareForValidation(): void {
        // `consumedItems` null sama dengan tidak dikirim: daftar suku cadang lama dipertahankan.
        $this->dropNullFlags(['capitalize_repair_cost', 'consumedItems']);
    }

    public function rules(): array {
        $type = $this->input('type');

        return [
            'type' => ['required', 'string', 'in:maintenance_task,repair'],
            // Requirement (bug fix): tidak ada field UI branch di Form.jsx
            // (rule branch_id lama vestigial dari scaffolding awal, sudah
            // dihapus) -- JANGAN deklarasi rule branch_id sendiri di sini,
            // biar BaseFormRequest::validated() auto-inject branch aktif
            // session (sama seperti WorkOrder/SalesOrder/PurchaseOrder).
            // Deklarasi sendiri di sini bikin auto-inject di-skip (lihat
            // komentar BaseFormRequest).
            'description' => ['nullable', 'string', 'max:16000'],
            // 'nullable' wajib disertakan di samping required/prohibited kondisional --
            // Inertia useForm() selalu mengirim SELURUH key `data` (termasuk yang
            // bernilai null untuk cabang type yang sedang tidak aktif), tanpa
            // 'nullable' rule format (string/date/exists) tetap dievaluasi thd
            // null dan gagal "must be a string"/"must be a date" walau field
            // memang seharusnya kosong untuk type tsb.
            'asset.id'                  => [$type === 'repair' ? 'required' : 'prohibited', 'nullable', 'string', new ExistsExcludingTrashed('assets')],
            'asset.*'                   => ['nullable'],
            'asset_maintenance_task_id' => [$type === 'maintenance_task' ? 'required' : 'prohibited', 'nullable', 'string', new ExistsExcludingTrashed('asset_maintenance_tasks')],
            'failure_date'              => [$type === 'repair' ? 'required' : 'prohibited', 'nullable', 'date', ...InputBounds::DATE],
            'capitalize_repair_cost'    => ['nullable', 'boolean'],
            'increase_in_asset_life'    => ['nullable', 'integer', 'min:0', 'max:1200'],
            'consumedItems'             => ['nullable', 'array'],
            // Requirement 4.5, spec asset-service-billing: item.id sekarang
            // ItemVariant (bukan Item langsung) — selaras SalesOrderItem/
            // InternalOrderItem.item_id, supaya bisa auto-derive 1:1 tanpa ambigu.
            'consumedItems.*.id'       => ['nullable', 'string'],
            'consumedItems.*.item.id'  => ['required_with:consumedItems', 'string', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('assetService')?->consumedItems()->pluck('item_id')->all() ?? [])],
            'consumedItems.*.unit.id'  => ['required_with:consumedItems', 'string', new ExistsExcludingTrashed('item_units')],
            'consumedItems.*.quantity' => ['required_with:consumedItems', 'numeric', 'min:0.0001', InputBounds::QUANTITY],
        ];
    }

    /** Satuan suku cadang harus milik barangnya; `RowUnitRules` memakai kunci `items`, dipetakan ke `consumedItems`. */
    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            $units = ValidatorFacade::make([], []);
            RowUnitRules::validate($units, RowUnitRules::rows($this->input('consumedItems')));
            foreach ($units->errors()->messages() as $key => $messages) {
                $validator->errors()->add(Str::replaceStart('items.', 'consumedItems.', $key), $messages[0]);
            }
        });
    }
}
