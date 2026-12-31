<?php

namespace App\Services\Core;

use App\Enums\FormStatus;
use App\Models\Asset\AssetService;
use App\Models\CRM\Quotation;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Services\Core\Setting\CurrencyMatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dokumen sumber (pesanan) dari pengiriman dan penerimaan (temuan QA akar H): harus aktif dan milik pihak yang sama.
 */
final class SourceDocumentGuard {
    /** Status yang tidak boleh menjadi sumber dokumen baru (sama dengan `isValidStatus` di frontend). */
    private const INACTIVE = [
        FormStatus::DRAFT,
        FormStatus::NEED_APPROVAL,
        FormStatus::CANCELED,
        FormStatus::REJECTED,
        FormStatus::DELETED,
        FormStatus::CLOSED,
        FormStatus::INACTIVE,
    ];

    /** Saat persetujuan hanya sumber yang sudah batal atau ditolak yang menggagalkan. */
    public const VOIDED = [FormStatus::CANCELED, FormStatus::REJECTED];

    /**
     * Urutan kunci semua dokumen turunan pesanan: header pesanan (urut id) dulu, lalu aset (urut id), baru faktur, baris, dan
     * stok.
     *
     * @param  iterable<?string>  $ids
     */
    public static function lockOrders(string $table, iterable $ids): void {
        self::orderLockQuery($table, $ids)->lockForUpdate()->get(['id']);
    }

    /**
     * Kueri yang sama untuk `cancelLockQuery` service: `Controller::cancel` menguncinya sebelum baris dokumen.
     *
     * @param  iterable<?string>  $ids
     */
    public static function orderLockQuery(string $table, iterable $ids): Builder {
        return DB::table($table)->whereIn('id', collect($ids)->filter()->unique()->sort()->values()->all())->orderBy('id')->select('id');
    }

    /**
     * Pesanan yang ditunjuk faktur dan faktur asalnya (retur), lewat header maupun baris. Di dalam transaksi luar
     * (persetujuan lewat `checkApproval`) snapshot MariaDB sudah terbentuk sebelum kunci, jadi nilai baris pesanan yang
     * dipakai berhitung sesudah kunci harus dibaca berkunci.
     *
     * @param  'sales'|'purchase'  $side
     * @return list<?string>
     */
    public static function invoiceOrderIds(Model $invoice, string $side): array {
        $invoiceIds = array_filter([$invoice->getKey(), $invoice->getAttribute('return_against_id')]);
        $lineIds    = DB::table("{$side}_invoice_items")->whereIn("{$side}_invoice_id", $invoiceIds)->whereNotNull("{$side}_order_item_id")->select("{$side}_order_item_id");

        return DB::table($invoice->getTable())->whereIn('id', $invoiceIds)->pluck("{$side}_order_id")
            ->merge(DB::table("{$side}_order_items")->whereIn('id', $lineIds)->pluck("{$side}_order_id"))
            ->all();
    }

    /**
     * Adakah pesanan yang sudah "Selesai". Status `completed` pada Sales/Purchase Order hanya ditulis Tandai Selesai
     * (tidak pernah otomatis), dan pesanan itu menolak pengiriman, penerimaan, dan faktur baru; retur tetap boleh
     * (keputusan pemilik produk 30 Desember 2026).
     *
     * @param  'sales_orders'|'purchase_orders'  $table
     * @param  iterable<?string>  $ids
     */
    public static function hasCompletedOrder(string $table, iterable $ids, bool $lock = false): bool {
        $ids = collect($ids)->filter();
        if ($ids->isEmpty()) {
            return false;
        }
        $query = self::orderLockQuery($table, $ids)->addSelect('status');

        return ($lock ? $query->lockForUpdate() : $query)->get()
            ->contains(fn (object $order): bool => \in_array(FormStatus::COMPLETED->value, (array) json_decode((string) $order->status, true), true));
    }

