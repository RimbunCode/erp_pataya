<?php

namespace App\Http\Controllers\Purchase;

use App\Enums\DefaultsDocumentType;
use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchase\PurchaseReceiptRequest;
use App\Models\Asset\Asset;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Core\BranchAccess;
use App\Services\Core\Setting\DocumentDefaultsResolver;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Purchase\PurchaseReceiptService;
use App\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PurchaseReceiptController extends Controller {
    public function __construct(Request $request, PurchaseReceiptService $service) {
        $this->service = $service;
        parent::__construct($request, PurchaseReceipt::class);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        PurchaseReceipt::dataTable($request);

        return Inertia::render('Purchase/PurchaseReceipts/Index', [
            'defaults' => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::PurchaseReceipt),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, ?string $ref = null) {
        if ($ref) {
            $split    = \explode('/', $ref);
            $modelOri = $split[0] ?? null;
            if ($modelOri) {
                switch ($modelOri) {
                    case 'purchaseOrder':
                        // Sumber di cabang lain: tawarkan pindah cabang, bukan form kosong (W11C-13, W11C-15).
                        BranchAccess::confirmSourceDocumentBranch($request, PurchaseOrder::class, $split[1] ?? null);
                        $purchaseOrder = PurchaseOrder::find($split[1]);
                        // Pesanan "Selesai" tidak ditawarkan sebagai sumber.
                        if ($purchaseOrder && ! \in_array(FormStatus::COMPLETED, (array) $purchaseOrder->status, true)) {
                            $purchaseReceipt = PurchaseReceipt::where('purchase_order_id', $purchaseOrder->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($purchaseReceipt) {
                                return redirect()->route('purchaseReceipts.show', $purchaseReceipt);
                            }
                            $purchaseOrder->loadRelations();

                            $defaultData = [
                                'date'           => now(),
                                'purchase_order' => $purchaseOrder,
                                'supplier'       => $purchaseOrder->supplier,
                                'items'          => $purchaseOrder->items->map(function ($item) {
                                    return [
                                        'id'                     => Utils::generateRandom(5),
                                        'purchase_order_item'    => $item,
                                        'purchase_order_item_id' => $item->id,
                                        'description'            => $item->description,
                                        'quantity'               => round((float) $item->unreceived_quantity, 6),
                                        'unit'                   => $item->unit,
                                        'conversion_factor'      => $item->conversion_factor,
                                        'target_warehouse'       => $item->targetWarehouse,
                                    ];
                                }),

                            ];
                        }
                        break;

                    case 'purchaseReceipt':
                        $purchaseReceiptTarget = PurchaseReceipt::find($split[1]);
                        if ($purchaseReceiptTarget) {
                            $purchaseReceipt = PurchaseReceipt::where('return_against_id', $purchaseReceiptTarget->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($purchaseReceipt) {
                                return redirect()->route('purchaseReceipts.show', $purchaseReceipt);
                            }

                            $purchaseReceiptTarget->loadRelations();
                            $defaultData = [
                                'is_return'      => true,
                                'return_against' => $purchaseReceiptTarget,
                                'date'           => now(),
                                'purchase_order' => $purchaseReceiptTarget->purchaseOrder,
                                'supplier'       => $purchaseReceiptTarget->supplier,
                                'items'          => $purchaseReceiptTarget->items->map(function ($item) {
                                    return [
                                        'id'                     => Utils::generateRandom(5),
                                        'return_against_item_id' => $item->id,
                                        'purchase_order_item'    => $item->purchaseOrderItem,
                                        'purchase_order_item_id' => $item->purchase_order_item_id,
                                        'item'                   => $item->purchase_order_item_id ? null : $item->item,
                                        'description'            => $item->description,
                                        'quantity'               => $item->quantity,
                                        'unit'                   => $item->unit,
                                        'conversion_factor'      => $item->conversion_factor,
                                        'target_warehouse'       => $item->targetWarehouse,
                                    ];
                                }),

                            ];
                        }
                        break;

                }
            }
        }

        $this->setBreadcrumbs('purchase.purchaseReceipt.new');

        return Inertia::render('Purchase/PurchaseReceipts/Show', [
            'defaultData' => $defaultData ?? [],
            'defaults'    => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::PurchaseReceipt),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(PurchaseReceiptRequest $request) {
        $data = $request->validated();
        // Cabang mengikuti dokumen referensi (PO dan dokumen yang diretur), bukan cabang aktif; tanpa cabang referensi cabang sesi
        // seperti dulu. Ditolak sebelum apa pun ditulis bila referensinya lintas cabang atau cabangnya tidak dapat dijangkau pengguna.
        $referenceBranch = app(DerivedDocumentBranch::class)->forPurchaseReceipt($data);
        DB::beginTransaction();

        $data['branch_id']     = $referenceBranch ?? $request->session()->get('currentBranch');
        $data['created_by_id'] = $request->user()->id;

        $purchaseReceipt = $this->service->create($data);

        DB::commit();
        app(FinanceBranchAccess::class)->noticeSavedBranch($purchaseReceipt->branch_id);

        return redirect()->route('purchaseReceipts.show', $purchaseReceipt)->with('id', $purchaseReceipt->id);
    }

    /**
     * Display the specified resource.
     */
    public function show(PurchaseReceipt $purchaseReceipt) {
        $this->setBreadcrumbs($purchaseReceipt);
        $purchaseReceipt->showDetail();

        // Load fixed-asset items for completion indicator
        $itemIds     = $purchaseReceipt->items()->pluck('id');
        $fixedAssets = Asset::whereIn('purchase_receipt_item_id', $itemIds)
            ->select('id', 'asset_name', 'code', 'asset_quantity', 'asset_category_id', 'asset_location_id', 'purchase_receipt_item_id')
            ->get();

        return Inertia::render('Purchase/PurchaseReceipts/Show', [
            'purchaseReceipt' => function () use ($purchaseReceipt) {
                $purchaseReceipt->loadRelations();

                return $purchaseReceipt;
            },
            'fixedAssets' => $fixedAssets,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id) {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(PurchaseReceiptRequest $request, PurchaseReceipt $purchaseReceipt) {
        $data = $request->validated();
        // Cabang tidak pernah dari input: nilai yang disisipkan dari cabang sesi dibuang, lalu diturunkan ulang dari
        // dokumen referensi (keputusan pemilik produk 11 Desember 2026); tanpa referensi bercabang cabang tersimpan tetap.
        unset($data['branch_id'], $data['branch']);
        $referenceBranch = app(DerivedDocumentBranch::class)->forPurchaseReceipt($data);
        if ($referenceBranch !== null) {
            $data['branch_id'] = $referenceBranch;
        }
        DB::beginTransaction();

        $updated = $this->service->update($purchaseReceipt, $data);

        DB::commit();
        app(FinanceBranchAccess::class)->noticeSavedBranch($updated->branch_id);

        return redirect()->back();
    }

    public function submit(PurchaseReceipt $purchaseReceipt) {
        // PO sumber bisa batal sesudah draft disimpan. Retur dinilai lewat dokumen asalnya.
        if ($purchaseReceipt->return_against_id === null && $purchaseReceipt->purchase_order_id !== null) {
            $problem = SourceDocumentGuard::problem('purchase_orders', $purchaseReceipt->purchase_order_id, 'supplier_id', $purchaseReceipt->supplier_id, lock: true);
            if ($problem !== null) {
                throw ValidationException::withMessages(['status' => __($problem === 'inactive' ? 'purchase/purchaseReceipt.validation.source_order_not_active' : 'purchase/purchaseReceipt.validation.source_order_other_supplier')]);
            }
        }

        $this->service->submit($purchaseReceipt);

        return redirect()->back();
    }
}
