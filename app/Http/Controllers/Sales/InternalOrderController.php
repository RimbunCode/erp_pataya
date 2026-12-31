<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\InternalOrderRequest;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Sales\InternalOrder;
use App\Rules\UsableWarehouse;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Core\SourceQuantityGuard;
use App\Services\Sales\InternalOrderService;
use App\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class InternalOrderController extends Controller {
    public function __construct(Request $request, InternalOrderService $service) {
        $this->service = $service;
        parent::__construct($request, InternalOrder::class);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        InternalOrder::dataTable($request);

        return Inertia::render('Sales/InternalOrders/Index');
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
                    case 'assetService':
                        $svc = AssetService::find($split[1]);
                        if ($svc) {
                            $svc->loadRelations();
                            $defaultData = [
                                'date'               => now(),
                                'referenceable_type' => AssetService::class,
                                'referenceable_id'   => $svc->id,
                                'referenceable'      => $svc,
                                'items'              => $svc->consumedItems->map(fn ($item) => [
                                    'id'                 => Utils::generateRandom(5),
                                    'item'               => $item->item,
                                    'quantity'           => $item->quantity,
                                    'unit'               => $item->itemUnit,
                                    'referenceable'      => $item,
                                    'referenceable_type' => AssetServiceConsumedItem::class,
                                    'referenceable_id'   => $item->id,
                                    'assetServiceLocked' => true,
                                ]),
                            ];
                        }
                        break;
                }
            }
        }

        $this->setBreadcrumbs();

        return Inertia::render('Sales/InternalOrders/Show', [
            'defaultData' => $defaultData ?? null,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(InternalOrderRequest $request) {
        $data = $request->validated();
        // Sumber header hanya Asset Service yang terlihat oleh pengguna (scope cabang).
        if (filled($data['referenceable_type'] ?? null) && ($data['referenceable_type'] !== AssetService::class
            || ! AssetService::query()->whereKey($data['referenceable_id'] ?? null)->exists())) {
            throw ValidationException::withMessages(['referenceable_id' => __('core/errors.source_not_available')]);
        }

        try {
            DB::beginTransaction();

            $data['branch_id']     = $request->session()->get('currentBranch');
            $data['created_by_id'] = $request->user()->id;

            $io = $this->service->create($data);
            UsableWarehouse::assertDocument($io);

            DB::commit();

            return redirect()->route('internalOrders.show', $io)->with('id', $io->id);
        } catch (\Throwable $th) {
            DB::rollBack();
            throw $th;
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(InternalOrder $internalOrder) {
        $this->setBreadcrumbs($internalOrder);
        $internalOrder->showDetail();

        return Inertia::render('Sales/InternalOrders/Show', [
            'internalOrder' => function () use ($internalOrder) {
                $internalOrder->loadRelations();
                // Form memfilter pilihan barang dari sparepart Asset Service sumber.
                $internalOrder->loadMorph('referenceable', [AssetService::class => ['consumedItems.item']]);

                return $internalOrder;
            },
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(InternalOrderRequest $request, InternalOrder $internalOrder) {
        abort_if($internalOrder->submitted_at, 403, 'Cannot update a submitted order.');

        try {
            $data = $request->validated();
            // Sumber dokumen tidak bisa diganti lewat ubah.
            // Cabang dokumen juga tidak berubah; nilai sisipan dari cabang sesi dibuang.
            unset($data['referenceable_type'], $data['referenceable_id'], $data['branch_id'], $data['branch']);
            DB::beginTransaction();

            $so = $this->service->update($internalOrder, $data);
            UsableWarehouse::assertDocument($so);

            $so->logs()->create([
                'user_id'  => $request->user()->id,
                'activity' => [
                    'en' => ':user updated this',
                    'id' => ':user memperbarui ini',
                ],
            ]);

            DB::commit();

            return redirect()->back();
        } catch (\Throwable $th) {
            DB::rollBack();
            throw $th;
        }
    }

    /**
     * Submit Sales Order.
     */
    public function submit(Request $request, InternalOrder $internalOrder) {
        // Kunci dokumen sumber dipegang sampai transaksi penjaga status (`Controller::callAction`) selesai.
        $problem = SourceDocumentGuard::headerProblem($internalOrder->referenceable_type, $internalOrder->referenceable_id, lock: true);
        if ($problem !== null) {
            throw ValidationException::withMessages(['status' => $problem]);
        }
        $errors = SourceQuantityGuard::errors($internalOrder);
        if ($errors !== []) {
            throw ValidationException::withMessages(['items' => $errors]);
        }
        SourceDocumentGuard::assertLineSourcesNotVoided(InternalOrder::class, $internalOrder->id);
        $so = $this->service->submit($internalOrder);

        $so->logs()->create([
            'user_id'  => $request->user()->id,
            'activity' => [
                'en' => ':user submitted this',
                'id' => ':user telah mensubmit ini',
            ],
        ]);

        return redirect()->back();
    }
}
