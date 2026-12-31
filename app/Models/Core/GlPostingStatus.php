<?php

namespace App\Models\Core;

use App\Casts\FormStatusCast;
use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Model;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Traits\DataTable;
use App\Traits\GuardsGenericLookup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GlPostingStatus extends Model {
    use DataTable, GuardsGenericLookup, HasUlids;

    /**
     * Jenis dokumen sumber yang menulis status posting. Dipakai pemuatan sumber dan lookup umum (tanpa memindai tabel);
     * keputusan "jenis ini punya kolom cabang atau tidak" ada di `FinanceBranchAccess::sourceHasBranchColumn`.
     *
     * @var list<class-string<\Illuminate\Database\Eloquent\Model>>
     */
    public const SOURCE_TYPES = [
        Asset::class, AssetDepreciationSchedule::class, AssetValueAdjustment::class, DeliveryNote::class,
        PurchaseInvoice::class, PurchaseReceipt::class, SalesInvoice::class, SalesInvoiceItem::class,
    ];

    protected $guarded = ['id'];
    protected $casts   = [
        'status'    => FormStatusCast::class,
        'posted_at' => 'datetime',
    ];
    protected $appends          = ['canRetry'];
    public string $translateKey = 'core.glPostingStatus';

    /**
     * Atribut accessor yang selalu di-SELECT DataTable (dipakai `enabled` row action retry).
     *
     * @var list<string>
     */
    protected static array $rowActionAttributes = ['canRetry'];

    public static function templateLink() {
        return ':referenceable_type - :status';
    }

    protected array $configColumns = [
        'referenceable_type' => [
            'show'  => true,
            'order' => 0,
        ],
        'referenceable' => [
            'show'   => true,
            'isLink' => false,
            'order'  => 1,
        ],
        'status' => [
            'show'  => true,
            'order' => 2,
        ],
        'retry_count' => [
            // Bilangan bulat: `decimalScale` ditimpa format angka perusahaan, `numberFormat` tidak.
            'numberFormat' => '#,###',
            'show'         => true,
            'order'        => 3,
        ],
        'last_error' => [
            'show'  => true,
            'order' => 4,
        ],
        'posted_at' => [
            'type'  => 'datetime',
            'show'  => true,
            'order' => 5,
        ],
        'created_at' => [
            'type'  => 'datetime',
            'show'  => true,
            'order' => 6,
        ],
        // Atribut untuk `enabled` row action retry; bukan kolom tabel (hidden).
        'canRetry' => [
            'hidden'    => true,
            'dependsOn' => ['status', 'referenceable_type'],
        ],
    ];

    protected function getCanRetryAttribute(): bool {
        // Pelepasan aset `pending` juga bisa diulang: job antreannya bisa hilang, dan returnya menahan faktur berikutnya
        // (31 Desember 2026). Aman bila job asli masih jalan: jurnal tidak ganda (`processed_at`), dan
        // `retry()` memeriksa ulang status di bawah kunci.
        return $this->status === FormStatus::FAILED
            || ($this->status === FormStatus::PENDING && $this->getAttribute('referenceable_type') === SalesInvoiceItem::class);
    }

    protected static function permissions(): array {
        return ['select', 'read', 'write'];
    }

    /**
     * Lewat endpoint lookup umum status hanya keluar bila dokumen sumbernya boleh diakses pengguna (aturan cabang yang
     * sama dengan halaman daftar: `FinanceBranchAccess::scopeSources`); jenis tanpa kolom cabang yang bukan sumber aset tetap
     * tampil, sumber aset dinilai dari lokasi asetnya.
     *
     * @param  Builder<GlPostingStatus>  $query
     */
    public static function constrainLookupParent(Builder $query): void {
        app(FinanceBranchAccess::class)->scopeSources($query, types: self::SOURCE_TYPES);
    }

    /**
     * Dokumen sumber posting. `morphWith` memuat relasi yang dirujuk `templateLink` anak
     * (`:asset.asset_name` pada jadwal depresiasi, `:asset`/`:item` pada baris Sales Invoice) karena child
     * morph di-SELECT tanpa relasi bersarang; tanpa ini label tampil sebagai token mentah (`:item`).
     *
     * Sumber ber-`HasBranch` yang tabelnya tidak punya kolom cabang, dan sumber aset (cabangnya dari lokasi aset; kolom
     * `assets.branch_id` tidak pernah diisi), dimuat tanpa scope cabang: scope itu menambahkan kolom yang tidak ada atau
     * kosong dan membuat daftar atau ulang posting gagal bagi pengguna berbatas cabang. Batas cabang dokumen sumber dinilai
     * terpisah (`FinanceBranchAccess`).
     */
    public function referenceable(): MorphTo {
        $withoutBranchScope = [];
        foreach (self::SOURCE_TYPES as $type) {
            if (FinanceBranchAccess::sourceLoadsWithoutBranchScope($type)) {
                $withoutBranchScope[$type] = fn (Builder $query) => $query->withoutGlobalScope('branch');
            }
        }

        return $this->morphTo()->morphWith([
            AssetDepreciationSchedule::class => ['asset'],
            SalesInvoiceItem::class          => ['item', 'asset'],
        ])->constrain($withoutBranchScope);
    }

    /**
     * Dokumen sumber untuk ulang posting (pemuatan malas, tidak melewati `constrain` di atas): aturan scope cabang sama
     * dengan `referenceable()`.
     */
    public function sourceDocument(): ?\Illuminate\Database\Eloquent\Model {
        $type = $this->getRawOriginal('referenceable_type');
        if (\in_array($type, self::SOURCE_TYPES, true) && FinanceBranchAccess::sourceLoadsWithoutBranchScope($type)) {
            return $type::query()->withoutGlobalScope('branch')->find($this->getRawOriginal('referenceable_id'));
        }

        return $this->referenceable;
    }

    public function scopePending(Builder $query): Builder {
        return $query->where('status', FormStatus::PENDING);
    }

    public function scopeFailed(Builder $query): Builder {
        return $query->where('status', FormStatus::FAILED);
    }

    /**
     * Ringkasan galat yang aman ditampilkan di daftar Status Posting GL. Galat basis data (berisi SQL dan nilai binding)
     * diganti pesan umum; galat lain dipotong. Rincian lengkap dicatat ke log aplikasi.
     */
    public static function safeError(\Throwable $e): string {
        Log::error('Posting GL gagal: ' . $e->getMessage(), ['exception' => $e]);

        // Galat basis data bisa dibungkus exception lain: telusuri rantai `previous`.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException || $cause instanceof \PDOException) {
                return __('core/glPostingStatus.safe_error.database');
            }
        }

        return Str::limit($e->getMessage(), 500);
    }
}
