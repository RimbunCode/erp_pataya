<?php

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseFormRequest;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

class ItemVariantRequest extends BaseFormRequest {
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
            'is_disabled'              => ['nullable', 'boolean'],
            'allow_alternative_item'   => ['nullable', 'boolean'],
            'description'            => ['nullable', 'string', 'max:16000'],
            'barcodes'                 => ['nullable', 'array'],
            'barcodes.*.barcode'     => ['required', 'string', 'min:3', 'max:255', 'distinct:ignore_case', Rule::unique('item_barcodes', 'barcode')->whereNull('deleted_at')->where(
                fn ($query) => $query->where('item_variant_id', '!=', $this->route('itemVariant')?->id),
            )],
            'barcodes.*.basic_unit.id' => ['required', 'string', new ExistsExcludingTrashed('units')],
        ];
    }
}
