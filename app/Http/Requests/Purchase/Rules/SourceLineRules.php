<?php

namespace App\Http\Requests\Purchase\Rules;

use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrderItem;
use App\Models\User\User;
use App\Services\Core\BranchAccess;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;

/**
 * `items.*.referenceable_type/id` pada Purchase Request dan Purchase Order: jenisnya terdaftar, barisnya ada, dokumen
 * induknya di cabang yang boleh dipakai pengguna, dan barangnya sama.
 */
final class SourceLineRules {
    /** Sumber baris Purchase Request (prefill Work Order, servis aset, dan Item Request). */
    public const array REQUEST_SOURCES = [
        WorkOrderItem::class,
        AssetServiceConsumedItem::class,
        SalesOrderItem::class,
        InternalOrderItem::class,
    ];

    /** Sumber baris Purchase Order: sumber Purchase Request ditambah baris Purchase Request. */
    public const array ORDER_SOURCES = [PurchaseRequestItem::class, ...self::REQUEST_SOURCES];

    /**
     * @param  array<int|string, mixed>  $rows  payload `items`
     * @param  list<class-string<Model>>  $types
     */
    public static function validate(Validator $validator, array $rows, array $types, ?User $user): void {
        foreach ($rows as $index => $row) {
            $type = data_get($row, 'referenceable_type');
            $id   = data_get($row, 'referenceable_id');
            if (blank($type) && blank($id)) {
                continue;
            }

            $source = \in_array($type, $types, true) && \is_string($id) ? $type::query()->find($id) : null;
            // Cabang diperiksa lebih dulu dan dijawab sama dengan baris yang tidak ada.
            if ($source === null || ! self::usable($source, $user)) {
                $validator->errors()->add("items.{$index}.referenceable_id", __('purchase/purchaseOrder.source_line_invalid'));

                continue;
            }

            $item = $source->item()->withTrashed()->first();
            if ($item !== null && strcasecmp((string) $item->getKey(), (string) data_get($row, 'item.id')) !== 0) {
                $validator->errors()->add("items.{$index}.item.id", __('purchase/purchaseOrder.source_line_other_item'));
            }
        }
    }

    private static function usable(Model $source, ?User $user): bool {
        $parent   = $source->{$source::$parentRelation}();
        $branchId = $parent->getRelated()->newQueryWithoutScopes()->whereKey($source->getAttribute($parent->getForeignKeyName()))->value('branch_id');

        return $branchId === null || ($user !== null && BranchAccess::canSwitchTo($user, (string) $branchId));
    }
}
