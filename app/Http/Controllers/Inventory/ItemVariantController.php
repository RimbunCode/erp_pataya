<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\ItemVariantRequest;
use App\Models\Core\File;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\Warehouse;
use App\Models\Sales\SalesOrder;
use App\Rules\UsableWarehouse;
use App\Services\Core\PermissionChecker;
use App\Services\Inventory\ItemServices;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ItemVariantController extends Controller {
    private $itemService;

    protected function exceptPermission($method) {
        if ($method == 'info') {
            return true;
        }
    }

    protected function enforcePermission($method) {
        if (\in_array($method, ['image', 'removeImage'])) {
            return ['write'];
        }
    }

    public function __construct(Request $request, ItemServices $itemService) {
        $this->itemService = $itemService;
        parent::__construct($request, ItemVariant::class);
    }

    public function index(Request $request) {
        return \redirect()->route('items.index');
    }

    /** Stok dipakai form Sales Order, jadi penyusun Sales Order boleh tanpa izin Item Variant. */
    private function assertCanReadStock(Request $request): void {
        $checker = PermissionChecker::forUser($request);
        abort_unless(
            $checker->canAction(ItemVariant::class, 'select') || $checker->canAction(ItemVariant::class, 'read')
                || $checker->canAction(SalesOrder::class, 'create') || $checker->canAction(SalesOrder::class, 'write'),
            403,
        );
    }

    /** @param  Collection<int, mixed>  $warehouseIds */
    private function assertUsableWarehouses(Collection $warehouseIds): void {
        $allowed = UsableWarehouse::usableBranchIds();
        if ($allowed === null || $warehouseIds->isEmpty()) {
            return;
        }

        $usable = Warehouse::withTrashed()->withoutBranch()->whereKey($warehouseIds->all())->whereIn('branch_id', $allowed)->count();
        abort_unless($usable === $warehouseIds->count(), 404);
    }

    public function info(Request $request) {
        $this->assertCanReadStock($request);
        $request->validate([
            'data'                       => ['nullable', 'array'],
            'data.*'                     => ['array'],
            'data.*.id'                  => ['required'],
            'data.*.item'                => ['nullable', 'array'],
            'data.*.item.id'             => ['required_with:data.*.item', 'string'],
            'data.*.source_warehouse'    => ['nullable', 'array'],
            'data.*.source_warehouse.id' => ['required_with:data.*.source_warehouse', 'string'],
            'idChanges'                  => ['nullable', 'array'],
        ]);

        $data           = $request->data ?? [];
        $idChanges      = array_flip($request->idChanges ?? []);
        $totalIdChanges = \count($idChanges);

        $result = [];

        // 1. Ambil pasangan item_variant_id + warehouse_id
        $pairs = collect($data)
            ->filter(function ($item) use ($totalIdChanges, $idChanges) {
                if ($totalIdChanges > 0 && ! isset($idChanges[$item['id']])) {
                    return false;
                }

                return isset($item['item'], $item['source_warehouse']);
            })
            ->map(fn ($item) => [
                'item_variant_id' => $item['item']['id'],
                'warehouse_id'    => $item['source_warehouse']['id'],
            ])
            ->unique()
            ->values();

        $this->assertUsableWarehouses($pairs->pluck('warehouse_id')->unique()->values());

        // 2. Query sekali
        $stocks = Stock::whereIn('item_variant_id', $pairs->pluck('item_variant_id'))
            ->whereIn('warehouse_id', $pairs->pluck('warehouse_id'))
            ->get()
            ->keyBy(fn ($s) => "{$s->item_variant_id}-{$s->warehouse_id}");

        // 3. Susun result
        foreach ($data as $item) {
            if ($totalIdChanges > 0 && ! isset($idChanges[$item['id']])) {
                continue;
            }

            if (! isset($item['item'], $item['source_warehouse'])) {
                $result[$item['id']] = [];

                continue;
            }

            $key = $item['item']['id'] . '-' . $item['source_warehouse']['id'];

            $result[$item['id']] = [
                'available_stock' => $stocks[$key]->actual_quantity ?? 0,
            ];
        }

        return response()->json($result);
    }

    public function show(ItemVariant $itemVariant) {
        $item = $itemVariant->item;
        $this->setBreadcrumbs($item, $itemVariant);
        $itemVariant->showDetail();
        $itemVariant->showStocks();

        return Inertia::render('Inventory/Items/ShowVariant', [
            'itemVariant' => function () use ($itemVariant) {
                $itemVariant->loadRelations();

                return $itemVariant;
            },
        ]);
    }

    public function update(ItemVariantRequest $request, ItemVariant $itemVariant) {
        $data = $request->validated();
        $itemVariant->fillForUpdate($data);
        // Tanpa key `barcodes`, barcode tersimpan tidak disentuh.
        if (array_key_exists('barcodes', $data)) {
            $this->itemService->updateBarcodes($itemVariant, $data['barcodes'] ?? []);
        }

        return back();
    }

    /** Tidak dibuat lewat halaman. */
    public function store() {
        abort(405);
    }

    public function create() {
        // Varian dibuat dari halaman Item, sama seperti index().
        return redirect()->route('items.index');
    }

    public function image(Request $request, ItemVariant $itemVariant) {
        // transaction(): validasi unggahan yang gagal harus rollback, kalau tidak flash error ikut hilang.
        DB::transaction(function () use ($request, $itemVariant): void {
            File::uploadFile($request, 'ItemVariant', function ($file) use ($itemVariant) {
                $itemVariant->update(['image' => $file->id]);
            }, imageOnly: true);
        });

        return back();
    }

    public function removeImage(ItemVariant $itemVariant) {
        $itemVariant->update(['image' => null]);

        return back();
    }
}
