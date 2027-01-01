<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Rules\RowUnitRules;
use App\Models\Inventory\ItemVariant;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\UsableWarehouse;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class StockEntryRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'date' => ['required', 'date', ...InputBounds::DATE],
            // Tautan sumber (Work Order); hanya dipakai saat membuat dokumen.
            'referenceable_type' => ['nullable', 'required_with:referenceable_id', 'string'],
            // Pemakaian bahan hanya lahir dari Work Order; dokumen yang sudah tertaut tidak mengirim ulang.
            'referenceable_id' => ['nullable', 'required_with:referenceable_type', Rule::requiredIf(
                fn (): bool => $this->input('type') === 'item_consumption' && $this->route('stockEntry')?->referenceable_id === null,
            ), 'string'],
            'type' => ['required', 'string', 'in:item_transfer,item_issue,item_consumption,item_receipt'],
            // 'received_date' => ['nullable', 'required_if:type,item_transfer', 'date'],
            'received_date'               => ['nullable', 'date', ...InputBounds::DATE],
            'notes'                       => ['nullable', 'string', 'max:16000'],
            'items'                       => ['required', 'array', 'min:1', InputBounds::total('basic_rate')],
            'items.*.id'                  => ['required'],
            'items.*.item.id'             => ['required', new ExistsExcludingTrashed('item_variants'), ...($this->filled('referenceable_id') ? [] : [new ActiveItemVariant($this->route('stockEntry')?->items()->pluck('item_id')->all() ?? [])])],
            'items.*.item.*'              => ['nullable'],
            'items.*.quantity'            => ['required', 'numeric', 'min:0.000001', InputBounds::QUANTITY],
            'items.*.unit.id'             => ['required', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'              => ['nullable'],
            'items.*.source_warehouse.id' => ['nullable', 'required_if:type,item_transfer,item_issue,item_consumption', new UsableWarehouse],
            'items.*.source_warehouse.*'  => ['nullable'],
            'items.*.description'         => ['nullable', 'string', 'max:16000'],
            'items.*.target_warehouse.id' => ['nullable', 'required_if:type,item_transfer,item_receipt', new UsableWarehouse, Rule::when($this->input('type') === 'item_transfer', 'different:items.*.source_warehouse.id')],
            'items.*.target_warehouse.*'  => ['nullable'],
            'items.*.basic_rate'          => ['nullable', 'required_if:type,item_receipt', 'numeric', 'min:0', InputBounds::MONEY],
            'items.*.conversion_factor'   => ['nullable', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'additional_costs'            => ['nullable', 'array'],
            'additional_costs.*.id'       => ['required'],
            'additional_costs.*.purpose'  => ['required', 'string', 'max:255'],
            'additional_costs.*.amount'   => ['required', 'numeric', 'min:0', InputBounds::MONEY],
        ];
    }

    /** Stock Entry hanya untuk barang stok, dengan satuan milik barang itu. */
    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            $rows = [];
            foreach ((array) $this->input('items', []) as $index => $item) {
                $rows[$index] = [data_get($item, 'item.id'), data_get($item, 'unit.id')];
            }

            RowUnitRules::validate($validator, $rows);

            $nonStock = ItemVariant::nonStockIds(array_filter(array_column($rows, 0), 'is_string'));
            foreach ($rows as $index => [$variantId]) {
                if (\in_array($variantId, $nonStock, true)) {
                    $validator->errors()->add("items.{$index}.item.id", __('inventory/stockEntry.not_stock_item'));
                }
            }
        });
    }

    /** @return array<string, string> */
    public function messages(): array {
        return ['items.*.target_warehouse.id.different' => __('inventory/stockEntry.same_warehouse')];
    }
}
