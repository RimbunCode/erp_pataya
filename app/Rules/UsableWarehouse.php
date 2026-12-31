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
 * Tambahan (`assertDocument`): gudang sumber Sales Order, Internal Order, Delivery Note, dan Stock Entry harus di
 * cabang dokumennya, untuk semua pengguna.
 */
class UsableWarehouse implements ValidationRule {
    private const DOCUMENTS = [
        DeliveryNote::class, InternalOrder::class, PurchaseOrder::class,
        PurchaseReceipt::class, SalesOrder::class, StockEntry::class,
    ];

    private const SOURCE_IN_DOCUMENT_BRANCH = [DeliveryNote::class, InternalOrder::class, SalesOrder::class, StockEntry::class];

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        $branchId = \is_scalar($value) ? Warehouse::withoutBranch()->whereKey((string) $value)->value('branch_id') : null;
        if ($branchId === null || ! self::usable($branchId)) {
            $fail('validation.exists')->translate();
        }
    }

    /**
     * Cabang yang gudangnya boleh dipakai pengguna; null = tidak dibatasi. Disimpan selama satu request: panggilan pertama
     * harus di luar kunci dokumen, supaya pemeriksaan di dalam transaksi tidak melakukan pembacaan biasa (pembacaan biasa
     * membuat snapshot MariaDB sebelum dokumen sumber terkunci).
     *
     * @return list<string>|null
     */
    public static function usableBranchIds(): ?array {
        $user = Auth::user();
        if ($user === null) {
            return null;
        }

        $key = "usableWarehouseBranches.{$user->getKey()}";
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, BranchAccess::isMainBranchUser($user) ? null : BranchAccess::ownedEnabledBranchIds($user));
        }

        return request()->attributes->get($key);
    }

    private static function usable(?string $branchId): bool {
        $allowed = self::usableBranchIds();

        return $allowed === null || \in_array($branchId, $allowed, true);
    }

    /**
     * Dipanggil sesudah simpan (cabang dokumen sudah pasti) dan saat ajukan: baris draft bisa disimpan pengguna lain
     * atau mewarisi gudang dokumen sumber. `$locked` dipakai di dalam transaksi, sesudah dokumennya dikunci.
     */
    public static function assertDocument(Model $document, bool $locked = false): void {
        if (! \in_array($document::class, self::DOCUMENTS, true)) {
            return;
        }

        // Dibaca di sini juga bila barisnya belum bergudang, supaya pemeriksaan di bawah kunci tidak perlu membacanya.
        self::usableBranchIds();

        $rows = $document->items()->toBase()->when($locked, fn (Builder $query) => $query->lockForUpdate())->get();
        $ids  = $rows->flatMap(fn (object $row): array => [$row->source_warehouse_id ?? null, $row->target_warehouse_id ?? null])
            ->filter()->unique();
        if ($ids->isEmpty()) {
            return;
        }

        // Gudang yang sudah dihapus tidak dinilai di sini; hanya cabangnya.
        $branches = Warehouse::withTrashed()->withoutBranch()->whereKey($ids->all())->toBase()
            ->when($locked, fn (Builder $query) => $query->sharedLock())->pluck('branch_id', 'id');
        // Penerimaan tidak memakai gudang sumber, walau barisnya masih menyimpan isian lama.
        $sourceBound = \in_array($document::class, self::SOURCE_IN_DOCUMENT_BRANCH, true) && $document->branch_id !== null
            && ! ($document instanceof StockEntry && $document->type === 'item_receipt');

        $errors = [];
        foreach ($rows->values() as $index => $row) {
            foreach (['source_warehouse', 'target_warehouse'] as $field) {
                $id = $row->{"{$field}_id"} ?? null;
                if ($id === null) {
                    continue;
                }

                if (! $branches->has($id) || ! self::usable($branches[$id])) {
                    $errors["items.{$index}.{$field}.id"] = __('core/errors.warehouse_not_usable');
                } elseif ($sourceBound && $field === 'source_warehouse' && $branches[$id] !== $document->branch_id) {
                    $errors["items.{$index}.{$field}.id"] = __('core/errors.source_warehouse_other_branch');
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
