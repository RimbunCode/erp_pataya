<?php

namespace App\Http\Requests\Finances;

use App\Enums\DefaultsDocumentType;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\ValidatesDerivedBranch;
use App\Http\Requests\Concerns\ValidatesRowTaxRequired;
use App\Http\Requests\Finances\Rules\AdditionalDiscountRules;
use App\Http\Requests\Finances\Rules\ExchangeRateInputRules;
use App\Http\Requests\Finances\Rules\PaymentSchedulesRules;
use App\Http\Requests\Finances\Rules\ReturnAgainstItemRules;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Rules\CustomerBranchRules;
use App\Http\Requests\Rules\RowUnitRules;
use App\Http\Requests\Sales\Rules\OffSourceItemRules;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Inventory\ItemUnit;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\SalesSetting;
use App\Rules\AccessibleFinanceDocument;
use App\Rules\ActiveItemVariant;
use App\Rules\AssetInBranch;
use App\Rules\ExistsExcludingTrashed;
use App\Services\Core\Setting\CurrencyMatcher;
use App\Services\Core\Setting\RateChangeComparator;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\DocumentDiscountCalculator;
use App\Services\Finances\InvoiceBilledValueResolver;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Tax\ItemTaxSelection;
use App\Services\Sales\RentalDurationService;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\DB;

