<?php

namespace App\Models\Finances;

use App\Enums\Permission;
use App\Models\Asset\Asset;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Warehouse;
use App\Models\Model;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderItem;
use App\Models\Purchase\PurchaseReceiptOffPoItem;
use App\Services\Finances\Accounting\DocumentFxScaler;
use App\Services\Finances\Accounting\PurchaseItemAcquisitionCost;
use App\Traits\ComputesLegacyInvoiceItemAmounts;
use App\Traits\ExposesInvoiceItemTaxes;
use App\Traits\GuardsInvoiceChildLookup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseInvoiceItem extends Model {
    use ComputesLegacyInvoiceItemAmounts, ExposesInvoiceItemTaxes, GuardsInvoiceChildLookup, HasUlids, SoftDeletes;

    /** Kolom harga satuan dan keberadaan kolom `amount` (dipakai `ComputesLegacyInvoiceItemAmounts`). */
    public const LEGACY_PRICE_COLUMN = 'rate';

    public const LEGACY_HAS_AMOUNT_COLUMN = true;

    /** Izin lihat kolom harga beli: pembuat PurchaseOrder atau PurchaseInvoice. */
    private const PRICE_VISIBILITY = [
        [PurchaseOrder::class, [Permission::Write, Permission::Create]],
        [PurchaseInvoice::class, [Permission::Write, Permission::Create]],
    ];

    public static $parentRelation = 'purchaseInvoice';

    /**
     * Sengaja memakai namespace lang dokumen induk (tanpa sufiks .item): model
     * baris item tidak punya berkas lang sendiri, kolomnya didefinisikan di
     * array columns milik induk. Jangan diubah balik ke .item, label kolom akan
     * tercetak sebagai kunci mentah.
     */
    public string $translateKey = 'finances.purchaseInvoice';

    protected $guarded = ['id'];
    protected $appends = ['tax_names', 'tax_rates'];
    protected $casts   = [
        'allocated_qty'       => 'float',
        'quantity'            => 'float',
        'returned_quantity'   => 'float',
        'unreturned_quantity' => 'float',
        'conversion_factor'   => 'float',
        'tax_rate'            => 'float',
        'basic_amount'        => 'float',
        'discount_amount'     => 'float',
        'dpp_amount'          => 'float',
        'tax_amount'          => 'float',
        'withholding_amount'  => 'float',
        'amount'              => 'float',
        'rate'                => 'float',
        'stock_gl_value'      => 'float',
    ];
    protected array $configColumns = [
        'item' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 0,
        ],
        'quantity' => [
            'type'  => 'numeric',
            'show'  => true,
            'order' => 1,
        ],
        'unit' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 2,
        ],
        'rate' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 3,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'basic_amount' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 4,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'dpp_amount' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 5,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'tax' => [
            'type'  => 'relation',
            'show'  => true,
            'order' => 6,
        ],
        'tax_names' => [
            'show'      => false,
            'dependsOn' => ['taxes'],
        ],
        'tax_rates' => [
            'show'      => false,
            'dependsOn' => ['taxes'],
        ],
        'taxes' => [
            'type' => 'relation',
            'show' => false,
        ],
        'taxLines' => [
            'ignore' => true,
        ],
        'tax_rate' => [
            'type'     => 'numeric',
            'show'     => false,
            'order'    => 7,
            'linkable' => true,
        ],
        'tax_amount' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 8,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'withholding_amount' => [
            'type'       => 'currency',
            'show'       => false,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'amount' => [
            'type'       => 'currency',
            'show'       => true,
            'order'      => 9,
            'linkable'   => true,
            'visibleFor' => self::PRICE_VISIBILITY,
        ],
        'acquisition_cost' => [
            'type'        => 'currency',
            'show'        => false,
            'forceAppend' => true,
            'sortable'    => false,
            'searchable'  => false,
            'dependsOn'   => ['amount'],
            'linkable'    => true,
            'visibleFor'  => self::PRICE_VISIBILITY,
        ],
        'targetWarehouse' => [
            'type'  => 'relation',
            'show'  => false,
            'order' => 10,
        ],
        'description' => [
            'show'  => false,
            'order' => 11,
        ],
        'returned_quantity' => [
            'type'  => 'numeric',
            'show'  => false,
            'order' => 12,
        ],
        'unreturned_quantity' => [
            'type'  => 'numeric',
            'show'  => false,
            'order' => 13,
        ],
        'conversion_factor' => [
            'hidden'   => true,
            'linkable' => true,
        ],
        'item_name' => [
            'ignore' => true,
        ],
        'unit_name' => [
            'ignore' => true,
        ],
        'purchaseInvoice' => [
            'ignore' => true,
        ],
        'purchase_invoice_id' => [
            'ignore' => true,
        ],
        'purchaseOrderItem' => [
            'ignore' => true,
        ],
        'purchase_order_item_id' => [
            'ignore' => true,
        ],
        'purchaseReceiptItem' => [
            'ignore' => true,
        ],
        'purchase_receipt_item_id' => [
            'ignore' => true,
        ],
        'returnAgainstItem' => [
            'ignore' => true,
        ],
        'return_against_item_id' => [
            'ignore' => true,
        ],
        'postedAccount' => [
            'ignore' => true,
        ],
        'posted_account_id' => [
            'ignore' => true,
        ],
        // Nilai jurnal stok per baris yang dicatat saat approve, dipakai retry posting: bukan kolom tabel data.
        'stock_gl_value' => [
            'ignore' => true,
        ],
        'referenceable' => [
            'ignore' => true,
        ],
    ];

    /** Qty faktur dikurangi retur yang berlaku, satuan baris. */
    public function netQuantity(): float {
        return max(0.0, (float) $this->quantity - (float) $this->returned_quantity);
    }

    public function purchaseInvoice() {
        return $this->belongsTo(PurchaseInvoice::class);
    }

    public function purchaseOrderItem() {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    /**
     * Baris receipt di luar PO yang ditagih baris invoice ini (spec
     * purchase-invoice-off-po-items).
     */
    public function purchaseReceiptItem() {
        // Model turunan yang sama dgn sub model dropdown LinkModel invoice: `thisModel`
        // nilai tersimpan harus cocok daftar model LinkModel, kalau tidak LinkModel
        // menganggapnya tak valid dan mengosongkan baris saat form dimuat.
        return $this->belongsTo(PurchaseReceiptOffPoItem::class, 'purchase_receipt_item_id');
    }

    /**
     * Rate per satuan invoice setelah diskon baris (alokasi diskon dokumen): `rate x (basic - diskon) / basic`.
     * Dipakai untuk menilai SLE dan `stock_queue` Purchase Invoice/Receipt supaya diskon baris stok mengurangi nilai
     * persediaan (keputusan pemilik produk 22 November 2026, Requirement 14.3), bukan mengendap sebagai residu di
     * SRNB. Tanpa diskon, atau `basic_amount` nol, hasilnya `rate` apa adanya.
     */
    public function netRate(): float {
        $rate     = (float) $this->rate;
        $basic    = (float) $this->basic_amount;
        $discount = (float) $this->discount_amount;
        if ($basic <= 0 || $discount <= 0) {
            return $rate;
        }

        return $rate * max(0.0, $basic - $discount) / $basic;
    }

    /**
     * `netRate()` dalam mata uang DASAR (keputusan pemilik produk 13 Desember 2026): nilai persediaan dan `stock_queue`
     * selalu dalam mata uang dasar, sehingga untuk faktur valas rate bersih dikalikan kurs tersimpan faktur (tidak
     * dibulatkan, seperti nilai baris jurnal). Faktur mata uang dasar: sama dengan `netRate()`.
     */
    public function baseNetRate(?PurchaseInvoice $invoice = null): float {
        $rate = $this->netRate();
        $invoice ??= $this->purchaseInvoice;
        $fx = $invoice === null ? null : DocumentFxScaler::fromDocument($invoice);

        return $fx === null ? $rate : $fx->raw($rate);
    }

    /**
     * Jumlah baris dokumen (mis. `basic_amount`, `amount`) dalam mata uang dasar, dibulatkan HALF_UP ke minor unit
     * dasar; dipakai nilai perolehan aset dari faktur valas. Faktur mata uang dasar: jumlah apa adanya.
     */
    public function toBaseAmount(float|int|string|null $amount, ?PurchaseInvoice $invoice = null): float {
        $amount = (float) $amount;
        $invoice ??= $this->purchaseInvoice;
        $fx = $invoice === null ? null : DocumentFxScaler::fromDocument($invoice);

        return $fx === null ? $amount : $fx->base($amount);
    }

    /** Hasil `preloadAppends()`; hidup sepanjang instance baris ini saja. */
    private ?float $preloadedAcquisitionCost = null;

    /**
     * Nilai perolehan aset dari baris ini (`PurchaseItemAcquisitionCost`), untuk isian form Asset. Barisnya dibaca ulang utuh:
     * pencarian hanya memuat sebagian kolom baris dan fakturnya, sehingga kurs dan pajaknya bisa kosong.
     */
    public function getAcquisitionCostAttribute(): ?float {
        if ($this->preloadedAcquisitionCost !== null || ! $this->exists) {
            return $this->preloadedAcquisitionCost;
        }

        return static::acquisitionCostsFor([$this->getKey()])[$this->getKey()] ?? null;
    }

    /**
     * Hook `DataTableColumnSelector::applyAppends()`: nilai perolehan seluruh baris lookup dihitung dalam satu batch.
     *
     * @param  iterable<int, self>  $items
     * @param  list<string>  $appends
     */
    public static function preloadAppends(iterable $items, array $appends): void {
        if (! \in_array('acquisition_cost', $appends, true)) {
            return;
        }

        $items = collect($items);
        $costs = static::acquisitionCostsFor($items->map->getKey()->filter()->all());
        $items->each(fn (self $item) => $item->preloadedAcquisitionCost = $costs[$item->getKey()] ?? null);
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, float>
     */
    private static function acquisitionCostsFor(array $ids): array {
        return app(PurchaseItemAcquisitionCost::class)->ofMany(
            static::query()->withoutGlobalScopes()->with(['purchaseInvoice', 'taxLines'])->findMany($ids),
        );
    }

    public function returnAgainstItem() {
        return $this->belongsTo(PurchaseInvoiceItem::class, 'return_against_item_id');
    }

    /**
     * Akun peran per baris yang dicatat engine posting saat approve (Task 12.1).
     */
    public function postedAccount(): BelongsTo {
        return $this->belongsTo(Account::class, 'posted_account_id');
    }

    public function unit() {
        return $this->belongsTo(ItemUnit::class, 'item_unit_id', 'id');
    }

    public function tax() {
        return $this->belongsTo(Tax::class);
    }

    /**
     * Baris pajak item (pajak majemuk), berurut `position`; `position` 0 = Pajak Utama. Satu-satunya sumber tulis:
     * `InvoiceItemTaxCalculator`.
     */
    public function taxLines(): HasMany {
        return $this->hasMany(PurchaseInvoiceItemTax::class)->orderBy('position');
    }

    /**
     * Semua pajak item berurut `position`, dengan kolom hitung pivot. `tax()` tetap menunjuk Pajak Utama.
     */
    public function taxes(): BelongsToMany {
        return $this->belongsToMany(Tax::class, 'purchase_invoice_item_taxes', 'purchase_invoice_item_id', 'tax_id')
            ->withPivot(['tax_rule_version_id', 'position', 'tax_rate', 'dpp_factor', 'base_amount', 'dpp_amount', 'tax_amount', 'withholding_amount'])
            ->withTrashed()
            ->orderByPivot('position');
    }

    public function targetWarehouse() {
        return $this->belongsTo(Warehouse::class, 'target_warehouse_id');
    }

    public function item() {
        return $this->belongsTo(ItemVariant::class, 'item_id');
    }

    public function referenceable() {
        return $this->morphTo();
    }

    public function asset(): HasOne {
        return $this->hasOne(Asset::class, 'purchase_invoice_item_id');
    }

    public static function templateLink() {
        return '<title>:item.code - :item.item_name</title><b>:item.code</b><br/><span>:item.item_name</span> — Qty :quantity';
    }

    /**
     * Baris untuk Item is_fixed_asset yang belum dikonversi jadi Asset —
     * dipakai LinkModel link manual Asset↔Purchase (spec
     * asset-management-purchase-integration-v2, Requirement 2).
     */
    public function scopeLinkModel(Builder $query, string $search): Builder {
        return $query
            ->whereHas('item.item', fn ($q) => $q->where('is_fixed_asset', true))
            ->whereDoesntHave('asset')
            ->when($search !== '', fn ($q) => $q->whereHas(
                'item.item',
                fn ($q2) => $q2->where('name', 'like', "%{$search}%"),
            ));
    }

    /**
     * Jumlah yang sudah dialokasikan ke penerimaan milik dokumen asal; salinan (amend) mulai dari nol.
     */
    public function replicate(?array $except = null) {
        return parent::replicate([...($except ?? []), 'allocated_qty']);
    }
}
