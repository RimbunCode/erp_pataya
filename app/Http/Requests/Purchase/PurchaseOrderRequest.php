<?php

namespace App\Http\Requests\Purchase;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\NormalizesRowTaxes;
use App\Http\Requests\Finances\Rules\AdditionalDiscountRules;
use App\Http\Requests\Finances\Rules\ExchangeRateInputRules;
use App\Http\Requests\Finances\Rules\PaymentSchedulesRules;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Rules\RowUnitRules;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrderItem;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\UsableWarehouse;
use App\Services\Core\BranchAccess;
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

            $this->validateSourceLines($validator);
            PaymentSchedulesRules::validateDueDates($validator, $this->input('date'), $this->input('payment_schedules'));
            $this->validateRowTaxCombinations($validator, (array) $this->input('items', []));
            InputBounds::assertWholeFixedAssets($validator, (array) $this->input('items', []));
            RowUnitRules::validate($validator, RowUnitRules::rows($this->input('items')));
        });
    }

    /** Jenis dokumen yang boleh menjadi sumber baris PO (prefill PR, Work Order, servis aset, dan Item Request). */
    private const SOURCE_LINES = [
        PurchaseRequestItem::class,
        WorkOrderItem::class,
        AssetServiceConsumedItem::class,
        SalesOrderItem::class,
        InternalOrderItem::class,
    ];

    /**
     * Baris sumber harus ada dan barangnya sama; Purchase Request sumber harus di cabang yang boleh dipakai pengguna.
     */
    private function validateSourceLines(Validator $validator): void {
        foreach ((array) $this->input('items', []) as $index => $row) {
            $type = $row['referenceable_type'] ?? null;
            $id   = $row['referenceable_id'] ?? null;
            if (blank($type) && blank($id)) {
                continue;
            }

            $source = \in_array($type, self::SOURCE_LINES, true) && \is_string($id) ? $type::query()->find($id) : null;
            if ($source === null) {
                $validator->errors()->add("items.{$index}.referenceable_id", __('purchase/purchaseOrder.source_line_invalid'));

                continue;
            }

            $item = $source->item()->withTrashed()->first();
            if ($item !== null && strcasecmp((string) $item->getKey(), (string) data_get($row, 'item.id')) !== 0) {
                $validator->errors()->add("items.{$index}.item.id", __('purchase/purchaseOrder.source_line_other_item'));
            }

            if ($source instanceof PurchaseRequestItem) {
                $branchId = PurchaseRequest::withoutGlobalScopes()->whereKey($source->purchase_request_id)->value('branch_id');
                if ($branchId !== null && ! BranchAccess::canSwitchTo($this->user(), (string) $branchId)) {
                    $validator->errors()->add("items.{$index}.referenceable_id", __('purchase/purchaseOrder.source_line_invalid'));
                }
            }
        }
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
