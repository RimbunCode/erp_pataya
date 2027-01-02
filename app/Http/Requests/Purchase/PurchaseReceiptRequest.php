<?php

namespace App\Http\Requests\Purchase;

use App\Enums\FormStatus;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Concerns\ValidatesDerivedBranch;
use App\Http\Requests\Finances\Rules\ReturnAgainstItemRules;
use App\Http\Requests\Inventory\InputBounds;
use App\Http\Requests\Rules\RowUnitRules;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseSetting;
use App\Rules\ActiveItemVariant;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\UsableWarehouse;
use App\Services\Core\Setting\ToleranceCalculator;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Purchase\PurchaseReceiptToleranceGuard;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

class PurchaseReceiptRequest extends BaseFormRequest {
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
     * Setiap baris item adalah salah satu dari (spec purchase-receipt-off-po-items):
     *  - normal: `purchase_order_item_id`
     *  - menggantikan PO Item X: `item.id` + `replaces_purchase_order_item_id` + `replaced_quantity`
     *  - berdiri sendiri: `item.id` saja
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array {
        return [
            'return_against.id'                       => ['nullable', new ExistsExcludingTrashed('purchase_receipts')],
            'date'                                    => ['required', 'date', ...InputBounds::DATE],
            'purchase_order.id'                       => ['required', new ExistsExcludingTrashed('purchase_orders')],
            'supplier.id'                             => ['required', new ExistsExcludingTrashed('suppliers')],
            'external_note'                           => ['nullable', 'string'],
            'items'                                   => ['required', 'array', 'min:1'],
            'items.*.id'                              => ['required', 'string'],
            'items.*.return_against_item_id'          => ['nullable', new ExistsExcludingTrashed('purchase_receipt_items')],
            'items.*.purchase_order_item_id'          => ['nullable', 'required_without:items.*.item.id', new ExistsExcludingTrashed('purchase_order_items')],
            'items.*.item.id'                         => ['nullable', 'required_without:items.*.purchase_order_item_id', new ExistsExcludingTrashed('item_variants'), new ActiveItemVariant($this->route('purchaseReceipt')?->items()->pluck('item_id')->all() ?? [])],
            'items.*.item.*'                          => ['nullable'],
            'items.*.replaces_purchase_order_item_id' => ['nullable', new ExistsExcludingTrashed('purchase_order_items')],
            'items.*.replaced_quantity'               => ['nullable', 'numeric', 'gt:0', InputBounds::QUANTITY],
            'items.*.quantity'                        => ['required', 'numeric', 'min:0', InputBounds::QUANTITY],
            'items.*.unit.id'                         => ['required', new ExistsExcludingTrashed('item_units')],
            'items.*.unit.*'                          => ['nullable'],
            'items.*.target_warehouse.id'             => ['nullable', 'required_without:items.*.purchase_order_item_id', new UsableWarehouse],
            'items.*.description'                     => ['nullable', 'string'],
        ];
    }

    /**
     * Baris retur mewarisi baris PO dan gudang baris penerimaan asalnya bila tidak dikirim. Substitusi dibaca dari baris
     * asal (`reverseSubstitution`), jadi isiannya pada retur diabaikan.
     */
    protected function prepareForValidation(): void {
        parent::prepareForValidation();
        $items = $this->input('items');
        if (! \is_array($items) || blank($this->input('return_against.id'))) {
            return;
        }

        foreach ($items as $index => $row) {
            if (\is_array($row)) {
                unset($items[$index]['replaces_purchase_order_item_id'], $items[$index]['replaced_quantity']);
            }
        }

        $this->merge(['items' => ReturnAgainstItemRules::inheritLinks($items, $this->input('return_against.id'), 'purchase_receipt_items', 'purchase_receipt_id', [
            'purchase_order_item_id' => 'purchase_order_item_id',
            'target_warehouse.id'    => 'target_warehouse_id',
        ])]);
    }