    /**
     * Faktur dengan retur yang masih berlaku (menunggu persetujuan atau sudah disetujui) tidak bisa dibatalkan, seperti
     * Delivery Note (keputusan pemilik produk 31 Desember 2026). Dipanggil di dalam transaksi pembatalan sesudah baris
     * faktur terkunci.
     *
     * @param  'sales_invoices'|'purchase_invoices'  $table
     */
    public static function assertNoActiveReturn(string $table, string $invoiceId): void {
        $query = DB::table($table)->where('return_against_id', $invoiceId)->whereNull('deleted_at')->whereNull('canceled_at');
        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $query->whereJsonDoesntContain('status', $inactive->value);
        }
        $returns = $query->sharedLock()->orderBy('code')->pluck('code', 'id');
        if ($returns->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => __('finances/returnAgainst.cancel_blocked_by_return', ['returns' => $returns->implode(', ')])]);
        }
    }

    /**
     * Retur tidak diajukan atau disetujui atas faktur yang sudah dibatalkan. Baris faktur asal dibaca berkunci.
     *
     * @param  'sales_invoices'|'purchase_invoices'  $table
     */
    public static function assertOriginNotCanceled(string $table, ?string $originId): void {
        if ($originId === null) {
            return;
        }

        $origin = DB::table($table)->where('id', $originId)->lockForUpdate()->first(['status', 'canceled_at']);
        if ($origin === null || $origin->canceled_at !== null || \in_array(FormStatus::CANCELED->value, (array) json_decode((string) $origin->status, true), true)) {
            throw ValidationException::withMessages(['status' => __('finances/returnAgainst.invoice_not_returnable')]);
        }
    }

    /**
     * Adakah pesanan bermata uang lain dari faktur: angkanya akan tercatat salah (QA W11C-14). Kosong = mata uang dasar.
     *
     * @param  'sales_orders'|'purchase_orders'  $table
     * @param  iterable<?string>  $ids
     */
    public static function hasOtherCurrencyOrder(string $table, iterable $ids, ?string $currency): bool {
        $matcher = app(CurrencyMatcher::class);

        return DB::table($table)->whereIn('id', collect($ids)->filter())->pluck('currency_code')
            ->contains(fn (?string $orderCurrency): bool => ! $matcher->same($orderCurrency, $currency));
    }

    /**
     * Adakah Sales Order milik pelanggan lain dari faktur (spec delivery-note-sales-invoice-off-source-items 7.4).
     *
     * @param  iterable<?string>  $ids
     */
    public static function hasOtherCustomerOrder(iterable $ids, string $customerId): bool {
        return DB::table('sales_orders')->whereIn('id', collect($ids)->filter())->where('customer_id', '!=', $customerId)->exists();
    }

    public static function completedOrderError(string $key = 'status'): ValidationException {
        return ValidationException::withMessages([$key => __('core/errors.source_completed')]);
    }

    /** Tandai Selesai dan Sinkronkan Item hanya untuk pesanan yang sudah diajukan dan masih berlaku. */
    public static function assertOrderInEffect(Model $order): void {
        foreach ([FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED] as $status) {
            if (\in_array($status, (array) $order->status, true)) {
                throw ValidationException::withMessages(['status' => __('core/reconcile.order_not_in_effect')]);
            }
        }
    }

    /**
     * Tandai Selesai ditolak selama masih ada dokumen draft atau menunggu persetujuan atas pesanan itu: sesudah Selesai
     * dokumen itu tidak bisa disetujui lagi (keputusan pemilik produk 30 Desember 2026). Retur tidak dihitung karena tetap
     * boleh sesudah Selesai. Tanpa global scope, supaya dokumen cabang lain ikut menahan.
     *
     * @param  'sales'|'purchase'  $side
     */
    public static function assertNoOpenDocuments(string $side, string $orderId): void {
        $lineInvoices = DB::table("{$side}_invoice_items")->whereNull('deleted_at')
            ->whereIn("{$side}_order_item_id", DB::table("{$side}_order_items")->where("{$side}_order_id", $orderId)->select('id'))
            ->select("{$side}_invoice_id");

        $queries = [
            'invoice' => DB::table("{$side}_invoices")->where(fn (Builder $query) => $query
                ->where("{$side}_order_id", $orderId)->orWhereIn('id', $lineInvoices)),
            ...($side === 'sales'
                ? ['delivery' => DB::table('delivery_notes')->where('referenceable_type', SalesOrder::class)->where('referenceable_id', $orderId)]
                : ['receipt' => DB::table('purchase_receipts')->where('purchase_order_id', $orderId)]),
        ];

        $documents = [];
        foreach ($queries as $type => $query) {
            $rows = $query->whereNull('deleted_at')->whereNull('return_against_id')
                ->where(fn (Builder $query) => $query
                    ->whereJsonContains('status', FormStatus::DRAFT->value)
                    ->orWhereJsonContains('status', FormStatus::NEED_APPROVAL->value))
                ->orderBy('id')->get(['id', 'code']);
            foreach ($rows as $row) {
                $documents[] = __("core/reconcile.document.{$type}") . ' ' . ($row->code ?: $row->id);
            }
        }

        if ($documents !== []) {
            throw ValidationException::withMessages(['status' => __('core/reconcile.open_documents', ['documents' => implode(', ', $documents)])]);
        }
    }

    /**
     * @param  ?string  $partyColumn  kolom pelanggan/pemasok pada dokumen sumber
     * @param  list<FormStatus>  $blocked
     * @return 'inactive'|'other_party'|null null bila sumber boleh dipakai atau tidak ditemukan (diurus aturan `exists`)
     */
    public static function problem(string $table, ?string $id, ?string $partyColumn = null, ?string $partyId = null, array $blocked = self::INACTIVE, bool $lock = false): ?string {
        $query = DB::table($table)->where('id', (string) $id);
        $row   = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null) {
            return null;
        }

        $statuses = (array) json_decode((string) $row->status, true);
        if ($row->deleted_at !== null || array_intersect(array_column($blocked, 'value'), $statuses) !== []) {
            return 'inactive';
        }

        $party = $partyColumn === null ? null : $row->{$partyColumn};

        return $party !== null && strcasecmp($party, (string) $partyId) !== 0 ? 'other_party' : null;
    }

    /**
     * Sumber header Sales Order atau Internal Order. Pelanggan hanya dibandingkan untuk Quotation.
     *
     * @param  list<FormStatus>  $blocked
     * @return ?string pesan untuk pengguna; null bila sumber boleh dipakai atau jenisnya bukan sumber header
     */
    public static function headerProblem(?string $type, ?string $id, ?string $customerId = null, array $blocked = self::INACTIVE, bool $lock = false): ?string {
        if (! \in_array($type, [Quotation::class, WorkOrder::class, AssetService::class], true)) {
            return null;
        }

        $isQuotation = $type === Quotation::class;
        $problem     = self::problem((new $type)->getTable(), $id, $isQuotation ? 'customer_id' : null, $customerId, $blocked, $lock);

        return match (true) {
            $problem === null       => null,
            $problem !== 'inactive' => __('sales/salesOrder.source_quotation_other_customer'),
            $isQuotation            => __('sales/salesOrder.source_quotation_not_active'),
            default                 => __('core/errors.source_not_active'),
        };
    }

    /**
     * Seperti `headerProblem`, untuk Work Order yang dirujuk baris Sales Order.
     *
     * @param  list<FormStatus>  $blocked
     */
    public static function workOrderLineProblem(string $salesOrderId, array $blocked = self::INACTIVE): ?string {
        $lineIds = DB::table('sales_order_items')->where('sales_order_id', $salesOrderId)->whereNull('deleted_at')
            ->where('referenceable_type', WorkOrderItem::class)->select('referenceable_id');
        foreach (DB::table('work_order_items')->whereIn('id', $lineIds)->pluck('work_order_id')->unique()->sort() as $id) {
            $problem = self::headerProblem(WorkOrder::class, $id, blocked: $blocked, lock: true);
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    /**
     * Adakah dokumen turunan yang masih berlaku (sudah disetujui dan tidak batal atau ditolak). Tanpa global scope,
     * supaya turunan di cabang lain ikut terhitung. Draft dan yang menunggu persetujuan tidak menahan pembatalan;
     * persetujuannya yang ditolak karena sumbernya batal.
     */
    public static function hasActiveDependent(string $table, string $sourceType, string $sourceId): bool {
        return self::active(DB::table($table), $table)
            ->where("{$table}.referenceable_type", $sourceType)
            ->where("{$table}.referenceable_id", $sourceId)
            ->exists();
    }

    /**
     * Sama, untuk tautan di baris dokumen.
     *
     * @param  array<class-string, list<string>>  $sources  jenis sumber => id
     */
    public static function hasActiveLineDependent(string $lineTable, string $headerTable, string $foreignKey, array $sources): bool {
        return self::active(DB::table($lineTable)->join($headerTable, "{$headerTable}.id", '=', "{$lineTable}.{$foreignKey}"), $headerTable)
            ->whereNull("{$lineTable}.deleted_at")
            ->where(function (Builder $query) use ($lineTable, $sources): void {
                foreach ($sources as $type => $ids) {
                    $query->orWhere(fn (Builder $query) => $query->where("{$lineTable}.referenceable_type", $type)->whereIn("{$lineTable}.referenceable_id", $ids));
                }
            })
            ->exists();
    }

    private static function active(Builder $query, string $table): Builder {
        $query->whereNull("{$table}.deleted_at")->whereNull("{$table}.canceled_at");
        foreach ([FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $query->whereJsonDoesntContain("{$table}.status", $inactive->value);
        }

        return $query;
    }
}
