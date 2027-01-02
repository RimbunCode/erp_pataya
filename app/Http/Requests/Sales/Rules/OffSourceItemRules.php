<?php

namespace App\Http\Requests\Sales\Rules;

use App\Enums\FormStatus;
use App\Models\Sales\SalesOrder;
use App\Rules\AssetInBranch;
use App\Services\Core\PermissionChecker;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Aturan bersama untuk baris di luar dokumen sumber pada Delivery Note dan Sales Invoice
 * (spec delivery-note-sales-invoice-off-source-items): izin khusus, Asset bebas harus aktif
 * dan belum ada di dokumen submitted sejenis, serta baris sumber harus milik dokumen header.
 */
final class OffSourceItemRules {
    /** Nama aksi izin tambahan pada model dokumen (lihat `extraPermissions()`). */
    public const PERMISSION = 'manage_off_source_items';

    /**
     * Baris bebas (ItemVariant/Asset di luar dokumen sumber) hanya boleh dibuat user dengan
     * izin `manage_off_source_items` pada model dokumen: harga dan pajak baris bebas berasal
     * dari input, bukan dari dokumen sumber.
     *
     * @param  list<int|string>  $freeRowIndexes
     */
    public static function validatePermission(Validator $validator, FormRequest $request, string $model, array $freeRowIndexes): void {
        if ($freeRowIndexes === [] || PermissionChecker::forUser($request)->canAction($model, self::PERMISSION)) {
            return;
        }

        foreach ($freeRowIndexes as $index) {
            $validator->errors()->add("items.{$index}.asset", __('sales/offSource.permission_required'));
        }
    }

    /**
     * Asset bebas harus berstatus `active` dan belum ada di dokumen submitted lain sejenis
     * (bukan retur, belum dibatalkan).
     *
     * @param  array<int|string,string>  $assetIdByIndex  index baris => asset id
     * @param  string  $itemsTable  mis. `delivery_note_items`
     * @param  string  $documentsTable  mis. `delivery_notes`
     * @param  string  $documentKey  kolom FK item ke dokumen, mis. `delivery_note_id`
     */
    public static function validateFreeAssets(Validator $validator, array $assetIdByIndex, string $itemsTable, string $documentsTable, string $documentKey, AssetInBranch $branch = new AssetInBranch): void {
        if ($assetIdByIndex === []) {
            return;
        }

        $ids    = array_values(array_unique($assetIdByIndex));
        $active = DB::table('assets')->whereIn('id', $ids)->whereJsonContains('status', 'active')->pluck('id')->flip();
        // Baris sewa tidak menjual aset, dan baris yang sudah diretur seluruhnya tidak lagi memakainya.
        $orderItemColumn = $itemsTable === 'sales_invoice_items' ? 'i.sales_order_item_id' : 'i.referenceable_id';
        $used            = DB::table($itemsTable . ' as i')
            ->join($documentsTable . ' as d', 'd.id', '=', "i.{$documentKey}")
            ->whereIn('i.asset_id', $ids)
            ->whereNotNull('d.submitted_at')
            ->whereNull('d.canceled_at')
            ->whereNull('d.return_against_id')
            ->whereNull('d.deleted_at')
            ->whereNull('i.deleted_at')
            ->whereColumn('i.returned_quantity', '<', 'i.quantity')
            ->whereNotExists(fn ($query) => $query->from('sales_order_items as soi')
                ->join('sales_orders as so', 'so.id', '=', 'soi.sales_order_id')
                ->whereColumn('soi.id', $orderItemColumn)
                ->where('so.is_rent', true))
            ->pluck('i.asset_id')
            ->flip();

        foreach ($assetIdByIndex as $index => $assetId) {
            if (! $branch->allows($assetId)) {
                $validator->errors()->add("items.{$index}.asset.id", __('sales/offSource.asset_not_in_active_branch'));
            } elseif (! $active->has($assetId)) {
                $validator->errors()->add("items.{$index}.asset.id", __($itemsTable === 'sales_invoice_items' ? 'sales/offSource.asset_not_billable' : 'sales/offSource.asset_not_active'));
            } elseif ($used->has($assetId)) {
                $validator->errors()->add("items.{$index}.asset.id", __('sales/offSource.asset_already_used'));
            }
        }
    }

    /**
     * Unit aset bebas yang sudah dikirim lewat Delivery Note atas Sales Order ini dan belum difaktur atas pesanan yang sama
     * (keputusan pemilik produk 31 Desember 2026): sebatas itu aset boleh difaktur walau sudah berstatus terjual.
     *
     * @param  bool  $lock  bacaan berkunci saat persetujuan (pemanggil sudah mengunci Sales Order dan aset)
     */
    public static function deliveredUnbilledAssetQuantity(?string $salesOrderId, string $assetId, bool $lock = false): float {
        if (blank($salesOrderId)) {
            return 0.0;
        }

        $delivered = DB::table('delivery_note_items as i')
            ->join('delivery_notes as d', 'd.id', '=', 'i.delivery_note_id')
            ->where('i.asset_id', $assetId)
            ->whereNull('i.referenceable_id')
            ->whereNotNull('i.processed_at')
            ->whereNull('i.deleted_at')
            ->where('d.referenceable_type', SalesOrder::class)
            ->where('d.referenceable_id', $salesOrderId)
            ->whereNull('d.return_against_id')
            ->whereNull('d.canceled_at')
            ->whereNull('d.deleted_at')
            ->when($lock, fn ($query) => $query->sharedLock())
            ->get(['i.quantity', 'i.returned_quantity']);
        $billed = DB::table('sales_invoice_items as i')
            ->join('sales_invoices as d', 'd.id', '=', 'i.sales_invoice_id')
            ->where('i.asset_id', $assetId)
            ->whereNull('i.sales_order_item_id')
            ->whereNull('i.deleted_at')
            ->where('d.sales_order_id', $salesOrderId)
            ->whereNull('d.return_against_id')
            ->whereNull('d.canceled_at')
            ->whereNull('d.deleted_at')
            ->where(function ($query): void {
                foreach ([FormStatus::UNPAID, FormStatus::OVERDUE, FormStatus::PARTIALLY_PAID, FormStatus::PAID] as $status) {
                    $query->orWhereJsonContains('d.status', $status->value);
                }
            })
            ->when($lock, fn ($query) => $query->sharedLock())
            ->get(['i.quantity', 'i.returned_quantity']);
        $net = fn ($rows): float => (float) $rows->sum(fn (object $row): float => (float) $row->quantity - (float) $row->returned_quantity);

        return $net($delivered) - $net($billed);
    }

    /**
     * Baris sumber harus milik dokumen header: `$sourceOwnerByIndex` berisi, per baris SO,
     * id dokumen pemilik yang sebenarnya (dari DB) dan `$headerId` id header yang dikirim.
     *
     * @param  array<int|string,?string>  $sourceOwnerByIndex  index baris => id dokumen pemilik baris sumber
     * @param  string  $errorField  mis. `referenceable_id` atau `sales_order_item.id`
     */
    public static function validateSourceBelongsToHeader(Validator $validator, array $sourceOwnerByIndex, ?string $headerId, string $errorField): void {
        if (blank($headerId)) {
            return;
        }

        foreach ($sourceOwnerByIndex as $index => $owner) {
            if ($owner !== null && $owner !== $headerId) {
                $validator->errors()->add("items.{$index}.{$errorField}", __('sales/offSource.source_not_in_header'));
            }
        }
    }
}
