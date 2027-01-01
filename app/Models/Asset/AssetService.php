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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
    public static string $service              = AssetServiceService::class;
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

    /** Servis perawatan memakai cabang lokasi asetnya, bukan cabang aktif pembuat (keputusan 29 Desember 2026). */
    protected static function booted(): void {
        static::saving(function (self $service): void {
            if ($service->type !== AssetServiceType::MAINTENANCE_TASK
                || ($service->exists && ! $service->isDirty(['type', 'asset_maintenance_task_id', 'branch_id']))) {
                return;
            }

            // Aset tanpa lokasi: cabang yang dikirim form (cabang aktif) dipakai; buatan jadwal tidak mengirimnya.
            $service->branch_id = static::assetBranchIdOfTask($service->asset_maintenance_task_id) ?? $service->branch_id;
        });
    }

    /** Cabang lokasi aset milik tugas perawatan; null bila asetnya tanpa lokasi. */
    public static function assetBranchIdOfTask(?string $taskId): ?string {
        return DB::table('asset_maintenance_tasks as tasks')
            ->join('asset_maintenances as maintenances', 'maintenances.id', '=', 'tasks.asset_maintenance_id')
            ->join('assets', 'assets.id', '=', 'maintenances.asset_id')
            ->where('tasks.id', $taskId)
            ->value('assets.branch_id');
    }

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

    /** Servis terbuka: belum selesai, dibatalkan, atau ditolak (draft termasuk). */
    public function scopeOpen(Builder $query): Builder {
        return $query->whereNull('completion_date')
            ->whereJsonDoesntContain('status', FormStatus::CANCELED->value)
            ->whereJsonDoesntContain('status', FormStatus::COMPLETED->value)
            ->whereJsonDoesntContain('status', FormStatus::REJECTED->value);
    }

    /**
     * Menolak penghapusan tugas perawatan atau jadwalnya selama masih ada servis terbuka (keputusan 1 Januari 2027).
     *
     * @param  iterable<int, string>  $taskIds
     */
    public static function assertNoOpenServices(iterable $taskIds): void {
        // Tanpa scope cabang: servis cabang lain juga menahan penghapusan.
        $codes = static::withoutGlobalScope('branch')->open()->whereIn('asset_maintenance_task_id', $taskIds)->pluck('code');
        if ($codes->isNotEmpty()) {
            throw ValidationException::withMessages(['delete' => __('asset/maintenance.has_open_service', ['codes' => $codes->implode(', ')])]);
        }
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
     * apapun selain draft/need_approval/rejected/canceled dianggap sudah lewat approval.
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
            [FormStatus::DRAFT->value, FormStatus::NEED_APPROVAL->value, FormStatus::REJECTED->value, FormStatus::CANCELED->value],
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

    /** Aktivitas dan lampirannya terkunci sesudah servis selesai (keputusan pemilik produk 26 Desember 2026). */
    public function isActivityLocked(): bool {
        return $this->completion_date !== null || \in_array(FormStatus::COMPLETED, (array) $this->status, true);
    }

    public function canCancel(): bool {
        // Kueri turunan hanya di halaman rincian; jalur batal memanggil `hasActiveDownstream()` sendiri.
        return ! \in_array(FormStatus::COMPLETED, (array) $this->status, true) && (! $this->isShowContext || ! $this->hasActiveDownstream());
    }

    /** Sales Order, Internal Order, atau Purchase Request/Order/Invoice yang berlaku (peta `SourceDocumentGuard`). */
    public function hasActiveDownstream(): bool {
        return SourceDocumentGuard::activeDependents($this)->isNotEmpty();
    }
}
