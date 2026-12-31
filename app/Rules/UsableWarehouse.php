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
use Illuminate\Support\Facades\Auth;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\ValidationException;

/**
 * Gudang pada dokumen harus berada di cabang yang boleh dipakai pengguna (`BranchAccess::canSwitchTo`); pengguna
 * cabang utama tidak dibatasi. Bukan hanya cabang aktif: dokumen turunan disimpan di cabang dokumen asalnya.
 */
class UsableWarehouse implements ValidationRule {
    private const DOCUMENTS = [
        DeliveryNote::class, InternalOrder::class, PurchaseOrder::class,
        PurchaseReceipt::class, SalesOrder::class, StockEntry::class,
    ];

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        $warehouse = \is_scalar($value) ? Warehouse::withoutBranch()->whereKey((string) $value) : null;
        if ($warehouse === null || ! $warehouse->exists() || ! self::usable($warehouse->pluck('branch_id')->all())) {
            $fail('validation.exists')->translate();
        }
    }

    /** @param  array<int, string>  $branchIds */
    private static function usable(array $branchIds): bool {
        $user = Auth::user();
        if ($user === null || BranchAccess::isMainBranchUser($user)) {
            return true;
        }

        foreach (array_unique($branchIds) as $branchId) {
            if (! BranchAccess::canSwitchTo($user, $branchId)) {
                return false;
            }
        }

        return true;
    }

    /** Diperiksa ulang saat ajukan: baris draft bisa disimpan pengguna lain atau mewarisi gudang dokumen sumber. */
    public static function assertDocument(Model $document): void {
        if (! \in_array($document::class, self::DOCUMENTS, true)) {
            return;
        }

        $ids = $document->items()->get()
            ->flatMap(fn (Model $row): array => [
                $row->getAttributes()['source_warehouse_id'] ?? null,
                $row->getAttributes()['target_warehouse_id'] ?? null,
            ])->filter()->unique();

        // Gudang yang sudah dihapus tidak dinilai di sini; hanya cabangnya.
        if ($ids->isNotEmpty() && ! self::usable(Warehouse::withTrashed()->withoutBranch()->whereKey($ids->all())->pluck('branch_id')->all())) {
            throw ValidationException::withMessages(['items' => __('validation.exists', ['attribute' => 'warehouse'])]);
        }
    }
}
