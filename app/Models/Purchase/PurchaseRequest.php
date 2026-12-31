<?php

namespace App\Models\Purchase;

use App\Enums\FormStatus;
use App\Models\Model;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Purchase\FromRequests\PurchaseRequestPoEligibility;
use App\Services\Purchase\PurchaseRequestService;
use App\Traits\DataTable;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class PurchaseRequest extends Model {
    use DataTable, HasUlids, SoftDeletes, Submitable;

    public static string $service = PurchaseRequestService::class;
    protected $guarded            = ['id'];
    protected $casts              = [
        'date'          => 'datetime',
        'required_date' => 'datetime',
    ];
    protected $appends                          = ['canCreatePo'];
    protected static array $rowActionAttributes = ['canCreatePo'];
    protected static string $defaultFormatCode  = '@[branch_code]/PR-@[iiii]/@[yy]';

    public function codeRelations() {
        return [
            'branch_code:branch.code',
            'branch_name:branch.name',
        ];
    }

    /**
     * Aksi sama dengan tombol di Purchase/PurchaseRequests/Show.jsx.
     */
    public static function expectedRelationPanels(): array {
        return [
            PurchaseOrder::class => [
                'action' => [
                    'route'      => 'purchaseOrders.create',
                    'params'     => ['ref' => 'purchaseRequest/{id}'],
                    'label'      => 'purchase.purchaseRequest.actions.create_po',
                    'permission' => 'create',
                ],
            ],
        ];
    }

    public static function templateLink() {
        return ':code';
    }

    public $keyBreadcrumb        = 'code';
    public string $formComponent = 'Purchase/PurchaseRequests/Form';
    public string $translateKey  = 'purchase.purchaseRequest';

    /**
     * Kolom yang dicari teks bebas Search Bar DataTable2 (chip "Cari") --
     * lihat DataTable::getSearchScope().
     *
     * @var list<string>
     */
    protected static array $searchScope = ['code', 'external_note', 'created_by.name'];

    protected array $configColumns = [
        'code' => [
            'show'   => true,
            'isLink' => true,
            'order'  => 0,
        ],
        'date' => [
            'show'  => true,
            'order' => 1,
        ],
        'required_date' => [
            'show'  => true,
            'order' => 2,
        ],
        'status' => [
            'show'      => true,
            'order'     => 3,
            'dependsOn' => ['status', 'items.quantity', 'items.ordered_quantity', 'items.received_quantity'],
        ],
        'items' => [
            'show'  => true,
            'order' => 10,
        ],
        'canCreatePo' => [
            'hidden'    => true,
            'dependsOn' => ['submitted_at', 'status', 'items.unordered_quantity'],
        ],
    ];

    protected function getCanCreatePoAttribute(): bool {
        return PurchaseRequestPoEligibility::isEligible($this);
    }

    protected static function loadRelationsOnShow() {
        return [
            'items',
            'items.item',
            'items.unit',
        ];
    }

    protected function replaceStatus() {
        $items            = $this->items;
        $quantity         = $items->sum('quantity');
        $orderedQuantity  = $items->sum('ordered_quantity');
        $receivedQuantity = $items->sum('received_quantity');

        if ($orderedQuantity <= 0) {
            return [];
        }

        if ($orderedQuantity < $quantity) {
            return [
                FormStatus::TO_ORDER->value => [FormStatus::PARTIALLY_ORDERED],
            ];
        }

        return [
            FormStatus::TO_ORDER->value => [$receivedQuantity >= $quantity - 0.0001 ? FormStatus::COMPLETED : FormStatus::ORDERED],
        ];
    }

    public static function relationPanel(): array {
        return [
            'title'   => 'purchase.purchaseRequest.panel.title',
            'columns' => [
                ['key' => 'code', 'label' => 'purchase.purchaseRequest.panel.code', 'align' => 'left'],
                ['key' => 'status', 'label' => 'purchase.purchaseRequest.panel.status', 'align' => 'left', 'format' => 'status'],
            ],
        ];
    }

    public function relationPanelRow(): array {
        return [
            'code'   => $this->code,
            'status' => $this->status,
        ];
    }

    public function items() {
        return $this->hasMany(PurchaseRequestItem::class)->with(['item', 'unit'])->orderBy('purchase_request_items.position')->orderBy('purchase_request_items.id');
    }

    public function canCancel(): bool {
        // Kueri turunan hanya di halaman rincian; jalur batal memeriksanya sendiri.
        return ! \in_array(FormStatus::COMPLETED, (array) $this->status, true) && (! $this->isShowContext || ! $this->hasActiveDownstream());
    }

    public function hasActiveDownstream(): bool {
        return SourceDocumentGuard::activeDependents($this)->isNotEmpty();
    }
}
