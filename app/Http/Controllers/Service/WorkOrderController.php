<?php

namespace App\Http\Controllers\Service;

use App\Http\Controllers\Controller;
use App\Http\Requests\Service\WorkOrderRequest;
use App\Models\Service\WorkOrder;
use App\Services\Service\WorkOrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class WorkOrderController extends Controller {
    public function __construct(Request $request, WorkOrderService $service) {
        $this->service = $service;
        parent::__construct($request, WorkOrder::class);
    }

    /**A
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        WorkOrder::dataTable($request);

        return Inertia::render(component: 'Services/WorkOrders/Index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create() {
        // Form hanya berupa dialog di daftar; `create=1` membukanya (DataTable2).
        return redirect()->route('workOrders.index', ['create' => 1]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(WorkOrderRequest $request) {
        $data = $request->validated();
        DB::beginTransaction();
        $data['branch_id'] = $request->session()->get('currentBranch');
        $wo                = $this->service->create($data);
        DB::commit();

        return redirect()->route('workOrders.show', $wo)->with('id', $wo->id);
    }

    /**
     * Display the specified resource.
     */
    public function show(WorkOrder $workOrder) {
        $this->setBreadcrumbs($workOrder);
        $workOrder->showDetail();

        return Inertia::render('Services/WorkOrders/Show', [
            'workOrder' => function () use ($workOrder) {
                $workOrder->loadRelations();

                return $workOrder;
            },
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(WorkOrderRequest $request, WorkOrder $workOrder, mixed $level = null) {
        // Closure: penolakan di service membatalkan transaksinya sendiri.
        DB::transaction(function () use ($request, $workOrder, $level): void {
            match ($level) {
                'start'    => $this->service->start($workOrder),
                'complate' => $this->service->complate($workOrder),
                null       => $this->service->update($workOrder, $request->validated()),
                default    => abort(404),
            };
        });

        return back();
    }

    public function submit(WorkOrder $workOrder) {
        $this->service->submit($workOrder);

        return back();
    }
}
