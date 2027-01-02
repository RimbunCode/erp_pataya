<?php

namespace App\Services\Core;

use App\Enums\FormStatus;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\CRM\Quotation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Services\Core\Setting\CurrencyMatcher;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
     * @param  'sales_orders'|'purchase_orders'|'internal_orders'  $table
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

    /** Dokumen turunan => [tabel, tabel baris, kunci ke header]. */
    private const DOCUMENTS = [
        DeliveryNote::class    => ['delivery_notes', 'delivery_note_items', 'delivery_note_id'],
        SalesOrder::class      => ['sales_orders', 'sales_order_items', 'sales_order_id'],
        InternalOrder::class   => ['internal_orders', 'internal_order_items', 'internal_order_id'],
        SalesInvoice::class    => ['sales_invoices', 'sales_invoice_items', 'sales_invoice_id'],
        PurchaseRequest::class => ['purchase_requests', 'purchase_request_items', 'purchase_request_id'],
        PurchaseOrder::class   => ['purchase_orders', 'purchase_order_items', 'purchase_order_id'],
        PurchaseReceipt::class => ['purchase_receipts', 'purchase_receipt_items', 'purchase_receipt_id'],
        PurchaseInvoice::class => ['purchase_invoices', 'purchase_invoice_items', 'purchase_invoice_id'],
        PaymentEntry::class    => ['payment_entries', null, null],
        StockEntry::class      => ['stock_entries', null, null],
    ];

    /** Jenis rujukan baris => [tabel header sumber, tabel baris sumber, kunci ke header]; baris null = merujuk header. */
    private const LINE_SOURCES = [
        AssetService::class             => ['asset_services', null, null],
        AssetServiceConsumedItem::class => ['asset_services', 'asset_service_consumed_items', 'asset_service_id'],
        InternalOrderItem::class        => ['internal_orders', 'internal_order_items', 'internal_order_id'],
        PurchaseRequestItem::class      => ['purchase_requests', 'purchase_request_items', 'purchase_request_id'],
        SalesOrderItem::class           => ['sales_orders', 'sales_order_items', 'sales_order_id'],
        WorkOrderItem::class            => ['work_orders', 'work_order_items', 'work_order_id'],
    ];

    /**
     * Dokumen turunan yang masih berlaku, yaitu menunggu persetujuan atau sudah disetujui (bukan draft, ditolak, batal,
     * atau terhapus): sumbernya tidak bisa dibatalkan sebelum turunan itu dibatalkan (keputusan pemilik produk
     * 31 Desember 2026, pola ERPNext/Odoo). Tanpa global scope, supaya turunan di cabang lain ikut terhitung.
     *
     * Dipanggil jalur batal sesudah sumber terkunci, dengan bacaan biasa: ajukan mengunci turunan dulu baru sumbernya,
     * jadi mengunci turunan di sini bisa saling menunggu.
     *
     * @return Collection<int, object{type: string, id: string, code: ?string, returned: bool}>
     */
    public static function activeDependents(Model $source): Collection {
        $found = collect();
        foreach (self::dependentLinks($source) as $class => [$header, $line]) {
            [$table, $lineTable, $foreignKey] = self::DOCUMENTS[$class];
            $query                            = self::active(DB::table($table), $table)->where(function (Builder $query) use ($table, $lineTable, $foreignKey, $header, $line): void {
                if ($header !== null) {
                    $query->orWhere(fn (Builder $query) => $header($query));
                }
                if ($line !== null) {
                    $query->orWhereIn("{$table}.id", DB::table($lineTable)->whereNull('deleted_at')->where(fn (Builder $query) => $line($query))->select($foreignKey));
                }
            });
            // Pembayaran yang sudah disetujui diatur alokasi aktifnya (`canCancel` faktur), bukan di sini.
            if ($class === PaymentEntry::class) {
                $query->whereJsonContains("{$table}.status", FormStatus::NEED_APPROVAL->value);
            }
            $returnable = $class === DeliveryNote::class || $class === PurchaseReceipt::class;
            $columns    = ["{$table}.id", "{$table}.code", ...($returnable ? ["{$table}.return_against_id", "{$table}.status"] : [])];
            foreach ($query->orderBy("{$table}.code")->get($columns) as $row) {
                $returned = $returnable && $row->return_against_id !== null
                    && \in_array(FormStatus::RETURNED->value, (array) json_decode((string) $row->status, true), true);
                $found->push((object) ['type' => Str::headline(class_basename($class)), 'id' => $row->id, 'code' => $row->code, 'returned' => $returned]);
            }
        }

        return $found;
    }

    /**
     * Pesan penolakan batal: jenis dan nomor dokumen yang harus dibatalkan lebih dulu (paling banyak 5), termasuk
     * dokumen cabang lain (keputusan pemilik produk 31 Desember 2026).
     *
     * @return ?string null bila tidak ada yang menahan
     */
    public static function dependentsMessage(Model $source): ?string {
        // Status yang tetap ditolak `canCancel` sesudah turunannya batal: jangan menyuruh membatalkan turunannya. Status kirim,
        // terima, dan tagih pesanan tidak termasuk karena ikut turun saat turunannya dibatalkan.
        $final = match (true) {
            $source instanceof InternalOrder, $source instanceof Quotation => [],
            // Pembayaran yang sudah disetujui tidak ada di daftar penahan.
            $source instanceof SalesInvoice, $source instanceof PurchaseInvoice => [FormStatus::PAID, FormStatus::PARTIALLY_PAID],
            default                                                             => [FormStatus::COMPLETED],
        };
        foreach ($final as $status) {
            if (\in_array($status, (array) $source->status, true)) {
                return null;
            }
        }
        $documents = self::activeDependents($source);
        if ($documents->isEmpty()) {
            return null;
        }

        $names = $documents->map(fn (object $document): string => "{$document->type} " . ($document->code ?: $document->id));
        $list  = $names->take(5)->implode(', ');
        if ($names->count() > 5) {
            $list .= ' ' . __('core/errors.and_more_documents', ['count' => $names->count() - 5]);
        }
        $message = __('core/errors.cancel_downstream_first', ['documents' => $list]);

        // Tandai Selesai hanya disarankan bila pesanan tertahan pengiriman atau penerimaan yang sudah diretur.
        return ($source instanceof SalesOrder || $source instanceof PurchaseOrder) && $documents->contains('returned', true)
            ? $message . ' ' . __('core/errors.cancel_downstream_complete_hint')
            : $message;
    }

    /**
     * Sisi turunan dari penahan batal: sumber yang dirujuk baris dokumen dikunci (urut tabel lalu id) dan tidak boleh
     * sudah batal atau ditolak. Dipanggil di dalam transaksi ajukan dan setujui.
     *
     * Kelonggaran (keputusan pemilik produk 31 Desember 2026): baris faktur yang punya pesanan pembelian tidak memeriksa
     * rujukannya lagi (barang sudah diterima, pesanannya diperiksa sendiri). Purchase Order dan Purchase Request boleh
     * merujuk Sales/Internal Order yang ditolak atau terhapus (alur Item Request mengambil pesanan draft); yang batal tidak.
     *
     * @param  class-string  $class  salah satu kunci `DOCUMENTS`
     * @param  array<string, list<?string>>  $headers  sumber di header [tabel => id], dikunci dalam urutan yang sama supaya
     *                                                 dua dokumen yang saling silang tidak saling menunggu
     */
    public static function assertLineSourcesNotVoided(string $class, string $documentId, array $headers = []): void {
        [, $lineTable, $foreignKey] = self::DOCUMENTS[$class];
        $lines                      = DB::table($lineTable)->where($foreignKey, $documentId)->whereNull('deleted_at')
            ->when($class === PurchaseInvoice::class, fn (Builder $query) => $query->whereNull('purchase_order_item_id'))
            ->whereIn('referenceable_type', array_keys(self::LINE_SOURCES))
            ->get(['referenceable_type', 'referenceable_id']);
        $sources = $headers;
        foreach ($lines->groupBy('referenceable_type') as $type => $rows) {
            [$table, $sourceLines, $headerKey] = self::LINE_SOURCES[$type];
            $ids                               = $rows->pluck('referenceable_id');
            if ($sourceLines !== null) {
                $ids = DB::table($sourceLines)->whereIn('id', $ids)->pluck($headerKey);
            }
            $sources[$table] = [...$sources[$table] ?? [], ...$ids->filter()->all()];
        }
        ksort($sources);
        $lenient = $class === PurchaseOrder::class || $class === PurchaseRequest::class;
        foreach ($sources as $table => $ids) {
            if ($lenient && ($table === 'sales_orders' || $table === 'internal_orders')) {
                self::assertNotCanceled($table, $ids);
            } else {
                self::assertNotVoided($table, $ids);
            }
        }
    }

    /**
     * Seperti `assertNotVoided`, tetapi hanya yang sudah dibatalkan yang ditolak.
     *
     * @param  iterable<?string>  $ids
     */
    private static function assertNotCanceled(string $table, iterable $ids): void {
        $canceled = self::orderLockQuery($table, $ids)->addSelect('status')->lockForUpdate()->get()
            ->contains(fn (object $row): bool => \in_array(FormStatus::CANCELED->value, (array) json_decode((string) $row->status, true), true));
        if ($canceled) {
            throw ValidationException::withMessages(['status' => __('core/errors.source_not_active')]);
        }
    }

    /**
     * Dokumen sumber (header) tidak boleh sudah batal atau ditolak; barisnya dikunci.
     *
     * @param  iterable<?string>  $ids
     */
    public static function assertNotVoided(string $table, iterable $ids): void {
        // Urut id supaya dua pengajuan atas sumber yang sama tidak saling menunggu.
        foreach (collect($ids)->filter()->unique()->sort() as $id) {
            if (self::problem($table, $id, blocked: self::VOIDED, lock: true) !== null) {
                throw ValidationException::withMessages(['status' => __('core/errors.source_not_active')]);
            }
        }
    }

    /**
     * Tautan turunan per jenis sumber: kelas turunan => [syarat pada header, syarat pada baris].
     *
     * @return array<class-string, array{0: ?Closure, 1: ?Closure}>
     */
    private static function dependentLinks(Model $source): array {
        $id      = $source->getKey();
        $lineIds = fn (string $table, string $key): array => DB::table($table)->where($key, $id)->pluck('id')->all();
        $refs    = fn (array $sources): Closure => function (Builder $query) use ($sources): void {
            foreach ($sources as $type => $ids) {
                $query->orWhere(fn (Builder $query) => $query->where('referenceable_type', $type)->whereIn('referenceable_id', $ids));
            }
        };
        $in = fn (string $column, array $values): Closure => fn (Builder $query) => $query->whereIn($column, $values);
        // Purchase Request, Purchase Order, dan Purchase Invoice merujuk sumbernya di baris.
        $purchasing = fn (array $sources): array => [
            PurchaseRequest::class => [null, $refs($sources)],
            PurchaseOrder::class   => [null, $refs($sources)],
            PurchaseInvoice::class => [null, $refs($sources)],
        ];
        // Payment Entry menunjuk faktur lewat `paymentable` atau baris alokasi draft (JSON).
        // Baris alokasi draft hanya ada pada pembayaran tanpa `paymentable` (ditolak saat simpan), jadi `LIKE` tidak perlu
        // menyapu pembayaran yang menunjuk dokumen lain.
        $payment = fn (): array => [PaymentEntry::class => [
            fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('paymentable_type', $source::class)->where('paymentable_id', $id))
                ->orWhere(fn (Builder $query) => $query->whereNull('paymentable_id')->where('allocation_lines', 'like', "%{$id}%")),
            null,
        ]];

        return match (true) {
            $source instanceof SalesOrder => [
                DeliveryNote::class => [$refs([SalesOrder::class => [$id]]), $refs([SalesOrderItem::class => $items = $lineIds('sales_order_items', 'sales_order_id')])],
                SalesInvoice::class => [$in('sales_order_id', [$id]), $in('sales_order_item_id', $items)],
                ...$purchasing([SalesOrderItem::class => $items]),
            ],
            $source instanceof PurchaseOrder => [
                PurchaseReceipt::class => [
                    $in('purchase_order_id', [$id]),
                    fn (Builder $query) => $query->whereIn('purchase_order_item_id', $items = $lineIds('purchase_order_items', 'purchase_order_id'))
                        ->orWhereIn('replaces_purchase_order_item_id', $items),
                ],
                PurchaseInvoice::class => [$in('purchase_order_id', [$id]), $in('purchase_order_item_id', $lineIds('purchase_order_items', 'purchase_order_id'))],
            ],
            $source instanceof InternalOrder => [
                DeliveryNote::class => [$refs([InternalOrder::class => [$id]]), $refs([InternalOrderItem::class => $items = $lineIds('internal_order_items', 'internal_order_id')])],
                ...$purchasing([InternalOrderItem::class => $items]),
            ],
            $source instanceof WorkOrder => [
                SalesOrder::class    => [$refs([WorkOrder::class => [$id]]), $refs([WorkOrderItem::class => $items = $lineIds('work_order_items', 'work_order_id')])],
                InternalOrder::class => [$refs([WorkOrder::class => [$id]]), $refs([WorkOrderItem::class => $items])],
                ...$purchasing([WorkOrderItem::class => $items]),
                StockEntry::class => [$refs([WorkOrder::class => [$id]]), null],
            ],
            $source instanceof AssetService => [
                SalesOrder::class => [
                    $refs([AssetService::class => [$id]]),
                    $lines = $refs([AssetService::class => [$id], AssetServiceConsumedItem::class => $items = $lineIds('asset_service_consumed_items', 'asset_service_id')]),
                ],
                InternalOrder::class => [$refs([AssetService::class => [$id]]), $lines],
                ...$purchasing([AssetServiceConsumedItem::class => $items]),
            ],
            $source instanceof Quotation => [
                SalesOrder::class    => [$refs([Quotation::class => [$id]]), null],
                InternalOrder::class => [$refs([Quotation::class => [$id]]), null],
            ],
            // Purchase Order dari PR ditahan `PurchaseRequestService::cancel` (juga yang draft).
            $source instanceof PurchaseRequest => [
                PurchaseInvoice::class => [null, $refs([PurchaseRequestItem::class => $lineIds('purchase_request_items', 'purchase_request_id')])],
            ],
            $source instanceof SalesInvoice, $source instanceof PurchaseInvoice => $payment(),
            default                                                             => [],
        };
    }

    private static function active(Builder $query, string $table): Builder {
        $query->whereNull("{$table}.deleted_at")->whereNull("{$table}.canceled_at");
        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $query->whereJsonDoesntContain("{$table}.status", $inactive->value);
        }

        return $query;
    }
}
