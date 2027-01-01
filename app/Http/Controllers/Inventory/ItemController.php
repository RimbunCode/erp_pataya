<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\ItemRequest;
use App\Models\Core\File;
use App\Models\Inventory\Category;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Services\Inventory\ItemServices;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ItemController extends Controller {
    public function __construct(Request $request, ItemServices $service) {
        $this->service = $service;
        parent::__construct($request, Item::class);
    }

    protected function enforcePermission($method) {
        if (\in_array($method, ['image', 'removeImage'])) {
            return ['write'];
        }
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        Item::dataTable($request);

        return Inertia::render('Inventory/Items/Index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create() {
        $this->setBreadcrumbs();

        return Inertia::render('Inventory/Items/Show');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(ItemRequest $request) {
        $data                    = $request->validated();
        $data['category_id']     = $data['category']['id'];
        $data['default_unit_id'] = $data['default_unit']['id'];
        $data['uoms']            = $this->service->sanitizeUoms($data['default_unit_id'], $data['uoms'] ?? []);
        $image                   = $data['image'][0]['id'] ?? null;
        unset($data['image']);

        $data['conversion_factor'] = $this->service->resolveDefaultUnitConversionFactor(
            $data['default_unit_id'],
            $data['uoms'],
        );

        DB::beginTransaction();
        $category      = Category::find($data['category_id']);
        $data          = $this->service->applyCategoryDerivedFields($data, $category);
        $data['image'] = $image;
        $item          = Item::create($data);
        $this->service->updateUom($item, $data['uoms']);
        $this->service->syncDefaultTaxes($item, $data);
        $itemVariant = $this->service->updateVariants($item, $data['format_variant'] ?? '', $data['attributes'] ?? []);
        $this->service->updateBarcodes($itemVariant, $data['barcodes'] ?? []);
        DB::commit();
        if ($itemVariant) {
            // Hanya dari halaman buat penuh; dialog LinkModel mengandalkan back() + flash `id`.
            $fromCreatePage = parse_url(url()->previous(), PHP_URL_PATH) === parse_url(route('items.create'), PHP_URL_PATH);

            return ($fromCreatePage ? redirect()->route('items.show', $item) : back())->with('id', $itemVariant->id);
        }

        return back();
    }

    /**
     * Display the specified resource.
     */
    public function show(Item $item) {
        $this->setBreadcrumbs($item);
        $item->showDetail();

        $variant = ItemVariant::where('item_id', $item->id)
            ->whereNull('format_variant')
            ->first();
        if ($variant) {
            $variant->showStocks();
        }

        return Inertia::render('Inventory/Items/Show', [
            'item' => function () use ($item) {
                $item->loadRelations([], withTrashed: true);
                $item->uoms = $item->uoms();
                $itemArray  = $item->toArray();
                // Transaksi menempel pada varian; tanpa ini Unit Bawaan tampak bisa diubah padahal diabaikan.
                $itemArray['have_transactions'] = $item->have_transactions || $item->variantsHaveTransactions();
                // Pajak default untuk form Item: objek pajak berurut `position` (nama field sama dengan field request).
                $itemArray['default_sales_taxes']    = $item->salesDefaultTaxes->toArray();
                $itemArray['default_purchase_taxes'] = $item->purchaseDefaultTaxes->toArray();

                $variant = $item->variants
                    ->whereNull('format_variant')
                    ->first();
                if ($variant) {
                    $itemArray['barcodes'] = $variant->barcodes()->with(['unit'])->get();
                }

                return $itemArray;
            },
            'variants' => Inertia::defer(function () use ($item) {
                // Hanya totalnya yang dikirim, bukan baris stok per gudang.
                return ItemVariant::withSum(['stocks as total_stock' => fn (Builder $stocks) => $stocks->inActiveBranch()], 'quantity')
                    ->where('item_id', $item->id)
                    ->orderBy('format_variant', 'asc')
                    ->get()
                    ->map(fn (ItemVariant $variant) => [...$variant->toArray(), 'total_stock' => (float) $variant->total_stock]);
            }),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(ItemRequest $request, Item $item) {
        $data                = $request->validated();
        $data['category_id'] = $data['category']['id'];
        // Transaksi menempel pada varian; penanda barang sendiri tidak ikut terisi (INV-5).
        if (! $item->have_transactions && ! $item->variantsHaveTransactions()) {
            $data['default_unit_id'] = $data['default_unit']['id'];
        } else {
            $data['default_unit_id'] = $item->default_unit_id;
        }
        $data['uoms']              = $this->service->sanitizeUoms($data['default_unit_id'], $data['uoms'] ?? []);
        $data['conversion_factor'] = $this->service->resolveDefaultUnitConversionFactor(
            $data['default_unit_id'],
            $data['uoms'],
        );

        DB::beginTransaction();
        $category = Category::find($data['category_id']);
        $data     = $this->service->applyCategoryDerivedFields($data, $category);
        $item->fillForUpdate($data);
        $this->service->updateUom($item, $data['uoms']);
        $this->service->syncDefaultTaxes($item, $data);
        $itemVariant = $this->service->updateVariants($item, $data['format_variant'] ?? '', $data['attributes'] ?? []);
        $this->service->updateBarcodes($itemVariant, $data['barcodes'] ?? []);

        DB::commit();

        return back();
    }

    public function image(Request $request, Item $item) {
        // transaction(): validasi unggahan yang gagal harus rollback, kalau tidak flash error ikut hilang.
        DB::transaction(function () use ($request, $item): void {
            File::uploadFile($request, 'Item', function ($file) use ($item) {
                $item->update(['image' => $file->id]);
            }, imageOnly: true);
        });

        return back();
    }

    public function removeImage(Item $item) {
        $item->update(['image' => null]);

        return back();
    }
}
