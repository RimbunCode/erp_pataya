<?php

namespace App\Http\Requests\Asset;

use App\Enums\FormStatus;
use App\Http\Requests\Inventory\InputBounds;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetLocation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Rules\ExistsExcludingTrashed;
use App\Rules\NotInactiveUser;
use App\Services\Asset\AssetPurchaseReturn;
use App\Services\Asset\AssetPurchaseValuation;
use App\Services\Asset\Depreciation\DepreciationMethodFactory;
use App\Services\Core\BranchAccess;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\Carbon;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AssetRequest extends FormRequest {
    /**
     * FE (Form.jsx) mengirim item/custodian/ownership sebagai objek relasi utuh
     * ({id, ...}), bukan `_id` flat -- normalisasi ke `_id` di sini SEBELUM
     * validasi jalan, supaya rule `item_id` (required) dan validator custom
     * (validateItemIsFixedAsset/validatePurchaseLinkConsistency, keduanya baca
     * $this->input('item_id')) melihat nilai yang sebenarnya dikirim FE. Sama
     * pola dengan AssetService::flattenRelationFields(), hanya dijalankan lebih
     * awal (pre-validation, bukan pre-save). `ownership` (morph) -> `ownership_id`.
     */
    protected function prepareForValidation(): void {
        foreach (['item', 'custodian', 'ownership', 'ownership_customer_branch'] as $field) {
            $idKey = "{$field}_id";
            if (! $this->filled($idKey) && $this->filled("{$field}.id")) {
                $this->merge([$idKey => $this->input("{$field}.id")]);
            }
        }

        // Isian opsional yang dikosongkan berarti 0; kolomnya NOT NULL.
        foreach (['additional_asset_cost', 'expected_value_after_useful_life', 'opening_accumulated_depreciation', 'opening_number_of_booked_depreciations'] as $field) {
            if ($this->exists($field) && $this->input($field) === null) {
                $this->merge([$field => 0]);
            }
        }
    }

    public function rules(): array {
        return [
            'asset_name'                       => ['required', 'string', 'max:255'],
            'asset_category.id'                => ['required', 'string', new ExistsExcludingTrashed('asset_categories')],
            'asset_category.*'                 => ['nullable'],
            'asset_location.id'                => ['required', 'string', new ExistsExcludingTrashed('asset_locations'), AssetLocation::inUserBranch()],
            'asset_location.*'                 => ['nullable'],
            'asset_type'                       => ['string', Rule::in(['existing_asset', 'composite_asset', 'composite_component'])],
            'item_id'                          => ['required', 'string', new ExistsExcludingTrashed('items')],
            'purchase_receipt_id'              => ['bail', 'nullable', 'string', $this->linkableDocument(...)],
            'purchase_invoice_id'              => ['bail', 'nullable', 'string', $this->linkableDocument(...)],
            'purchase_receipt_item_id'         => ['bail', 'nullable', 'string', $this->linkableDocument(...)],
            'purchase_invoice_item_id'         => ['bail', 'nullable', 'string', $this->linkableDocument(...)],
            'asset_quantity'                   => ['integer', 'min:1', InputBounds::QUANTITY],
            'is_rentable'                      => ['boolean'],
            'allow_bulk_quantity'              => ['boolean'],
            'ownership_type'                   => ['string', Rule::in(['company', 'supplier', 'customer'])],
            'ownership_id'                     => ['nullable', 'string'],
            'ownership_customer_branch_id'     => ['nullable', 'string'],
            'custodian_id'                     => ['nullable', 'string', new ExistsExcludingTrashed('users'), new NotInactiveUser([$this->route('asset')?->custodian_id])],
            'purchase_date'                    => ['nullable', 'date', ...InputBounds::DATE],
            'available_for_use_date'           => ['nullable', 'date', ...InputBounds::DATE],
            'net_purchase_amount'              => ['numeric', 'min:0', InputBounds::MONEY],
            'gross_purchase_amount'            => ['sometimes', 'required', 'numeric', 'min:0', InputBounds::MONEY],
            'additional_asset_cost'            => ['numeric', 'min:0', InputBounds::MONEY],
            'calculate_depreciation'           => ['boolean'],
            'is_depreciable'                   => ['nullable', 'boolean'],
            'depreciation_method'              => ['nullable', 'string', Rule::in(DepreciationMethodFactory::METHODS)],
            'frequency_of_depreciation'        => ['nullable', 'integer', 'min:0', 'max:1200'],
            'total_number_of_depreciations'    => ['nullable', 'integer', 'min:0', 'max:1200'],
            'opening_accumulated_depreciation' => ['numeric', 'min:0', InputBounds::MONEY],
            'manual_depreciation_amount'       => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],

            'opening_number_of_booked_depreciations' => ['integer', 'min:0', 'max:1200'],
            'next_depreciation_date'                 => ['nullable', 'date', ...InputBounds::DATE],
            'expected_value_after_useful_life'       => ['nullable', 'numeric', 'min:0', InputBounds::MONEY],
            'salvage_value_percentage'               => ['nullable', 'numeric', 'min:0', 'max:100'],
            'rate_of_depreciation'                   => ['nullable', 'numeric', 'min:0', 'max:100'],
            'daily_prorata_based'                    => ['boolean'],
            'maintenance_required'                   => ['boolean'],
            'insurance_policy_number'                => ['nullable', 'string', 'max:255'],
            'insurance_insurer'                      => ['nullable', 'string', 'max:255'],
            'insurance_insured_value'                => ['nullable', 'numeric', 'min:0', InputBounds::MONEY],
            'insurance_start_date'                   => ['nullable', 'date', ...InputBounds::DATE],
            'insurance_end_date'                     => ['nullable', 'date', ...InputBounds::DATE],
            'insurance_comprehensive'                => ['nullable', 'boolean'],
        ];
    }

    /**
     * Tautan pembelian baru atau yang diganti harus ke dokumen yang berlaku (bukan retur) di cabang yang boleh dipakai
     * pengguna (keputusan pemilik produk 31 Desember 2026). Id yang tidak ada dan semua penolakan berpesan sama.
     */
    private function linkableDocument(string $attribute, mixed $value, Closure $fail): void {
        if ($value === $this->route('asset')?->{$attribute}) {
            return;
        }

        $document = match ($attribute) {
            'purchase_receipt_id'      => PurchaseReceipt::withoutGlobalScope('branch')->find($value),
            'purchase_invoice_id'      => PurchaseInvoice::withoutGlobalScope('branch')->find($value),
            'purchase_receipt_item_id' => PurchaseReceipt::withoutGlobalScope('branch')->find(PurchaseReceiptItem::find($value)?->purchase_receipt_id),
            'purchase_invoice_item_id' => PurchaseInvoice::withoutGlobalScope('branch')->find(PurchaseInvoiceItem::find($value)?->purchase_invoice_id),
        };
        $user     = $this->user();
        $branchId = $document?->getAttribute($document->getBranchColumn());

        if (! $document || $document->return_against_id !== null
            || ! app(AssetPurchaseValuation::class)->isEffective($document->status)
            || ! (BranchAccess::isMainBranchUser($user) || ($branchId !== null && BranchAccess::canSwitchTo($user, $branchId)))) {
            $fail(__('validation.exists', ['attribute' => $attribute]));
        }
    }

    public function withValidator(Validator $validator): void {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateDateOrder($validator);
            $this->validateDepreciation($validator);
            $this->validateOwnershipExclusivity($validator);
            $this->validateRentableQuantity($validator);
            $this->validateItemIsFixedAsset($validator);
            $this->validatePurchaseLinkConsistency($validator);
        });
    }

    /**
     * Dibandingkan per hari bisnis: tanggal beli bisa disalin dari waktu dokumen penerimaan, jadi jamnya diabaikan.
     * Field yang tidak dikirim memakai nilai tersimpan.
     */
    private function validateDateOrder(Validator $validator): void {
        $periods = app(FiscalPeriodService::class);
        $day     = function (string $field) use ($periods): ?string {
            $value = $this->has($field) ? $this->input($field) : $this->route('asset')?->getAttribute($field);

            return $value ? $periods->businessDay(Carbon::parse($value)) : null;
        };

        foreach ([
            ['purchase_date', 'available_for_use_date', 'available_before_purchase'],
            ['insurance_start_date', 'insurance_end_date', 'insurance_ends_before_start'],
        ] as [$from, $to, $message]) {
            if ($day($from) && $day($to) && $day($to) < $day($from)) {
                $validator->errors()->add($to, __("asset/asset.{$message}"));
            }
        }
    }

    /** Field yang tidak dikirim memakai nilai tersimpan. */
    private function validateDepreciation(Validator $validator): void {
        $value = fn (string $field): mixed => $this->has($field) ? $this->input($field) : $this->route('asset')?->getAttribute($field);
        if (! filter_var($value('calculate_depreciation'), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $fail = fn (string $field, string $message) => $validator->errors()->add($field, __("asset/asset.{$message}"));

        foreach (['frequency_of_depreciation', 'total_number_of_depreciations'] as $field) {
            if ($value($field) !== null && (int) $value($field) < 1) {
                $fail($field, "{$field}_required");
            }
        }
        // Nilai perolehan 0 berarti belum diketahui (draft dari pembelian): nilai sisa dan akumulasi awal diperiksa saat
        // diajukan (`AssetService::submit`).
        $known       = (float) $value('gross_purchase_amount') > 0;
        $depreciable = (float) $value('gross_purchase_amount') + (float) $value('additional_asset_cost');
        $salvage     = (float) $value('expected_value_after_useful_life');
        if ($known && $salvage > $depreciable) {
            $fail('expected_value_after_useful_life', 'salvage_exceeds_cost');
        }
        $opening = (float) $value('opening_accumulated_depreciation');
        if ($known && $opening > 0 && $opening > $depreciable - $salvage) {
            $fail('opening_accumulated_depreciation', 'opening_exceeds_depreciable');
        }
        $booked = (int) $value('opening_number_of_booked_depreciations');
        if ($booked > 0 && $booked >= (int) $value('total_number_of_depreciations')) {
            $fail('opening_number_of_booked_depreciations', 'booked_exceeds_total');
        }
        if ($value('depreciation_method') === 'written_down_value' && (float) $value('rate_of_depreciation') <= 0) {
            $fail('rate_of_depreciation', 'rate_of_depreciation_required');
        }
        if ($value('depreciation_method') === 'manual' && (float) $value('manual_depreciation_amount') <= 0) {
            $fail('manual_depreciation_amount', 'manual_depreciation_amount_required');
        }
    }

    private function validateItemIsFixedAsset(Validator $validator): void {
        $itemId = $this->input('item_id');
        if (! $itemId) {
            return;
        }

        if (! Item::where('id', $itemId)->where('is_fixed_asset', true)->exists()) {
            $validator->errors()->add('item_id', __('asset/asset.item_must_be_fixed_asset'));
        }
    }

    /**
     * Consistency check untuk link manual Asset↔Purchase (spec
     * asset-management-purchase-integration-v2, Requirement 2 & 4): guard
     * idempoten server-side, kecocokan Item, kecocokan field derived, dan
     * kecocokan PurchaseOrderItem antara Receipt & Invoice bila keduanya diisi.
     */
    private function validatePurchaseLinkConsistency(Validator $validator): void {
        $currentAssetId = $this->route('asset')?->id;
        // Revisi (amend) membawa tautan pembelian dokumen asal/saudaranya. Hanya yang sudah ditolak atau dibatalkan yang
        // tidak dihitung: yang masih hidup berarti dua aset dari satu baris pembelian.
        $rootId = $this->route('asset')?->amended_from_id;
        $others = fn ($query) => $query
            ->when($currentAssetId, fn ($q) => $q->where('id', '!=', $currentAssetId))
            ->when($rootId, fn ($q) => $q->whereNot(fn ($dead) => $dead
                ->where(fn ($family) => $family->where('id', $rootId)->orWhere(fn ($sibling) => $sibling->whereNotNull('amended_from_id')->where('amended_from_id', $rootId)))
                ->where(fn ($status) => $status->whereJsonContains('status', FormStatus::REJECTED->value)->orWhereJsonContains('status', FormStatus::CANCELED->value))));

        $receiptItem = $this->filled('purchase_receipt_item_id')
            ? PurchaseReceiptItem::with('item.item')->find($this->input('purchase_receipt_item_id'))
            : null;
        $invoiceItem = $this->filled('purchase_invoice_item_id')
            ? PurchaseInvoiceItem::with('item.item')->find($this->input('purchase_invoice_item_id'))
            : null;

        if ($receiptItem && ! $this->sharesSplitPurchase('purchase_receipt_item_id', $receiptItem->id)
            && $others(Asset::withoutGlobalScope('branch')->where('purchase_receipt_item_id', $receiptItem->id)
                // Tautan yang tidak diganti: saudara batal (retur, dibatalkan pengguna) tidak memegang baris lagi.
                ->when($receiptItem->id === $this->route('asset')?->purchase_receipt_item_id, fn ($query) => $query->alive()))->exists()) {
            $validator->errors()->add('purchase_receipt_item_id', __('asset/asset.purchase_item_already_converted'));
        }
        // Tautan faktur yang tidak diganti selalu sah: satu baris faktur boleh mencakup beberapa penerimaan.
        if ($invoiceItem && $invoiceItem->id !== $this->route('asset')?->purchase_invoice_item_id
            && ! $this->sharesSplitPurchase('purchase_invoice_item_id', $invoiceItem->id)
            && $others(Asset::withoutGlobalScope('branch')->where('purchase_invoice_item_id', $invoiceItem->id))->exists()) {
            $validator->errors()->add('purchase_invoice_item_id', __('asset/asset.purchase_item_already_converted'));
        }

        // Baris yang seluruhnya sudah diretur tidak bisa ditautkan baru: unit asetnya akan 0.
        if ($receiptItem && $receiptItem->id !== $this->route('asset')?->purchase_receipt_item_id && app(AssetPurchaseReturn::class)->netUnits($receiptItem) < 1) {
            $validator->errors()->add('purchase_receipt_item_id', __('asset/asset.purchase_item_fully_returned'));
        }

        if ($invoiceItem && ! $receiptItem && $invoiceItem->id !== $this->route('asset')?->purchase_invoice_item_id
            && app(AssetPurchaseReturn::class)->isDirectInvoiceLine($invoiceItem) && app(AssetPurchaseReturn::class)->netUnits($invoiceItem) < 1) {
            $validator->errors()->add('purchase_invoice_item_id', __('asset/asset.purchase_item_fully_returned'));
        }

        $itemId = $this->input('item_id');
        foreach (['purchase_receipt_item_id' => $receiptItem, 'purchase_invoice_item_id' => $invoiceItem] as $field => $row) {
            if ($row && $itemId && $row->item?->item?->id !== $itemId) {
                $validator->errors()->add($field, __('asset/asset.purchase_item_mismatch'));
            }
        }

        // asset_quantity/net_purchase_amount/gross_purchase_amount TIDAK
        // divalidasi terhadap nilai yang dikirim FE -- AssetService::create()/
        // update() meng-override langsung dari baris pembelian (server selalu
        // punya akses penuh ke model, tidak seperti FE yang bisa kena gate
        // `visibleFor` pada kolom rate/amount PurchaseInvoiceItem untuk user
        // tanpa akses Purchase, justru target utama fitur ini).

        // Baris faktur yang menagih langsung baris penerimaan itu sudah pasangannya, dengan atau tanpa baris pesanan.
        if ($receiptItem && $invoiceItem && $invoiceItem->purchase_receipt_item_id !== $receiptItem->id) {
            $receiptPoItemId = $receiptItem->purchase_order_item_id ?? $receiptItem->replaces_purchase_order_item_id;
            $invoicePoItemId = app(AssetPurchaseValuation::class)->orderItemId($invoiceItem);
            if (! $receiptPoItemId || ! $invoicePoItemId || $receiptPoItemId !== $invoicePoItemId) {
                $validator->errors()->add('purchase_invoice_item_id', __('asset/asset.purchase_receipt_invoice_mismatch'));
            }
        }
    }

    /**
     * Pecahan hasil split sah berbagi satu baris pembelian. Tautan baru dibatasi qty barisnya (penerimaan atau faktur) atas unit aset yang hidup.
     */
    private function sharesSplitPurchase(string $column, string $rowId): bool {
        $asset  = $this->route('asset');
        $origin = $asset?->purchase_receipt_item_id ? 'purchase_receipt_item_id' : 'purchase_invoice_item_id';
        if (! $asset?->isSplitPiece() || $this->input($origin, $asset->{$origin}) !== $asset->{$origin}) {
            return false;
        }

        $others  = Asset::withoutGlobalScope('branch')->where($column, $rowId)->whereKeyNot($asset->id);
        $holders = (clone $others)->alive()->get();
        if (! $others->exists() || ! $holders->every(fn (Asset $holder) => $holder->{$origin} === $asset->{$origin})) {
            return false;
        }
        $row = $column === 'purchase_receipt_item_id' ? PurchaseReceiptItem::find($rowId) : PurchaseInvoiceItem::find($rowId);

        // Pecahan asal penerimaan tetap memakai qty faktur utuh (spec asset-cancel-and-purchase-return 2.6).
        $quantity = match (true) {
            $row instanceof PurchaseReceiptItem       => $row->netQuantity(),
            $row === null                             => 0.0,
            $asset->purchase_receipt_item_id !== null => (float) $row->quantity,
            default                                   => app(AssetPurchaseReturn::class)->invoiceLineQuantity($row),
        };

        return $holders->sum('asset_quantity') + $asset->asset_quantity <= max(1, (int) $quantity);
    }

    private function validateOwnershipExclusivity(Validator $validator): void {
        if (! $this->has('ownership_type')) {
            return;
        }

        $ownershipType = $this->input('ownership_type');

        // Model pemilik per tipe (company bukan model). Spec asset-ownership-morph Req 4.
        $modelByType = [
            'supplier' => Supplier::class,
            'customer' => Customer::class,
        ];

        if (! \in_array($ownershipType, ['company', ...\array_keys($modelByType)], true)) {
            return;
        }

        if ($ownershipType === 'company') {
            if ($this->filled('ownership_id')) {
                $validator->errors()->add('ownership', __('asset/asset.ownership_field_must_be_empty', ['field' => 'ownership']));
            }
        } else {
            $model = $modelByType[$ownershipType];
            if (! $this->filled('ownership_id')) {
                $validator->errors()->add('ownership', __('validation.required', ['attribute' => 'ownership']));
            } else {
                $thisModel = $this->input('ownership.thisModel');
                if ($thisModel !== null && $thisModel !== $model) {
                    $validator->errors()->add('ownership', __('asset/asset.ownership_model_mismatch', ['type' => $ownershipType]));
                } elseif (! $model::query()->whereKey($this->input('ownership_id'))->exists()) {
                    $validator->errors()->add('ownership', __('validation.exists', ['attribute' => 'ownership']));
                }
            }
        }

        // Cabang customer hanya relevan utk pemilik customer.
        if ($ownershipType !== 'customer' && $this->filled('ownership_customer_branch_id')) {
            $validator->errors()->add('ownership_customer_branch_id', __('asset/asset.ownership_field_must_be_empty', ['field' => 'ownership_customer_branch_id']));
        }
    }

    /**
     * Requirement 2.2, spec asset-category-simplification: allow_bulk_quantity
     * kini milik Asset sendiri (bukan AssetCategory) -- baca dari input request,
     * fallback ke record existing untuk update partial yang tidak mengirim
     * ulang field ini (pola sama dengan validatePurchaseLinkConsistency()).
     */
    private function validateRentableQuantity(Validator $validator): void {
        // Kalau link Receipt ada, quantity efektif adalah hasil override
        // AssetService::applyPurchaseLinkOverrides() (dari baris pembelian),
        // BUKAN nilai mentah yang dikirim FE -- FE tidak wajib bisa
        // menghitung nilai akurat sendiri (spec
        // asset-management-purchase-integration-v2, Requirement 3).
        $asset         = $this->route('asset');
        $receiptItemId = $this->input('purchase_receipt_item_id', $asset?->purchase_receipt_item_id);
        $quantity      = $receiptItemId
            ? (int) (PurchaseReceiptItem::find($receiptItemId)?->netQuantity() ?? $this->input('asset_quantity', 1))
            : (int) $this->input('asset_quantity', 1);
        // Tautan penerimaan yang tidak diganti: AssetService mempertahankan jumlah aset, bukan jumlah baris.
        if ($receiptItemId && $asset?->purchase_receipt_item_id === $receiptItemId) {
            $quantity = (int) $asset->asset_quantity;
        }

        if ($quantity <= 1) {
            return;
        }

        $allowBulk = $this->has('allow_bulk_quantity')
            ? $this->boolean('allow_bulk_quantity')
            : (bool) $this->route('asset')?->allow_bulk_quantity;

        if (! $allowBulk) {
            $validator->errors()->add('asset_quantity', __('asset/asset.rentable_must_be_single_unit'));
        }
    }
}