class SalesInvoiceRequest extends BaseFormRequest {
    use ValidatesDerivedBranch;
    use ValidatesRowTaxRequired;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * Spec delivery-note-sales-invoice-off-source-items: satu `items[]`, tiap baris
     * punya salah satu dari tiga sumber -- baris SO (`sales_order_item.id`), `item.id`
     * (ItemVariant bebas), atau `asset.id` (Asset bebas). Bila lebih dari satu,
     * prioritas baris SO > item > asset (sama dengan SalesInvoiceService).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'date'               => ['required', 'date', ...InputBounds::DATE],
            'sales_order.id'     => ['nullable', new ExistsExcludingTrashed('sales_orders')],
            'sales_order.*'      => ['nullable'],
            'return_against.id'  => ['nullable', 'bail', new ExistsExcludingTrashed('sales_invoices'), new AccessibleFinanceDocument(SalesInvoice::class)],
            'customer.id'        => ['required', new ExistsExcludingTrashed('customers')],
            'customer.*'         => ['nullable'],
            'customer_branch.id' => ['required', new ExistsExcludingTrashed('branches'), ...CustomerBranchRules::make($this->input('customer.id'), $this->input('customer_branch.id'), [
                'sales_invoices' => [$this->route('salesInvoice')?->id, $this->input('return_against.id')],
                'sales_orders'   => [$this->input('sales_order.id'), ...$this->lineOrderIds()],
            ])],
            'customer_branch.*'              => ['nullable'],
            'items'                          => ['required', 'array', 'min:1', InputBounds::total('price', $this->input('exchange_rate'))],
            'items.*.id'                     => ['required', 'string'],
            'items.*.sales_order_item.id'    => ['nullable', 'required_without_all:items.*.item.id,items.*.asset.id', new ExistsExcludingTrashed('sales_order_items')],
            'items.*.sales_order_item.*'     => ['nullable'],
            'items.*.item.id'                => ['nullable', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('salesInvoice')?->items()->pluck('item_id')->all() ?? [])],
            'items.*.item.*'                 => ['nullable'],
            'items.*.asset.id'               => ['nullable', new ExistsExcludingTrashed('assets')],
            'items.*.asset.*'                => ['nullable'],
            'items.*.description'            => ['nullable', 'string'],
            'items.*.quantity'               => ['required', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'items.*.unit.id'                => ['nullable', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'                 => ['nullable'],
            'items.*.tax.id'                 => ['nullable', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.tax.*'                  => ['nullable'],
            'items.*.taxes'                  => ['nullable', 'array', 'max:' . ItemTaxSelection::MAX_TAXES],
            'items.*.taxes.*.id'             => ['required', 'bail', 'string', new ExistsExcludingTrashed('taxes')],
            'items.*.taxes.*.*'              => ['nullable'],
            'items.*.price'                  => ['nullable', 'numeric', 'min:0', InputBounds::MONEY, 'required_without:items.*.sales_order_item.id'],
            'items.*.rental_billed_until'    => ['nullable', 'date'],
            'items.*.rental_billed_from'     => ['nullable', 'date'],
            'items.*.rental_duration_days'   => ['nullable', 'integer', 'min:0', 'max:36500'],
            'items.*.return_against_item_id' => ['nullable', new ExistsExcludingTrashed('sales_invoice_items')],
            'currency.code'                  => ['nullable', 'exists:currencies,code'],
            'exchange_rate'                  => ExchangeRateInputRules::make(),
            'exchange_rate_override_reason'  => ['nullable', 'string', 'max:500'],
            'external_note'                  => ['nullable', 'string'],
            ...AdditionalDiscountRules::make($this),
            ...PaymentSchedulesRules::make($this),
        ];
    }

    /** @return array<int, mixed> */
    private function lineOrderIds(): array {
        $lineIds = collect((array) $this->input('items', []))->pluck('sales_order_item.id')->filter(fn ($id): bool => \is_string($id))->all();

        return $lineIds === [] ? [] : SalesOrderItem::query()->whereKey($lineIds)->pluck('sales_order_id')->all();
    }

    public function withValidator(Validator $validator): void {
        $this->validateDerivedBranch($validator, 'forSalesInvoice');
        $validator->after(function (Validator $validator): void {
            $this->validateRowUnits($validator);
            if ($validator->errors()->isNotEmpty() || filled($this->input('return_against.id'))) {
                return;
            }
            $lineIds  = collect((array) $this->input('items', []))->pluck('sales_order_item.id')->filter(fn ($id): bool => \is_string($id))->all();
            $orderIds = SalesOrderItem::query()->whereKey($lineIds)->pluck('sales_order_id')->push($this->input('sales_order.id'))->filter(fn ($id): bool => \is_string($id));
            if (SourceDocumentGuard::hasCompletedOrder('sales_orders', $orderIds)) {
                $validator->errors()->add('sales_order.id', __('core/errors.source_completed'));
            }
            if (SourceDocumentGuard::hasOtherCurrencyOrder('sales_orders', $orderIds, $this->input('currency.code'))) {
                $validator->errors()->add('currency.code', __('core/errors.source_other_currency'));
            }
            if (filled($this->input('customer.id')) && SourceDocumentGuard::hasOtherCustomerOrder($orderIds, $this->input('customer.id'))) {
                $validator->errors()->add('customer.id', __('core/errors.source_other_customer'));
            }
        });
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateRateOverride($validator);

            $rows     = (array) $this->input('items', []);
            $assetIds = $this->sourceAssetIdsOf($rows);
            $isReturn = filled($this->input('return_against.id'));
            ReturnAgainstItemRules::validate($validator, $rows, $this->input('return_against.id'), 'sales_invoice_items', 'sales_invoice_id', 'sales_invoices', [
                'sales_order_item.id' => 'sales_order_item_id',
                'item.id'             => 'item_id',
                'asset.id'            => 'asset_id',
                'unit.id'             => 'item_unit_id',
            ]);
            ReturnAgainstItemRules::validateOrigin($validator, $this->input('return_against.id'), 'sales_invoices', 'sales_invoice_items', $rows, 'customer_id', 'customer', $this->input('customer.id'), $this->input('currency.code'), 'price');
            $freeRows  = [];
            $freeAsset = [];

            foreach ($rows as $index => $row) {
                $hasSource = filled($row['sales_order_item']['id'] ?? null);
                $assetId   = $hasSource ? ($assetIds[$index] ?? null) : ($row['asset']['id'] ?? null);
                $isAsset   = filled($assetId) && ($hasSource || blank($row['item']['id'] ?? null));

                if (! $hasSource) {
                    $freeRows[] = $index;
                    if ($isAsset) {
                        $freeAsset[$index] = $assetId;
                    }
                }

                if ($isAsset) {
                    $this->validateAssetRow($validator, $index, $row, $hasSource, $assetId, $isReturn);
                } elseif (blank($row['unit']['id'] ?? null)) {
                    $validator->errors()->add("items.{$index}.unit.id", __('validation.required', ['attribute' => 'unit']));
                }
            }

            // Baris di luar SO: izin khusus, Asset aktif dan belum ada di SI submitted lain;
            // baris SO harus milik SO header.
            OffSourceItemRules::validatePermission($validator, $this, SalesInvoice::class, $freeRows);
            // Aset yang sudah dikirim atas pesanan yang sama dan belum difaktur boleh ditagih walau berstatus terjual.
            $salesOrderId = $this->input('sales_order.id');
            foreach (array_unique($freeAsset) as $assetId) {
                $indexes = array_keys($freeAsset, $assetId, true);
                $wanted  = array_sum(array_map(fn ($index): float => (float) $rows[$index]['quantity'], $indexes));
                if ($wanted <= OffSourceItemRules::deliveredUnbilledAssetQuantity($salesOrderId, $assetId) + 0.000001) {
                    $freeAsset = array_diff_key($freeAsset, array_flip($indexes));
                }
            }
            OffSourceItemRules::validateFreeAssets($validator, $freeAsset, 'sales_invoice_items', 'sales_invoices', 'sales_invoice_id', new AssetInBranch($this->route('salesInvoice')?->items()->pluck('asset_id')->all() ?? []));
            OffSourceItemRules::validateSourceBelongsToHeader($validator, $this->sourceOrderOf($rows), $this->input('sales_order.id'), 'sales_order_item.id');

            $this->validateRowTaxRequired($validator, DefaultsDocumentType::SalesInvoice, $rows, $this->itemIdsOfRows($this->rowsWithSourceIdentity($rows)), multiTax: true);
            $this->validateTaxCombinations($validator, $rows);

            if (! $isReturn) {
                $this->validateRateChanges($validator, $rows);
                $this->validateBillingTolerance($validator, $rows);
            }
        });
    }

    /** Barang baris SO diambil dari baris SO-nya, sama dengan `SalesInvoiceService::fillItemRelations`. */
    private function validateRowUnits(Validator $validator): void {
        $rows      = (array) $this->input('items', []);
        $lineIds   = collect($rows)->pluck('sales_order_item.id')->filter(fn ($id): bool => \is_string($id))->all();
        $lineItems = array_change_key_case(SalesOrderItem::query()->whereKey($lineIds)->pluck('item_id', 'id')->all());
        $pairs     = RowUnitRules::rows($rows);
        foreach ($rows as $index => $row) {
            $lineId = data_get($row, 'sales_order_item.id');
            if (\is_string($lineId)) {
                $pairs[$index][0] = $lineItems[strtolower($lineId)] ?? $pairs[$index][0];
            }
        }

        RowUnitRules::validate($validator, $pairs);
    }

    /**
     * Kurs ketikan hanya dari pengguna berizin `override_exchange_rate` beserta alasan (U-10-2); aturan dan pelakunya
     * dikelola `InvoiceRateOverride`.
     */
    private function validateRateOverride(Validator $validator): void {
        $existing = $this->route('salesInvoice');
        $problem  = app(InvoiceRateOverride::class)->check(
            $existing instanceof SalesInvoice ? $existing : null,
            SalesInvoice::class,
            $this->input('currency.code'),
            $this->input('date'),
            $this->input('exchange_rate'),
            $this->input('exchange_rate_override_reason'),
            [
                'customer_id'       => $this->input('customer.id'),
                'return_against_id' => $this->input('return_against.id'),
                'sales_order_id'    => $this->input('sales_order.id'),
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
            'customer.id.required' => __('finances/salesInvoice.errors.customer_required'),
        ];
    }

    /**
     * Normalisasi kontrak pajak majemuk (Q-MT-8): `tax` tunggal menjadi `taxes: [tax]`; bila keduanya dikirim, `taxes`
     * menang dan `tax` dibuang. Pemeriksaan di `withValidator()`/service memakai `ItemTaxSelection::rowTaxes()` yang
     * sama, sehingga hasilnya konsisten bahkan tanpa langkah ini.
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

        $this->merge(['items' => ReturnAgainstItemRules::inheritLinks($items, $this->input('return_against.id'), 'sales_invoice_items', 'sales_invoice_id', ['sales_order_item.id' => 'sales_order_item_id'])]);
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

    /**
     * Baris SO membawa identitas barang/asset dari baris SO sumbernya.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @return array<int|string, array<string, mixed>>
     */
    private function rowsWithSourceIdentity(array $rows): array {
        $sourceIds = array_filter(array_map(fn ($row) => $row['sales_order_item']['id'] ?? null, $rows));
        $sources   = $sourceIds === [] ? collect() : SalesOrderItem::query()->whereIn('id', array_unique($sourceIds))->get(['id', 'item_id', 'asset_id'])->keyBy('id');

        foreach ($rows as $index => $row) {
            $source = $sources->get($row['sales_order_item']['id'] ?? '');
            if ($source) {
                $rows[$index]['item']  = ['id' => $source->item_id];
                $rows[$index]['asset'] = ['id' => $source->asset_id];
            }
        }

        return $rows;
    }

    /** @param array<int|string,mixed> $rows */
    private function validateBillingTolerance(Validator $validator, array $rows): void {
        $tolerance = SalesSetting::current()->over_billing_tolerance_percent;
        if ($tolerance === null) {
            return;
        }

        $groupedRows = collect($rows)
            ->filter(fn ($row) => filled($row['sales_order_item']['id'] ?? null))
            ->groupBy('sales_order_item.id', true);
        if ($groupedRows->isEmpty()) {
            return;
        }

        $sourceItems = SalesOrderItem::query()
            ->with('salesOrder:id,exchange_rate,currency_code,is_rent', 'taxLines')
            ->whereIn('id', $groupedRows->keys())
            ->get()
            ->keyBy('id');
        $calculator   = app(ToleranceCalculator::class);
        $resolver     = app(InvoiceBilledValueResolver::class);
        $exchangeRate = (float) ($this->input('exchange_rate') ?: 1);
        $netValues    = $resolver->netValues(
            $resolver->alignTaxesToSource($rows, fn (array $row) => $sourceItems->get($row['sales_order_item']['id'] ?? '')),
            fn (array $row) => (float) ($row['price'] ?? $sourceItems->get($row['sales_order_item']['id'] ?? '')?->price ?? 0),
            $this->input('discount_on'),
            $this->input('discount_rate'),
            $this->input('discount_amount'),
            $this->input('date'),
            // Sama dengan service: pada diskon berpersen nominal kiriman klien tidak dipakai.
            DocumentDiscountCalculator::keyOf($this->input('discount_type'), $this->input('discount_rate')),
        );
        $currencies = app(CurrencyMatcher::class);

        // Mata uang sama dengan SO: nilai dibandingkan apa adanya dalam mata uang dokumen (tanpa kurs).
        $sourceInfo = [];
        foreach ($groupedRows->keys() as $sourceId) {
            $source = $sourceItems->get($sourceId);
            if ($source) {
                $sourceInfo[$sourceId] = [
                    'currency'           => $source->salesOrder?->currency_code,
                    'exchange_rate'      => (float) ($source->exchange_rate ?: ($source->salesOrder?->exchange_rate ?: 1)),
                    'in_source_currency' => $currencies->same($source->salesOrder?->currency_code, $this->input('currency.code')),
                ];
            }
        }
        $billedValues = $resolver->billedValues(SalesInvoiceItem::class, 'salesInvoice', 'sales_order_item_id', $sourceInfo);
        $lineFactors  = ItemUnit::whereIn('item_units.id', collect($rows)->pluck('unit.id')->filter()->unique()->values())
            ->pluck('item_units.conversion_factor', 'item_units.id');

        foreach ($groupedRows as $sourceId => $sourceRows) {
            $source = $sourceItems->get($sourceId);
            if (! $source) {
                continue;
            }

            // Kuantitas dibandingkan dalam satuan baris SO, satuan `billed_quantity`.
            $requestedQuantity = (float) $sourceRows->sum(fn ($row) => (float) $row['quantity']
                * (float) ($lineFactors[$row['unit']['id'] ?? ''] ?? $source->conversion_factor ?: 1)) / (float) ($source->conversion_factor ?: 1);
            $inSourceCurrency = $sourceInfo[$sourceId]['in_source_currency'];
            $requestedValue   = (float) $sourceRows->keys()->sum(fn ($rowIndex) => $netValues[$rowIndex] * ($inSourceCurrency ? 1 : $exchangeRate));
            $sourceValue      = $inSourceCurrency
                ? (float) $source->basic_amount - (float) $source->discount_amount
                : (float) $source->basic_amount_base_currency;
            $alreadyBilledValue = (float) ($billedValues[$sourceId] ?? 0);
            $index              = $sourceRows->keys()->first();
            // Sewa ditagih per periode: batas kuantitas berlaku per faktur, batas nilai tidak (periode dijaga saat submit/approve).
            $isRent         = (bool) $source->salesOrder?->is_rent;
            $billedQuantity = $isRent ? 0.0 : (float) $source->billed_quantity;

            if ($calculator->exceeds($requestedQuantity, (float) $source->quantity, $billedQuantity, $tolerance)) {
                $validator->errors()->add("items.{$index}.quantity", __('finances/salesInvoice.validation.over_billing_tolerance_exceeded', [
                    'remaining' => max(0, (float) $source->quantity - $billedQuantity),
                    'tolerance' => $tolerance,
                ]));
            }

            if (! $isRent && $calculator->exceedsValue($requestedValue, $sourceValue, $alreadyBilledValue, $tolerance)) {
                $validator->errors()->add("items.{$index}.price", __('finances/salesInvoice.validation.over_billing_value_tolerance_exceeded', [
                    'remaining' => round(max(0, $sourceValue - $alreadyBilledValue), 2),
                    'tolerance' => $tolerance,
                ]));
            }
        }
    }

    /** @param array<int|string,mixed> $rows */
    private function validateRateChanges(Validator $validator, array $rows): void {
        $action = SalesSetting::current()->rate_change_action;
        if ($action === 'none') {
            return;
        }

        $groupedRows = collect($rows)
            ->filter(fn ($row) => filled($row['sales_order_item']['id'] ?? null))
            ->groupBy('sales_order_item.id');
        $sourceItems = $groupedRows->isEmpty()
            ? collect()
            : SalesOrderItem::query()
                ->with('salesOrder:id,exchange_rate,currency_code,is_rent')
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
                $documentRate   = (float) ($row['price'] ?? $source->price);
                $documentFactor = (float) ($unitFactors[$row['unit']['id'] ?? ''] ?? $source->conversion_factor ?: 1);
                if ($source->salesOrder?->is_rent) {
                    // Nilai tak sah sudah ditolak aturan `date`; di sini cukup dilewati.
                    $day          = fn (mixed $value) => \is_string($value) && strtotime($value) !== false ? Carbon::parse($value) : null;
                    $documentRate = app(RentalDurationService::class)->impliedMonthlyRate(
                        $source,
                        $documentRate,
                        (int) ($row['rental_duration_days'] ?? 0),
                        $day($row['rental_billed_from'] ?? null),
                        $day($row['rental_billed_until'] ?? null) ?? $day($this->input('date')),
                    );
                }
                if (! $comparator->hasChanged(
                    (float) $source->price,
                    (float) ($source->salesOrder?->exchange_rate ?: 1),
                    (float) ($source->conversion_factor ?: 1),
                    $documentRate,
                    $exchangeRate,
                    $documentFactor,
                    $currencies->same($source->salesOrder?->currency_code, $this->input('currency.code')),
                )) {
                    continue;
                }

                $message = __('finances/salesInvoice.validation.rate_changed', [
                    'source'   => $source->price,
                    'document' => $documentRate,
                ]);
                if ($action === 'stop') {
                    $validator->errors()->add("items.{$index}.price", $message);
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
     * Baris Asset: tanpa unit. Baris Asset dari SO harus cocok dengan asset baris SO;
     * baris Asset bebas dijual dan tidak dapat diretur.
     *
     * @param  array<string,mixed>  $row
     */
    private function validateAssetRow(Validator $validator, int|string $index, array $row, bool $hasSource, string $assetId, bool $isReturn): void {
        InputBounds::assertWholeAsset($validator, $index, $row['quantity'] ?? null);
        if (filled($row['unit']['id'] ?? null)) {
            $validator->errors()->add("items.{$index}.unit.id", __('finances/salesInvoice.asset_row_no_unit'));
        }

        if (! $hasSource) {
            if ($isReturn) {
                $validator->errors()->add("items.{$index}.asset.id", __('finances/salesInvoice.free_asset_cannot_be_returned'));
            }

            return;
        }

        if (filled($row['asset']['id'] ?? null) && $row['asset']['id'] !== $assetId) {
            $validator->errors()->add("items.{$index}.asset.id", __('asset/asset.item_mismatch'));
        }
    }

    /**
     * Id SO pemilik tiap baris SO (dari DB).
     *
     * @param  array<int|string,mixed>  $rows
     * @return array<int|string,?string>
     */
    private function sourceOrderOf(array $rows): array {
        $ids = array_values(array_filter(array_map(fn ($row) => $row['sales_order_item']['id'] ?? null, $rows)));
        $map = $ids === [] ? collect() : DB::table('sales_order_items')->whereIn('id', $ids)->pluck('sales_order_id', 'id');

        $owners = [];
        foreach ($rows as $index => $row) {
            $id = $row['sales_order_item']['id'] ?? null;
            if (filled($id)) {
                $owners[$index] = $map[$id] ?? null;
            }
        }

        return $owners;
    }

    /**
     * asset_id per baris SO, lewat SalesOrderItem yang dirujuk baris SI (baris
     * tanpa sumber SO tidak diisi).
     *
     * @param  array<int|string,mixed>  $rows
     * @return array<int|string,?string>
     */
    private function sourceAssetIdsOf(array $rows): array {
        $salesOrderItemIds = array_values(array_filter(array_map(
            fn ($row) => $row['sales_order_item']['id'] ?? null,
            $rows,
        )));

        $assetBySalesOrderItem = $salesOrderItemIds === []
            ? collect()
            : DB::table('sales_order_items')->whereIn('id', $salesOrderItemIds)->pluck('asset_id', 'id');

        return array_map(function ($row) use ($assetBySalesOrderItem) {
            $id = $row['sales_order_item']['id'] ?? null;

            return $id ? ($assetBySalesOrderItem[$id] ?? null) : null;
        }, $rows);
    }
}
