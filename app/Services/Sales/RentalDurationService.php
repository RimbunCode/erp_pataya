<?php

namespace App\Services\Sales;

use App\Enums\FormStatus;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalDurationService {
    /**
     * Periode paling awal yang belum ditagih Sales Invoice aktif dan punya hari sewa sampai `$cutoff`, termasuk celah di
     * antara faktur (mis. faktur yang dibatalkan; keputusan pemilik produk 27 Desember 2026). Faktur tanpa
     * `rental_billed_until` (dibuat sebelum kolom itu ada) dianggap menagih sampai tanggal fakturnya; tanpa
     * `rental_billed_from`, sejak awal sewa. Tanpa periode tersisa, hasilnya sisa sesudah faktur terakhir dengan 0 hari.
     *
     * @return array{from: ?Carbon, until: Carbon, end: ?Carbon, days: int, duration: array<string, mixed>} `from` null =
     *                                                                                                      sejak awal
     *                                                                                                      sewa; `end` =
     *                                                                                                      batas celah
     */
    public function nextUnbilledPeriod(SalesOrderItem $item, Carbon $cutoff): array {
        $taken = $this->activeInvoiceRows($item->id)
            // Baris yang sudah dikredit penuh lewat retur tidak lagi menagih periodenya.
            ->whereColumn('items.returned_quantity', '<', 'items.quantity')
            ->get(['items.rental_billed_from as from', DB::raw('coalesce(items.rental_billed_until, date(invoices.date)) as until')])
            ->sortBy(fn (object $row) => (string) $row->from);

        $period = function (?Carbon $from, ?Carbon $end) use ($item, $cutoff): array {
            $until    = $end !== null && $end->lt($cutoff) ? $end : $cutoff;
            $duration = $this->calculateDuration($item, $until, $from);

            return ['from' => $from, 'until' => $until, 'end' => $end, 'days' => (int) collect($duration['segments'])->sum('duration_days'), 'duration' => $duration];
        };

        $cursor = null;
        foreach ($taken as $row) {
            if ($row->from !== null) {
                $start = Carbon::parse($row->from)->startOfDay();
                if ($cursor === null || $start->gt($cursor)) {
                    $gap = $period($cursor, $start->copy()->subDay());
                    if ($gap['days'] > 0) {
                        return $gap;
                    }
                }
            }
            $next = Carbon::parse($row->until)->startOfDay()->addDay();
            if ($cursor === null || $next->gt($cursor)) {
                $cursor = $next;
            }
        }

        return $period($cursor, null);
    }

    /** Hari ini menurut zona waktu perusahaan, sebagai tanggal di zona aplikasi (sama dengan kolom tanggal). */
    public function today(): Carbon {
        return Carbon::parse(now(app(FiscalPeriodService::class)->companyTimezone())->toDateString());
    }

    /** Masih ada hari sewa sampai hari ini yang belum ditagih pada salah satu baris SO. */
    public function hasUnbilledPeriod(SalesOrder $salesOrder): bool {
        return (bool) $salesOrder->is_rent && $salesOrder->items->contains(
            fn (SalesOrderItem $item) => $this->nextUnbilledPeriod($item, $this->today())['days'] > 0,
        );
    }

    /**
     * Bulan tagih per satuan baris SO: jumlah (unit segmen x nilai tarif 1 selama hari segmen) dibagi kuantitas SO, sehingga
     * `tarif x faktor x kuantitas` = jumlah nilai tiap segmen (keputusan pemilik produk 27 Desember 2026).
     *
     * @param  array<array{quantity: float, unit_factor: float, duration_days: int}>  $segments
     */
    public function billingFactor(SalesOrderItem $item, array $segments): float {
        $total = 0.0;
        foreach ($segments as $segment) {
            $total += $this->segmentQuantity($item, $segment) * $this->calculateAmount(1.0, $segment['duration_days']);
        }

        return (float) $item->quantity > 0 ? $total / (float) $item->quantity : 0.0;
    }

    /**
     * Kuantitas segmen dalam satuan baris SO.
     *
     * @param  array{quantity: float, unit_factor: float}  $segment
     */
    public function segmentQuantity(SalesOrderItem $item, array $segment): float {
        return (float) $segment['quantity'] * $segment['unit_factor'] / (float) ($item->conversion_factor ?: 1);
    }

    /** Tarif bulanan tersirat dari harga satu baris faktur sewa untuk periodenya. */
    public function impliedMonthlyRate(SalesOrderItem $item, float $price, int $days, ?Carbon $from, ?Carbon $until): float {
        if ($days <= 0) {
            return $price;
        }

        $factor = $this->billingFactor($item, $this->calculateDuration($item, $until ?? $this->today(), $from)['segments']);

        // Tanpa pengiriman (isian manual): harga dianggap nilai `$days` hari; submit menolaknya lewat `assertDurations()`.
        return $this->monthlyRate($price, $factor > 0 ? $factor : $this->calculateAmount(1.0, $days), (float) $item->price);
    }

    /**
     * Penjaga tagihan ganda (keputusan pemilik produk 26 Desember 2026), dipanggil di dalam transaksi submit dan approve:
     * baris SO sewa dikunci, lalu periode tiap baris faktur dibandingkan dengan baris faktur aktif lain. Baris tanpa
     * awal periode dianggap menagih sejak awal sewa. Baris bernilai 0 tidak menagih periode apa pun.
     *
     * @param  Collection<int, SalesInvoiceItem>  $items
     * @return list<string> id baris SO sewa di faktur ini
     *
     * @throws ValidationException
     */
    public function assertPeriodsFree(SalesInvoice $invoice, Collection $items): array {
        $rentalIds = SalesOrderItem::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $items->pluck('sales_order_item_id')->filter()->unique())
            ->whereIn('sales_order_id', SalesOrder::query()->withoutGlobalScopes()->where('is_rent', true)->select('id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();
        if ($rentalIds === []) {
            return [];
        }

        $invoiceDate = Carbon::parse($invoice->date)->toDateString();
        $rows        = $items->whereIn('sales_order_item_id', $rentalIds);
        $billing     = $rows->filter(fn (SalesInvoiceItem $row) => (float) $row->price > 0);
        $taken       = [];

        foreach ($rentalIds as $id) {
            // Baca berkunci: di MySQL (REPEATABLE READ) SELECT biasa masih melihat snapshot lama sesudah menunggu kunci.
            $taken[$id] = $this->activeInvoiceRows($id)
                ->where('invoices.id', '!=', $invoice->id)
                ->whereColumn('items.returned_quantity', '<', 'items.quantity')
                ->lockForUpdate()
                ->get(['items.rental_billed_from as from', DB::raw('coalesce(items.rental_billed_until, date(invoices.date)) as until')])
                ->map(fn (object $row) => [$row->from === null ? null : substr($row->from, 0, 10), substr($row->until, 0, 10)])
                ->all();
        }

        // Faktur tanpa satu pun periode tertagih tidak boleh lewat bila baris sewanya sudah pernah ditagih.
        if ($billing->isEmpty() && array_filter($taken) !== []) {
            $this->rejectPeriod('rental_period_empty');
        }

        foreach ($billing as $row) {
            $from  = $row->rental_billed_from?->toDateString();
            $until = $row->rental_billed_until?->toDateString() ?? $invoiceDate;
            if ($from !== null && $until < $from) {
                $this->rejectPeriod('rental_period_empty');
            }
            foreach ($taken[$row->sales_order_item_id] as [$otherFrom, $otherUntil]) {
                if (($from === null || $otherUntil >= $from) && ($otherFrom === null || $otherFrom <= $until)) {
                    $this->rejectPeriod('rental_period_billed', ['until' => $otherUntil]);
                }
            }
            $taken[$row->sales_order_item_id][] = [$from, $until];
        }

        return $rentalIds;
    }

    /**
     * Jumlah hari tiap baris sewa harus sama dengan hitungan server untuk periodenya (keputusan pemilik produk
     * 27 Desember 2026): nilai dari klien tidak dipercaya. Hanya untuk submit dan approve; pembatalan nota kredit
     * tidak memakainya karena pengiriman/retur sesudah faktur terbit mengubah hitungan.
     *
     * @param  Collection<int, SalesInvoiceItem>  $items
     * @param  list<string>  $rentalIds  hasil `assertPeriodsFree()`
     *
     * @throws ValidationException
     */
    public function assertDurations(SalesInvoice $invoice, Collection $items, array $rentalIds): void {
        if ($rentalIds === []) {
            return;
        }

        $sources     = SalesOrderItem::query()->withoutGlobalScopes()->whereIn('id', $rentalIds)->get()->keyBy('id');
        $invoiceDate = Carbon::parse($invoice->date)->toDateString();
        foreach ($items->whereIn('sales_order_item_id', $rentalIds) as $row) {
            // Baris bernilai 0 tidak menagih periode apa pun.
            if ((float) $row->price <= 0) {
                continue;
            }
            $duration = $this->calculateDuration(
                $sources[$row->sales_order_item_id],
                Carbon::parse($row->rental_billed_until?->toDateString() ?? $invoiceDate),
                $row->rental_billed_from === null ? null : Carbon::parse($row->rental_billed_from->toDateString()),
            );
            $expected = (int) collect($duration['segments'])->sum('duration_days');
            // Harga tanpa hari sewa menurut server (mis. Delivery Note masih draft) tidak menagih apa pun.
            if ($expected === 0) {
                $this->rejectPeriod('rental_period_empty');
            }
            if ((int) $row->rental_duration_days !== $expected) {
                $this->rejectPeriod('rental_days_mismatch', ['days' => (string) $expected]);
            }
        }
    }

    /** @param  array<string, string>  $replace */
    private function rejectPeriod(string $key, array $replace = []): never {
        throw ValidationException::withMessages(['items' => __("finances/salesInvoice.validation.{$key}", $replace)]);
    }

    /** Baris faktur penjualan (bukan retur) yang menduduki periode: bukan draft, ditolak, batal, atau bernilai 0. */
    private function activeInvoiceRows(string $salesOrderItemId): Builder {
        $query = DB::table('sales_invoice_items as items')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'items.sales_invoice_id')
            ->where('items.sales_order_item_id', $salesOrderItemId)
            ->where('items.price', '>', 0)
            ->whereNull('items.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->whereNull('invoices.return_against_id');
        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $query->whereJsonDoesntContain('invoices.status', $inactive->value);
        }

        return $query;
    }

    /**
     * Dengan `$from`, hari sebelum tanggal itu (sudah ditagih) tidak dihitung.
     *
     * @return array{segments: array<array{quantity: float, unit_factor: float, returned_date: ?Carbon, start_date: Carbon, end_date: Carbon, duration_days: int, status: string}>, status: 'running'|'completed'|'partially_completed'|null}
     */
    public function calculateDuration(SalesOrderItem $item, ?Carbon $cutoffDate = null, ?Carbon $from = null): array {
        $deliveryItems = $item->deliveryNoteItems()
            ->whereNull('return_against_item_id')
            ->whereHas('deliveryNote', $this->effectiveDeliveryNotes(...))
            ->with('deliveryNote')
            ->get();

        if ($deliveryItems->isEmpty()) {
            return [
                'segments' => [],
                'status'   => null,
            ];
        }

        $segments     = [];
        $anyRunning   = false;
        $anyCompleted = false;

        foreach ($deliveryItems as $deliveryItem) {
            $shippedDate = $deliveryItem->deliveryNote->delivery_date;
            if ($from !== null && $from->gt($shippedDate)) {
                $shippedDate = $from;
            }
            $returnItems = DeliveryNoteItem::where('return_against_item_id', $deliveryItem->id)
                ->whereHas('deliveryNote', $this->effectiveDeliveryNotes(...))
                ->with('deliveryNote')
                ->get();

            if ($returnItems->isEmpty()) {
                $anyRunning = true;
                $endDate    = $cutoffDate ?? $this->today();
                $segments[] = [
                    'quantity'      => $deliveryItem->quantity,
                    'unit_factor'   => (float) ($deliveryItem->conversion_factor ?: 1),
                    'returned_date' => null,
                    'start_date'    => $shippedDate,
                    'end_date'      => $endDate,
                    'duration_days' => $this->diffInDaysInclusive($shippedDate, $endDate),
                    'status'        => 'running',
                ];

                continue;
            }

            $returnedQty = $returnItems->sum('quantity');
            foreach ($returnItems as $returnItem) {
                $anyCompleted = true;
                // Retur sesudah cut-off: hanya sampai cut-off, sisanya ditagih pada periode berikutnya.
                $returnedAt = $returnItem->deliveryNote->delivery_date;
                if ($cutoffDate !== null && $cutoffDate->lt($returnedAt)) {
                    $returnedAt = $cutoffDate;
                }
                $segments[] = [
                    'quantity'      => $returnItem->quantity,
                    'unit_factor'   => (float) ($returnItem->conversion_factor ?: 1),
                    'returned_date' => $returnItem->deliveryNote->delivery_date,
                    'start_date'    => $shippedDate,
                    'end_date'      => $returnedAt,
                    'duration_days' => $this->diffInDaysInclusive($shippedDate, $returnedAt),
                    'status'        => 'completed',
                ];
            }

            $remainingQty = $deliveryItem->quantity - $returnedQty;
            if ($remainingQty > 0) {
                $anyRunning = true;
                $endDate    = $cutoffDate ?? $this->today();
                $segments[] = [
                    'quantity'      => $remainingQty,
                    'unit_factor'   => (float) ($deliveryItem->conversion_factor ?: 1),
                    'returned_date' => null,
                    'start_date'    => $shippedDate,
                    'end_date'      => $endDate,
                    'duration_days' => $this->diffInDaysInclusive($shippedDate, $endDate),
                    'status'        => 'running',
                ];
            }
        }

        $status = match (true) {
            $anyRunning && $anyCompleted => 'partially_completed',
            $anyRunning                  => 'running',
            default                      => 'completed',
        };

        return [
            'segments' => $segments,
            'status'   => $status,
        ];
    }

    /**
     * Hanya Delivery Note yang sudah disetujui dan tidak dibatalkan yang dihitung, untuk kirim maupun retur (keputusan
     * pemilik produk 28 Desember 2026). Data lama tanpa status tetap dihitung.
     */
    private function effectiveDeliveryNotes(EloquentBuilder $query): void {
        $query->where(fn (EloquentBuilder $inner) => $inner->whereNull('status')->orWhere(function (EloquentBuilder $approved): void {
            foreach ([FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
                $approved->whereJsonDoesntContain('status', $inactive->value);
            }
        }));
    }

    public function diffInDaysInclusive(Carbon $start, Carbon $end): int {
        return max(0, (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1);
    }

    /** Selisih pembulatan sen terhadap tarif sepakat `$agreed` diabaikan. */
    public function monthlyRate(float $price, float $factor, float $agreed): float {
        if ($factor <= 0) {
            return $price;
        }

        return abs($price - $agreed * $factor) < 0.01 ? $agreed : $price / $factor;
    }

    public function calculateAmount(float $monthlyRate, int $durationDays): float {
        if ($durationDays <= 30) {
            return $monthlyRate / 30 * $durationDays;
        }

        $fullMonths    = intdiv($durationDays, 30);
        $remainingDays = $durationDays % 30;

        return ($fullMonths * $monthlyRate) + ($remainingDays * ($monthlyRate / 30));
    }
}
