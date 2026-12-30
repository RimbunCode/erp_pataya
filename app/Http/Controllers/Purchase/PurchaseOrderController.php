<?php

namespace App\Http\Controllers\Purchase;

use App\Enums\DefaultsDocumentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchase\PurchaseOrderRequest;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\Branch;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Services\Core\Setting\DocumentDefaultsResolver;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Tax\DocumentTaxRules;
use App\Services\Purchase\ItemRequestService;
use App\Services\Purchase\PurchaseOrderService;
use App\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PurchaseOrderController extends Controller {
    public function __construct(Request $request, PurchaseOrderService $service) {
        $this->service = $service;
        parent::__construct($request, PurchaseOrder::class);
    }

    protected function enforcePermission(string $method): ?string {
        return match ($method) {
            'markDone', 'syncItems', 'reopen' => 'write',
            default                           => null,
        };
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        PurchaseOrder::dataTable($request);

        return Inertia::render('Purchase/PurchaseOrders/Index', [
            'defaults' => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::PurchaseOrder),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, $ref = null) {
        if ($ref) {
            $split    = \explode('/', $ref);
            $modelOri = $split[0] ?? null;
            if ($modelOri) {
                switch ($modelOri) {
                    case 'workOrder':
                        $wo = WorkOrder::find($split[1]);
                        if ($wo) {
                            $wo->loadRelations();
                            $defaultData = [
                                'items' => $wo->items->map(fn ($item) => [
                                    ...$item,
                                    'id'                 => Utils::generateRandom(5),
                                    'quantity'           => $item->required_quantity,
                                    'unit'               => $item->unit,
                                    'referenceable_type' => WorkOrderItem::class,
                                    'referenceable_id'   => $item->id,
                                ]),
                            ];
                        }
                        break;

                    case 'purchaseRequest':
                        $pr = PurchaseRequest::find($split[1]);
                        if ($pr) {
                            $pr->loadRelations();
                            $defaultData = [
                                'required_date' => $pr->required_date,
                                'items'         => $pr->items->map(function ($item) {
                                    return [
                                        ...$item->toArray(),
                                        'id'                 => Utils::generateRandom(5),
                                        'quantity'           => $item->unordered_quantity,
                                        'required_date'      => $item->required_date,
                                        'unit'               => $item->unit,
                                        'referenceable_type' => PurchaseRequestItem::class,
                                        'referenceable_id'   => $item->id,
                                    ];
                                }),
                            ];
                        }
                        break;

                    case 'assetService':
                        $svc = AssetService::find($split[1]);
                        if ($svc) {
                            $svc->loadRelations();
                            $defaultData = [
                                'items' => $svc->consumedItems->filter(fn ($item) => $item->item->is_stock_item)
                                    ->map(fn ($item) => [
                                        ...$item->toArray(),
                                        'id'                 => Utils::generateRandom(5),
                                        'item'               => $item->item,
                                        'quantity'           => $item->quantity,
                                        'unit'               => $item->itemUnit,
                                        'referenceable_type' => AssetServiceConsumedItem::class,
                                        'referenceable_id'   => $item->id,
                                    ]),
                            ];
                        }
                        break;

                        // spec item-request-auto-detect: batch multi-select lintas
                        // banyak Source Document (SO/IO/AssetService) sekaligus —
                        // beda dari case lain di atas yang cuma 1 parent id.
                    case 'itemRequestBatch':
                        $defaultData = [
                            'items' => app(ItemRequestService::class)->resolveBatch($split[1]),
                        ];
                        break;

                }
            }
        }
        $this->setBreadcrumbs('purchase.purchaseOrder.new');

        return Inertia::render('Purchase/PurchaseOrders/Show', [
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'defaultData'     => $defaultData ?? null,
            'defaults'        => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::PurchaseOrder),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PurchaseOrderRequest $request) {
        $data = $request->validated();
        // branch dari session
        $data['branch_id']     = $request->session()->get('currentBranch');
        $data['created_by_id'] = $request->user()->id;

        $po = DB::transaction(fn () => $this->service->create($data));

        $this->noticeRequestFromOtherBranch($po, $data['items'] ?? []);

        return redirect()->route('purchaseOrders.show', $po)->with('id', $po->id);
    }

    /**
     * Keputusan 17: PO dari PR cabang lain tetap di cabang aktif, pengguna diberi tahu. Cabang PR tidak disebut
     * karena pengguna belum tentu boleh mengaksesnya.
     */
    private function noticeRequestFromOtherBranch(PurchaseOrder $po, array $items): void {
        $requestItemIds  = collect($items)->where('referenceable_type', PurchaseRequestItem::class)->pluck('referenceable_id')->filter();
        $fromOtherBranch = $requestItemIds->isNotEmpty() && PurchaseRequest::withoutGlobalScopes()
            ->whereHas('items', fn ($query) => $query->whereIn('id', $requestItemIds))
            ->where('branch_id', '!=', $po->branch_id)
            ->exists();

        if ($fromOtherBranch) {
            session()->flash('branchSwitched', __('purchase/purchaseOrder.saved_from_other_branch_request', [
                'branch' => (string) Branch::query()->withoutGlobalScope('country')->whereKey($po->branch_id)->value('name'),
            ]));
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(PurchaseOrder $purchaseOrder) {
        $this->setBreadcrumbs($purchaseOrder);
        $purchaseOrder->showDetail();

        return Inertia::render('Purchase/PurchaseOrders/Show', [
            'invoicePrices'   => fn () => $this->service->invoicePriceDifferences($purchaseOrder),
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'purchaseOrder'   => function () use ($purchaseOrder) {
                $purchaseOrder->loadRelations();

                return $purchaseOrder;
            },
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(PurchaseOrderRequest $request, PurchaseOrder $purchaseOrder) {
        $data = $request->validated();
        DB::transaction(fn () => $this->service->update($purchaseOrder, $data));

        return redirect()->back();
    }

    /**
     * Submit Purchase Order.
     */
    public function submit(Request $request, PurchaseOrder $purchaseOrder) {
        $po = $this->service->submit($purchaseOrder);

        return redirect()->back();
    }

    /**
     * Sinkron pajak dan gudang baris PO dari Invoice dan Receipt; qty dan harga pesanan tetap.
     */
    public function syncItems(PurchaseOrder $purchaseOrder) {
        SourceDocumentGuard::assertOrderInEffect($purchaseOrder);
        $syncLog = $this->service->syncItems($purchaseOrder);

        return back()->with('success', 'Items berhasil disinkronisasi.');
    }

    public function reopen(PurchaseOrder $purchaseOrder) {
        $this->service->reopen($purchaseOrder);

        return back()->with('success', true);
    }

    /**
     * Validasi receipt == invoice qty, lalu finalisasi PO sebagai COMPLETED.
     */
    public function markDone(PurchaseOrder $purchaseOrder) {
        try {
            $result = $this->service->markDone($purchaseOrder);

            return back()->with('success', 'Purchase Order telah selesai.');
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }
    }
}
