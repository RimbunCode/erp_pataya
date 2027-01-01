<?php

namespace App\Http\Controllers\Sales;

use App\Enums\AssetOwnershipType;
use App\Enums\DefaultsDocumentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\SalesOrderRequest;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\Branch;
use App\Models\CRM\Quotation;
use App\Models\Inventory\ItemUnit;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;
use App\Rules\UsableWarehouse;
use App\Services\Core\Setting\DocumentDefaultsResolver;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Core\SourceQuantityGuard;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Tax\DocumentTaxRules;
use App\Services\Sales\RentalDurationService;
use App\Services\Sales\SalesOrderService;
use App\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class SalesOrderController extends Controller {
    public function __construct(Request $request, SalesOrderService $service) {
        $this->service = $service;
        parent::__construct($request, SalesOrder::class);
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
        SalesOrder::dataTable($request);

        return Inertia::render('Sales/SalesOrders/Index', [
            'defaults' => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::SalesOrder),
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
                    case 'workOrder':
                        $wo = WorkOrder::find($split[1]);
                        if ($wo) {
                            $so = SalesOrder::where('referenceable_type', WorkOrder::class)
                                ->where('referenceable_id', $wo->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($so) {
                                return redirect()->route('salesOrders.show', $so);
                            }
                            $unordered   = $wo->unorderedLines();
                            $defaultData = [
                                'date'               => now(),
                                'customer'           => $wo->customer,
                                'customer_branch'    => $wo->customerBranch,
                                'referenceable_type' => WorkOrder::class,
                                'referenceable_id'   => $wo->id,
                                'referenceable'      => $wo,
                                'external_note'      => $wo->external_note,
                                // Hanya sisa yang belum dipesan lewat Sales Order lain.
                                'items' => $unordered->map(fn (array $line): array => [
                                    'id'       => Utils::generateRandom(5),
                                    'item'     => $line['item']->item,
                                    'quantity' => $line['quantity'],
                                    'unit'     => $line['item']->unit,
                                ]),
                            ];
                        }
                        break;

                    case 'quotation':
                        $quotation = Quotation::find($split[1]);
                        if ($quotation) {
                            $so = SalesOrder::where('referenceable_type', Quotation::class)
                                ->where('referenceable_id', $quotation->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($so) {
                                return redirect()->route('salesOrders.show', $so);
                            }
                            $quotation->loadRelations();
                            // Baris tanpa satuan dihitung faktor 1, jadi isiannya satuan barang berfaktor 1 (bukan
                            // `defaultUom`, yang faktornya bisa lain). Tanpa satuan seperti itu, dibiarkan kosong.
                            $baseUnits = ItemUnit::whereIn('item_units.item_id', $quotation->items->pluck('item.item_id')->filter()->all())
                                ->where('item_units.conversion_factor', 1)
                                ->get()
                                ->sortByDesc('is_default')
                                ->unique('item_id')
                                ->keyBy('item_id');
                            $defaultData = [
                                'date'               => now(),
                                'customer'           => $quotation->customer,
                                'referenceable_type' => Quotation::class,
                                'referenceable_id'   => $quotation->id,
                                'referenceable'      => $quotation,
                                // Pajak baris Quotation disalin utuh (pajak majemuk, Requirement 14.5).
                                'items' => $quotation->items->map(fn ($item) => [
                                    'id'          => Utils::generateRandom(5),
                                    'item'        => $item->item,
                                    'description' => $item->description,
                                    'quantity'    => $item->quantity,
                                    'unit'        => $item->itemUnit ?? $baseUnits->get($item->item?->item_id),
                                    'price'       => $item->price,
                                    'taxes'       => DocumentTaxRules::prefillTaxes($item),
                                ]),
                            ];
                        }
                        break;

                    case 'assetService':
                        $svc = AssetService::find($split[1]);
                        if ($svc) {
                            $svc->loadRelations();
                            // Requirement 7.1-7.4, spec asset-service-billing-reference-flow:
                            // di controller (native Eloquent::load()), batasan kedalaman
                            // `with` 2-segmen milik endpoint /model TIDAK berlaku — jadi
                            // path ownership (morph Supplier/Customer) bisa dimuat penuh
                            // walau lewat chain assetMaintenanceTask.assetMaintenance.asset.
                            $svc->load([
                                'asset.ownership',
                                'asset.ownershipCustomerBranch',
                                'assetMaintenanceTask.assetMaintenance.asset.ownership',
                                'assetMaintenanceTask.assetMaintenance.asset.ownershipCustomerBranch',
                            ]);
                            $resolvedAsset   = $svc->resolvedAsset();
                            $billingCustomer = null;
                            if ($svc->bill_to_renter) {
                                $billingCustomer = [$svc->customer, $svc->customerBranch];
                            } elseif ($resolvedAsset?->ownership_type === AssetOwnershipType::CUSTOMER) {
                                $billingCustomer = [$resolvedAsset->ownership, $resolvedAsset->ownershipCustomerBranch];
                            }
                            $defaultData = [
                                'date'               => now(),
                                'referenceable_type' => AssetService::class,
                                'referenceable_id'   => $svc->id,
                                'referenceable'      => $svc,
                                'customer'           => $billingCustomer[0] ?? null,
                                'customer_branch'    => $billingCustomer[1] ?? null,
                                'items'              => $svc->consumedItems->map(fn ($item) => [
                                    'id'                 => Utils::generateRandom(5),
                                    'item'               => $item->item,
                                    'quantity'           => $item->quantity,
                                    'unit'               => $item->itemUnit,
                                    'price'              => $item->valuation_rate,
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

        $this->setBreadcrumbs('sales.salesOrder.new');

        return Inertia::render('Sales/SalesOrders/Show', [
            'taxRuleVersions' => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'defaultData'     => $defaultData ?? null,
            'rateSettings'    => app(InvoiceRateOverride::class)->pageProps(SalesOrder::class),
            'defaults'        => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::SalesOrder),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SalesOrderRequest $request) {
        $data = $request->validated();
        // Sumber header hanya Quotation, Work Order, atau Asset Service yang terlihat oleh pengguna (scope cabang).
        $sourceType = $data['referenceable_type'] ?? null;
        if (filled($sourceType) && (! \in_array($sourceType, [Quotation::class, WorkOrder::class, AssetService::class], true)
            || ! $sourceType::query()->whereKey($data['referenceable_id'] ?? null)->exists())) {
            throw ValidationException::withMessages(['referenceable_id' => __('core/errors.source_not_available')]);
        }
        // branch dari session
        $data['branch_id']     = $request->session()->get('currentBranch');
        $data['created_by_id'] = $request->user()->id;

        // create SO
        $so = DB::transaction(function () use ($data) {
            $so = $this->service->create($data);
            UsableWarehouse::assertDocument($so);

            return $so;
        });

        return redirect()->route('salesOrders.show', $so)->with('id', $so->id);
    }

    /**
     * Display the specified resource
     */
    public function show(SalesOrder $salesOrder) {
        $this->setBreadcrumbs($salesOrder);
        $salesOrder->showDetail();

        return Inertia::render('Sales/SalesOrders/Show', [
            'hasUnbilledRentalPeriod' => fn () => app(RentalDurationService::class)->hasUnbilledPeriod($salesOrder),
            'rateSettings'            => app(InvoiceRateOverride::class)->pageProps(SalesOrder::class, $salesOrder),
            'invoicePrices'           => fn () => $this->service->invoicePriceDifferences($salesOrder),
            'taxRuleVersions'         => fn () => app(DocumentTaxRules::class)->versionsForClient(),
            'salesOrder'              => function () use ($salesOrder) {
                $salesOrder->loadRelations();
                // Form memfilter pilihan barang dari sparepart Asset Service sumber.
                $salesOrder->loadMorph('referenceable', [AssetService::class => ['consumedItems.item']]);

                return $salesOrder;
            },
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(SalesOrderRequest $request, SalesOrder $salesOrder) {
        $data = $request->validated();
        // Cabang dokumen tidak berubah saat diubah; nilai sisipan dari cabang sesi dibuang.
        unset($data['branch_id'], $data['branch']);
        // Sumber dokumen tidak bisa diganti lewat ubah.
        unset($data['referenceable_type'], $data['referenceable_id']);
        DB::transaction(function () use ($salesOrder, $data): void {
            UsableWarehouse::assertDocument($this->service->update($salesOrder, $data));
        });

        return redirect()->back();
    }

    /**
     * Submit Sales Order.
     */
    public function submit(Request $request, SalesOrder $salesOrder) {
        // Kunci dokumen sumber dipegang sampai transaksi penjaga status (`Controller::callAction`) selesai.
        $problem = SourceDocumentGuard::headerProblem($salesOrder->referenceable_type, $salesOrder->referenceable_id, $salesOrder->customer_id, lock: true);
        if ($problem !== null) {
            throw ValidationException::withMessages(['status' => $problem]);
        }
        $errors = SourceQuantityGuard::errors($salesOrder);
        if ($errors !== []) {
            throw ValidationException::withMessages(['items' => $errors]);
        }
        // Sesudah penjaga jumlah, yang mengunci semua sumber dalam urutan tetap.
        $problem = SourceDocumentGuard::workOrderLineProblem($salesOrder->id);
        if ($problem !== null) {
            throw ValidationException::withMessages(['items' => $problem]);
        }
        SourceDocumentGuard::assertLineSourcesNotVoided(SalesOrder::class, $salesOrder->id);
        $so = $this->service->submit($salesOrder);

        return redirect()->back();
    }

    public function syncItems(SalesOrder $salesOrder) {
        $this->service->syncItems($salesOrder);

        return redirect()->back()->with('success', true);
    }

    public function reopen(SalesOrder $salesOrder) {
        $this->service->reopen($salesOrder);

        return back()->with('success', true);
    }

    public function markDone(SalesOrder $salesOrder) {
        $this->service->markDone($salesOrder);

        return redirect()->back()->with('success', true);
    }
}
