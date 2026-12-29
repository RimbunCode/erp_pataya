<?php

namespace App\Models\Asset;

use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Core\Branch;
use App\Models\Model;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Sales\Customer;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Services\Asset\AssetServiceService;
use App\Services\Core\SourceDocumentGuard;
use App\Traits\DataTable;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class AssetService extends Model {
    use DataTable, HasFactory, HasUlids, SoftDeletes, Submitable;

    public static string $alias = 'Work Order';

    // Requirement (bug fix, CI): TANPA @[branch_code] -- placeholder itu
    // butuh $data['branch']['code'] ter-resolve di setiap create()/submit()/
    // complete()/cancel() (FormatingSeries::generate() melempar Error keras
    // kalau tidak ketemu), tapi AssetService TIDAK PERNAH punya konsep
    // branch wajib sepanjang siklus hidupnya (banyak test & sebagian jalur
    // produksi membuat/mengubah AssetService tanpa branch_id sama sekali).
    // Format "WO-@[iiii]/@[yy]" tetap mirip WorkOrder tanpa butuh resolusi
    // relasi apa pun (placeholder bawaan doang).
    protected static string $defaultFormatCode = 'WO-@[iiii]/@[yy]';
    protected static $service                  = AssetServiceService::class;
    public string $formComponent               = 'Asset/Services/Form';
    public string $translateKey                = 'asset.service';
    protected $guarded                         = ['id'];
    protected $casts                           = [
        'type'                   => AssetServiceType::class,
        'failure_date'           => 'datetime',
        'completion_date'        => 'datetime',
        'start_date'             => 'datetime',
        'capitalize_repair_cost' => 'boolean',
        'bill_to_renter'         => 'boolean',
        'generated_by_schedule'  => 'boolean',
    ];

    /**
     * Empat aksi sama dengan dropdown Actions di Asset/Services/Show.jsx. Setiap
     * aksi membawa ref assetService/{id}.
     */
    public static function expectedRelationPanels(): array {
        return [
            PurchaseRequest::class => [
                'action' => [
                    'route'      => 'purchaseRequests.create',
                    'params'     => ['ref' => 'assetService/{id}'],
                    'label'      => 'asset.service.actions.create_pr',
                    'permission' => 'create',
                ],
            ],
            PurchaseOrder::class => [
                'action' => [
                    'route'      => 'purchaseOrders.create',
                    'params'     => ['ref' => 'assetService/{id}'],
                    'label'      => 'asset.service.actions.create_po',
                    'permission' => 'create',
                ],
            ],
            SalesOrder::class => [
                'action' => [
                    'route'      => 'salesOrders.create',
                    'params'     => ['ref' => 'assetService/{id}'],
                    'label'      => 'asset.service.actions.create_so',
                    'permission' => 'create',
                ],
            ],
            InternalOrder::class => [
                'action' => [
                    'route'      => 'internalOrders.create',
                    'params'     => ['ref' => 'assetService/{id}'],
                    'label'      => 'asset.service.actions.create_io',
                    'permission' => 'create',
                ],
            ],
        ];
    }

    public static function templateLink() {
        return ':code';
    }

    protected array $configColumns = [
        'canDelete' => [
            'dependsOn' => ['status', 'generated_by_schedule', 'amended_from_id', 'asset_maintenance_task_id'],
        ],
        'code' => [
            'show'   => true,
            'order'  => 0,
            'isLink' => true,
        ],
        'type' => [
            'show'       => true,
            'order'      => 1,
            'valueTrans' => 'asset.service.type',
            'groupable'  => true,
        ],
        /**
         * Requirement 7.1/7.2, spec asset-service-billing: relasi ini HARUS
         * terdaftar di configColumns (walau hidden) supaya bisa diminta lewat
         * prop `with` LinkModel — resolver ModelController/DataTableColumnSelector
         * menolak (RelationNotFoundException) atau diam-diam membuang relasi
         * yang tidak terdaftar di sini, TERMASUK accessor Attribute:: (sudah
         * dicoba & terbukti tidak didukung sama sekali oleh mekanisme ini).
         */
        'customer' => [
            'type'   => 'relation',
            'hidden' => true,
        ],
        'customerBranch' => [
            'type'   => 'relation',
            'hidden' => true,
        ],
        'asset' => [
            'type'   => 'relation',
            'hidden' => true,
        ],
        // Barang yang dikonsumsi; relasi hasMany harus terdaftar agar tercetak di
        // print template. Tersembunyi dari tabel.
        'consumedItems' => [
            'hidden' => true,
        ],
        'status' => [
            'show'       => true,
            'order'      => 2,
            'valueTrans' => 'status',
        ],
    ];

    protected static function loadRelationsOnShow() {
        return [
            'asset',
            'assetMaintenanceTask.assetMaintenance.asset',
            'activities.pic',
            'activities.files',
            'consumedItems.item',
            'consumedItems.itemUnit',
            'branch',
            'customer',
            'customerBranch',
        ];
    }

    public function asset(): BelongsTo {
        return $this->belongsTo(Asset::class);
    }

    public function assetMaintenanceTask(): BelongsTo {
        return $this->belongsTo(AssetMaintenanceTask::class);
    }

    /**
     * Requirement 6 AC8: urutan tampilan DAN basis "activity terakhir"
     * (dipakai isFullyChecked(), prefill FE, dst) — action_date ASC, id
     * ASC tie-break. Activity paling akhir dalam koleksi = action_date
     * terbesar (bisa beda dari urutan simpan kalau di-backdate).
     */
    public function activities(): HasMany {
        return $this->hasMany(AssetServiceActivity::class)
            ->orderBy('action_date')
            ->orderBy('id');
    }

    public function consumedItems(): HasMany {
        return $this->hasMany(AssetServiceConsumedItem::class)->orderBy('asset_service_consumed_items.position')->orderBy('asset_service_consumed_items.id');
    }

    /**
     * Asset terkait, diturunkan sesuai type: repair → asset_id langsung,
     * maintenance_task → via chain assetMaintenanceTask.assetMaintenance.asset.
     */
    public function resolvedAsset(): ?Asset {
        return $this->type === AssetServiceType::REPAIR
            ? $this->asset
            : $this->assetMaintenanceTask?->assetMaintenance?->asset;
    }

    /**
     * Requirement 6 AC4 (redefinisi): AssetServiceActivity::booted() (lihat
     * model itu) menjaga `status` di sini SELALU sinkron dengan status
     * activity ber-action_date terbesar — cukup baca langsung, tidak perlu
     * requery activities lagi.
     */
    public function isFullyChecked(): bool {
        return in_array(FormStatus::COMPLETED, $this->status ?? [], true);
    }

    /**
     * Requirement 8 AC6: satu-satunya definisi "AssetService sudah lewat
     * tahap approval" — dipakai ulang di 5 titik consumer yang sebelumnya
     * cek literal FormStatus::APPROVED (AssetServiceController::assertApproved(),
     * SalesOrderRequest, InternalOrderRequest, Show.jsx, Form.jsx). Status
     * apapun selain draft/need_approval/canceled dianggap sudah lewat approval.
     */
    public function hasPassedApproval(): bool {
        // Status kosong/null (belum pernah di-set) BUKAN "sudah lewat
        // approval" -- array_intersect([], ...) === [] vacuously true kalau
        // tidak di-guard eksplisit di sini.
        if (($this->status ?? []) === []) {
            return false;
        }

        return array_intersect(
            array_map(fn (FormStatus $s) => $s->value, $this->status),
            [FormStatus::DRAFT->value, FormStatus::NEED_APPROVAL->value, FormStatus::CANCELED->value],
        ) === [];
    }

    public function totalRepairCost(): float {
        return (float) $this->consumedItems()->sum('total_value');
    }

    /**
     * Requirement 10.2, spec asset-service-billing: PENGECUALIAN sadar —
     * customer/customerBranch di sini adalah master data (bukan dokumen
     * transaksi Sales), snapshot penyewa aktif Asset saat billToRenter()
     * dipanggil. AssetService TETAP TIDAK boleh punya relasi ke SalesOrder/
     * SalesOrderItem/SalesInvoice/DeliveryNote manapun. Pengecualian (29 Desember 2026): `hasActiveDownstream()` hanya
     * membaca SO/IO untuk menahan pembatalan; bukan relasi atau field.
     */
    public function customer(): BelongsTo {
        return $this->belongsTo(Customer::class);
    }

    public function customerBranch(): BelongsTo {
        return $this->belongsTo(Branch::class, 'customer_branch_id');
    }

    /**
     * Requirement 6, spec asset-service-billing: snapshot (beku) penyewa aktif
     * Asset terkait saat dipanggil — TIDAK berubah lagi otomatis walau status
     * rental Asset berubah setelahnya.
     */
    public function billToRenter(?string $renterId = null): void {
        $renters = $this->resolvedAsset()?->activeRenters();
        if (! $renters?->isNotEmpty()) {
            throw new LogicException(__('asset/service.not_currently_rented'));
        }
        // Lebih dari satu penyewa: pengguna yang menentukan (keputusan pemilik produk 26 Desember 2026).
        $renter = $renterId === null && $renters->count() === 1 ? $renters->first() : $renters->firstWhere('id', $renterId);
        if (! $renter) {
            throw new LogicException(__('asset/service.choose_renter'));
        }

        $this->update([
            'bill_to_renter'     => true,
            'customer_id'        => $renter->customer_id,
            'customer_branch_id' => $renter->customer_branch_id,
        ]);
    }

    /**
     * Draft siklus buatan jadwal tidak boleh dihapus manual selama tugasnya ada (keputusan pemilik produk 26 Desember 2026);
     * tanpa draft itu siklus perawatan berhenti. Salinan hasil amend bukan buatan jadwal.
     */
    public function isProtectedScheduleDraft(): bool {
        return $this->generated_by_schedule
            && $this->amended_from_id === null
            && \in_array(FormStatus::DRAFT, (array) $this->status, true)
            && $this->assetMaintenanceTask?->assetMaintenance !== null;
    }

    public function canDelete(): bool {
        return ! $this->isProtectedScheduleDraft();
    }

    /** Aktivitas dan lampirannya terkunci sesudah servis selesai (keputusan pemilik produk 26 Desember 2026). */
    public function isActivityLocked(): bool {
        return $this->completion_date !== null || \in_array(FormStatus::COMPLETED, (array) $this->status, true);
    }

    public function canCancel(): bool {
        // Kueri turunan hanya di halaman rincian; jalur batal memanggil `hasActiveDownstream()` sendiri.
        return ! \in_array(FormStatus::COMPLETED, (array) $this->status, true) && (! $this->isShowContext || ! $this->hasActiveDownstream());
    }

    /** Sales Order atau Internal Order yang berlaku, lewat tautan header maupun baris. */
    public function hasActiveDownstream(): bool {
        $sources = [
            self::class                     => [$this->id],
            AssetServiceConsumedItem::class => $this->consumedItems()->pluck('id')->all(),
        ];

        return SourceDocumentGuard::hasActiveDependent('sales_orders', self::class, $this->id)
            || SourceDocumentGuard::hasActiveDependent('internal_orders', self::class, $this->id)
            || SourceDocumentGuard::hasActiveLineDependent('sales_order_items', 'sales_orders', 'sales_order_id', $sources)
            || SourceDocumentGuard::hasActiveLineDependent('internal_order_items', 'internal_orders', 'internal_order_id', $sources);
    }
}
