<?php

namespace App\Models\Service;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Inventory\ItemVariant;
use App\Models\Model;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Sales\Customer;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Service\WorkOrderService;
use App\Traits\DataTable;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WorkOrder extends Model {
    use DataTable, HasUlids, SoftDeletes, Submitable;

    /**
     * Fitur ini sudah digantikan AssetService (menu disembunyikan di
     * DeskSeeder), tapi model & data tetap dipertahankan. Alias di-set eksplisit
     * supaya Permission.name tidak bentrok dengan AssetService yang sekarang
     * memakai nama "Work Order" (lihat AssetService::$alias).
     */
    public static string $alias = 'Work Order (Lama)';

    public static string $service = WorkOrderService::class;
    protected $guarded            = ['id'];
    protected $casts              = [
        'date'         => 'datetime',
        'started_at'   => 'datetime',
        'completed_at' => 'datetime',
    ];
    protected $appends = ['for_internal'];

    protected function forInternal(): Attribute {
        return new Attribute(get: fn () => $this->customer_id == null);
    }

    protected static string $defaultFormatCode = '@[branch_code]/WO-@[iiii]/@[yy]';

    public function codeRelations() {
        return [
            'branch_code:branch.code',
            'branch_name:branch.name',
        ];
    }

    public $keyBreadcrumb = 'code';

    protected static function loadRelationsOnShow() {
        return [
            'items',
            'items.item',
            'items.unit',
            'customer',
            'customerBranch',
            'itemService',
        ];
    }

    /**
     * Aksi PR sama dengan dropdown di Services/WorkOrders/Show.jsx. Tombol SO/IO
     * di dropdown itu tidak masuk panel, sesuai cakupan spec.
     */
    public static function expectedRelationPanels(): array {
        return [
            PurchaseRequest::class => [
                'action' => [
                    'route'      => 'purchaseRequests.create',
                    'params'     => ['ref' => 'workOrder/{id}'],
                    'label'      => 'service.workOrder.actions.create_pr',
                    'permission' => 'create',
                ],
            ],
        ];
    }

    public static function templateLink() {
        return ':code';
    }

    public string $formComponent   = 'Services/WorkOrders/Form';
    public string $translateKey    = 'service.workOrder';
    protected array $configColumns = [
        'code' => [
            'isLink' => true,
            'show'   => true,
            'order'  => 0,
        ],
        'date' => [
            'type'  => 'date',
            'show'  => true,
            'order' => 1,
        ],
        'branch',
        'for_internal' => [
            'type'      => 'boolean',
            'show'      => true,
            'width'     => 'fit',
            'order'     => 3,
            'dependsOn' => ['customer_id'],
        ],
        'items' => [
            'show'  => true,
            'order' => 10,
        ],
        'customer' => [
            'show'      => true,
            'order'     => 4,
            'groupable' => true,
        ],
        'customerBranch' => [
            'disabledNavigation' => true,
        ],
        'itemService' => [
            'show'  => true,
            'order' => 5,
        ],
        'status' => [
            'show'  => true,
            'order' => 8,
        ],
        'customer_name' => [
            'ignore' => true,
        ],
        'customer_branch_name' => [
            'ignore' => true,
        ],
        'item_service_name' => [
            'ignore' => true,
        ],
    ];

    public function branch() {
        return $this->belongsTo(Branch::class);
    }

    public function items() {
        return $this->hasMany(WorkOrderItem::class)->with(['item', 'unit'])->orderBy('work_order_items.position')->orderBy('work_order_items.id');
    }

    public function customer() {
        return $this->belongsTo(Customer::class);
    }

    public function customerBranch() {
        return $this->belongsTo(Branch::class, 'customer_branch_id');
    }

    public function itemService() {
        return $this->belongsTo(ItemVariant::class, 'item_service_id');
    }

    public function canCancel(): bool {
        // Kueri turunan hanya di halaman rincian; jalur batal memanggil `hasActiveDownstream()` sendiri.
        return ! \in_array(FormStatus::COMPLETED, (array) $this->status) && (! $this->isShowContext || ! $this->hasActiveDownstream());
    }

    public function hasActiveDownstream(): bool {
        return SourceDocumentGuard::hasActiveDependent('sales_orders', self::class, $this->id)
            || SourceDocumentGuard::hasActiveDependent('internal_orders', self::class, $this->id);
    }

    /**
     * Jumlah (satuan dasar) per barang yang sudah dipesan lewat Sales Order yang diajukan dan tidak ditolak atau batal.
     *
     * @param  ?string  $currentOrderId  Sales Order yang sedang diajukan (statusnya masih draft)
     * @return array<string, float>
     */
    public function orderedQuantities(?string $currentOrderId = null): array {
        return $this->orderedLines($currentOrderId)
            ->groupBy('sales_order_items.item_id')
            ->selectRaw('sales_order_items.item_id as item_id, sum(sales_order_items.quantity * sales_order_items.conversion_factor) as ordered')
            ->pluck('ordered', 'item_id')
            ->map(fn ($quantity) => (float) $quantity)
            ->all();
    }

    /**
     * Baris yang masih bersisa beserta jumlah sisanya (satuan baris). Barang yang berulang menghabiskan jumlah pesanan
     * baris demi baris.
     *
     * @return Collection<int, array{item: WorkOrderItem, quantity: float}>
     */
    public function unorderedLines(): Collection {
        $ordered = $this->orderedQuantities();

        return $this->items->map(function (WorkOrderItem $item) use (&$ordered): array {
            $factor = (float) $item->conversion_factor ?: 1;
            $taken  = min($ordered[$item->item_variant_id] ?? 0, (float) $item->remaining_quantity * $factor);
            if ($taken > 0) {
                $ordered[$item->item_variant_id] -= $taken;
            }

            return ['item' => $item, 'quantity' => round((float) $item->remaining_quantity - $taken / $factor, 6)];
        })->filter(fn (array $line): bool => $line['quantity'] > 0)->values()->toBase();
    }

    public function hasUnorderedQuantity(?string $currentOrderId = null): bool {
        $required = $this->items()->get()
            ->whereNotNull('item_variant_id')
            ->groupBy('item_variant_id')
            ->map(fn ($rows) => $rows->sum(fn ($row) => (float) $row->quantity * ((float) $row->conversion_factor ?: 1)));
        // Tanpa baris barang yang bisa dihitung: satu Sales Order dianggap menghabiskan.
        if ($required->isEmpty()) {
            return ! $this->orderedLines($currentOrderId)->exists();
        }
        $ordered = $this->orderedQuantities($currentOrderId);

        return $required->contains(fn (float $quantity, string $itemId): bool => round($quantity - ($ordered[$itemId] ?? 0), 6) > 0);
    }

    private function orderedLines(?string $currentOrderId): Builder {
        return DB::table('sales_order_items')
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.sales_order_id')
            ->where('sales_orders.referenceable_type', self::class)
            ->where('sales_orders.referenceable_id', $this->id)
            ->whereNull('sales_orders.deleted_at')
            ->whereNull('sales_order_items.deleted_at')
            ->where(function (Builder $query) use ($currentOrderId): void {
                $query->where(function (Builder $query): void {
                    foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
                        $query->whereJsonDoesntContain('sales_orders.status', $inactive->value);
                    }
                })->orWhere('sales_orders.id', $currentOrderId);
            });
    }
}
