<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StockEntryRequest;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryItem;
use App\Models\Service\WorkOrder;
use App\Rules\UsableWarehouse;
use App\Services\Core\PermissionChecker;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Inventory\StockEntryService;
use App\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class StockEntryController extends Controller {
    public function __construct(Request $request, StockEntryService $service) {
        $this->service = $service;
        parent::__construct($request, StockEntry::class);
    }

    protected function hideRestrictedColumns(Model $data): void {
        \assert($data instanceof StockEntry);
        $data->hideRatesUnlessVisibleTo(PermissionChecker::forUser(request()));
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        StockEntry::dataTable($request);

        return Inertia::render('Inventory/StockEntries/Index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, ?string $ref = null) {
        if ($ref) {
            $select   = $request->has('select') ? $request->select : null;
            $split    = \explode('/', $ref);
            $modelOri = $split[0] ?? null;
            if ($modelOri) {
                switch ($modelOri) {
                    case 'workOrder':
                        $workOrder = WorkOrder::find($split[1] ?? null);
                        if ($workOrder) {
                            $defaultData = [
                                'date'               => now(),
                                'referenceable_type' => WorkOrder::class,
                                'referenceable_id'   => $workOrder->id,
                                'referenceable'      => $workOrder,
                                'type'               => 'item_consumption',
                                'branch_id'          => $workOrder->branch_id,
                                'items'              => $workOrder->items->map(fn ($item) => [
                                    'id'   => Utils::generateRandom(5),
                                    'item' => $item->item,
                                ]),
                            ];
                        }
                        break;

                }
            }
        }
        $this->setBreadcrumbs('inventory.stockEntry.new');

        return Inertia::render('Inventory/StockEntries/Show', [
            'defaultData' => $defaultData ?? null,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StockEntryRequest $request) {
        $data = $request->validated();
        // Sumber header hanya Work Order yang terlihat oleh pengguna (scope cabang) dan belum batal atau ditolak.
        $sourceType = $data['referenceable_type'] ?? null;
        if (filled($sourceType) && ($sourceType !== WorkOrder::class
            || ! WorkOrder::query()->whereKey($data['referenceable_id'])->exists()
            || SourceDocumentGuard::problem('work_orders', $data['referenceable_id'], blocked: SourceDocumentGuard::VOIDED) !== null)) {
            throw ValidationException::withMessages(['referenceable_id' => __('core/errors.source_not_available')]);
        }
        $stockEntry = DB::transaction(function () use ($data) {
            $stockEntry = $this->service->create($data);
            UsableWarehouse::assertDocument($stockEntry);

            return $stockEntry;
        });

        return redirect()->route('stockEntries.show', $stockEntry)->with('id', $stockEntry->id);
    }

    /**
     * Display the specified resource.
     */
    public function show(StockEntry $stockEntry) {
        $this->setBreadcrumbs($stockEntry);
        $stockEntry->showDetail();

        return Inertia::render('Inventory/StockEntries/Show', [
            'canSeeRates' => PermissionChecker::forUser(request())->satisfies(StockEntryItem::RATE_VISIBILITY),
            'stockEntry'  => function () use ($stockEntry) {
                $stockEntry->loadRelations();
                $stockEntry->reloadTargetWarehouses();
                $this->hideRestrictedColumns($stockEntry);

                return $stockEntry;
            },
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
    public function update(StockEntryRequest $request, StockEntry $stockEntry) {
        $data = $request->validated();
        // Cabang dokumen tidak berubah saat diubah; nilai sisipan dari cabang sesi dibuang.
        unset($data['branch_id'], $data['branch']);
        // Tautan sumber tidak diganti saat ubah dokumen.
        unset($data['referenceable_type'], $data['referenceable_id']);
        $stockEntry = DB::transaction(function () use ($stockEntry, $data) {
            $updated = $this->service->update($stockEntry, $data);
            UsableWarehouse::assertDocument($updated);

            return $updated;
        });

        return redirect()->route('stockEntries.show', $stockEntry);
    }

    public function submit(StockEntry $stockEntry) {
        $this->service->submit($stockEntry);

        return back();
    }
}
