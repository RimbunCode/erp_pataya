<?php

namespace App\Http\Requests\Finances;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\ValidatesDerivedBranch;
use App\Http\Requests\Finances\Rules\AdditionalDiscountRules;
use App\Http\Requests\Finances\Rules\ExchangeRateInputRules;
use App\Http\Requests\Finances\Rules\PaymentSchedulesRules;
use App\Http\Requests\Finances\Rules\ReturnAgainstItemRules;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Rules\RowUnitRules;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Inventory\ItemUnit;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Purchase\PurchaseSetting;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrderItem;
use App\Rules\AccessibleFinanceDocument;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use App\Services\Core\Setting\CurrencyMatcher;
use App\Services\Core\Setting\RateChangeComparator;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\DocumentDiscountCalculator;
use App\Services\Finances\InvoiceBilledValueResolver;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Tax\ItemTaxSelection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PurchaseInvoiceRequest extends BaseFormRequest {
    /**
     * Jenis sumber baris yang boleh dirujuk lewat `referenceable` (daftar putih; jenis lain ditolak).
     *
     * @var list<class-string>
     */
    public const REFERENCEABLE_TYPES = [
        PurchaseOrderItem::class,
        PurchaseReceiptItem::class,
        PurchaseRequestItem::class,
        WorkOrderItem::class,
        AssetServiceConsumedItem::class,
        // Baris PO hasil prefill Item Request merujuk sumber penjualan/internal (ItemRequestService::buildPrefillItem) dan
        // ikut tersalin ke faktur lewat `...$item->toArray()`.
        SalesOrderItem::class,
        InternalOrderItem::class,
    ];

    use ValidatesDerivedBranch;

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
            'date'                             => ['required', 'date', ...InputBounds::DATE],
            'purchase_order'                   => ['nullable', 'array'],
            'purchase_order.id'                => ['nullable', new ExistsExcludingTrashed('purchase_orders')],
            'purchase_order.*'                 => ['nullable'],
            'return_against'                   => ['nullable', 'array'],
            'return_against.id'                => ['nullable', 'bail', new ExistsExcludingTrashed('purchase_invoices'), new AccessibleFinanceDocument(PurchaseInvoice::class)],
            'items'                            => ['required', 'array', 'min:1', InputBounds::total('rate', $this->input('exchange_rate'))],
            'items.*.id'                       => ['required', 'string'],
            'items.*.purchase_order_item.id'   => ['nullable', 'required_without_all:items.*.purchase_receipt_item.id,items.*.item.id', new ExistsExcludingTrashed('purchase_order_items')],
            'items.*.purchase_order_item.*'    => ['nullable'],
            'items.*.purchase_receipt_item.id' => ['nullable', new ExistsExcludingTrashed('purchase_receipt_items')],
            'items.*.purchase_receipt_item.*'  => ['nullable'],
            'items.*.item.id'                  => ['nullable', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('purchaseInvoice')?->items()->pluck('item_id')->all() ?? [])],
            'items.*.item.*'                   => ['nullable'],
            'items.*.description'              => ['nullable', 'string'],
            'items.*.referenceable_type'       => ['nullable', 'string', Rule::in(self::REFERENCEABLE_TYPES)],
            'items.*.referenceable_id'         => ['nullable', 'string'],
            'items.*.quantity'                 => ['required', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'items.*.unit.id'                  => ['required', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'                   => ['nullable'],
            'items.*.tax.id'                   => ['nullable', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.tax.*'                    => ['nullable'],
            'items.*.taxes'                    => ['nullable', 'array', 'max:' . ItemTaxSelection::MAX_TAXES],
            'items.*.taxes.*.id'               => ['required', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.taxes.*.*'                => ['nullable'],
            'items.*.rate'                     => ['required', 'numeric', 'min:0', InputBounds::MONEY],
            'items.*.return_against_item_id'   => ['nullable', new ExistsExcludingTrashed('purchase_invoice_items')],
            'supplier.id'                      => ['required', new ExistsExcludingTrashed('suppliers')],
            'supplier.*'                       => ['nullable'],
            'currency.code'                    => ['nullable', 'exists:currencies,code'],
            'exchange_rate'                    => ExchangeRateInputRules::make(),
            'exchange_rate_override_reason'    => ['nullable', 'string', 'max:500'],
            'external_note'                    => ['nullable', 'string'],
            'supplier_invoice'                 => ['bail', 'required', 'string', 'max:255'],
            ...AdditionalDiscountRules::make($this),
            ...PaymentSchedulesRules::make($this),
        ];
    }

    public function withValidator(Validator $validator): void {
        $this->validateDerivedBranch($validator, 'forPurchaseInvoice');
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || filled($this->input('return_against.id'))) {
                return;
            }
            $lineIds  = collect((array) $this->input('items', []))->pluck('purchase_order_item.id')->filter(fn ($id): bool => \is_string($id))->all();
            $orderIds = PurchaseOrderItem::query()->whereKey($lineIds)->pluck('purchase_order_id')->push($this->input('purchase_order.id'))->filter(fn ($id): bool => \is_string($id));
            if (SourceDocumentGuard::hasCompletedOrder('purchase_orders', $orderIds)) {
                $validator->errors()->add('purchase_order.id', __('core/errors.source_completed'));
            }
            if (SourceDocumentGuard::hasOtherCurrencyOrder('purchase_orders', $orderIds, $this->input('currency.code'))) {
                $validator->errors()->add('currency.code', __('core/errors.source_other_currency'));
            }
        });
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateRateOverride($validator);

            // Pajak wajib per baris (minimal satu) dan aturan kombinasi pajak majemuk, galat pada `items.{i}.taxes`.
            $rows = (array) $this->input('items', []);
            foreach ($rows as $index => $row) {
                if (ItemTaxSelection::rowTaxes((array) $row) === []) {
                    $validator->errors()->add("items.{$index}.taxes", ItemTaxSelection::message(ItemTaxSelection::VIOLATION_REQUIRED));
                }
            }
            $this->validateTaxCombinations($validator, $rows);

            // Retur memakai baris invoice asal (return_against_item_id): aturan
            // baris di luar PO hanya untuk invoice biasa.
            if (! $this->input('return_against.id')) {
                $this->validateRowUnits($validator, $rows);
                $this->validateLineOwners($validator, $rows);
                $this->validateOffPoRows($validator);
                InputBounds::assertWholeFixedAssets($validator, $this->rowsWithSourceItem($rows));
            }
            ReturnAgainstItemRules::validate($validator, (array) $this->input('items', []), $this->input('return_against.id'), 'purchase_invoice_items', 'purchase_invoice_id', 'purchase_invoices', [
                'purchase_order_item.id'   => 'purchase_order_item_id',
                'purchase_receipt_item.id' => 'purchase_receipt_item_id',
                'item.id'                  => 'item_id',
                'unit.id'                  => 'item_unit_id',
            ]);
            ReturnAgainstItemRules::validateOrigin($validator, $this->input('return_against.id'), 'purchase_invoices', 'purchase_invoice_items', (array) $this->input('items', []), 'supplier_id', 'supplier', $this->input('supplier.id'), $this->input('currency.code'), 'rate');

            if (! $this->input('return_against.id')) {
                $this->validateRateChanges($validator, (array) $this->input('items', []));
                $this->validateBillingTolerance($validator, (array) $this->input('items', []));
            }
        });
    }

    /**
     * Barang tiap baris menurut sumbernya, dengan urutan yang sama seperti `PurchaseInvoiceService::fillItemRelations`:
     * baris PO, baris receipt, lalu `item.id`. Baris dari PO atau receipt tidak membawa `item.id`.
     *
     * @param  array<int|string, mixed>  $rows
     * @return array<int|string, mixed>
     */
    private function rowsWithSourceItem(array $rows): array {
        $poItems      = PurchaseOrderItem::query()->whereKey(collect($rows)->pluck('purchase_order_item.id')->filter()->all())->get(['id', 'item_id'])->keyBy(fn (PurchaseOrderItem $line): string => strtolower($line->id));
        $receiptItems = PurchaseReceiptItem::query()->whereKey(collect($rows)->pluck('purchase_receipt_item.id')->filter()->all())->get(['id', 'item_id'])->keyBy(fn (PurchaseReceiptItem $line): string => strtolower($line->id));

        return array_map(static function (mixed $row) use ($poItems, $receiptItems): array {
            $row       = (array) $row;
            $poId      = strtolower((string) data_get($row, 'purchase_order_item.id'));
            $receiptId = strtolower((string) data_get($row, 'purchase_receipt_item.id'));
            $itemId    = match (true) {
                $poId !== ''      => $poItems->get($poId)?->item_id,
                $receiptId !== '' => $receiptItems->get($receiptId)?->item_id,
                default           => data_get($row, 'item.id'),
            };

            return ['quantity' => $row['quantity'] ?? null, 'item' => ['id' => $itemId]];
        }, $rows);
    }

    /**
     * Kurs ketikan hanya dari pengguna berizin `override_exchange_rate` beserta alasan (U-10-2); aturan dan pelakunya
     * dikelola `InvoiceRateOverride`.
     */
    private function validateRateOverride(Validator $validator): void {
        $existing = $this->route('purchaseInvoice');
        $problem  = app(InvoiceRateOverride::class)->check(
            $existing instanceof PurchaseInvoice ? $existing : null,
            PurchaseInvoice::class,
            $this->input('currency.code'),
            $this->input('date'),
            $this->input('exchange_rate'),
            $this->input('exchange_rate_override_reason'),
            [
                'supplier_id'       => $this->input('supplier.id'),
                'return_against_id' => $this->input('return_against.id'),
                'purchase_order_id' => $this->input('purchase_order.id'),
            ],
        );
        if ($problem !== null) {
            $validator->errors()->add($problem[0], $problem[1]);
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array {
        return [
            'supplier.id.required' => __('finances/purchaseInvoice.errors.supplier_required'),
        ];
    }

    /**
     * Normalisasi kontrak pajak majemuk (Q-MT-8): `tax` tunggal menjadi `taxes: [tax]`; bila keduanya dikirim, `taxes`
     * menang dan `tax` dibuang.
     */
    protected function prepareForValidation(): void {
        $items = $this->input('items');
        if (! \is_array($items)) {
            return;
        }

        foreach ($items as $index => $row) {
            if (\is_array($row)) {
                $items[$index]['taxes'] = ItemTaxSelection::rowTaxes($row);
                unset($items[$index]['tax']);
            }
        }

        $this->merge(['items' => ReturnAgainstItemRules::inheritLinks($items, $this->input('return_against.id'), 'purchase_invoice_items', 'purchase_invoice_id', ['purchase_order_item.id' => 'purchase_order_item_id', 'purchase_receipt_item.id' => 'purchase_receipt_item_id'])]);
    }

    /**
     * Aturan kombinasi pajak (duplikat, lebih dari satu PPN standar, batas jumlah) pada `items.{i}.taxes`.
     *
     * @param  array<int|string, mixed>  $rows
     */
    private function validateTaxCombinations(Validator $validator, array $rows): void {
        $ids   = collect($rows)->flatMap(fn ($row): array => ItemTaxSelection::rowTaxIds((array) $row))->unique()->values()->all();
        $taxes = $ids === [] ? [] : Tax::query()->whereIn('id', $ids)->get()->keyBy('id')->all();

        foreach (ItemTaxSelection::errorsForRows($rows, $taxes) as $key => $messages) {
            foreach ($messages as $message) {
                $validator->errors()->add($key, $message);
            }
        }
    }

    /** @param array<int|string,mixed> $rows */
    private function validateBillingTolerance(Validator $validator, array $rows): void {
        $tolerance = PurchaseSetting::current()->over_billing_tolerance_percent;
        if ($tolerance === null) {
            return;
        }

        $calculator    = app(ToleranceCalculator::class);
        $resolver      = app(InvoiceBilledValueResolver::class);
        $exchangeRate  = (float) ($this->input('exchange_rate') ?: 1);
        $poItemsForTax = collect($rows)->pluck('purchase_order_item.id')->filter()->unique()->values();
        $taxSources    = $poItemsForTax->isEmpty() ? collect() : PurchaseOrderItem::query()->with('taxLines')->whereIn('id', $poItemsForTax)->get()->keyBy('id');
        $netValues     = $resolver->netValues(
            $resolver->alignTaxesToSource($rows, fn (array $row) => $taxSources->get($row['purchase_order_item']['id'] ?? '')),
            fn (array $row) => (float) ($row['rate'] ?? 0),
            $this->input('discount_on'),
            $this->input('discount_rate'),
            $this->input('discount_amount'),
            $this->input('date'),
            DocumentDiscountCalculator::keyOf($this->input('discount_type'), $this->input('discount_rate')),
        );
        $currencies = app(CurrencyMatcher::class);
        $poRows     = collect($rows)
            ->filter(fn ($row) => filled($row['purchase_order_item']['id'] ?? null))
            ->groupBy('purchase_order_item.id', true);
        $poItems = $poRows->isEmpty()
            ? collect()
            : PurchaseOrderItem::query()->with('purchaseOrder:id,exchange_rate,currency_code')->whereIn('id', $poRows->keys())->get()->keyBy('id');

        // Mata uang sama dengan PO: nilai dibandingkan apa adanya dalam mata uang dokumen (tanpa kurs).
        $sourceInfo = [];
        foreach ($poRows as $sourceId => $invoiceRows) {
            $source = $poItems->get($sourceId);
            if ($source) {
                $sourceInfo[$sourceId] = [
                    'currency'           => $source->purchaseOrder?->currency_code,
                    'exchange_rate'      => (float) ($source->purchaseOrder?->exchange_rate ?: 1),
                    'in_source_currency' => $currencies->same($source->purchaseOrder?->currency_code, $this->input('currency.code')),
                ];
            }
        }
        $lineFactors = ItemUnit::whereIn('item_units.id', collect($rows)->pluck('unit.id')->filter()->unique()->values())
            ->pluck('item_units.conversion_factor', 'item_units.id');
        $billedValues = $resolver->billedValues(PurchaseInvoiceItem::class, 'purchaseInvoice', 'purchase_order_item_id', $sourceInfo);

        foreach ($poRows as $sourceId => $invoiceRows) {
            $source = $poItems->get($sourceId);
            if (! $source) {
                continue;
            }

            $inSourceCurrency = $sourceInfo[$sourceId]['in_source_currency'];
            // Kuantitas dibandingkan dalam satuan baris PO, satuan `billed_quantity`.
            $requestedQuantity = (float) $invoiceRows->sum(fn ($row) => (float) $row['quantity']
                * (float) ($lineFactors[$row['unit']['id'] ?? ''] ?? $source->conversion_factor ?: 1)) / (float) ($source->conversion_factor ?: 1);
            $requestedValue     = (float) $invoiceRows->keys()->sum(fn ($rowIndex) => $netValues[$rowIndex] * ($inSourceCurrency ? 1 : $exchangeRate));
            $sourceExchangeRate = $inSourceCurrency ? 1.0 : $sourceInfo[$sourceId]['exchange_rate'];
            $sourceValue        = ((float) $source->basic_amount - (float) $source->discount_amount) * $sourceExchangeRate;
            $alreadyBilledValue = (float) ($billedValues[$sourceId] ?? 0);
            $index              = $invoiceRows->keys()->first();

            if ($calculator->exceeds($requestedQuantity, (float) $source->quantity, (float) $source->billed_quantity, $tolerance)) {
                $validator->errors()->add("items.{$index}.quantity", __('finances/purchaseInvoice.validation.over_billing_tolerance_exceeded', [
                    'remaining' => max(0, (float) $source->quantity - (float) $source->billed_quantity),
                    'tolerance' => $tolerance,
                ]));
            }

            if ($calculator->exceedsValue($requestedValue, $sourceValue, $alreadyBilledValue, $tolerance)) {
                $validator->errors()->add("items.{$index}.rate", __('finances/purchaseInvoice.validation.over_billing_value_tolerance_exceeded', [
                    'remaining' => round(max(0, $sourceValue - $alreadyBilledValue), 2),
                    'tolerance' => $tolerance,
                ]));
            }
        }

        $receiptRows = collect($rows)
            ->filter(fn ($row) => blank($row['purchase_order_item']['id'] ?? null) && filled($row['purchase_receipt_item']['id'] ?? null))
            ->groupBy('purchase_receipt_item.id', true);
        $receiptItems = $receiptRows->isEmpty()
            ? collect()
            : PurchaseReceiptItem::query()->whereIn('id', $receiptRows->keys())->get()->keyBy('id');

        foreach ($receiptRows as $sourceId => $invoiceRows) {
            $source = $receiptItems->get($sourceId);
            if (! $source) {
                continue;
            }

            $requestedQuantity = (float) $invoiceRows->sum(fn ($row) => (float) $row['quantity']);
            if ($calculator->exceeds($requestedQuantity, (float) $source->quantity, (float) $source->billed_quantity, $tolerance)) {
                $index = $invoiceRows->keys()->first();
                $validator->errors()->add("items.{$index}.quantity", __('finances/purchaseInvoice.validation.over_billing_tolerance_exceeded', [
                    'remaining' => max(0, (float) $source->quantity - (float) $source->billed_quantity),
                    'tolerance' => $tolerance,
                ]));
            }
        }
    }

    /** @param array<int|string,mixed> $rows */
    private function validateRowUnits(Validator $validator, array $rows): void {
        $poItems                  = PurchaseOrderItem::query()->whereKey(collect($rows)->pluck('purchase_order_item.id')->filter()->all())->pluck('item_id', 'id')->all();
        $receiptItems             = PurchaseReceiptItem::query()->whereKey(collect($rows)->pluck('purchase_receipt_item.id')->filter()->all())->pluck('item_id', 'id')->all();
        [$poItems, $receiptItems] = [array_change_key_case($poItems), array_change_key_case($receiptItems)];
        RowUnitRules::validate($validator, array_map(static fn (mixed $row): array => [
            $poItems[strtolower((string) data_get($row, 'purchase_order_item.id'))]
                ?? $receiptItems[strtolower((string) data_get($row, 'purchase_receipt_item.id'))]
                ?? data_get($row, 'item.id'),
            data_get($row, 'unit.id'),
        ], $rows));
    }

    /** @param array<int|string,mixed> $rows */
    private function validateRateChanges(Validator $validator, array $rows): void {
        $action = PurchaseSetting::current()->rate_change_action;
        if ($action === 'none') {
            return;
        }

        $groupedRows = collect($rows)
            ->filter(fn ($row) => filled($row['purchase_order_item']['id'] ?? null))
            ->groupBy('purchase_order_item.id');
        $sourceItems = $groupedRows->isEmpty()
            ? collect()
            : PurchaseOrderItem::query()
                ->with('purchaseOrder:id,exchange_rate,currency_code')
                ->whereIn('id', $groupedRows->keys())
                ->get()
                ->keyBy('id');
        $unitIds     = collect($rows)->pluck('unit.id')->filter()->unique();
        $unitFactors = $unitIds->isEmpty()
            ? collect()
            : ItemUnit::whereIn('item_units.id', $unitIds)->pluck('item_units.conversion_factor', 'item_units.id');
        $exchangeRate = (float) ($this->input('exchange_rate') ?: 1);
        $comparator   = app(RateChangeComparator::class);
        $currencies   = app(CurrencyMatcher::class);
        $warnings     = [];

        foreach ($groupedRows as $sourceId => $sourceRows) {
            $source = $sourceItems->get($sourceId);
            if (! $source) {
                continue;
            }

            foreach ($sourceRows as $index => $row) {
                $documentRate   = (float) $row['rate'];
                $documentFactor = (float) ($unitFactors[$row['unit']['id'] ?? ''] ?? $source->conversion_factor ?: 1);
                if (! $comparator->hasChanged(
                    (float) $source->rate,
                    (float) ($source->purchaseOrder?->exchange_rate ?: 1),
                    (float) ($source->conversion_factor ?: 1),
                    $documentRate,
                    $exchangeRate,
                    $documentFactor,
                    $currencies->same($source->purchaseOrder?->currency_code, $this->input('currency.code')),
                )) {
                    continue;
                }

                $message = __('finances/purchaseInvoice.validation.rate_changed', [
                    'source'   => $source->rate,
                    'document' => $documentRate,
                ]);
                if ($action === 'stop') {
                    $validator->errors()->add("items.{$index}.rate", $message);
                } else {
                    $warnings[] = $message;
                }
            }
        }

        if ($warnings !== [] && $this->hasSession()) {
            $this->session()->flash('priceWarnings', array_values(array_unique($warnings)));
        }
    }

    /**
     * Baris PO pada faktur harus milik PO faktur dan pemasok yang sama.
     *
     * @param  array<int|string, mixed>  $rows
     */
    private function validateLineOwners(Validator $validator, array $rows): void {
        $lineIds = collect($rows)->pluck('purchase_order_item.id')->filter()->all();
        $owners  = PurchaseOrderItem::query()->whereKey($lineIds)->with('purchaseOrder:id,supplier_id')->get()
            ->keyBy(fn (PurchaseOrderItem $line): string => strtolower($line->id));
        $orderId    = (string) $this->input('purchase_order.id');
        $supplierId = (string) $this->input('supplier.id');

        foreach ($rows as $index => $row) {
            $line = $owners->get(strtolower((string) data_get($row, 'purchase_order_item.id')));
            if ($line === null) {
                continue;
            }
            $supplier = (string) $line->purchaseOrder?->supplier_id;
            if (($orderId !== '' && strcasecmp($line->purchase_order_id, $orderId) !== 0) || ($supplier !== '' && strcasecmp($supplier, $supplierId) !== 0)) {
                $validator->errors()->add("items.{$index}.purchase_order_item.id", __('finances/purchaseInvoice.validation.line_of_other_order'));
            }
        }
    }

    /**
     * Baris receipt: milik receipt PO ini, sudah di-approve, bertipe berdiri
     * sendiri. Item bebas: bukan item PO mana pun pada PO ini (anti-bypass
     * dedupe dropdown). Keduanya butuh `purchase_order.id`.
     */
    private function validateOffPoRows(Validator $validator): void {
        $purchaseOrderId = $this->input('purchase_order.id');
        $items           = (array) $this->input('items', []);

        $poItemIds = $purchaseOrderId
            ? PurchaseOrderItem::where('purchase_order_id', $purchaseOrderId)->pluck('item_id')->all()
            : [];

        foreach ($items as $index => $item) {
            // Prioritas sumber (sama dgn PurchaseInvoiceService): PO Item > baris receipt > item.
            // Baris ber-PO Item (termasuk baris retur yang membawa `item` dari relasi) dilewati.
            if (data_get($item, 'purchase_order_item.id')) {
                continue;
            }
            $receiptItemId = data_get($item, 'purchase_receipt_item.id');
            $itemId        = $receiptItemId ? null : data_get($item, 'item.id');
            if (! $receiptItemId && ! $itemId) {
                continue;
            }

            if (! $purchaseOrderId) {
                $validator->errors()->add("items.{$index}.purchase_order_item.id", __('finances/purchaseInvoice.validation.purchase_order_required'));

                continue;
            }

            if ($itemId && \in_array($itemId, $poItemIds, true)) {
                $validator->errors()->add("items.{$index}.item.id", __('finances/purchaseInvoice.validation.item_already_in_po'));
            }

            if ($receiptItemId && ! $this->isBillableReceiptItem($receiptItemId, $purchaseOrderId)) {
                $validator->errors()->add("items.{$index}.purchase_receipt_item.id", __('finances/purchaseInvoice.validation.receipt_item_not_billable'));
            }
        }
    }

    private function isBillableReceiptItem(string $receiptItemId, string $purchaseOrderId): bool {
        $row = PurchaseReceiptItem::find($receiptItemId);
        if (! $row || $row->purchase_order_item_id || $row->replaces_purchase_order_item_id) {
            return false;
        }

        return PurchaseReceipt::whereKey($row->purchase_receipt_id)
            ->where('purchase_order_id', $purchaseOrderId)
            ->whereNotNull('submitted_at')
            ->whereJsonContains('status', 'received')
            ->exists();
    }
}
