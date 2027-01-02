<?php

namespace App\Http\Requests\Purchase;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\NormalizesRowTaxes;
use App\Http\Requests\Finances\Rules\AdditionalDiscountRules;
use App\Http\Requests\Finances\Rules\ExchangeRateInputRules;
use App\Http\Requests\Finances\Rules\PaymentSchedulesRules;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Purchase\Rules\SourceLineRules;
use App\Http\Requests\Rules\RowUnitRules;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\UsableWarehouse;
use App\Services\Finances\Tax\ItemTaxSelection;
use DateTimeInterface;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PurchaseOrderRequest extends BaseFormRequest {
    use NormalizesRowTaxes;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * `tax` tunggal dinormalisasi menjadi `taxes: [tax]` (kontrak pajak majemuk per item, Q-MT-8).
     */
    protected function prepareForValidation(): void {
        parent::prepareForValidation();
        $this->normalizeRowTaxes();
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            SourceLineRules::validate($validator, (array) $this->input('items', []), SourceLineRules::ORDER_SOURCES, $this->user());
            PaymentSchedulesRules::validateDueDates($validator, $this->input('date'), $this->input('payment_schedules'));
            $this->validateRowTaxCombinations($validator, (array) $this->input('items', []));
            InputBounds::assertWholeFixedAssets($validator, (array) $this->input('items', []));
            RowUnitRules::validate($validator, RowUnitRules::rows($this->input('items')));
        });
    }

    /** Pesan bawaan memuat tanggal mentah ISO (GAPB-3). */
    public function messages(): array {
        $message = __('purchase/bounds.required_date_before_order');

        return [
            'required_date.after_or_equal'         => $message,
            'items.*.required_date.after_or_equal' => $message,
        ];
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return self::fieldRules($this);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function fieldRules(Request $request): array {
        $date              = $request->input('date');
        $requiredDateRules = ['required', 'date', ...InputBounds::DATE];
        if (is_scalar($date) || $date instanceof DateTimeInterface) {
            $requiredDateRules[] = Rule::date()->afterOrEqual($date instanceof DateTimeInterface ? $date : (string) $date);
        }

        return [
            'date'                        => ['required', 'date', ...InputBounds::DATE],
            'required_date'               => $requiredDateRules,
            'external_note'               => ['nullable', 'string'],
            'supplier.id'                 => ['required', new ExistsExcludingTrashed('suppliers')],
            'supplier.*'                  => ['nullable'],
            'exchange_rate'               => ExchangeRateInputRules::make(),
            'currency.code'               => ['nullable', 'exists:currencies,code'],
            'currency.*'                  => ['nullable'],
            'items'                       => ['required', 'array', 'min:1', InputBounds::total('rate', $request->input('exchange_rate'))],
            'items.*.id'                  => ['required', 'string'],
            'items.*.item.id'             => ['required', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($request->route('purchaseOrder')?->items()->pluck('item_id')->all() ?? [])],
            'items.*.item.*'              => ['nullable'],
            'items.*.description'         => ['nullable', 'string'],
            'items.*.referenceable_type'  => ['nullable', 'string'],
            'items.*.referenceable_id'    => ['nullable', 'string'],
            'items.*.required_date'       => $requiredDateRules,
            'items.*.quantity'            => ['required', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'items.*.unit.id'             => ['required', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'              => ['nullable'],
            'items.*.target_warehouse.id' => ['required', new UsableWarehouse],
            'items.*.target_warehouse.*'  => ['nullable'],
            'items.*.tax.id'              => ['nullable', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.tax.*'               => ['nullable'],
            'items.*.taxes'               => ['required', 'array', 'min:1', 'max:' . ItemTaxSelection::MAX_TAXES],
            'items.*.taxes.*.id'          => ['required', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.taxes.*.*'           => ['nullable'],
            'items.*.rate'                => ['required', 'numeric', 'min:0', InputBounds::MONEY],
            ...AdditionalDiscountRules::make($request),
            ...PaymentSchedulesRules::make($request),
        ];
    }
}
