<?php

namespace App\Models\Asset;

use App\Enums\AssetMovementPurpose;
use App\Enums\AssetOwnershipType;
use App\Enums\AssetType;
use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Events\Asset\AssetScrapped;
use App\Exceptions\Core\BusinessRuleException;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Journal;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Model;
use App\Models\Purchase\PurchaseReceiptItem;
use App\Models\User\User;
use App\Services\Asset\AssetPurchaseReturn;
use App\Services\Asset\AssetService;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Traits\DataTable;
use App\Traits\Submitable;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Asset extends Model {
    /** Instance tampilan berisi kode dan nama saja (`MovedAssetNames`): data turunannya tidak boleh dibaca. */
    public bool $isNameOnly = false;

    use DataTable, HasFactory, HasUlids, SoftDeletes, Submitable {
        Submitable::amend as private amendDocument;
    }

    protected static string $defaultFormatCode = 'AST-@[iiii]/@[yy]';

    /** Grup bawaan index: pemilik (nama Customer/Supplier/perusahaan) lalu jenis aset. */
    protected static array|string|null $defaultGroups = ['ownership', 'asset_type'];

    public static string $service = AssetService::class;
    public string $formComponent  = 'Asset/Assets/Form';
    public string $translateKey   = 'asset.asset';
    protected $guarded            = ['id'];
    protected $casts              = [
        'asset_type'              => AssetType::class,
        'ownership_type'          => AssetOwnershipType::class,
        'calculate_depreciation'  => 'boolean',
        'is_depreciable'          => 'boolean',
        'is_fully_depreciated'    => 'boolean',
        'maintenance_required'    => 'boolean',
        'insurance_comprehensive' => 'boolean',
        'daily_prorata_based'     => 'boolean',
        'is_rentable'             => 'boolean',
        'allow_bulk_quantity'     => 'boolean',
        'purchase_date'           => 'date',
        'available_for_use_date'  => 'date',
        'disposal_date'           => 'date',
        'insurance_start_date'    => 'date',
        'insurance_end_date'      => 'date',
        'rental_quantity'         => 'float',
        'sold_quantity'           => 'float',
    ];

    public static function templateLink() {
        return '<title>:code - :asset_name</title><b>:code</b><br/><span>:asset_name</span>';
    }

    protected array $configColumns = [
        'item_id' => [
            'hidden'   => true,
            'linkable' => true,
        ],
        'code' => [
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        'asset_name' => [
            'show'  => true,
            'order' => 1,
        ],
        'assetCategory' => [
            'type'      => 'relation',
            'show'      => true,
            'order'     => 2,
            'groupable' => true,
        ],
        'assetLocation' => [
            'type'      => 'relation',
            'show'      => true,
            'order'     => 3,
            'groupable' => true,
        ],
        // `linkable`: kolom grup AssetLinkModel (ownership_type > asset_type) harus
        // lolos gerbang kolom aman endpoint lookup.
        'asset_type' => [
            'valueTrans' => 'asset.asset.columns.asset_type.options',
            'linkable'   => true,
            'groupable'  => true,
        ],
        'ownership_type' => [
            'valueTrans' => 'asset.asset.columns.ownership_type.options',
            'linkable'   => true,
            'groupable'  => true,
        ],
        'is_depreciable' => [
            'groupable' => true,
        ],
        'depreciation_method' => [
            'valueTrans' => 'asset.asset.columns.depreciation_method.options',
        ],
        'is_rentable' => [
            'groupable' => true,
        ],
        'status' => [
            'show'       => true,
            'order'      => 4,
            'valueTrans' => 'status',
        ],
        'gross_purchase_amount' => [
            'show'  => true,
            'order' => 5,
        ],
        /**
         * Pemilik (Supplier/Customer; company = ownership_id NULL). Dipakai (a)
         * sbg level grup `ownership` (nama pemilik langsung; grup company =
         * nama perusahaan dari Preference, urutan teratas) dan (b) lewat prop
         * `with` LinkModel (AssetServiceLinkModel) saat resolve customer
         * billing dari Asset.ownership_type=customer (spec asset-service-billing
         * Requirement 7.1/7.2). Spec asset-ownership-morph Requirement 7-9.
         */
        'ownership' => [
            'type'           => 'relation',
            'typeRelation'   => 'morph',
            'groupable'      => true,
            'groupMorph'     => true,
            'groupNullLabel' => ['preference' => 'company_name'],
        ],
        'ownershipCustomerBranch' => [
            'type'   => 'relation',
            'hidden' => true,
        ],
    ];

    protected static function loadRelationsOnShow() {
        return [
            'assetCategory',
            'assetLocation',
            'item',
            'custodian',
            'ownership',
            // Nested sesuai `with` yang diminta FE (PurchaseReceiptItemLinkModel/
            // PurchaseInvoiceItemLinkModel di Form.jsx) -- tanpa ini, relasi
            // tersimpan tapi FE tidak pernah melihatnya utuh setelah reload.
            'purchaseReceiptItem.item.item',
            'purchaseReceiptItem.purchaseReceipt',
            'purchaseInvoiceItem.item.item',
            'purchaseInvoiceItem.purchaseInvoice',
        ];
    }

    public function assetCategory(): BelongsTo {
        return $this->belongsTo(AssetCategory::class);
    }

    public function assetLocation(): BelongsTo {
        return $this->belongsTo(AssetLocation::class);
    }

    public function item(): BelongsTo {
        return $this->belongsTo(Item::class);
    }

    public function custodian(): BelongsTo {
        return $this->belongsTo(User::class, 'custodian_id');
    }

    /**
     * Pemilik Asset (Supplier/Customer) lewat morph `ownership_type` +
     * `ownership_id`. `company` (dan tipe tak terpetakan) -> `null` tanpa query.
     * Subclass MorphTo khusus (peta lokal, tanpa morphMap global) -- lihat
     * AssetOwnershipMorphTo.
     */
    public function ownership(): MorphTo {
        $type  = $this->getAttributes()['ownership_type'] ?? null;
        $class = AssetOwnershipMorphTo::MODELS[$type] ?? null;

        if ($class === null) {
            // Eager-load (belum ada tipe), company, atau tipe tak dikenal.
            return new AssetOwnershipMorphTo($this->newQuery()->setEagerLoads([]), $this, 'ownership_id', null, 'ownership_type', 'ownership');
        }

        $instance = $this->newRelatedInstance($class);

        return new AssetOwnershipMorphTo($instance->newQuery(), $this, 'ownership_id', $instance->getKeyName(), 'ownership_type', 'ownership');
    }

    public function ownershipCustomerBranch(): BelongsTo {
        return $this->belongsTo(Branch::class, 'ownership_customer_branch_id');
    }

    /** Aset yang tidak batal/ditolak. */
    public function scopeAlive(Builder $query): Builder {
        return $query->whereJsonDoesntContain('status', FormStatus::CANCELED->value)
            ->whereJsonDoesntContain('status', FormStatus::REJECTED->value);
    }

    /**
     * Pecahan hasil split: jumlah unitnya lebih kecil dari baris pembelian asalnya (baris penerimaan; bila tidak ada, baris
     * faktur). Tidak bergantung pada saudaranya, jadi tetap berlaku walau pecahan lain sudah batal.
     */
    public function isSplitPiece(): bool {
        $row = $this->purchase_receipt_item_id
            ? PurchaseReceiptItem::find($this->purchase_receipt_item_id)
            : ($this->purchase_invoice_item_id ? PurchaseInvoiceItem::find($this->purchase_invoice_item_id) : null);

        // Unit yang diretur ke pemasok bukan pecahan lain.
        if ($row === null) {
            return false;
        }
        $quantity = $row instanceof PurchaseReceiptItem ? $row->netQuantity() : app(AssetPurchaseReturn::class)->invoiceLineQuantity($row);

        return $this->asset_quantity < max(1, (int) $quantity);
    }

    public function purchaseReceiptItem(): BelongsTo {
        return $this->belongsTo(PurchaseReceiptItem::class);
    }

    public function purchaseInvoiceItem(): BelongsTo {
        return $this->belongsTo(PurchaseInvoiceItem::class);
    }

    public function depreciationSchedules(): HasMany {
        return $this->hasMany(AssetDepreciationSchedule::class);
    }

    public function assetMovementItems(): HasMany {
        return $this->hasMany(AssetMovementItem::class);
    }

    /**
     * Penyewa aktif Asset ini (spec asset-service-billing): satu baris RENT_OUT terbaru per pelanggan yang
     * jumlah sewanya belum seluruhnya kembali. Aset berjumlah banyak bisa disewa beberapa pelanggan sekaligus.
     *
     * @return SupportCollection<int, AssetMovementItem> terbaru lebih dulu
     */
    public function activeRenters(): SupportCollection {
        if ($this->isNameOnly) {
            return new Collection;
        }

        // Urutan berdasar `id` (ULID, sortable+unik), BUKAN created_at yang presisinya detik.
        return $this->assetMovementItems()
            ->whereHas('assetMovement', fn ($q) => $q->whereNull('canceled_at')->whereIn('purpose', [AssetMovementPurpose::RENT_OUT, AssetMovementPurpose::RETURN_FROM_RENT]))
            ->with(['assetMovement', 'customer', 'customerBranch'])
            ->orderByDesc('id')
            ->get()
            // Per pelanggan, bukan per cabangnya: cabang pada DN retur boleh berbeda dari cabang saat kirim.
            ->groupBy(fn (AssetMovementItem $item) => (string) $item->customer_id)
            ->map(function (Collection $items) {
                $out = $items->sum(fn (AssetMovementItem $item) => $item->assetMovement->purpose === AssetMovementPurpose::RENT_OUT ? (float) $item->quantity : -(float) $item->quantity);

                return $out > 0.000001 ? $items->first(fn (AssetMovementItem $item) => $item->assetMovement->purpose === AssetMovementPurpose::RENT_OUT) : null;
            })
            ->filter()
            ->sortByDesc('id')
            ->values();
    }

    /**
     * Nama pemilik untuk tampilan: Supplier/Customer (`name`), atau nama
     * perusahaan dari Preference `company_name` untuk ownership company.
     */
    protected function ownershipName(): Attribute {
        return Attribute::get(function (): ?string {
            if ($this->ownership_type === AssetOwnershipType::COMPANY) {
                return app(SettingsService::class)->get(CoreSetting::class)->company_name;
            }

            return $this->ownership?->name;
        });
    }

    /**
     * Cabang LOKASI aset (dipakai akun kategori). Untuk Aturan Cabang pakai kolom `branch_id`: sama dengan cabang lokasi,
     * tetapi aset tanpa lokasi memakai cabang dokumen pembeliannya. Tanpa scope cabang: akunnya tidak bergantung pada
     * cabang aktif pengguna.
     */
    public function branch(): ?Branch {
        return $this->asset_location_id === null ? null : $this->assetLocation()->withoutGlobalScope('branch')->first()?->branch;
    }

    protected function totalAssetCost(): Attribute {
        // ponytail: computed accessor, not physical column — avoids out-of-sync risk
        return Attribute::get(fn () => ($this->gross_purchase_amount ?? 0) + ($this->additional_asset_cost ?? 0));
    }

    protected function availableQuantity(): Attribute {
        return Attribute::get(fn () => (float) $this->asset_quantity - (float) $this->rental_quantity - (float) $this->sold_quantity);
    }

    /**
     * Akumulasi penyusutan total aset: `opening_accumulated_depreciation` (saldo awal/migrasi, dibentuk lewat Journal
     * Voucher; metode penyusutan memulai jadwal dari angka ini) ditambah jadwal yang sudah terposting ke GL. Satu-satunya
     * sumber angka akumulasi untuk nilai buku, jurnal pelepasan (T-7), dan scrap.
     *
     * Dengan `$asOf` (jurnal pelepasan lewat invoice, tanggal pembukuan = tanggal dokumen), hanya jadwal bertanggal
     * sampai hari itu (zona waktu perusahaan) yang dihitung; saldo awal selalu ikut. Null = semua jadwal terposting.
     */
    public function accumulatedDepreciation(?CarbonInterface $asOf = null): float {
        $posted = $this->depreciationSchedules()
            ->whereHas('glPostingStatus', fn ($q) => $q->where('status', FormStatus::POSTED))
            ->when($asOf !== null, fn ($q) => $q->whereDate('schedule_date', '<=', app(FiscalPeriodService::class)->businessDay($asOf)))
            ->sum('depreciation_amount');

        return (float) ($this->opening_accumulated_depreciation ?? 0) + (float) $posted;
    }

    /**
     * Tanggal jadwal penyusutan terposting paling akhir yang jatuh sesudah hari `$asOf` (zona waktu perusahaan), atau null
     * bila tidak ada. Penjualan aset lewat Sales Invoice bertanggal sebelum penyusutan terakhir ditolak (keputusan 6 Desember
     * 2026): akumulasi di jurnal pelepasan hanya sampai tanggal faktur, sehingga jadwal terposting sesudahnya akan
     * meninggalkan saldo akumulasi penyusutan pada aset yang sudah terjual.
     */
    public function latestPostedDepreciationDateAfter(CarbonInterface $asOf): ?string {
        $date = $this->depreciationSchedules()
            ->whereHas('glPostingStatus', fn ($q) => $q->where('status', FormStatus::POSTED))
            ->whereDate('schedule_date', '>', app(FiscalPeriodService::class)->businessDay($asOf))
            ->max('schedule_date');

        return $date === null ? null : Carbon::parse($date)->toDateString();
    }

    public function bookValue(): float {
        return (float) $this->total_asset_cost - $this->accumulatedDepreciation();
    }

    /**
     * Keadaan aset yang diubah Asset Movement: lokasi, pemegang, dan status `issued`.
     *
     * @return array{location_id: string|null, custodian_id: string|null, issued: bool}
     */
    public function movementState(): array {
        return [
            'location_id'  => $this->asset_location_id,
            'custodian_id' => $this->custodian_id,
            'issued'       => \in_array(FormStatus::ISSUED, $this->status ?? [], true),
        ];
    }

    // ─── Guard ───────────────────────────────────────────────────────────

    /** Jadwal penyusutan dan riwayat perpindahan milik aset asal, tidak disalin saat amend. */
    protected function amendExcludedRelations(): array {
        return ['depreciationSchedules', 'assetMovementItems'];
    }

    /**
     * Hanya aset yang sudah disetujui (spec asset-cancel-and-purchase-return 1.1). Keadaan operasional dan dokumen pemakai
     * ditolak `AssetService::cancel`, supaya pesannya menyebut penyebab.
     */
    public function canCancel(): bool {
        return array_intersect(array_column((array) $this->status, 'value'), [
            FormStatus::DRAFT->value, FormStatus::NEED_APPROVAL->value, FormStatus::REJECTED->value, FormStatus::CANCELED->value,
        ]) === [];
    }

    public function isCanceled(): bool {
        return \in_array(FormStatus::CANCELED, (array) $this->status, true);
    }

    /**
     * Persetujuan dokumen penjualan yang memakai aset: aset bisa dibatalkan selagi dokumennya belum disetujui. Dibaca
     * berkunci (urut id), jadi panggil di dalam transaksi.
     *
     * @param  iterable<int, ?string>  $ids
     *
     * @throws ValidationException
     */
    public static function assertNoneCanceled(iterable $ids): void {
        $ids = collect($ids)->filter()->unique()->values()->all();
        if ($ids === []) {
            return;
        }
        $canceled = static::query()->withoutGlobalScope('branch')->whereKey($ids)->orderBy('id')->lockForUpdate()->get()
            ->first(fn (self $asset): bool => $asset->isCanceled());
        if ($canceled !== null) {
            throw ValidationException::withMessages(['items' => __('asset/asset.is_canceled', ['code' => $canceled->code])]);
        }
    }

    protected function amendExcludedColumns(): array {
        return ['is_fully_depreciated', 'disposal_date', 'sold_quantity', 'rental_quantity', 'journal_entry_for_scrap_id'];
    }

    /**
     * Revisi aset dari penerimaan tidak boleh memegang lebih dari unit bersih yang belum dipegang aset hidup lain
     * (spec asset-cancel-and-purchase-return 2.3). Baris PO dan penerimaan dikunci sebelum baris aset dikunci `amend`.
     */
    public function amend($withRelations = true) {
        // Dibaca sebelum transaksi: bacaan pertama di dalamnya harus berkunci.
        $returns = app(AssetPurchaseReturn::class);
        $row     = $this->purchase_receipt_item_id ? PurchaseReceiptItem::find($this->purchase_receipt_item_id) : null;
        // Aset faktur yang barisnya sudah ditagih lewat penerimaan tidak punya unit lagi.
        $superseded = false;
        if ($this->purchase_receipt_item_id === null && $this->purchase_invoice_item_id !== null) {
            $line       = PurchaseInvoiceItem::find($this->purchase_invoice_item_id);
            $row        = $line !== null && $returns->isDirectInvoiceLine($line) ? $line : null;
            $superseded = $line !== null && $row === null;
        }

        return DB::transaction(function () use ($withRelations, $row, $returns, $superseded) {
            $units = $row ? $returns->lockAmendableUnits($this, $row) : ($superseded ? 0 : null);
            if ($units !== null && $units <= 0) {
                throw ValidationException::withMessages(['status' => __('asset/asset.amend_no_units')]);
            }
            $revision = $this->amendDocument($withRelations);
            if ($units !== null && $revision->asset_quantity > $units) {
                $revision->update(['asset_quantity' => $units]);
            }
            if ($row instanceof PurchaseInvoiceItem) {
                $returns->revalueInvoiceDrafts($row->fresh());
                $revision->refresh();
            }

            return $revision;
        });
    }

    public function canDelete(): bool {
        return false;
    }

    /**
     * Ditolak sebelum status berubah bila akun kategori untuk cabang aset belum lengkap; listener posting tetap
     * melempar bila konfigurasi berubah sesudahnya.
     *
     * @throws ValidationException
     */
    public function assertCategoryAccounts(string ...$columns): void {
        $branch = $this->branch();
        $row    = $this->assetCategory?->accounts()->where('branch_id', $branch?->id)->first();

        // Tanpa kolom: cukup barisnya yang wajib ada (`branch_id` selalu terisi).
        foreach ($columns ?: ['branch_id'] as $column) {
            if (! $row?->getAttribute($column)) {
                throw ValidationException::withMessages(['asset' => __('asset/asset.category_account_missing', [
                    'category' => $this->assetCategory?->category_name ?? '-',
                    'branch'   => $branch?->name ?? '-',
                ])]);
            }
        }
    }

    // ─── Status operasional — di luar Submitable ───────────────────────────

    public function scrap(): void {
        // Unit yang masih di penyewa tidak ikut dihapusbukukan; terima kembali dulu.
        if ((float) $this->rental_quantity > 0) {
            throw ValidationException::withMessages(['asset' => __('asset/asset.cannot_scrap_rented', ['code' => $this->code])]);
        }
        $this->assertStatusTransition(
            allowedFrom: [FormStatus::ACTIVE, FormStatus::ISSUED, FormStatus::OUT_OF_ORDER],
            to: FormStatus::SCRAPPED,
        );

        $writeOffAmount = $this->bookValue();

        // Tanggal dokumen scrap = tanggal pelepasan (hari ini dalam zona waktu perusahaan); jurnal penghapusan memakainya
        // lewat `bookingDate()` (Task 11.2, 12 Desember 2026). Periode tertutup menolak sebelum status aset berubah.
        $periods     = app(FiscalPeriodService::class);
        $disposalDay = $periods->documentDay(null);
        $bookingDate = $periods->bookingDate($disposalDay);
        if ($this->is_depreciable && $writeOffAmount > 0) {
            $periods->assertDocumentDateCanBePosted($bookingDate, Auth::user());
            $this->assertCategoryAccounts('fixed_asset_account_id', 'accumulated_depreciation_account_id', 'gain_loss_disposal_account_id');
        }

        DB::transaction(function () use ($disposalDay) {
            $this->deleteUnpostedDepreciationSchedules();

            $this->status        = [...$this->removeStatuses([FormStatus::ACTIVE, FormStatus::ISSUED, FormStatus::OUT_OF_ORDER]), FormStatus::SCRAPPED];
            $this->disposal_date = $disposalDay;
            $this->save();
        });

        if ($this->is_depreciable && $writeOffAmount > 0) {
            GlPostingStatus::create([
                'referenceable_type' => static::class,
                'referenceable_id'   => $this->id,
                'status'             => 'pending',
            ]);
            event(new AssetScrapped($this, $writeOffAmount, $bookingDate, Auth::id() === null ? null : (string) Auth::id()));
        }
    }

    /**
     * Hapus jadwal penyusutan yang belum terposting ke GL (yang sudah terposting tetap sebagai riwayat). Idempoten.
     */
    public function deleteUnpostedDepreciationSchedules(): void {
        $this->depreciationSchedules()
            ->whereDoesntHave('glPostingStatus', fn ($q) => $q->where('status', FormStatus::POSTED))
            ->delete();
    }

    /**
     * Terjual habis: seluruh qty aset sudah terjual lewat Delivery Note/sell manual (`sold_quantity`) ATAU jurnal pelepasan
     * dari Sales Invoice sudah terposting untuk seluruh qty (alur SI approve lebih dulu, DN belakangan atau tak pernah ada).
     * Penjualan sebagian tidak termasuk.
     */
    public function isFullySold(): bool {
        if ((float) $this->asset_quantity <= 0) {
            return false;
        }

        return (float) $this->sold_quantity >= (float) $this->asset_quantity || $this->hasFullyPostedDisposal();
    }

    /**
     * Total qty baris Sales Invoice aset ini yang jurnal pelepasannya berstatus `posted`, dikurangi baris retur yang
     * pembalikannya `posted`. Baris yang dibatalkan (dan retur lama tanpa pembalikan) berstatus `skipped`.
     */
    public function postedDisposalQuantity(): float {
        $postedLineIds = GlPostingStatus::query()
            ->where('referenceable_type', SalesInvoiceItem::class)
            ->where('status', FormStatus::POSTED->value)
            ->select('referenceable_id');

        $lines = SalesInvoiceItem::query()
            ->where('asset_id', $this->getKey())
            ->whereIn('id', $postedLineIds)
            ->get(['quantity', 'return_against_item_id']);

        return (float) $lines->whereNull('return_against_item_id')->sum('quantity') - (float) $lines->whereNotNull('return_against_item_id')->sum('quantity');
    }

    /** Qty pada jurnal pelepasan yang sudah `posted` mencapai seluruh qty aset. */
    public function hasFullyPostedDisposal(): bool {
        return (float) $this->asset_quantity > 0 && round($this->postedDisposalQuantity(), 6) >= round((float) $this->asset_quantity, 6);
    }

    /**
     * Pulihkan jadwal penyusutan yang dihentikan saat aset terlepas; bulan yang terlewat dikejar `assets:post-depreciation`
     * (keputusan pemilik produk 31 Desember 2026). Jadwal yang jurnalnya sudah dibalik tidak dihidupkan: penggantinya
     * (`reverseDepreciationPostedSince`) yang dipulihkan.
     */
    public function restoreStoppedDepreciation(): void {
        $type     = (new AssetDepreciationSchedule)->getMorphClass();
        $trashed  = $this->depreciationSchedules()->onlyTrashed()->pluck('id');
        $reversed = Journal::query()->withoutGlobalScopes()->where('source_type', $type)->whereIn('source_id', $trashed)
            ->where('status', JournalStatus::Reversed->value)->pluck('source_id');
        $ids = $trashed->diff($reversed)->values()->all();

        // Jadwal yang dilewati karena asetnya terjual harus bisa diposting lagi: perintah hanya mengambil yang tanpa status.
        GlPostingStatus::query()->where('referenceable_type', $type)->whereIn('referenceable_id', $ids)
            ->where('status', FormStatus::SKIPPED->value)->delete();
        $this->depreciationSchedules()->onlyTrashed()->whereIn('id', $ids)->restore();
    }

    /**
     * Retur dibatalkan: penyusutan yang terposting sejak retur dibalik, dan tiap jadwalnya diganti baris baru yang belum
     * terposting (jurnal lama memegang kunci posting jadwal lama). Tanpa `$since` semua yang terposting; `$replace` false
     * (aset dibatalkan) tidak membuat baris pengganti.
     */
    public function reverseDepreciationPostedSince(?CarbonInterface $since, bool $replace = true): void {
        $type      = (new AssetDepreciationSchedule)->getMorphClass();
        $schedules = $this->depreciationSchedules()
            ->whereHas('glPostingStatus', fn ($query) => $query->where('status', FormStatus::POSTED)
                ->when($since !== null, fn ($query) => $query->where('posted_at', '>=', $since)))
            ->get();
        if ($schedules->isEmpty()) {
            return;
        }

        foreach ($schedules as $schedule) {
            Journal::query()->withoutGlobalScopes()->where('source_type', $type)->where('source_id', $schedule->id)
                ->where('status', JournalStatus::Posted->value)->whereNull('reverses_journal_id')->get()
                ->each(fn (Journal $journal) => app(JournalReversalService::class)->reverse($journal));
            $schedule->glPostingStatus()->update(['status' => FormStatus::SKIPPED->value]);
            if ($replace) {
                $schedule->replicate()->save();
            }
            $schedule->delete();
        }

        $this->status               = $this->removeStatuses([FormStatus::FULLY_DEPRECIATED]);
        $this->is_fully_depreciated = false;
        $this->save();
    }

    /**
     * Aset dibatalkan: jurnal penyusutan terposting dibalik bertanggal hari ini, semua status posting jadwal ditutup
     * `skipped` (termasuk `pending`/`failed`), dan jadwal dihentikan.
     */
    public function closeDepreciation(): void {
        $this->reverseDepreciationPostedSince(null, replace: false);

        GlPostingStatus::query()
            ->where('referenceable_type', (new AssetDepreciationSchedule)->getMorphClass())
            ->whereIn('referenceable_id', $this->depreciationSchedules()->withTrashed()->pluck('id'))
            ->where('status', '!=', FormStatus::SKIPPED->value)
            ->update(['status' => FormStatus::SKIPPED->value, 'last_error' => null]);
        $this->depreciationSchedules()->delete();
    }

    /**
     * Status "fully depreciated" mengikuti jadwal: semua baris terposting, atau tanpa baris karena nilai buku sudah di
     * nilai sisa (baris bernilai 0 tidak dibuat). Dipanggil sesudah posting dan hitung ulang jadwal.
     */
    public function syncFullyDepreciated(): void {
        $full = ! $this->depreciationSchedules()
            ->whereDoesntHave('glPostingStatus', fn ($query) => $query->where('status', FormStatus::POSTED->value))
            ->exists()
            && ($this->depreciationSchedules()->exists()
                // Biaya 0 berarti belum diketahui, bukan habis disusutkan.
                || ((float) $this->total_asset_cost > 0
                    && (float) $this->total_asset_cost - $this->accumulatedDepreciation() <= (float) $this->expected_value_after_useful_life + 0.005));
        if ($full === (bool) $this->is_fully_depreciated) {
            return;
        }

        $status = $this->removeStatuses([FormStatus::FULLY_DEPRECIATED]);
        $this->update([
            'status'               => $full ? [...$status, FormStatus::FULLY_DEPRECIATED] : $status,
            'is_fully_depreciated' => $full,
        ]);
    }

    public function sell(): void {
        // Tanpa unit tersisa (disewa atau terjual habis) penjualan 0 unit malah membuat aset tampak aktif lagi.
        if ($this->available_quantity <= 0) {
            throw ValidationException::withMessages(['asset' => __('asset/asset.insufficient_available_quantity')]);
        }
        $this->addSoldQuantity($this->available_quantity);
    }

    /**
     * @param  list<FormStatus>  $blocked
     *
     * @throws ValidationException
     */
    public function assertStatusNotIn(array $blocked): void {
        if ($this->isCanceled()) {
            throw ValidationException::withMessages(['asset' => __('asset/asset.is_canceled', ['code' => $this->code])]);
        }
        $found = array_intersect(array_column((array) $this->status, 'value'), array_column($blocked, 'value'));
        if ($found !== []) {
            throw ValidationException::withMessages(['asset' => __('asset/asset.status_not_allowed', [
                'code'   => $this->code,
                'status' => FormStatus::from(reset($found))->label(),
            ])]);
        }
    }

    /** Aset yang belum disetujui, sudah dibuang, rusak, atau sedang dirawat tidak bisa disewakan atau dijual. */
    private function assertAvailableForSaleOrRent(): void {
        $this->assertStatusNotIn([
            FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::SCRAPPED,
            FormStatus::OUT_OF_ORDER, FormStatus::IN_MAINTENANCE,
        ]);
    }

    public function addRentedQuantity(float $quantity): void {
        $this->assertAvailableForSaleOrRent();
        if ($quantity > $this->available_quantity) {
            throw new BusinessRuleException(__('asset/asset.insufficient_available_quantity'));
        }
        $this->rental_quantity = (float) $this->rental_quantity + $quantity;
        $this->recomputeQuantityStatus(FormStatus::IN_RENT, FormStatus::PARTIALLY_RENTED, $this->rental_quantity);
        $this->save();
    }

    public function removeRentedQuantity(float $quantity): void {
        if ($quantity > (float) $this->rental_quantity + 0.000001) {
            throw new BusinessRuleException(__('asset/asset.return_exceeds_rented_quantity'));
        }
        $this->rental_quantity = max(0, (float) $this->rental_quantity - $quantity);
        $this->recomputeQuantityStatus(FormStatus::IN_RENT, FormStatus::PARTIALLY_RENTED, $this->rental_quantity);
        $this->save();
    }

    public function addSoldQuantity(float $quantity): void {
        $this->assertAvailableForSaleOrRent();
        if ($quantity > $this->available_quantity) {
            throw new BusinessRuleException(__('asset/asset.insufficient_available_quantity'));
        }
        $this->sold_quantity = (float) $this->sold_quantity + $quantity;
        $this->recomputeQuantityStatus(FormStatus::SOLD, FormStatus::PARTIALLY_SOLD, $this->sold_quantity);
        if ($this->available_quantity <= 0) {
            $this->disposal_date ??= now();
        }
        DB::transaction(function () {
            $this->save();

            // Terjual habis: seperti scrap, jadwal penyusutan yang belum terposting dihentikan agar tidak ada akumulasi
            // bersaldo kredit tanpa aset. Penjualan sebagian tidak menghentikan jadwal.
            if ($this->isFullySold()) {
                $this->deleteUnpostedDepreciationSchedules();
            }
        });
    }

    /**
     * Kebalikan addSoldQuantity (dipakai saat Delivery Note penjualan aset dibatalkan): kurangi sold_quantity (tidak
     * kurang dari 0), pulihkan status, kosongkan disposal_date, dan pulihkan jadwal penyusutan yang belum terposting
     * hanya bila aset tidak lagi terjual habis. Aset SCRAPPED tidak disentuh. Pemanggil wajib mengunci baris aset.
     *
     * Bila aset masih terjual habis lewat jurnal pelepasan Sales Invoice (hasFullyPostedDisposal), hanya qty yang
     * dikurangi; status, disposal_date, dan jadwal dibiarkan karena aset tetap terlepas.
     */
    public function reduceSoldQuantity(float $quantity): void {
        if (in_array(FormStatus::SCRAPPED, $this->status ?? [], true)) {
            return;
        }

        DB::transaction(function () use ($quantity) {
            $wasFullySold        = in_array(FormStatus::SOLD, $this->status ?? [], true);
            $this->sold_quantity = max(0, (float) $this->sold_quantity - $quantity);

            if ($this->isFullySold()) {
                $this->save();

                return;
            }

            $statuses  = $this->removeStatuses([FormStatus::SOLD, FormStatus::PARTIALLY_SOLD]);
            $hasActive = in_array(FormStatus::ACTIVE, $statuses, true);

            if ((float) $this->sold_quantity <= 0) {
                if ($wasFullySold && ! $hasActive) {
                    $statuses[] = FormStatus::ACTIVE;
                }
            } elseif ($this->available_quantity <= 0) {
                $statuses[] = FormStatus::SOLD;
            } else {
                if ($wasFullySold && ! $hasActive) {
                    $statuses[] = FormStatus::ACTIVE;
                }
                $statuses[] = FormStatus::PARTIALLY_SOLD;
            }

            $this->status        = $statuses;
            $this->disposal_date = null;
            $this->save();

            $this->restoreStoppedDepreciation();
        });
    }

    /**
     * Tambah/hapus status full/partial berdasar threshold available_quantity,
     * menjaga ACTIVE tetap ada selama available_quantity > 0.
     */
    private function recomputeQuantityStatus(FormStatus $fullStatus, FormStatus $partialStatus, float $movedQuantity): void {
        $statuses = $this->removeStatuses([$fullStatus, $partialStatus, FormStatus::ACTIVE]);

        // Aset yang kembali selagi rusak atau dirawat belum aktif.
        $active = $this->isUnderService() ? [] : [FormStatus::ACTIVE];
        if ($movedQuantity <= 0) {
            array_push($statuses, ...$active);
        } elseif ($this->available_quantity <= 0) {
            $statuses[] = $fullStatus;
        } else {
            array_push($statuses, ...$active, ...[$partialStatus]);
        }

        $this->status = $statuses;
    }

    public function setInMaintenance(): void {
        $this->assertStatusTransition(
            allowedFrom: [FormStatus::ACTIVE, FormStatus::ISSUED],
            to: FormStatus::IN_MAINTENANCE,
        );
        $this->status = [...$this->removeStatuses([FormStatus::ACTIVE, FormStatus::ISSUED]), FormStatus::IN_MAINTENANCE];
        $this->save();
    }

    private function isUnderService(): bool {
        return array_intersect(array_column((array) $this->status, 'value'), [FormStatus::OUT_OF_ORDER->value, FormStatus::IN_MAINTENANCE->value]) !== [];
    }

    public function setOutOfOrder(): void {
        // Aset yang disewa penuh bisa diperbaiki; status sewanya tetap. Sudah rusak tidak bisa dirusakkan lagi.
        $this->assertStatusTransition(
            allowedFrom: \in_array(FormStatus::OUT_OF_ORDER, $this->status ?? [], true)
                ? []
                : [FormStatus::ACTIVE, FormStatus::ISSUED, FormStatus::IN_MAINTENANCE, FormStatus::IN_RENT],
            to: FormStatus::OUT_OF_ORDER,
        );
        $this->status = [...$this->removeStatuses([FormStatus::ACTIVE, FormStatus::ISSUED, FormStatus::IN_MAINTENANCE]), FormStatus::OUT_OF_ORDER];
        $this->save();
    }

    public function reactivate(): void {
        $this->assertStatusTransition(
            allowedFrom: [FormStatus::OUT_OF_ORDER, FormStatus::IN_MAINTENANCE, FormStatus::ISSUED],
            to: FormStatus::ACTIVE,
        );
        $this->status = $this->removeStatuses([FormStatus::OUT_OF_ORDER, FormStatus::IN_MAINTENANCE, FormStatus::ISSUED]);
        // Disewa atau terjual habis: tidak ada unit yang aktif kembali.
        if ($this->available_quantity > 0) {
            $this->status = [...$this->status, FormStatus::ACTIVE];
        }
        $this->save();
    }

    // ─── Boot hooks ────────────────────────────────────────────────────────

    protected static function booted(): void {
        // Cabang aset = cabang lokasinya; tanpa lokasi = cabang dokumen pembeliannya (Aturan Cabang).
        static::saving(function (self $asset) {
            if (! $asset->exists || $asset->isDirty(['asset_location_id', 'branch_id', 'purchase_receipt_id', 'purchase_invoice_id'])) {
                $asset->branch_id = $asset->derivedBranchId();
            }
        });

        static::saved(function (self $asset) {
            if ($asset->wasChanged('branch_id')) {
                DB::table('asset_maintenances')->where('asset_id', $asset->id)->update(['branch_id' => AssetMaintenance::branchIdOfAsset($asset->id)]);
            }
        });

        static::saving(function (self $asset) {
            // Auto-false is_depreciable for non-company ownership (unless explicit override)
            if (
                $asset->isDirty('ownership_type')
                && $asset->ownership_type !== AssetOwnershipType::COMPANY
                && ! $asset->isDirty('is_depreciable')
            ) {
                $asset->is_depreciable = false;
            }

            // Cabang customer hanya bermakna utk pemilik customer: kosongkan saat
            // tipe berganti ke non-customer (spec asset-ownership-morph Req 3.2).
            if (
                $asset->isDirty('ownership_type')
                && $asset->ownership_type !== AssetOwnershipType::CUSTOMER
            ) {
                $asset->ownership_customer_branch_id = null;
            }

            // Default is_depreciable dari AssetCategory saat create (asset-management-core Req 2.2, keputusan
            // pemilik produk 2026-11-15): true kecuali kategori non_depreciable_category. Nilai eksplisit
            // (termasuk false) dan aturan kepemilikan non-company di atas tetap diutamakan.
            if (
                ! $asset->exists
                && $asset->asset_category_id
                && ($asset->is_depreciable === null || ! $asset->isDirty('is_depreciable'))
            ) {
                $category = AssetCategory::find($asset->asset_category_id);
                if ($category) {
                    $asset->is_depreciable = ! $category->non_depreciable_category;
                }
            }

            // Aset tanpa kategori (dibuat dari pembelian) mendapat default database `false`; nilainya baru bisa
            // diturunkan saat kategori pertama kali diisi.
            if (
                $asset->exists
                && $asset->isDirty('asset_category_id')
                && $asset->getOriginal('asset_category_id') === null
                && ! $asset->isDirty('is_depreciable')
                && ($asset->ownership_type ?? AssetOwnershipType::COMPANY) === AssetOwnershipType::COMPANY
            ) {
                $category = AssetCategory::find($asset->asset_category_id);
                if ($category) {
                    $asset->is_depreciable = ! $category->non_depreciable_category;
                }
            }

            // Validate asset_quantity > 1 only allowed when the Asset itself opts in
            if (
                ($asset->isDirty('allow_bulk_quantity') || $asset->isDirty('asset_quantity'))
                && $asset->asset_quantity > 1
                && ! $asset->allow_bulk_quantity
            ) {
                throw new BusinessRuleException(__('asset/asset.rentable_must_be_single_unit'));
            }
        });
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    private function derivedBranchId(): ?string {
        if ($this->asset_location_id !== null) {
            return DB::table('asset_locations')->where('id', $this->asset_location_id)->value('branch_id');
        }
        foreach (['purchase_receipts' => $this->purchase_receipt_id, 'purchase_invoices' => $this->purchase_invoice_id] as $table => $id) {
            if ($id !== null && ($branchId = DB::table($table)->where('id', $id)->value('branch_id')) !== null) {
                return $branchId;
            }
        }

        return null;
    }

    protected function assertStatusTransition(array $allowedFrom, FormStatus $to): void {
        $current       = $this->status ?? [];
        $currentValues = array_map(fn (FormStatus $s) => $s->value, $current);
        $allowedValues = array_map(fn (FormStatus $s) => $s->value, $allowedFrom);

        if (empty(array_intersect($allowedValues, $currentValues))) {
            throw new BusinessRuleException(
                __('asset/asset.cannot_transition_status', ['to' => $to->value]),
            );
        }
    }

    private function removeStatuses(array $remove): array {
        $removeValues = array_map(fn (FormStatus $s) => $s->value, $remove);

        return array_values(array_filter(
            $this->status ?? [],
            fn (FormStatus $s) => ! in_array($s->value, $removeValues, true),
        ));
    }
}
