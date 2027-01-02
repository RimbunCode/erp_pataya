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
use App\Http\Requests\Rules\CustomerBranchRules;
use App\Http\Requests\Rules\RowUnitRules;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\CRM\Quotation;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Rules\ActiveItemVariant;
use App\Rules\AssetInBranch;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\UsableWarehouse;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Core\SourceQuantityGuard;
use App\Services\Finances\Settlement\InvoiceRateOverride;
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
        $isRent = $this->boolean('is_rent');

        return [
            'date' => ['required', 'date', ...InputBounds::DATE],
            // Sumber header; jenis yang disimpan ditentukan `SalesOrderController`.
            'referenceable_type' => ['nullable', 'required_with:referenceable_id', 'string'],
            'referenceable_id'   => ['nullable', 'required_with:referenceable_type', 'string'],
            'rent_date'          => ['nullable', 'array'],
            'rent_date.from'     => ['nullable', Rule::requiredIf($isRent), 'bail', 'date', ...InputBounds::DATE],
            'rent_date.to'       => [
                'nullable',
                Rule::requiredIf($isRent),
                'bail',
                'date',
                ...InputBounds::DATE,
                'after_or_equal:rent_date.from',
            ],
            'is_rent'            => ['nullable', 'boolean'],
            'customer.id'        => ['required', new ExistsExcludingTrashed('customers')],
            'customer.*'         => ['nullable'],
            'customer_branch.id' => ['required', new ExistsExcludingTrashed('branches'), ...CustomerBranchRules::make($this->input('customer.id'), $this->input('customer_branch.id'), [
                'sales_orders' => [$this->route('salesOrder')?->id, $this->input('reference_so.id')],
            ])],
            'customer_branch.*'             => ['nullable'],
            'reference_so.id'               => ['nullable', new ExistsExcludingTrashed('sales_orders')],
            'reference_so.*'                => ['nullable'],
            'items'                         => ['required', 'array', 'min:1', InputBounds::total('price', $this->input('exchange_rate'))],
            'items.*.id'                    => ['required', 'string'],
            'items.*.item.id'               => ['required_without:items.*.asset.id', 'nullable', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('salesOrder')?->items()->pluck('item_id')->all() ?? [])],
            'items.*.item.*'                => ['nullable'],
            'items.*.asset.id'              => ['required_without:items.*.item.id', 'nullable', new ExistsExcludingTrashed('assets'), new AssetInBranch($this->route('salesOrder')?->items()->pluck('asset_id')->all() ?? [])],
            'items.*.asset.*'               => ['nullable'],
            'items.*.description'           => ['nullable', 'string'],
            'items.*.quantity'              => ['required', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'items.*.unit.id'               => ['required_without:items.*.asset.id', 'nullable', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'                => ['nullable'],
            'items.*.tax.id'                => ['nullable', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.tax.*'                 => ['nullable'],
            'items.*.taxes'                 => ['nullable', 'array', 'max:' . ItemTaxSelection::MAX_TAXES],
            'items.*.taxes.*.id'            => ['required', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.taxes.*.*'             => ['nullable'],
            'items.*.price'                 => ['nullable', 'numeric', 'min:0', InputBounds::MONEY],
            'items.*.source_warehouse.id'   => ['nullable', new UsableWarehouse],
            'items.*.referenceable.type'    => ['nullable', 'string', Rule::in([AssetService::class, AssetServiceConsumedItem::class, WorkOrderItem::class])],
            'items.*.referenceable.id'      => ['nullable', 'string', 'required_with:items.*.referenceable.type'],
            'currency.code'                 => ['nullable', 'exists:currencies,code'],
            'exchange_rate'                 => ExchangeRateInputRules::make(),
            'exchange_rate_override_reason' => ['nullable', 'string', 'max:500'],
            'external_note'                 => ['nullable', 'string'],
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
        $this->nestWorkOrderReferences();
        $this->dropNullFlags(['is_rent']);
    }

    /** Impor baris Work Order mengirim rujukan datar (`referenceable_type`/`referenceable_id`). */
    private function nestWorkOrderReferences(): void {
        $items = $this->input('items');
        if (! \is_array($items)) {
            return;
        }
        foreach ($items as $index => $row) {
            if (\is_array($row) && ($row['referenceable_type'] ?? null) === WorkOrderItem::class) {
                $items[$index]['referenceable'] = ['type' => WorkOrderItem::class, 'id' => $row['referenceable_id'] ?? null];
            }
        }
        $this->merge(['items' => $items]);
    }

    /**
     * Baris rujukan Work Order: barangnya sama dan Work Order-nya masih berlaku. Rujukan baru juga harus terlihat pengguna
     * (scope cabang), seperti sumber header; yang sudah tersimpan di pesanan ini dipercaya.
     */
    private function validateWorkOrderLines(Validator $validator): void {
        $stored = $this->route('salesOrder')?->items()->where('referenceable_type', WorkOrderItem::class)->pluck('referenceable_id')->all() ?? [];
        foreach ((array) $this->input('items', []) as $index => $row) {
            if (($row['referenceable']['type'] ?? null) !== WorkOrderItem::class) {
                continue;
            }
            $id   = $row['referenceable']['id'] ?? null;
            $line = \is_string($id) ? WorkOrderItem::query()->find($id) : null;
            if ($line !== null && ! \in_array($line->id, $stored, true) && ! WorkOrder::query()->whereKey($line->work_order_id)->exists()) {
                $line = null;
            }
            if ($line === null || strcasecmp((string) $line->item_variant_id, (string) ($row['item']['id'] ?? '')) !== 0) {
                $validator->errors()->add("items.{$index}.item.id", __('sales/salesOrder.work_order_line_invalid'));

                continue;
            }
            $problem = SourceDocumentGuard::headerProblem(WorkOrder::class, $line->work_order_id);
            if ($problem !== null) {
                $validator->errors()->add("items.{$index}.item.id", $problem);
            }
        }
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            RowUnitRules::validate($validator, RowUnitRules::rows($this->input('items')));
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateRateOverride($validator);
            PaymentSchedulesRules::validateDueDates($validator, $this->input('date'), $this->input('payment_schedules'));
            $this->validateHeaderSource($validator);
            $this->validateItemOrAsset($validator);
            $this->validateAssetServiceReferenceables($validator);
            $this->validateWorkOrderLines($validator);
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
        $usedInPayload = [];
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

                    // Requirement 2.3, spec asset-service-internal-order: 1:1 lintas Sales Order dan Internal Order, di antara
                    // pesanan yang diajukan, dan di dalam dokumen yang sama.
                    $alreadyUsed = \in_array($id, $usedInPayload, true)
                        || SourceQuantityGuard::consumedItemInUse($id, $item['id'] ?? null);
                    $usedInPayload[] = $id;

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

    /** Sumber header draft, batal, atau (Quotation) milik pelanggan lain ditolak. Saat ubah dipakai tautan tersimpan. */
    private function validateHeaderSource(Validator $validator): void {
        $order = $this->route('salesOrder');
        $type  = $order ? $order->referenceable_type : $this->input('referenceable_type');
        $id    = $order ? $order->referenceable_id : $this->input('referenceable_id');

        // Id dari klien (buat baru) yang tidak terlihat pengguna ditolak `SalesOrderController`.
        $visible = ! $order && \is_string($id) && \in_array($type, [Quotation::class, WorkOrder::class, AssetService::class], true)
            && $type::query()->whereKey($id)->exists();
        if (! $order && ! $visible) {
            return;
        }

        $customerId = $this->input('customer.id');
        $problem    = SourceDocumentGuard::headerProblem($type, $id, $customerId);
        if ($problem !== null) {
            $field = $problem === __('sales/salesOrder.source_quotation_other_customer') ? 'customer.id' : 'referenceable_id';
            $validator->errors()->add($field, $problem);
        }
    }

    /** Kurs yang berbeda dari master wajib izin `override_exchange_rate` dan alasan, sama dengan faktur (SAL-19). */
    private function validateRateOverride(Validator $validator): void {
        $existing = $this->route('salesOrder');
        $problem  = app(InvoiceRateOverride::class)->check(
            $existing instanceof SalesOrder ? $existing : null,
            SalesOrder::class,
            $this->input('currency.code'),
            $this->input('date'),
            $this->input('exchange_rate'),
            $this->input('exchange_rate_override_reason'),
            ['customer_id' => $this->input('customer.id')],
        );
        if ($problem !== null) {
            $validator->errors()->add($problem[0], $problem[1]);
        }
    }
}
