<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Warehouse;
use App\Models\User\User;
use App\Services\Core\BranchAccess;
use App\Services\Core\Lookup\LookupParentScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;

class StockLedgerController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, StockLedgerEntry::class);
        $this->guardWarehouseBranch($request);
    }

    /**
     * Kartu stok tidak punya kolom cabang: rincian dan aksi per baris mengikuti cabang gudangnya (Aturan Cabang butir
     * 2 dan 3). Dipasang di konstruktor supaya semua route per baris lewat sini, sesudah izin diperiksa.
     */
    private function guardWarehouseBranch(Request $request): void {
        $user = $request->user();
        $id   = $request->route()?->originalParameter('stockLedger');
        if (! $user instanceof User || ! \is_string($id)) {
            return;
        }

        $warehouseId = StockLedgerEntry::withTrashed()->whereKey($id)->value('warehouse_id');
        if ($warehouseId === null) {
            return;
        }

        BranchAccess::confirmLoggedDocumentBranch($request, $user, Warehouse::class, $warehouseId);
        BranchAccess::assertDocumentsAccessible($user, Warehouse::class, [$warehouseId]);
    }

    /** Kartu stok hanya-baca: barisnya dibuat sistem sebagai jejak transaksi, tidak dihapus satu per satu maupun massal. */
    public function destroy(mixed $id): never {
        abort(405);
    }

    public function destroyMany(Request $request): never {
        abort(405);
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        // Daftar mengikuti cabang gudang (Aturan Cabang butir 1).
        StockLedgerEntry::query()
            ->tap(fn (Builder $query) => LookupParentScope::whereParentVisible($query, 'warehouse'))
            ->dataTable($request);

        return Inertia::render('Inventory/StockLedger', [
        ]);
    }

    public function show(StockLedgerEntry $stockLedger) {
        $this->setBreadcrumbs($stockLedger);
        $stockLedger->showDetail();

        return Inertia::render('Inventory/StockLedgers/Show', [
            'stockLedger' => function () use ($stockLedger) {
                $stockLedger->loadRelations();

                return $stockLedger;
            },
        ]);
    }
}
