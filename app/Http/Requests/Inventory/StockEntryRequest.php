<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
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
            'type' => ['required', 'string', 'in:item_transfer,item_issue,item_consumption,item_receipt'],
            // 'in_transit' => ['nullable', 'required_if:type,item_transfer', 'boolean'],
            'in_transit' => ['nullable', 'boolean'],
            // 'received_date' => ['nullable', 'required_if:type,item_transfer', 'date'],
            'received_date'               => ['nullable', 'date', ...InputBounds::DATE],
            'notes'                       => ['nullable', 'string'],
            'items'                       => ['required', 'array', 'min:1', InputBounds::total('basic_rate')],
            'items.*.id'                  => ['required'],
            'items.*.item.id'             => ['required', new ExistsExcludingTrashed('item_variants')],
            'items.*.item.*'              => ['nullable'],
            'items.*.quantity'            => ['required', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'items.*.unit.id'             => ['required', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'              => ['nullable'],
            'items.*.source_warehouse.id' => ['nullable', 'required_if:type,item_transfer,item_issue,item_consumption', new ExistsExcludingTrashed('warehouses')],
            'items.*.source_warehouse.*'  => ['nullable'],
            'items.*.target_warehouse.id' => ['nullable', 'required_if:type,item_transfer,item_receipt', new ExistsExcludingTrashed('warehouses'), Rule::when($this->input('type') === 'item_transfer', 'different:items.*.source_warehouse.id')],
            'items.*.target_warehouse.*'  => ['nullable'],
            'items.*.basic_rate'          => ['nullable', 'required_if:type,item_receipt', 'numeric', 'min:0', InputBounds::MONEY],
            'items.*.conversion_factor'   => ['nullable', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'additional_costs'            => ['nullable', 'array'],
            'additional_costs.*.id'       => ['required'],
            'additional_costs.*.purpose'  => ['required', 'string'],
            'additional_costs.*.amount'   => ['required', 'numeric', 'min:0', InputBounds::MONEY],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array {
        return ['items.*.target_warehouse.id.different' => __('inventory/stockEntry.same_warehouse')];
    }
}
