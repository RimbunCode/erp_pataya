<?php

namespace App\Http\Requests\Sales;

use App\Enums\DefaultsDocumentType;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\NormalizesRowTaxes;
use App\Http\Requests\Concerns\ValidatesRowTaxRequired;
use App\Http\Requests\Finances\Rules\AdditionalDiscountRules;
use App\Http\Requests\Finances\Rules\ExchangeRateInputRules;
use App\Http\Requests\Finances\Rules\PaymentSchedulesRules;
use App\Http\Requests\Inventory\InputBounds;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\CRM\Quotation;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrderItem;
use App\Rules\ExistsExcludingTrashed;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Tax\ItemTaxSelection;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class SalesOrderRequest extends BaseFormRequest {
    use NormalizesRowTaxes, ValidatesRowTaxRequired;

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
        // Spec sales-order-asset-in-items-column: satu `items[]`, tiap baris punya
        // `item.id` (ItemVariant) XOR `asset.id` (Asset); aturan khusus baris
        // asset (tanpa unit/gudang) dicek di withValidator.
        return [
<<<<<<< Updated upstream
            'date' => ['required', 'date', ...InputBounds::DATE],
            // Sumber header; hanya Quotation yang disimpan (`SalesOrderController`).
=======
            'date'           => ['required', 'date', ...InputBounds::DATE],
            // Sumber header; jenis yang disimpan ditentukan `SalesOrderController`.
>>>>>>> Stashed changes
            'referenceable_type' => ['nullable', 'string'],
            'referenceable_id'   => ['nullable', 'string'],
            'rent_date.from'     => [Rule::requiredIf($this->is_rent ?? false), 'date', ...InputBounds::DATE, 'nullable'],
            'rent_date.to'       => [
                Rule::requiredIf($this->is_rent ?? false),
                Rule::date()->afterOrEqual($this->start_date ?? now()),
                'date',
                ...InputBounds::DATE,
                'nullable',
            ],
            'is_rent'                     => ['nullable', 'boolean'],
            'customer.id'                 => [Rule::requiredIf(! ($this->is_rent ?? false)), new ExistsExcludingTrashed('customers')],
            'customer.*'                  => ['nullable'],
            'customer_branch.id'          => ['required', new ExistsExcludingTrashed('branches')],
            'customer_branch.*'           => ['nullable'],
            'reference_so.id'             => ['nullable', new ExistsExcludingTrashed('sales_orders')],
            'reference_so.*'              => ['nullable'],
            'items'                       => ['required', 'array', 'min:1', InputBounds::total('price', $this->input('exchange_rate'))],
            'items.*.id'                  => ['required', 'string'],
            'items.*.item.id'             => ['required_without:items.*.asset.id', 'nullable', new ExistsExcludingTrashed('item_variants')],
            'items.*.item.*'              => ['nullable'],
            'items.*.asset.id'            => ['required_without:items.*.item.id', 'nullable', new ExistsExcludingTrashed('assets')],
            'items.*.asset.*'             => ['nullable'],
            'items.*.description'         => ['nullable', 'string'],
            'items.*.quantity'            => ['required', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'items.*.unit.id'             => ['required_without:items.*.asset.id', 'nullable', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'              => ['nullable'],
            'items.*.tax.id'              => ['nullable', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.tax.*'               => ['nullable'],
            'items.*.taxes'               => ['nullable', 'array', 'max:' . ItemTaxSelection::MAX_TAXES],
            'items.*.taxes.*.id'          => ['required', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.taxes.*.*'           => ['nullable'],
            'items.*.price'               => ['nullable', 'numeric', 'min:0', InputBounds::MONEY],
            'items.*.source_warehouse.id' => ['nullable', new ExistsExcludingTrashed('warehouses')],
            'items.*.referenceable.type'  => ['nullable', 'string', Rule::in([AssetService::class, AssetServiceConsumedItem::class])],
            'items.*.referenceable.id'    => ['nullable', 'string', 'required_with:items.*.referenceable.type'],
            'currency.code'               => ['nullable', 'exists:currencies,code'],
            'exchange_rate'               => ExchangeRateInputRules::make(),
            'external_note'               => ['nullable', 'string'],
            ...AdditionalDiscountRules::make($this),
            ...PaymentSchedulesRules::make($this),
        ];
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

            $this->validateSourceQuotation($validator);
            $this->validateItemOrAsset($validator);
            $this->validateAssetServiceReferenceables($validator);
            $this->validateSourceWarehouseRequired($validator);
            $rows = (array) $this->input('items', []);
            $this->validateRowTaxRequired($validator, DefaultsDocumentType::SalesOrder, $rows, $this->itemIdsOfRows($rows), multiTax: true);
            $this->validateRowTaxCombinations($validator, $rows);
        });
    }

    /**
     * Tiap baris wajib tepat satu dari `item.id` atau `asset.id`; baris asset
     * tidak boleh membawa unit maupun gudang asal.
     */
    private function validateItemOrAsset(Validator $validator): void {
        foreach ((array) $this->input('items', []) as $index => $row) {
            $hasItem  = filled($row['item']['id'] ?? null);
            $hasAsset = filled($row['asset']['id'] ?? null);

            if ($hasItem && $hasAsset) {
                $validator->errors()->add("items.{$index}.asset", __('sales/salesOrder.item_and_asset_exclusive'));

                continue;
            }

            if ($hasAsset) {
                InputBounds::assertWholeAsset($validator, $index, $row['quantity'] ?? null);
                foreach (['unit.id' => $row['unit']['id'] ?? null, 'source_warehouse.id' => $row['source_warehouse']['id'] ?? null] as $field => $value) {
                    if (filled($value)) {
                        $validator->errors()->add("items.{$index}.{$field}", __('sales/salesOrder.asset_row_no_unit_warehouse'));
                    }
                }
            }
        }
    }

    /**
     * Gudang Asal wajib diisi untuk baris ItemVariant yang is_stock_item —
     * item jasa (is_stock_item=false) tidak butuh gudang, kolomnya di-disable
     * di FE, jadi TIDAK boleh diwajibkan di sini juga.
     */
    private function validateSourceWarehouseRequired(Validator $validator): void {
        foreach ([(array) $this->input('items', [])] as $rows) {
            foreach ($rows as $index => $item) {
                $itemVariantId = $item['item']['id'] ?? null;
                if (! $itemVariantId) {
                    continue;
                }

                $itemVariant = ItemVariant::find($itemVariantId);
                if (! $itemVariant?->is_stock_item) {
                    continue;
                }

                if (empty($item['source_warehouse']['id'] ?? null)) {
                    $validator->errors()->add(
                        "items.{$index}.source_warehouse.id",
                        __('sales/salesOrder.source_warehouse_required'),
                    );
                }
            }
        }
    }

    /**
     * Requirement 5, spec asset-service-billing: baris SalesOrderItem yang
     * referenceable ke AssetService/AssetServiceConsumedItem hanya boleh dibuat
     * kalau AssetService terkait sudah APPROVED, dan tiap AssetServiceConsumedItem
     * hanya boleh dipakai SATU baris SalesOrderItem (1:1, tidak boleh dobel).
     */
    private function validateAssetServiceReferenceables(Validator $validator): void {
        foreach ([(array) $this->input('items', [])] as $rows) {
            foreach ($rows as $index => $item) {
                $type = $item['referenceable']['type'] ?? null;
                $id   = $item['referenceable']['id'] ?? null;

                if (! $type || ! $id) {
                    continue;
                }

                if ($type === AssetService::class) {
                    $assetService = AssetService::find($id);
                    if (! $assetService || ! $assetService->hasPassedApproval()) {
                        $validator->errors()->add(
                            "items.{$index}.referenceable.id",
                            __('sales/salesOrder.referenceable_not_approved'),
                        );
                    }

                    continue;
                }

                if ($type === AssetServiceConsumedItem::class) {
                    $consumedItem = AssetServiceConsumedItem::with('assetService')->find($id);
                    if (! $consumedItem || ! $consumedItem->assetService?->hasPassedApproval()) {
                        $validator->errors()->add(
                            "items.{$index}.referenceable.id",
                            __('sales/salesOrder.referenceable_not_approved'),
                        );

                        continue;
                    }

                    // Requirement 2.3, spec asset-service-internal-order: 1:1 harus
                    // dicek LINTAS SalesOrderItem DAN InternalOrderItem sekaligus.
                    $alreadyUsed = SalesOrderItem::where('referenceable_type', AssetServiceConsumedItem::class)
                        ->where('referenceable_id', $id)
                        ->where('id', '!=', $item['id'] ?? null)
                        ->exists()
                        || InternalOrderItem::where('referenceable_type', AssetServiceConsumedItem::class)
                            ->where('referenceable_id', $id)
                            ->exists();

                    if ($alreadyUsed) {
                        $validator->errors()->add(
                            "items.{$index}.referenceable.id",
                            __('sales/salesOrder.referenceable_already_used'),
                        );
                    }
                }
            }
        }
    }

    /** Sales Order tidak boleh bersumber dari Quotation draft, batal, atau terhapus. Saat ubah dipakai tautan tersimpan. */
    private function validateSourceQuotation(Validator $validator): void {
        $order = $this->route('salesOrder');
        $type  = $order ? $order->referenceable_type : $this->input('referenceable_type');
        $id    = $order ? $order->referenceable_id : $this->input('referenceable_id');

        // Id dari klien (buat baru) dicari dengan scope cabang; tautan tersimpan (ubah) tidak.
        $visible = $order ? Quotation::query()->withoutGlobalScopes() : Quotation::query();

        if ($type !== Quotation::class) {
            return;
        }

        $problem = is_string($id) && $visible->whereKey($id)->exists()
            ? SourceDocumentGuard::problem('quotations', $id, 'customer_id', $this->input('customer.id'))
            : 'inactive';
        if ($problem === 'inactive') {
            $validator->errors()->add('referenceable_id', __('sales/salesOrder.source_quotation_not_active'));
        } elseif ($problem === 'other_party') {
            $validator->errors()->add('customer.id', __('sales/salesOrder.source_quotation_other_customer'));
        }
    }
}
