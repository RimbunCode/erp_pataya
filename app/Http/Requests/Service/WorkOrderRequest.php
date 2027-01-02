<?php

namespace App\Http\Requests\Service;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Rules\CustomerBranchRules;
use App\Http\Requests\Rules\RowUnitRules;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class WorkOrderRequest extends BaseFormRequest {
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
        // `start` dan `complate` adalah aksi tanpa isian form.
        if (\in_array($this->route('level'), ['start', 'complate'], true)) {
            return [];
        }

        $forInternal = $this->boolean('for_internal');

        return [
            'date'               => ['required', 'date', ...InputBounds::DATE],
            'for_internal'       => ['nullable', 'boolean'],
            'customer.id'        => [Rule::requiredIf(! $forInternal), new ExistsExcludingTrashed('customers')],
            'customer.*'         => ['nullable'],
            'customer_branch.id' => ['required', new ExistsExcludingTrashed('branches'), ...($forInternal
                ? CustomerBranchRules::company($this->input('customer_branch.id'), ['work_orders' => [$this->route('workOrder')?->id]])
                : CustomerBranchRules::make($this->input('customer.id'), $this->input('customer_branch.id'), ['work_orders' => [$this->route('workOrder')?->id]]))],
            'customer_branch.*'   => ['nullable'],
            'item_service.id'     => ['required', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant([$this->route('workOrder')?->item_service_id])],
            'item_service.*'      => ['nullable'],
            'items'               => ['required', 'array', 'min:1'],
            'items.*.id'          => ['required', 'string'],
            'items.*.item.id'     => ['required', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('workOrder')?->items()->pluck('item_variant_id')->all() ?? []), 'distinct'],
            'items.*.item.code'   => ['nullable', 'string', 'max:255'],
            'items.*.item.*'      => ['nullable'],
            'items.*.description' => ['nullable', 'string', 'max:16000'],
            'items.*.quantity'    => ['required', 'numeric', 'min:0.000001', InputBounds::QUANTITY],
            'items.*.unit.id'     => ['required', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'      => ['nullable'],
            'external_note'       => ['nullable', 'string', 'max:16000'],
        ];
    }

    public function withValidator(Validator $validator): void {
        $validator->after(fn (Validator $validator) => RowUnitRules::validate($validator, RowUnitRules::rows($this->input('items'))));
    }
}
