<?php

namespace App\Http\Requests\Inventory;

use App\Enums\FormStatus;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\ValidatesDerivedBranch;
use App\Http\Requests\Finances\Rules\ReturnAgainstItemRules;
use App\Http\Requests\Rules\CustomerBranchRules;
use App\Http\Requests\Rules\RowUnitRules;
use App\Http\Requests\Sales\Rules\OffSourceItemRules;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\ItemUnit;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\SalesSetting;
use App\Rules\ActiveItemVariant;
use App\Rules\AssetInBranch;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\UsableWarehouse;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Inventory\DeliveryNoteService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DeliveryNoteRequest extends BaseFormRequest {
    /** @var array<string, float>|null */
    private ?array $unitFactorCache = null;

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
     * Spec delivery-note-sales-invoice-off-source-items: satu `items[]`, tiap baris
     * punya salah satu dari tiga sumber -- baris SO/IO (`referenceable_id`), `item.id`
     * (ItemVariant bebas), atau `asset.id` (Asset bebas). Bila lebih dari satu,
     * prioritas baris SO > item > asset (sama dengan DeliveryNoteService).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'return_against'                 => ['nullable', 'array'],
            'return_against.id'              => ['nullable', new ExistsExcludingTrashed('delivery_notes')],
            'customer'                       => ['nullable', 'array'],
            'customer.id'                    => [Rule::requiredIf($this->input('reference_to.model') === SalesOrder::class), new ExistsExcludingTrashed('customers')],
            'customer_branch'                => ['required', 'array'],
            'customer_branch.id'             => ['required', new ExistsExcludingTrashed('branches'), ...$this->customerBranchRules()],
            'reference_to'                   => ['required', 'array'],
            'reference_to.id'                => ['required', 'string', new ExistsExcludingTrashed('permissions')],
            'reference_to.*'                 => ['nullable'],
            'referenceable_id'               => ['required', 'string'],
            'referenceable_type'             => ['required', Rule::in([SalesOrder::class, InternalOrder::class])],
            'delivery_date'                  => ['required', 'date', ...InputBounds::DATE],
            'items'                          => ['required', 'array', 'min:1'],
            'items.*'                        => ['required', 'array', 'min:1'],
            'items.*.id'                     => ['required', 'string'],
            'items.*.source_warehouse.id'    => ['nullable', new UsableWarehouse],
            'items.*.referenceable_id'       => ['nullable', 'string', 'required_without_all:items.*.item.id,items.*.asset.id'],
            'items.*.referenceable_type'     => ['nullable', 'required_with:items.*.referenceable_id', Rule::in([SalesOrderItem::class, InternalOrderItem::class])],
            'items.*.item.id'                => ['nullable', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('deliveryNote')?->items()->pluck('item_id')->all() ?? [])],
            'items.*.item.*'                 => ['nullable'],
            'items.*.asset.id'               => ['nullable', new ExistsExcludingTrashed('assets')],
            'items.*.asset.*'                => ['nullable'],
            'items.*.description'            => ['nullable', 'string', 'max:16000'],
            'items.*.quantity'               => ['required', 'numeric', 'min:0.0001', InputBounds::QUANTITY],
            'items.*.unit.id'                => ['nullable', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'                 => ['nullable'],
            'items.*.return_against_item.id' => ['nullable', new ExistsExcludingTrashed('delivery_note_items')],
        ];
    }

    /** Delivery Note penjualan: cabang pelanggan milik pelanggannya (W5A-18); Internal Order: cabang perusahaan aktif (K-b5). */
    private function customerBranchRules(): array {
        $deliveryNotes = [$this->route('deliveryNote')?->id, $this->input('return_against.id')];

        return $this->input('referenceable_type') === SalesOrder::class
            ? CustomerBranchRules::make($this->input('customer.id'), $this->input('customer_branch.id'), [
                'delivery_notes' => $deliveryNotes,
                'sales_orders'   => [$this->input('referenceable_id')],
            ])
            : CustomerBranchRules::company($this->input('customer_branch.id'), ['delivery_notes' => $deliveryNotes]);
    }

    public function withValidator(Validator $validator): void {
        $this->validateDerivedBranch($validator, 'forDeliveryNote');
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateSourceOrder($validator);
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $rows      = (array) $this->input('items', []);
            $assetIds  = $this->sourceAssetIdsOf($rows);
            $isReturn  = filled($this->input('return_against.id'));
            $rentables = $this->nonRentableAssetIds($rows, $assetIds);
            $rentRows  = $this->rentSourceRows($rows);
            $freeRows  = [];
            $freeAsset = [];

            foreach ($rows as $index => $row) {
                $hasSource = filled($row['referenceable_id'] ?? null);
                $assetId   = $hasSource ? ($assetIds[$index] ?? null) : ($row['asset']['id'] ?? null);
                $isAsset   = filled($assetId) && ($hasSource || blank($row['item']['id'] ?? null));

                if (! $hasSource) {
                    $freeRows[] = $index;
                    if ($isAsset) {
                        $freeAsset[$index] = $assetId;
                    }
                }

                if ($isAsset && $isReturn && $hasSource && ! isset($rentRows[$index])) {
                    // Retur hanya mengembalikan aset sewa; penjualan aset dibalik dengan membatalkan Delivery Note-nya.
                    $validator->errors()->add("items.{$index}.asset.id", __('inventory/deliveryNote.sold_asset_cannot_be_returned'));
                } elseif ($isAsset) {
                    $this->validateAssetRow($validator, $index, $row, $hasSource, $assetId, $isReturn, $rentables, $isReturn || isset($rentRows[$index]));
                } else {
                    $this->validateItemRow($validator, $index, $row);
                }
            }

            $this->validateAssetServiceConsumedItemQuantity($validator);

            // Baris di luar SO/IO: izin khusus, Asset aktif dan belum ada di DN submitted lain;
            // baris sumber harus milik header.
            OffSourceItemRules::validatePermission($validator, $this, DeliveryNote::class, $freeRows);
            OffSourceItemRules::validateFreeAssets($validator, $freeAsset, 'delivery_note_items', 'delivery_notes', 'delivery_note_id', new AssetInBranch($this->route('deliveryNote')?->items()->pluck('asset_id')->all() ?? []));
            OffSourceItemRules::validateSourceBelongsToHeader($validator, $this->sourceOwnersOf($rows), $this->input('referenceable_id'), 'referenceable_id');
            if (! $isReturn) {
                $this->validateRowUnits($validator, $rows);
            }
            $this->validateSalesOrderDeliveryTolerance($validator, $rows, $isReturn, $rentRows);
            $this->validateReturnRows($validator, $rows, $assetIds, $rentRows);
        });
    }

    /** @param  array<int|string, array<string,mixed>>  $rows */
    private function validateRowUnits(Validator $validator, array $rows): void {
        $sources = [];
        foreach ([SalesOrderItem::class, InternalOrderItem::class] as $class) {
            $ids             = collect($rows)->where('referenceable_type', $class)->pluck('referenceable_id')->filter()->all();
            $sources[$class] = $ids === [] ? collect() : $class::query()->whereKey($ids)->pluck('item_id', 'id');
            $sources[$class] = collect(array_change_key_case($sources[$class]->all()));
        }
        RowUnitRules::validate($validator, array_map(static fn (array $row): array => [
            ($sources[$row['referenceable_type'] ?? ''] ?? collect())[strtolower((string) ($row['referenceable_id'] ?? ''))] ?? data_get($row, 'item.id'),
            filled(data_get($row, 'asset.id')) ? null : data_get($row, 'unit.id'),
        ], $rows));
    }

    /**
     * Pesanan sumber harus aktif, dan Sales Order harus milik pelanggan yang sama. Retur dinilai lewat dokumen asalnya.
     */
    private function validateSourceOrder(Validator $validator): void {
        if (filled($this->input('return_against.id'))) {
            return;
        }

        $isSalesOrder = $this->input('referenceable_type') === SalesOrder::class;
        if ($isSalesOrder && SourceDocumentGuard::hasCompletedOrder('sales_orders', [(string) $this->input('referenceable_id')])) {
            $validator->errors()->add('referenceable_id', __('core/errors.source_completed'));
        }
        $problem = SourceDocumentGuard::problem(
            $isSalesOrder ? 'sales_orders' : 'internal_orders',
            $this->input('referenceable_id'),
            $isSalesOrder ? 'customer_id' : null,
            $this->input('customer.id'),
        );
        if ($problem === 'inactive') {
            $validator->errors()->add('referenceable_id', __('inventory/deliveryNote.source_order_not_active'));
        } elseif ($problem === 'other_party') {
            $validator->errors()->add('customer.id', __('inventory/deliveryNote.source_order_other_customer'));
        }
    }

    /**
     * Retur: tiap baris barang menunjuk baris Delivery Note asal (barang dan satuan sama) dan jumlahnya tidak melebihi sisa
     * yang dapat diretur. Baris sewa aset ikut aturan yang sama per baris asal (V-36); baris asset lain dilewati.
     * Pemeriksaan diulang saat approve di bawah kunci (`DeliveryNoteService::onApproved`).
     *
     * @param  array<int|string, array<string,mixed>>  $rows
     * @param  array<int|string, ?string>  $assetIds
     * @param  array<int|string, true>  $rentRows
     */
    private function validateReturnRows(Validator $validator, array $rows, array $assetIds, array $rentRows): void {
        $returnAgainstId = $this->input('return_against.id');
        if (blank($returnAgainstId)) {
            return;
        }

        $origin = DB::table('delivery_notes')->where('id', (string) $returnAgainstId)->whereNull('deleted_at')->first(['status', 'return_against_id']);
        $status = \is_string($origin?->status) ? (array) json_decode($origin->status, true) : [];
        if ($origin === null || $origin->return_against_id !== null || ! \in_array(FormStatus::DELIVERED->value, $status, true) || \in_array(FormStatus::CANCELED->value, $status, true)) {
            $validator->errors()->add('return_against.id', __('inventory/deliveryNote.return_origin_not_returnable'));

            return;
        }

        // Retur baris jasa Asset Service ditolak: pembatalannya juga tidak membalik baris itu. Sumbernya dibaca dari
        // baris asal, karena isian baris retur tidak selalu membawanya.
        $originIds      = collect($rows)->map(fn ($row) => data_get($row, 'return_against_item.id'))->filter(fn ($id) => \is_string($id))->all();
        $origins        = DB::table('delivery_note_items')->whereIn('id', $originIds)->get(['id', 'referenceable_type', 'referenceable_id']);
        $serviceOrigins = [];
        foreach ([SalesOrderItem::class, InternalOrderItem::class] as $class) {
            $ofClass = $origins->where('referenceable_type', $class);
            if ($ofClass->isEmpty()) {
                continue;
            }
            $services = array_change_key_case($class::query()->whereKey($ofClass->pluck('referenceable_id')->all())->where('referenceable_type', AssetService::class)->pluck('id', 'id')->all());
            foreach ($ofClass as $origin) {
                if (isset($services[strtolower((string) $origin->referenceable_id)])) {
                    $serviceOrigins[strtolower((string) $origin->id)] = true;
                }
            }
        }

        $itemRows = [];
        foreach ($rows as $index => $row) {
            if (isset($serviceOrigins[strtolower((string) data_get($row, 'return_against_item.id'))])) {
                $validator->errors()->add("items.{$index}.return_against_item", __('inventory/deliveryNote.service_line_cannot_be_returned'));

                continue;
            }
            $isAsset = filled($assetIds[$index] ?? null) || (blank($row['referenceable_id'] ?? null) && blank($row['item']['id'] ?? null));
            if ($isAsset && ! isset($rentRows[$index])) {
                continue;
            }
            if ($isAsset) {
                // Aset asal dicocokkan lewat `asset_id` (dari baris SO, bukan kiriman klien).
                $row['asset_id'] = $assetIds[$index] ?? null;
                unset($row['item'], $row['unit']);
            }

            $row['return_against_item_id'] = $row['return_against_item']['id'] ?? null;
            $itemRows[$index]              = $row;
        }

        ReturnAgainstItemRules::validate($validator, $itemRows, (string) $returnAgainstId, 'delivery_note_items', 'delivery_note_id', '', ['unit.id' => 'item_unit_id', 'asset_id' => 'asset_id', 'referenceable_id' => 'referenceable_id']);
    }

    /**
     * Toleransi pengiriman berlaku untuk baris Sales Order dan Internal Order (semua jenis baris);
     * batas keras consumed item (validateAssetServiceConsumedItemQuantity) berjalan terpisah.
     *
     * @param  array<int|string, array<string,mixed>>  $rows
     * @param  array<int|string, true>  $rentRows
     */
    private function validateSalesOrderDeliveryTolerance(Validator $validator, array $rows, bool $isReturn, array $rentRows): void {
        // Toleransi kosong = tidak boleh lebih dari sisa pesanan.
        $configured = SalesSetting::current()->over_delivery_tolerance_percent;
        $tolerance  = $configured ?? 0;
        if ($isReturn) {
            return;
        }
        // Baris sewa tanpa toleransi tidak dibatasi (lihat `DeliveryNoteService::overDeliveryErrors()`).
        if ($configured === null) {
            $rows = array_diff_key($rows, $rentRows);
        }

        $calculator = app(ToleranceCalculator::class);
        $factors    = $this->unitFactors();
        foreach ([SalesOrderItem::class, InternalOrderItem::class] as $sourceClass) {
            $groups = collect($rows)
                ->filter(fn (array $row): bool => ($row['referenceable_type'] ?? null) === $sourceClass && filled($row['referenceable_id'] ?? null))
                ->groupBy('referenceable_id', true);
            if ($groups->isEmpty()) {
                continue;
            }

            $sourceItems = $sourceClass::whereIn('id', $groups->keys())->get()->keyBy('id');
            foreach ($groups as $sourceId => $sourceRows) {
                $source = $sourceItems->get($sourceId);
                if (! $source) {
                    continue;
                }
                // Dibandingkan dalam satuan baris pesanan.
                $requested = (float) $sourceRows->sum(fn (array $row): float => (float) ($row['quantity'] ?? 0) * ($factors[$row['unit']['id'] ?? ''] ?? 1.0) / (float) ($source->conversion_factor ?: 1));
                $index     = $sourceRows->keys()->first();
                // Baris sewa: yang dihitung unit yang sedang di luar (lihat `DeliveryNoteService::overDeliveryErrors()`).
                $used = isset($rentRows[$index]) && filled($source->asset_id)
                    ? app(DeliveryNoteService::class)->rentedOutQuantity($source, $this->route('deliveryNote')?->id)
                    : (float) $source->delivered_quantity;
                if (! $calculator->exceeds($requested, (float) $source->quantity, $used, $tolerance)) {
                    continue;
                }

                $validator->errors()->add("items.{$index}.quantity", __('inventory/deliveryNote.over_delivery_tolerance_exceeded', [
                    'remaining' => max(0, (float) $source->quantity - $used),
                    'limit'     => $calculator->allowed((float) $source->quantity, $used, $tolerance),
                ]));
            }
        }
    }

    /**
     * Baris ItemVariant (dari SO/IO maupun bebas): gudang asal dan unit wajib.
     *
     * @param  array<string,mixed>  $row
     */
    private function validateItemRow(Validator $validator, int|string $index, array $row): void {
        if (blank($row['source_warehouse']['id'] ?? null)) {
            $validator->errors()->add("items.{$index}.source_warehouse.id", __('validation.required', ['attribute' => 'source warehouse']));
        }
        if (blank($row['unit']['id'] ?? null)) {
            $validator->errors()->add("items.{$index}.unit.id", __('validation.required', ['attribute' => 'unit']));
        }
    }

    /**
     * Baris Asset: tanpa unit/gudang. Baris Asset dari SO harus cocok dengan asset
     * baris SO dan rentable (alur sewa); baris Asset bebas dijual -- tidak wajib
     * rentable dan tidak boleh diretur.
     *
     * @param  array<string,mixed>  $row
     * @param  array<string,bool>  $nonRentable
     * @param  bool  $mustBeRentable  alur sewa (SO rental atau retur); SO penjualan biasa tidak wajib
     */
    private function validateAssetRow(Validator $validator, int|string $index, array $row, bool $hasSource, string $assetId, bool $isReturn, array $nonRentable, bool $mustBeRentable): void {
        InputBounds::assertWholeAsset($validator, $index, $row['quantity'] ?? null);
        foreach (['unit.id' => $row['unit']['id'] ?? null, 'source_warehouse.id' => $row['source_warehouse']['id'] ?? null] as $field => $value) {
            if (filled($value)) {
                $validator->errors()->add("items.{$index}.{$field}", __('inventory/deliveryNote.asset_row_no_unit_warehouse'));
            }
        }

        if (! $hasSource) {
            if ($isReturn) {
                $validator->errors()->add("items.{$index}.asset.id", __('inventory/deliveryNote.free_asset_cannot_be_returned'));
            }

            return;
        }

        if (($row['asset']['id'] ?? null) !== null && $row['asset']['id'] !== $assetId) {
            $validator->errors()->add("items.{$index}.asset.id", __('asset/asset.item_mismatch'));
        }
        if ($mustBeRentable && isset($nonRentable[$assetId])) {
            $validator->errors()->add("items.{$index}.asset.id", __('asset/asset.asset_not_rentable'));
        }
    }

    /**
     * asset_id per baris SO, lewat SalesOrderItem yang dirujuk (baris tanpa
     * sumber SO tidak diisi).
     *
     * @param  array<int|string,mixed>  $rows
     * @return array<int|string,?string>
     */
    private function sourceAssetIdsOf(array $rows): array {
        $ids = array_values(array_filter(array_map(
            fn ($row) => ($row['referenceable_type'] ?? null) === SalesOrderItem::class
                ? ($row['referenceable_id'] ?? null)
                : null,
            $rows,
        )));
        $assetBySource = $ids === [] ? collect() : DB::table('sales_order_items')->whereIn('id', $ids)->pluck('asset_id', 'id');

        return array_map(
            fn ($row) => ($row['referenceable_type'] ?? null) === SalesOrderItem::class
                ? ($assetBySource[$row['referenceable_id'] ?? ''] ?? null)
                : null,
            $rows,
        );
    }

    /**
     * Id dokumen pemilik tiap baris sumber (SO/IO) dari DB; baris yang tipenya tidak cocok
     * dengan tipe header diberi penanda agar ditolak.
     *
     * @param  array<int|string,mixed>  $rows
     * @return array<int|string,?string>
     */
    private function sourceOwnersOf(array $rows): array {
        $expected = [
            SalesOrder::class    => SalesOrderItem::class,
            InternalOrder::class => InternalOrderItem::class,
        ][$this->input('referenceable_type')] ?? null;

        $owners = [];
        foreach ($rows as $index => $row) {
            $type = $row['referenceable_type'] ?? null;
            $id   = $row['referenceable_id'] ?? null;
            if (blank($id)) {
                continue;
            }
            if ($type !== $expected) {
                $owners[$index] = '__type_mismatch__';

                continue;
            }
            // Id yang tidak ada dianggap bukan milik header.
            $owners[$index] = ($type === SalesOrderItem::class
                ? DB::table('sales_order_items')->where('id', $id)->value('sales_order_id')
                : DB::table('internal_order_items')->where('id', $id)->value('internal_order_id')) ?? '';
        }

        return $owners;
    }

    /**
     * Index baris yang bersumber SalesOrderItem milik SO rental (`is_rent`).
     *
     * @param  array<int|string,mixed>  $rows
     * @return array<int|string,true>
     */
    private function rentSourceRows(array $rows): array {
        $ids = array_values(array_filter(array_map(
            fn ($row) => ($row['referenceable_type'] ?? null) === SalesOrderItem::class ? ($row['referenceable_id'] ?? null) : null,
            $rows,
        )));
        if ($ids === []) {
            return [];
        }
        $rentItemIds = DB::table('sales_order_items as soi')
            ->join('sales_orders as so', 'so.id', '=', 'soi.sales_order_id')
            ->whereIn('soi.id', $ids)
            ->where('so.is_rent', true)
            ->pluck('soi.id')->flip();

        $result = [];
        foreach ($rows as $index => $row) {
            if (($row['referenceable_type'] ?? null) === SalesOrderItem::class && $rentItemIds->has($row['referenceable_id'] ?? '')) {
                $result[$index] = true;
            }
        }

        return $result;
    }

    /**
     * Id Asset (dari baris SO) yang tidak rentable, untuk validasi alur sewa.
     *
     * @param  array<int|string,mixed>  $rows
     * @param  array<int|string,?string>  $assetIds
     * @return array<string,bool>
     */
    private function nonRentableAssetIds(array $rows, array $assetIds): array {
        $ids = array_values(array_unique(array_filter($assetIds)));
        if ($ids === []) {
            return [];
        }

        return DB::table('assets')->whereIn('id', $ids)->where('is_rentable', false)
            ->pluck('id')->flip()->map(fn () => true)->all();
    }

    /**
     * Requirement 8.1, spec asset-service-billing; Requirement 3.4, spec
     * asset-service-internal-order: baris DeliveryNoteItem yang SalesOrderItem
     * ATAU InternalOrderItem asalnya referenceable ke AssetServiceConsumedItem
     * tidak boleh mengambil quantity melebihi part yang sebenarnya dipakai.
     */
    private function validateAssetServiceConsumedItemQuantity(Validator $validator): void {
        $rows    = array_filter((array) $this->input('items', []), fn ($row): bool => \in_array($row['referenceable_type'] ?? null, [SalesOrderItem::class, InternalOrderItem::class], true));
        $sources = [];
        foreach ([SalesOrderItem::class, InternalOrderItem::class] as $sourceClass) {
            $ids = collect($rows)->where('referenceable_type', $sourceClass)->pluck('referenceable_id')->filter()->all();
            foreach ($ids === [] ? [] : $sourceClass::whereIn('id', $ids)->where('referenceable_type', AssetServiceConsumedItem::class)->with('referenceable')->get() as $source) {
                $sources[$source->id] = $source->referenceable;
            }
        }
        if (array_filter($sources) === []) {
            return;
        }

        $factors         = $this->unitFactors();
        $consumedFactors = ItemUnit::whereIn('item_units.id', collect($sources)->filter()->pluck('item_unit_id')->filter()->all())
            ->get()->pluck('conversion_factor', 'id');
        foreach ($rows as $index => $item) {
            $consumedItem = $sources[$item['referenceable_id'] ?? ''] ?? null;
            if (! $consumedItem) {
                continue;
            }

            $factor         = $factors[$item['unit']['id'] ?? ''] ?? 1.0;
            $consumedFactor = (float) ($consumedFactors[$consumedItem->item_unit_id] ?? 1) ?: 1.0;
            if (round((float) ($item['quantity'] ?? 0) * $factor / $consumedFactor - (float) $consumedItem->quantity, 4) > 0) {
                $validator->errors()->add(
                    "items.{$index}.quantity",
                    __('asset/service.consumed_item_quantity_exceeded'),
                );
            }
        }
    }

    /**
     * Dimuat sekali untuk semua baris permintaan.
     *
     * @return array<string, float> faktor konversi per id ItemUnit
     */
    private function unitFactors(): array {
        if ($this->unitFactorCache === null) {
            $ids = array_values(array_filter(array_map(fn ($row) => $row['unit']['id'] ?? null, (array) $this->input('items', []))));

            $this->unitFactorCache = $ids === [] ? [] : ItemUnit::whereIn('item_units.id', $ids)->get()
                ->mapWithKeys(fn (ItemUnit $unit): array => [$unit->id => (float) ($unit->conversion_factor ?: 1)])->all();
        }

        return $this->unitFactorCache;
    }
}
