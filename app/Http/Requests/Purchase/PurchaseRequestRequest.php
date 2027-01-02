<?php

namespace App\Http\Requests\Purchase;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Purchase\Rules\SourceLineRules;
use App\Http\Requests\Rules\RowUnitRules;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class PurchaseRequestRequest extends BaseFormRequest {
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            InputBounds::assertWholeFixedAssets($validator, (array) $this->input('items', []));
            RowUnitRules::validate($validator, RowUnitRules::rows($this->input('items')));
            SourceLineRules::validate($validator, (array) $this->input('items', []), SourceLineRules::REQUEST_SOURCES, $this->user());
        });
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        // Tanpa `date` yang sah, `afterOrEqual(null)` melempar TypeError (500); aturan `date` sendiri sudah menolaknya.
        $date      = $this->input('date');
        $afterDate = is_string($date) && $date !== '' ? [Rule::date()->afterOrEqual($date)] : [];

        return [
            'date'                       => ['required', 'date', ...InputBounds::DATE],
            'required_date'              => ['required', 'date', ...InputBounds::DATE, ...$afterDate],
            'external_note'              => ['nullable', 'string'],
            'items'                      => ['required', 'array', 'min:1'],
            'items.*.id'                 => ['required', 'string'],
            'items.*.item.id'            => ['required', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('purchaseRequest')?->items()->pluck('item_variant_id')->all() ?? [])],
            'items.*.item.*'             => ['nullable'],
            'items.*.description'        => ['nullable', 'string'],
            'items.*.referenceable_type' => ['nullable', 'string'],
            'items.*.referenceable_id'   => ['nullable', 'string'],
            'items.*.required_date'      => ['required', 'date', ...InputBounds::DATE, ...$afterDate],
            'items.*.quantity'           => ['required', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'items.*.unit.id'            => ['required', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'             => ['nullable'],

        ];
    }
}
