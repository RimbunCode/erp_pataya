<?php

namespace App\Rules;

use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Services\Core\BranchAccess;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\ValidationException;

/**
 * Gudang pada dokumen harus berada di cabang yang boleh dipakai pengguna (`BranchAccess::canSwitchTo`); pengguna
 * cabang utama tidak dibatasi. Bukan hanya cabang aktif: dokumen turunan disimpan di cabang dokumen asalnya.
 * Tambahan (`assertDocument`): gudang sumber Sales Order, Delivery Note, dan Stock Entry harus di cabang dokumennya,
 * untuk semua pengguna.
 */
class UsableWarehouse implements ValidationRule {
    private const DOCUMENTS = [
        DeliveryNote::class, InternalOrder::class, PurchaseOrder::class,
        PurchaseReceipt::class, SalesOrder::class, StockEntry::class,
    ];

    private const SOURCE_IN_DOCUMENT_BRANCH = [DeliveryNote::class, SalesOrder::class, StockEntry::class];

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        $branchId = \is_scalar($value) ? Warehouse::withoutBranch()->whereKey((string) $value)->value('branch_id') : null;
        if ($branchId === null || ! self::usable([$branchId])) {
            $fail('validation.exists')->translate();
        }
    }

    /**
     * Jawaban per cabang disimpan selama satu request, supaya pemeriksaan ulang di dalam transaksi tidak melakukan
     * pembacaan biasa (pembacaan biasa membuat snapshot MariaDB sebelum dokumen sumber terkunci).
     *
     * @param  iterable<string>  $branchIds
     */
    private static function usable(iterable $branchIds): bool {
        $user = Auth::user();
        if ($user === null) {
            return true;
        }

        foreach ($branchIds as $branchId) {
            $key = "usableWarehouseBranch.{$user->getKey()}.{$branchId}";
            if (! request()->attributes->has($key)) {
                request()->attributes->set($key, BranchAccess::isMainBranchUser($user) || BranchAccess::canSwitchTo($user, $branchId));
            }
            if (! request()->attributes->get($key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Dipanggil sesudah simpan (cabang dokumen sudah pasti) dan saat ajukan: baris draft bisa disimpan pengguna lain
     * atau mewarisi gudang dokumen sumber. `$locked` dipakai di dalam transaksi, sesudah dokumennya dikunci.
     */
    public static function assertDocument(Model $document, bool $locked = false): void {
        if (! \in_array($document::class, self::DOCUMENTS, true)) {
            return;
        }

        $rows = $document->items()->toBase()->when($locked, fn (Builder $query) => $query->lockForUpdate())->get();
        $ids  = $rows->flatMap(fn (object $row): array => [$row->source_warehouse_id ?? null, $row->target_warehouse_id ?? null])
            ->filter()->unique();
        if ($ids->isEmpty()) {
            return;
        }

        // Gudang yang sudah dihapus tidak dinilai di sini; hanya cabangnya.
        $branches = Warehouse::withTrashed()->withoutBranch()->whereKey($ids->all())->toBase()
            ->when($locked, fn (Builder $query) => $query->sharedLock())->pluck('branch_id', 'id');
        if (! self::usable($branches->unique())) {
            throw ValidationException::withMessages(['items' => __('validation.exists', ['attribute' => 'warehouse'])]);
        }

        // Penerimaan tidak memakai gudang sumber, walau barisnya masih menyimpan isian lama.
        if (! \in_array($document::class, self::SOURCE_IN_DOCUMENT_BRANCH, true) || $document->branch_id === null
            || ($document instanceof StockEntry && $document->type === 'item_receipt')) {
            return;
        }

        $errors = [];
        foreach ($rows->values() as $index => $row) {
            $source = $row->source_warehouse_id ?? null;
            if ($source !== null && ($branches[$source] ?? null) !== $document->branch_id) {
                $errors["items.{$index}.source_warehouse.id"] = __('core/errors.source_warehouse_other_branch');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
