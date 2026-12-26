<?php

namespace App\Services\Sales;

use App\Enums\FormStatus;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Sales\SalesOrderItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class RentalDurationService {
    /**
     * Tanggal terakhir yang sudah ditagih untuk baris SO ini, dari Sales Invoice aktif. Faktur tanpa
     * `rental_billed_until` (dibuat sebelum kolom itu ada) dianggap menagih sampai tanggal fakturnya.
     */
    public function billedUntil(SalesOrderItem $item): ?Carbon {
        $query = DB::table('sales_invoice_items as items')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'items.sales_invoice_id')
            ->where('items.sales_order_item_id', $item->id)
            ->whereNull('items.deleted_at')
            ->whereNull('invoices.deleted_at')
            ->whereNull('invoices.return_against_id')
            // Baris yang sudah dikredit penuh lewat retur tidak lagi menagih periodenya.
            ->whereColumn('items.returned_quantity', '<', 'items.quantity');
        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $query->whereJsonDoesntContain('invoices.status', $inactive->value);
        }
        $until = $query->max(DB::raw('coalesce(items.rental_billed_until, date(invoices.date))'));

        return $until === null ? null : Carbon::parse($until)->startOfDay();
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
                $segments[]   = [
                    'quantity'      => $returnItem->quantity,
                    'start_date'    => $shippedDate,
                    'end_date'      => $returnItem->deliveryNote->delivery_date,
                    'duration_days' => $this->diffInDaysInclusive($shippedDate, $returnItem->deliveryNote->delivery_date),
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

    public function calculateAmount(float $monthlyRate, int $durationDays): float {
        if ($durationDays <= 30) {
            return $monthlyRate / 30 * $durationDays;
        }

        $fullMonths    = intdiv($durationDays, 30);
        $remainingDays = $durationDays % 30;

        return ($fullMonths * $monthlyRate) + ($remainingDays * ($monthlyRate / 30));
    }
}