    public function withValidator(Validator $validator): void {
        $this->validateDerivedBranch($validator, 'forPurchaseReceipt');
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // Retur memakai baris receipt asal (return_against_item_id): aturan
            // substitusi/sisa PO Item hanya untuk receipt biasa. Yang berlaku untuk retur: baris menunjuk baris
            // receipt yang diretur (satuan sama) dan jumlahnya tidak melebihi sisa yang dapat diretur.
            if ($this->input('return_against.id')) {
                $origin = DB::table('purchase_receipts')->where('id', (string) $this->input('return_against.id'))->whereNull('deleted_at')->first(['status', 'return_against_id', 'purchase_order_id', 'supplier_id']);
                $status = \is_string($origin?->status) ? (array) json_decode($origin->status, true) : [];
                if ($origin === null || $origin->return_against_id !== null || ! \in_array(FormStatus::RECEIVED->value, $status, true) || \in_array(FormStatus::CANCELED->value, $status, true)) {
                    $validator->errors()->add('return_against.id', __('purchase/purchaseReceipt.validation.return_origin_not_returnable'));

                    return;
                }

                foreach (['purchase_order' => 'purchase_order_id', 'supplier' => 'supplier_id'] as $field => $column) {
                    if ($origin->{$column} !== null && strcasecmp($origin->{$column}, (string) $this->input("{$field}.id")) !== 0) {
                        $validator->errors()->add("{$field}.id", __('purchase/purchaseReceipt.validation.return_header_mismatch'));
                    }
                }
                ReturnAgainstItemRules::validate($validator, (array) $this->input('items', []), (string) $this->input('return_against.id'), 'purchase_receipt_items', 'purchase_receipt_id', '', [
                    'unit.id'                => 'item_unit_id',
                    'purchase_order_item_id' => 'purchase_order_item_id',
                ]);
                $this->validateFixedAssetQuantities($validator);

                return;
            }

            ReturnAgainstItemRules::validate($validator, (array) $this->input('items', []), null, 'purchase_receipt_items', 'purchase_receipt_id');
            $this->validateSourceOrder($validator);
            $this->validateRowUnits($validator);
            $this->validateOffPoRows($validator);
            $this->validateFixedAssetQuantities($validator);
        });
    }

    private function validateRowUnits(Validator $validator): void {
        $rows    = (array) $this->input('items', []);
        $poItems = PurchaseOrderItem::query()->whereKey(collect($rows)->pluck('purchase_order_item_id')->filter()->all())->pluck('item_id', 'id')->all();
        $poItems = array_change_key_case($poItems);
        RowUnitRules::validate($validator, array_map(static fn (array $row): array => [
            $poItems[strtolower((string) ($row['purchase_order_item_id'] ?? ''))] ?? data_get($row, 'item.id'),
            data_get($row, 'unit.id'),
        ], $rows));
    }

    /**
     * PO sumber harus aktif dan milik pemasok yang sama, dan tiap baris PO yang dirujuk harus milik PO itu.
     */
    private function validateSourceOrder(Validator $validator): void {
        $purchaseOrderId = (string) $this->input('purchase_order.id');
        $problem         = SourceDocumentGuard::problem('purchase_orders', $purchaseOrderId, 'supplier_id', $this->input('supplier.id'));
        if ($problem === 'inactive') {
            $validator->errors()->add('purchase_order.id', __('purchase/purchaseReceipt.validation.source_order_not_active'));
        } elseif ($problem === 'other_party') {
            $validator->errors()->add('supplier.id', __('purchase/purchaseReceipt.validation.source_order_other_supplier'));
        }

        if (blank($this->input('return_against.id')) && SourceDocumentGuard::hasCompletedOrder('purchase_orders', [$purchaseOrderId])) {
            $validator->errors()->add('purchase_order.id', __('core/errors.source_completed'));
        }

        $rows   = (array) $this->input('items', []);
        $owners = PurchaseOrderItem::query()->whereKey(collect($rows)->pluck('purchase_order_item_id')->filter()->all())->pluck('purchase_order_id', 'id')->all();
        $owners = array_change_key_case($owners);
        foreach ($rows as $index => $row) {
            $owner = $owners[strtolower((string) ($row['purchase_order_item_id'] ?? ''))] ?? null;
            if ($owner !== null && strcasecmp($owner, $purchaseOrderId) !== 0) {
                $validator->errors()->add("items.{$index}.purchase_order_item_id", __('purchase/purchaseReceipt.validation.line_of_other_order'));
            }
        }
    }

    /**
     * Barang aset wajib berkuantitas bilangan bulat (keputusan pemilik produk 24 Desember 2026). Kuantitas 0 tetap boleh:
     * barang pada baris PO yang tidak datang. Barangnya dibaca dari baris PO bila ada, sama dengan saat disimpan. Retur atas
     * baris lama berkuantitas pecahan tetap boleh, sama dengan retur faktur.
     */
    private function validateFixedAssetQuantities(Validator $validator): void {
        $rows    = array_filter((array) $this->input('items', []), static fn (mixed $row): bool => (float) data_get($row, 'quantity') !== 0.0);
        $origins = DB::table('purchase_receipt_items')->whereIn('id', collect($rows)->pluck('return_against_item_id')->filter(fn ($id): bool => \is_string($id))->all())->pluck('quantity', 'id')->all();
        $rows    = array_filter($rows, static function (mixed $row) use ($origins): bool {
            $origin = $origins[(string) data_get($row, 'return_against_item_id')] ?? null;

            return $origin === null || floor((float) $origin) === (float) $origin;
        });
        $poItems = PurchaseOrderItem::query()->whereKey(collect($rows)->pluck('purchase_order_item_id')->filter()->all())->get(['id', 'item_id'])->keyBy(fn (PurchaseOrderItem $line): string => strtolower($line->id));

        InputBounds::assertWholeFixedAssets($validator, array_map(static function (array $row) use ($poItems): array {
            $poItemId = strtolower((string) ($row['purchase_order_item_id'] ?? ''));

            return ['quantity' => $row['quantity'], 'item' => ['id' => $poItemId !== '' ? $poItems->get($poItemId)?->item_id : data_get($row, 'item.id')]];
        }, $rows));
    }

    /**
     * Aturan lintas-baris baris di luar PO: substitusi hanya bersama `item.id`,
     * X milik PO yang sama, Y bukan item PO, dan jumlah `replaced_quantity` per X
     * tidak melebihi sisa X. Dicek ulang di bawah lock saat approve
     * (PurchaseReceiptService::onApproved).
     */
    private function validateOffPoRows(Validator $validator): void {
        $purchaseOrderId = $this->input('purchase_order.id');
        $items           = (array) $this->input('items', []);

        $replacedIds = collect($items)->pluck('replaces_purchase_order_item_id')->filter()->unique()->all();
        $replaced    = PurchaseOrderItem::with('item')->whereIn('id', $replacedIds)->get()->keyBy('id');
        $variants    = ItemVariant::query()->whereKey(collect($items)->pluck('item.id')->filter()->unique()->all())->get()->keyBy(fn (ItemVariant $variant): string => strtolower($variant->id));
        $poItemIds   = PurchaseOrderItem::where('purchase_order_id', $purchaseOrderId)->pluck('item_id')->all();
        // Toleransi kosong = tidak boleh lebih dari pesanan.
        $tolerance  = PurchaseSetting::current()->over_receipt_tolerance_percent ?? 0.0;
        $calculator = app(ToleranceCalculator::class);

        $replacedSum     = [];
        $replacedFlagged = [];
        foreach ($items as $index => $item) {
            $replacesId = $item['replaces_purchase_order_item_id'] ?? null;
            $itemId     = data_get($item, 'item.id');
            $poItemId   = $item['purchase_order_item_id'] ?? null;

            if ($itemId && ! $poItemId && \in_array($itemId, $poItemIds, true)) {
                $validator->errors()->add("items.{$index}.item.id", __('purchase/purchaseReceipt.validation.item_already_in_po'));
            }

            if (! $replacesId) {
                continue;
            }

            if ($poItemId || ! $itemId) {
                $validator->errors()->add("items.{$index}.replaces_purchase_order_item_id", __('purchase/purchaseReceipt.validation.replaces_requires_item'));

                continue;
            }
            if (empty($item['replaced_quantity'])) {
                $validator->errors()->add("items.{$index}.replaced_quantity", __('purchase/purchaseReceipt.validation.replaced_quantity_required'));

                continue;
            }
            if (($replaced[$replacesId]->purchase_order_id ?? null) !== $purchaseOrderId) {
                $validator->errors()->add("items.{$index}.replaces_purchase_order_item_id", __('purchase/purchaseReceipt.validation.replaces_other_po'));

                continue;
            }
            $variant = $variants->get(strtolower($itemId));
            if (! $replaced[$replacesId]->hasSameStockKind($variant)) {
                $validator->errors()->add("items.{$index}.item.id", __('purchase/purchaseReceipt.validation.replaced_other_stock_kind', ['item' => $variant?->code ?? $itemId]));

                continue;
            }

            $replacedSum[$replacesId] = ($replacedSum[$replacesId] ?? 0) + (float) $item['replaced_quantity'];
            $remaining                = $calculator->allowed(
                (float) $replaced[$replacesId]->quantity,
                (float) $replaced[$replacesId]->received_quantity,
                $tolerance,
            );
            if ($replacedSum[$replacesId] - $remaining > 0.0001) {
                $replacedFlagged[$replacesId] = true;
                $validator->errors()->add("items.{$index}.replaced_quantity", __('purchase/purchaseReceipt.validation.replaced_exceeds_remaining', [
                    'quantity'  => $replacedSum[$replacesId],
                    'remaining' => $remaining,
                ]));
            }
        }

        $unitFactors = ItemUnit::query()
            ->whereIn('item_units.id', collect($items)->pluck('unit.id')->filter()->unique()->all())
            ->pluck('item_units.conversion_factor', 'item_units.id');
        $rows = [];
        foreach ($items as $index => $item) {
            $rows[$index] = [
                'purchase_order_item_id'          => $item['purchase_order_item_id'] ?? null,
                'quantity'                        => $item['quantity'] ?? 0,
                'conversion_factor'               => $unitFactors[data_get($item, 'unit.id')] ?? 1,
                'replaces_purchase_order_item_id' => $item['replaces_purchase_order_item_id'] ?? null,
                'replaced_quantity'               => $item['replaced_quantity'] ?? null,
            ];
        }

        // Kuantitas baris normal dan porsi yang digantikan baris pengganti dijumlahkan per
        // PO Item dalam satu batas. PO Item yang sudah ditolak pemeriksaan sisa di atas dilewati.
        $violations = app(PurchaseReceiptToleranceGuard::class)->violations($rows, $tolerance, $replacedFlagged);
        foreach ($violations as $violation) {
            $key = ($items[$violation['index']]['purchase_order_item_id'] ?? null) ? 'quantity' : 'replaced_quantity';
            $validator->errors()->add("items.{$violation['index']}.{$key}", __('purchase/purchaseReceipt.validation.over_receipt_tolerance_exceeded', [
                'remaining' => $violation['remaining'],
                'limit'     => $violation['limit'],
            ]));
        }
    }
}
