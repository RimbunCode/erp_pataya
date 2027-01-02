<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\DefaultsDocumentType;
use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\DeliveryNoteRequest;
use App\Models\Asset\AssetService;
use App\Models\Inventory\DeliveryNote;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\User\Permission;
use App\Rules\UsableWarehouse;
use App\Services\Core\BranchAccess;
use App\Services\Core\Setting\DocumentDefaultsResolver;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Inventory\DeliveryNoteService;
use App\Utils;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DeliveryNoteController extends Controller {
    public function __construct(Request $request, DeliveryNoteService $service) {
        $this->service = $service;
        parent::__construct($request, DeliveryNote::class);
    }

    protected function enforcePermission(string $method): ?array {
        return $method === 'redeliverable' ? ['create', 'write'] : null;
    }

    /** Sisa kirim baris aset SO sewa, untuk form yang memilih Sales Order lewat LinkModel. */
    public function redeliverable(SalesOrder $salesOrder): JsonResponse {
        // Izin baca SO, termasuk "hanya milik sendiri"; cabang disaring scope saat route binding.
        $onlyCreator = SalesOrder::_checkPermission(['select', 'read']);
        abort_if($onlyCreator && $salesOrder->created_by_id != request()->user()->id, 403);

        return response()->json($this->service->redeliverableQuantities($salesOrder));
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        DeliveryNote::dataTable($request);

        return Inertia::render('Inventory/DeliveryNotes/Index', [
            'defaults' => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::DeliveryNote),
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
                    case 'salesOrder':
                        // Sumber di cabang lain: tawarkan pindah cabang, bukan form kosong (W11C-13, W11C-15).
                        BranchAccess::confirmSourceDocumentBranch($request, SalesOrder::class, $split[1] ?? null);
                        $so = SalesOrder::find($split[1]);
                        // Pesanan "Selesai" tidak ditawarkan sebagai sumber.
                        if ($so && ! \in_array(FormStatus::COMPLETED, (array) $so->status, true)) {
                            $do = DeliveryNote::where('referenceable_type', SalesOrder::class)
                                ->where('referenceable_id', $so->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($do) {
                                return redirect()->route('deliveryNotes.show', $do);
                            }
                            $so->loadRelations();
                            $redeliverable = $this->service->redeliverableQuantities($so);
                            $openQuantity  = fn ($item): float => round((float) ($redeliverable[$item->id] ?? $item->undelivered_quantity), 6);

                            $mapSalesOrderItem = fn ($item) => [
                                'id'                => Utils::generateRandom(5),
                                'source_warehouse'  => $item->asset_id ? null : $item->sourceWarehouse,
                                'asset'             => $item->asset,
                                'quantity'          => $openQuantity($item),
                                'required_quantity' => $openQuantity($item),
                                'unit'              => $item->unit,
                                // Faktor satuan: batas qty di form dihitung ulang saat satuan diganti.
                                'conversion_factor'          => $item->asset_id ? 1 : $item->conversion_factor,
                                'required_conversion_factor' => $item->conversion_factor,
                                'referenceable'              => $item,
                                'referenceable_type'         => SalesOrderItem::class,
                                'referenceable_id'           => $item->id,
                            ];

                            $defaultData = [
                                'delivery_date'      => now(),
                                'customer'           => $so->customer,
                                'customer_branch'    => $so->customerBranch,
                                'referenceable_type' => SalesOrder::class,
                                'referenceable_id'   => $so->id,
                                'referenceable'      => $so,
                                'external_note'      => $so->external_note,
                                'reference_to'       => Permission::where('model', SalesOrder::class)->first(),
                                // Baris SO dengan asset_id ikut prefill (relasi Asset ikut dibawa
                                // agar source LinkModel menampilkan aset); item non-stok dan baris yang sudah terkirim penuh dilewati.
                                'items' => $so->items
                                    ->filter(fn ($item) => ($item->asset_id || $item->item->is_stock_item) && $openQuantity($item) > 0)
                                    ->map($mapSalesOrderItem)
                                    ->values(),
                            ];
                        }
                        break;

                    case 'internalOrder':
                        // Sumber di cabang lain: tawarkan pindah cabang, bukan form kosong (W11C-13, W11C-15).
                        BranchAccess::confirmSourceDocumentBranch($request, InternalOrder::class, $split[1] ?? null);
                        $io = InternalOrder::find($split[1]);
                        if ($io) {
                            $do = DeliveryNote::where('referenceable_type', InternalOrder::class)
                                ->where('referenceable_id', $io->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($do) {
                                return redirect()->route('deliveryNotes.show', $do);
                            }
                            $io->loadRelations();
                            $defaultData = [
                                'delivery_date'      => now(),
                                'customer_branch'    => $io->branch,
                                'referenceable_type' => InternalOrder::class,
                                'referenceable_id'   => $io->id,
                                'referenceable'      => $io,
                                'external_note'      => $io->external_note,
                                'reference_to'       => Permission::where('model', InternalOrder::class)->first(),
                                'items'              => $io->items
                                    ->filter(fn ($item) => $item->item->is_stock_item && round((float) $item->undelivered_quantity, 6) > 0)
                                    ->map(fn ($item) => [
                                        'id'                         => Utils::generateRandom(5),
                                        'source_warehouse'           => $item->sourceWarehouse,
                                        'quantity'                   => round((float) $item->undelivered_quantity, 6),
                                        'required_quantity'          => round((float) $item->undelivered_quantity, 6),
                                        'unit'                       => $item->unit,
                                        'conversion_factor'          => $item->conversion_factor,
                                        'required_conversion_factor' => $item->conversion_factor,
                                        'referenceable'              => $item,
                                        'referenceable_type'         => InternalOrderItem::class,
                                        'referenceable_id'           => $item->id,
                                    ])
                                    ->values(),
                            ];
                        }
                        break;

                    case 'deliveryNote':
                        $doTarget = DeliveryNote::find($split[1]);
                        if ($doTarget) {
                            $do = DeliveryNote::where('return_against_id', $doTarget->id)
                                ->whereRaw('json_overlaps(`status`, ?)', [json_encode(['draft'])])
                                ->where('created_by_id', $request->user()->id)
                                ->first();
                            if ($do) {
                                return redirect()->route('deliveryNotes.show', $do);
                            }

                            $doTarget->loadRelations();
                            // `load` memuat ulang `items`, jadi nama barang baris sumber ikut dimuat di sini.
                            $doTarget->load(['items.asset', 'items.item', 'items.referenceable' => function (MorphTo $morphTo): void {
                                $morphTo->morphWith([
                                    SalesOrderItem::class    => ['item', 'asset'],
                                    InternalOrderItem::class => ['item'],
                                ]);
                            }]);

                            // Baris retur membawa asset_id dan relasi Asset langsung
                            // dari DN asal; quantity tetap dapat dikurangi untuk retur sebagian.
                            $mapReturnItem = fn ($item) => [
                                'id'               => Utils::generateRandom(5),
                                'source_warehouse' => $item->asset_id ? null : $item->sourceWarehouse,
                                'asset'            => $item->asset,
                                // Baris ItemVariant bebas (tanpa sumber SO) dikenali form lewat `item`.
                                'item'                       => blank($item->referenceable_id) && ! $item->asset_id ? $item->item : null,
                                'quantity'                   => $item->unreturned_quantity,
                                'required_quantity'          => $item->unreturned_quantity,
                                'unit'                       => $item->unit,
                                'conversion_factor'          => $item->conversion_factor,
                                'required_conversion_factor' => $item->conversion_factor,
                                'referenceable'              => $item->referenceable,
                                'referenceable_type'         => $item->referenceable_type,
                                'referenceable_id'           => $item->referenceable_id,
                                'return_against_item'        => $item,
                            ];

                            $defaultData = [
                                'is_return'          => true,
                                'return_against'     => $doTarget,
                                'delivery_date'      => now(),
                                'reference_to'       => Permission::where('model', $doTarget->referenceable_type)->first(),
                                'customer'           => $doTarget->customer,
                                'customer_branch'    => $doTarget->customerBranch,
                                'referenceable_type' => $doTarget->referenceable_type,
                                'referenceable_id'   => $doTarget->referenceable_id,
                                'referenceable'      => $doTarget->referenceable,
                                'external_note'      => $doTarget->external_note,
                                // Baris jasa Asset Service tidak bisa diretur, jadi tidak ikut diisikan.
                                'items' => $doTarget->items
                                    ->reject(fn ($item) => ($item->referenceable?->referenceable_type ?? null) === AssetService::class)
                                    ->map($mapReturnItem)->values(),
                            ];
                        }
                        break;

                }
            }
        }

        $this->setBreadcrumbs('inventory.deliveryNote.new');

        return Inertia::render('Inventory/DeliveryNotes/Show', [
            'defaultData' => $defaultData ?? null,
            'defaults'    => app(DocumentDefaultsResolver::class)->defaultsFor(DefaultsDocumentType::DeliveryNote),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(DeliveryNoteRequest $request) {
        try {
            $data = $request->validated();
            // Cabang mengikuti dokumen referensi (SO atau Internal Order, dan dokumen yang diretur); tanpa cabang referensi
            // cabang sesi seperti dulu. Ditolak sebelum apa pun ditulis bila referensinya lintas cabang atau di luar akses.
            $referenceBranch = app(DerivedDocumentBranch::class)->forDeliveryNote($data);
            DB::beginTransaction();

            $data['branch_id']     = $referenceBranch ?? $request->session()->get('currentBranch');
            $data['created_by_id'] = $request->user()->id;

            $deliveryNote = $this->service->create($data);
            UsableWarehouse::assertDocument($deliveryNote);

            DB::commit();
            app(FinanceBranchAccess::class)->noticeSavedBranch($deliveryNote->branch_id);

            return redirect()->route('deliveryNotes.show', $deliveryNote)
                ->with('success', 'DeliveryNote successfully created!')
                ->with('id', $deliveryNote->id);
        } catch (\Throwable $th) {
            DB::rollBack();
            throw $th;
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(DeliveryNote $deliveryNote) {
        $this->setBreadcrumbs($deliveryNote);
        $deliveryNote->showDetail();

        return Inertia::render('Inventory/DeliveryNotes/Show', [
            'deliveryNote' => function () use ($deliveryNote) {
                $deliveryNote->loadRelations();

                return $deliveryNote;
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
    public function update(DeliveryNoteRequest $request, DeliveryNote $deliveryNote) {
        $data = $request->validated();
        // Cabang tidak pernah dari input: nilai yang disisipkan dari cabang sesi dibuang, lalu diturunkan ulang dari
        // dokumen referensi (keputusan pemilik produk 11 Desember 2026); tanpa referensi bercabang cabang tersimpan tetap.
        unset($data['branch_id'], $data['branch']);
        $referenceBranch = app(DerivedDocumentBranch::class)->forDeliveryNote($data);
        if ($referenceBranch !== null) {
            $data['branch_id'] = $referenceBranch;
        }
        $updated = DB::transaction(function () use ($deliveryNote, $data) {
            $updated = $this->service->update($deliveryNote, $data);
            UsableWarehouse::assertDocument($updated);

            return $updated;
        });
        app(FinanceBranchAccess::class)->noticeSavedBranch($updated->branch_id);

        return redirect()->back();
    }

    public function submit(DeliveryNote $deliveryNote) {
        // Pesanan sumber bisa batal sesudah draft disimpan. Retur dinilai lewat dokumen asalnya.
        $isSalesOrder = $deliveryNote->referenceable_type === SalesOrder::class;
        if ($deliveryNote->return_against_id === null && $deliveryNote->referenceable_id !== null) {
            $problem = SourceDocumentGuard::problem($isSalesOrder ? 'sales_orders' : 'internal_orders', $deliveryNote->referenceable_id, $isSalesOrder ? 'customer_id' : null, $deliveryNote->customer_id, lock: true);
            if ($problem !== null) {
                throw ValidationException::withMessages(['status' => __($problem === 'inactive' ? 'inventory/deliveryNote.source_order_not_active' : 'inventory/deliveryNote.source_order_other_customer')]);
            }
        }

        if ($deliveryNote->return_against_id === null) {
            $errors = $this->service->overDeliveryErrors($deliveryNote->items()->with('referenceable')->get());
            if ($errors !== []) {
                throw ValidationException::withMessages(['items' => $errors]);
            }
        }
        $this->service->submit($deliveryNote);

        return redirect()->back();
    }
}
