<?php

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asset\AssetRequest;
use App\Http\Requests\Asset\CompleteAssetDataRequest;
use App\Models\Asset\Asset;
use App\Models\Core\CoreSetting;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Services\Asset\AssetService;
use App\Services\Core\Setting\OtherModuleDefaultsResolver;
use App\Services\Core\Setting\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AssetController extends Controller {
    private AssetService $assetService;

    protected function enforcePermission(string $method): ?string {
        return \in_array($method, ['action', 'completeData'], true) ? 'write' : null;
    }

    public function __construct(Request $request) {
        parent::__construct($request, Asset::class);
        $this->assetService = app(AssetService::class);
        // `Controller::cancel` memanggil service lewat properti induk.
        $this->service = $this->assetService;
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        Asset::dataTable($request);

        return Inertia::render('Asset/Assets/Index');
    }

    public function create() {
        $this->setBreadcrumbs();

        return Inertia::render('Asset/Assets/Show', [
            'companyName' => app(SettingsService::class)->get(CoreSetting::class)->company_name,
            'defaults'    => app(OtherModuleDefaultsResolver::class)->forAsset(),
        ]);
    }

    public function store(AssetRequest $request) {
        $data  = $request->validated();
        $asset = $this->assetService->create($data);

        return redirect()->route('assets.show', $asset)->with('id', $asset->id);
    }

    public function show(Asset $asset) {
        $this->setBreadcrumbs($asset);
        $asset->showDetail();

        return Inertia::render('Asset/Assets/Show', [
            'companyName' => app(SettingsService::class)->get(CoreSetting::class)->company_name,
            'asset'       => function () use ($asset) {
                $asset->loadRelations();

                return $asset;
            },
            'depreciationSchedules' => fn () => $this->depreciationSchedules($asset),
        ]);
    }

    /**
     * Jadwal penyusutan baca-saja untuk rincian aset (tanpa detail galat posting).
     *
     * @return list<array{id: string, schedule_date: string, depreciation_amount: float, accumulated: float, status: ?string}>
     */
    private function depreciationSchedules(Asset $asset): array {
        return $asset->depreciationSchedules()
            ->with('glPostingStatus:id,referenceable_type,referenceable_id,status')
            ->orderBy('schedule_date')
            ->get()
            ->map(function ($schedule) {
                $status = $schedule->glPostingStatus?->status;

                return [
                    'id'                  => $schedule->id,
                    'schedule_date'       => $schedule->schedule_date->toDateString(),
                    'depreciation_amount' => (float) $schedule->depreciation_amount,
                    // Tersimpan oleh generator jadwal; sudah termasuk akumulasi awal.
                    'accumulated' => (float) $schedule->accumulated_depreciation_amount,
                    'status'      => $status instanceof \BackedEnum ? $status->value : $status,
                ];
            })
            ->all();
    }

    public function update(AssetRequest $request, Asset $asset) {
        // Dijaga di sini, bukan di Service: sinkron faktur pembelian (`CreateAssetFromPurchase`) sah mengubah aset aktif.
        DB::transaction(function () use ($request, $asset) {
            $this->lockInvoiceLines($asset, $request->validated('purchase_invoice_item_id'));
            $asset->lockDraft('core/errors.update_not_draft');
            $this->assetService->update($asset, $request->validated());
        });

        return back();
    }

    /** Baris faktur dikunci sebelum asetnya, urutan yang sama dengan persetujuan retur faktur. */
    private function lockInvoiceLines(Asset $asset, ?string $newInvoiceLineId): void {
        $invoiceLineIds = array_filter([$asset->purchase_invoice_item_id, $newInvoiceLineId]);
        if ($invoiceLineIds !== []) {
            PurchaseInvoiceItem::query()->whereKey($invoiceLineIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    public function submit(Asset $asset) {
        $this->assetService->submit($asset);

        return back();
    }

    public function action(Asset $asset, string $action) {
        return DB::transaction(function () use ($asset, $action) {
            // Dikunci dan dibaca ulang sebelum diperiksa: aksi atau dokumen lain atas aset ini menunggu.
            $asset = Asset::withoutGlobalScope('branch')->lockForUpdate()->findOrFail($asset->getKey());
            match ($action) {
                'scrap'            => $asset->scrap(),
                'setInMaintenance' => $asset->setInMaintenance(),
                'setOutOfOrder'    => $asset->setOutOfOrder(),
                'reactivate'       => $asset->reactivate(),
                'sell'             => $asset->sell(),
                default            => abort(404, "Unknown action: {$action}"),
            };

            return back();
        });
    }

    public function completeData(CompleteAssetDataRequest $request, Asset $asset) {
        $validated = $request->validated();

        DB::transaction(function () use ($asset, $validated) {
            $this->lockInvoiceLines($asset, $validated['purchase_invoice_item_id'] ?? null);
            $asset->lockDraft('asset/asset.cannot_complete_after_submit');

            if ($validated['mode'] === 'split') {
                $this->assetService->split($asset, $validated['rows']);
            } else {
                $this->assetService->update($asset, $validated);
            }
        });

        return back();
    }
}
