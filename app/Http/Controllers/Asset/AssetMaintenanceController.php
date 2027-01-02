<?php

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asset\AssetMaintenanceRequest;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\User\User;
use App\Services\Asset\Maintenance\AssetMaintenanceService;
use App\Services\Core\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AssetMaintenanceController extends Controller {
    private AssetMaintenanceService $assetMaintenanceService;

    public function __construct(Request $request) {
        parent::__construct($request, AssetMaintenance::class);
        $this->assetMaintenanceService = app(AssetMaintenanceService::class);
        $this->guardTaskBranch($request);
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        AssetMaintenance::dataTable($request);

        return Inertia::render('Asset/Maintenances/Index');
    }

    public function create(Request $request) {
        $this->setBreadcrumbs();

        return $this->renderShow(
            'Asset/Maintenances/Show',
            'assetMaintenance',
            null,
            new AssetMaintenance,
        );
    }

    public function store(AssetMaintenanceRequest $request) {
        $data        = $request->validated();
        $maintenance = DB::transaction(function () use ($data) {
            $maintenance = $this->assetMaintenanceService->create($data);
            foreach ($data['tasks'] ?? [] as $taskData) {
                $this->assetMaintenanceService->createTask($maintenance, $taskData);
            }

            return $maintenance;
        });

        return redirect()->route('assetMaintenances.show', $maintenance)->with('id', $maintenance->id);
    }

    public function show(AssetMaintenance $assetMaintenance) {
        $assetMaintenance->showDetail();
        $assetMaintenance->loadRelations();
        $this->setBreadcrumbs((string) $assetMaintenance->asset?->asset_name);

        return $this->renderShow(
            'Asset/Maintenances/Show',
            'assetMaintenance',
            $assetMaintenance->asset?->asset_name,
            $assetMaintenance,
        );
    }

    public function update(AssetMaintenanceRequest $request, AssetMaintenance $assetMaintenance) {
        $this->assetMaintenanceService->update($assetMaintenance, $request->validated());

        return back();
    }

    /** Tugas tidak punya halaman sendiri; tautan ke tugas (mis. dari Work Order) membuka maintenance induknya. */
    public function showTask(AssetMaintenanceTask $task) {
        return redirect()->route('assetMaintenances.show', $task->asset_maintenance_id);
    }

    public function storeTask(AssetMaintenanceRequest $request, AssetMaintenance $assetMaintenance) {
        DB::transaction(function () use ($request, $assetMaintenance) {
            foreach ($request->validated('tasks') ?? [] as $taskData) {
                $this->assetMaintenanceService->createTask($assetMaintenance, $taskData);
            }
        });

        return back();
    }

    public function updateTask(AssetMaintenanceRequest $request, AssetMaintenanceTask $task) {
        $this->assetMaintenanceService->updateTask($task, $request->validated('tasks.0') ?? []);

        return back();
    }

    public function destroyTask(AssetMaintenanceTask $task) {
        $this->assetMaintenanceService->deleteTask($task);

        return back();
    }

    /**
     * Route `{task}` tidak membawa parameter `assetMaintenance`, jadi penjaga umum melewatkannya: aturan cabang dan
     * "hanya milik sendiri" diterapkan lewat maintenance induknya, sebelum binding dan validasi.
     */
    private function guardTaskBranch(Request $request): void {
        $task = $request->route()?->parameter('task');
        $user = $request->user();
        if ($task === null || ! $user instanceof User) {
            return;
        }

        $id = DB::table('asset_maintenance_tasks')
            ->where('id', $task instanceof AssetMaintenanceTask ? $task->id : (string) $task)
            ->value('asset_maintenance_id');
        if ($id !== null) {
            BranchAccess::confirmLoggedDocumentBranch($request, $user, AssetMaintenance::class, (string) $id);
            BranchAccess::assertDocumentsAccessible($user, AssetMaintenance::class, [$id]);
            // "Hanya milik sendiri" dinilai lewat maintenance induknya.
            abort_if($this->onlyCreator && DB::table('asset_maintenances')->where('id', $id)->value('created_by_id') != $user->id, 403);
        }
    }

    protected function enforcePermission(string $method) {
        return match ($method) {
            'showTask'    => 'read',
            'storeTask'   => 'create',
            'updateTask'  => 'write',
            'destroyTask' => 'delete',
            default       => parent::enforcePermission($method),
        };
    }
}
