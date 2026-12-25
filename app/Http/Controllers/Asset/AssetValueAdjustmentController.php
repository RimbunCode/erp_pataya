<?php

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asset\AssetValueAdjustmentRequest;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetValueAdjustment;
use App\Services\Asset\AssetValueAdjustmentService;
use App\Services\Core\BranchAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\OptionalProp;

class AssetValueAdjustmentController extends Controller {
    private AssetValueAdjustmentService $assetValueAdjustmentService;

    public function __construct(Request $request) {
        parent::__construct($request, AssetValueAdjustment::class);
        $this->assetValueAdjustmentService = app(AssetValueAdjustmentService::class);
        $this->service                     = $this->assetValueAdjustmentService;
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        AssetValueAdjustment::dataTable($request);

        return Inertia::render('Asset/ValueAdjustments/Index', ['assetBookValue' => $this->assetBookValue($request)]);
    }

    public function create(Request $request) {
        $this->setBreadcrumbs();

        return Inertia::render('Asset/ValueAdjustments/Show', ['assetBookValue' => $this->assetBookValue($request)]);
    }

    /**
     * Nilai buku aset yang sedang dipilih di form (partial reload), hanya untuk aset cabang yang boleh diakses.
     */
    private function assetBookValue(Request $request): OptionalProp {
        return Inertia::optional(function () use ($request): ?array {
            $id    = $request->query('book_value_asset');
            $asset = \is_string($id) ? Asset::find($id) : null;
            $user  = $request->user();
            if ($asset === null || ! (BranchAccess::isMainBranchUser($user) || BranchAccess::owns($user, $asset->branch()?->id))) {
                return null;
            }

            return ['id' => $asset->id, 'value' => $asset->bookValue()];
        });
    }

    public function store(AssetValueAdjustmentRequest $request) {
        $adjustment = $this->assetValueAdjustmentService->create($request->validated());

        return redirect()->route('assetValueAdjustments.show', $adjustment)->with('id', $adjustment->id);
    }

    public function show(Request $request, AssetValueAdjustment $assetValueAdjustment) {
        $this->setBreadcrumbs($assetValueAdjustment);
        $assetValueAdjustment->showDetail();

        return Inertia::render('Asset/ValueAdjustments/Show', [
            'assetBookValue'       => $this->assetBookValue($request),
            'assetValueAdjustment' => function () use ($assetValueAdjustment) {
                $assetValueAdjustment->loadRelations();

                return $assetValueAdjustment;
            },
        ]);
    }

    public function update(AssetValueAdjustmentRequest $request, AssetValueAdjustment $assetValueAdjustment) {
        $this->assetValueAdjustmentService->update($assetValueAdjustment, $request->validated());

        return back();
    }

    public function submit(AssetValueAdjustment $assetValueAdjustment) {
        $this->assetValueAdjustmentService->submit($assetValueAdjustment);

        return back();
    }
}
