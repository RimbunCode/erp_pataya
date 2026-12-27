<?php

namespace App\Services\Sales;

use App\Enums\FormStatus;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalDurationService {
    /**
     * Tanggal terakhir yang sudah ditagih untuk baris SO ini, dari Sales Invoice aktif. Faktur tanpa
     * `rental_billed_until` (dibuat sebelum kolom itu ada) dianggap menagih sampai tanggal fakturnya.
     */
    public function billedUntil(SalesOrderItem $item): ?Carbon {
        $until = $this->activeInvoiceRows($item->id)
            // Baris yang sudah dikredit penuh lewat retur tidak lagi menagih periodenya.
            ->whereColumn('items.returned_quantity', '<', 'items.quantity')
            ->max(DB::raw('coalesce(items.rental_billed_until, date(invoices.date))'));

        return $until === null ? null : Carbon::parse($until)->startOfDay();
    }

    /** Masih ada hari sewa sampai hari ini yang belum ditagih pada salah satu baris SO. */
    public function hasUnbilledPeriod(SalesOrder $salesOrder): bool {
        return (bool) $salesOrder->is_rent && $salesOrder->items->contains(
            fn (SalesOrderItem $item) => collect($this->calculateDuration($item, null, $this->billedUntil($item)?->addDay())['segments'])->sum('duration_days') > 0,
        );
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
     * @return array{segments: array<array{quantity: float, start_date: Carbon, end_date: Carbon, duration_days: int, status: string}>, status: 'running'|'completed'|'partially_completed'|null}
     */
    public function calculateDuration(SalesOrderItem $item, ?Carbon $cutoffDate = null, ?Carbon $from = null): array {
        $deliveryItems = $item->deliveryNoteItems()
            ->whereNull('return_against_item_id')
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
                ->with('deliveryNote')
                ->get();

            if ($returnItems->isEmpty()) {
                $anyRunning = true;
                $endDate    = $cutoffDate ?? Carbon::today();
                $segments[] = [
                    'quantity'      => $deliveryItem->quantity,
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
                    'start_date'    => $shippedDate,
                    'end_date'      => $returnedAt,
                    'duration_days' => $this->diffInDaysInclusive($shippedDate, $returnedAt),
                    'status'        => 'completed',
                ];
            }

            $remainingQty = $deliveryItem->quantity - $returnedQty;
            if ($remainingQty > 0) {
                $anyRunning = true;
                $endDate    = $cutoffDate ?? Carbon::today();
                $segments[] = [
                    'quantity'      => $remainingQty,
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

    public function diffInDaysInclusive(Carbon $start, Carbon $end): int {
        return max(0, (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1);
    }

    /**
     * Tarif bulanan yang tersirat dari nilai `$days` hari. Selisih pembulatan sen terhadap tarif sepakat `$agreed` diabaikan.
     * Tanpa jumlah hari (baris diisi manual), harga dipakai apa adanya.
     */
    public function monthlyRate(float $price, int $days, float $agreed): float {
        if ($days <= 0) {
            return $price;
        }

        $perUnit = $this->calculateAmount(1.0, $days);

        return abs($price - $agreed * $perUnit) < 0.01 ? $agreed : $price / $perUnit;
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
