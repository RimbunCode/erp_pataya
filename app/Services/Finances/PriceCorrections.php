<?php

namespace App\Services\Finances;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\Exceptions\UnresolvedAccountRoleException;
use App\Services\Finances\Posting\PostingGateway;
use App\Services\Inventory\Fifo\StockQueue;
use App\Services\Purchase\Accounting\PurchaseReceiptPostingContextFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Koreksi harga karena Purchase Invoice dibatalkan: jurnal atas penerimaannya, baris nilai ulang kartu stok, dan
 * pembalikan porsi HPP milik dokumen keluar yang dibatalkan sesudahnya (keputusan pemilik produk 30 Desember 2026).
 */
class PriceCorrections {
    /**
     * Jurnal `stock` dan `cost_of_goods_sold` lawan `stock_received_but_not_billed`, bersumber penerimaan (ikut di-void
     * bila penerimaan dibatalkan, tidak ikut di-void pembatalan faktur atau dokumen keluar). Bertanggal hari ini.
     *
     * @param  array<string, float>  $lines  id baris receipt => perubahan nilai stok
     */
    public function post(string $receiptId, array $lines, float $cogs, string $key): void {
        $total = array_sum($lines);
        if (abs($total) < 0.000001 && abs($cogs) < 0.000001) {
            return;
        }

        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate(now());
        $periods->assertDocumentDateCanBePosted($bookingDate, Auth::user());
        try {
            app(PostingGateway::class)->post(app(PurchaseReceiptPostingContextFactory::class)->forPosting(
                PurchaseReceipt::findOrFail($receiptId),
                $total,
                false,
                $bookingDate,
                $lines,
                "price_correction:{$key}",
                $cogs,
            ));
        } catch (UnresolvedAccountRoleException $e) {
            // Galat validasi, bukan 500; transaksi pembatalan tergulung.
            throw $e->toValidationException();
        }
    }

    /** Nilai ulang sebagai baris kartu stok baru tanpa kuantitas; snapshot kosong agar tidak ikut hitung ulang jurnal. */
    public function revaluation(StockLedgerEntry $sle, ?Stock $stock, float $amount): void {
        StockLedgerEntry::create([
            ...$sle->only(['item_id', 'item_unit_id', 'conversion_factor', 'referenceable_type', 'referenceable_id']),
            'warehouse_id'               => $stock?->warehouse_id ?? $sle->warehouse_id,
            'quantity_change'            => 0,
            'quantity_after_transaction' => (float) $stock?->actual_quantity,
            'valuation_rate'             => (float) $stock?->valuation_rate,
            'balance_stock_value'        => StockQueue::value((array) $stock?->stock_queue),
            'change_in_stock_value'      => $amount,
            'stock_queue'                => [],
            'is_valuated'                => true,
            'transaction_date'           => now(),
        ]);
    }

    /**
     * Layer yang dikembalikan dokumen keluar: yang keluar pada harga faktur yang kemudian dibatalkan kembali pada harga
     * koreksinya, ditandai `corrected` supaya tidak terhitung milik faktur pengganti. Panggil sesudah baris stok terkunci.
     *
     * @param  list<array<string, mixed>>  $layers
     * @param  string  $issuedRowId  id kartu stok dokumen keluar: hanya faktur yang menilai sebelum barang keluar dan dibatalkan sesudahnya
     * @param  bool  $asQueued  batal retur: layer disamakan dengan yang kini ada di antrean (ALUR-1 kembali belum dinilai)
     * @return array{0: list<array<string, mixed>>, 1: list<array{sle: StockLedgerEntry, invoice: string, line: string, amount: float, rate: float, quantity: float, pending: bool}>}
     */
    public function repriceIssued(array $layers, string $warehouseId, string $issuedRowId, bool $asQueued = false): array {
        $corrections = [];
        foreach ($layers as $index => $layer) {
            if (($layer['sle_id'] ?? null) === null || ($layer['corrected'] ?? false) || ! ($layer['is_valuated'] ?? true)) {
                continue;
            }

            $application = DB::table('stock_return_applications')
                ->where('return_type', PurchaseInvoice::class)
                // Baris faktur menyimpan id kartu stoknya di sini: kunci menyempit lewat indeks (return_type, origin_item_id).
                ->where('origin_item_id', $layer['sle_id'])
                ->lockForUpdate()
                ->get()
                ->filter(fn (object $row): bool => strcasecmp($row->id, $issuedRowId) < 0
                    && abs((float) (json_decode($row->effects, true)['rate'] ?? 0) - (float) $layer['rate']) < 0.000001)
                ->sortBy(fn (object $row): string => strtolower($row->id))
                ->last();
            $effects   = $application ? json_decode($application->effects, true) : [];
            $corrected = $effects['corrected_rate'] ?? null;
            // Barang yang keluar sesudah faktur batal tidak pernah masuk koreksi HPP.
            if ($corrected === null || $application->reversed_at === null || strcasecmp($issuedRowId, $effects['corrected_marker']) > 0) {
                continue;
            }
            $sle = StockLedgerEntry::query()->whereKey($layer['sle_id'])->first();
            if ($sle === null) {
                continue;
            }

            $pending       = ! isset($effects['order_rate']);
            $corrections[] = [
                'sle'       => $sle,
                'warehouse' => $warehouseId,
                'invoice'   => $application->return_id,
                'line'      => $layer['receipt_item_id'] ?? '',
                'amount'    => ((float) $layer['rate'] - (float) $corrected) * (float) $layer['quantity'],
                'rate'      => (float) $layer['rate'],
                'quantity'  => (float) $layer['quantity'],
                'pending'   => $pending,
            ];
            $layers[$index] = [...$layer, 'rate' => (float) $corrected, ...match (true) {
                ! $asQueued                      => ['corrected' => true],
                $pending                         => ['is_valuated' => false],
                default                          => [],
            }];
        }

        return [array_values($layers), $corrections];
    }

    /**
     * HPP dikembalikan sebesar selisih yang tadinya dikurangkan, nilai stok sebaliknya; SRNB tidak berubah. Panggil
     * sesudah antrean stok disimpan.
     *
     * @param  list<array{sle: StockLedgerEntry, invoice: string, line: string, amount: float}>  $corrections
     */
    public function reverseIssued(array $corrections, string $documentId): void {
        foreach ($this->grouped($corrections) as $key => $group) {
            [$receiptId, $invoiceId] = explode('|', $key);
            $lines                   = [];
            foreach ($group as $correction) {
                $lines[$correction['line']] = ($lines[$correction['line']] ?? 0.0) - $correction['amount'];
                $this->revalueRow($correction, -$correction['amount']);
            }
            $this->post($receiptId, $lines, (float) $group->sum('amount'), "{$invoiceId}:{$documentId}");
        }
    }

    /**
     * Batal retur sesudah faktur batal: unitnya keluar lagi, jadi dikoreksi seperti barang keluar saat faktur dibatalkan.
     * ALUR-2: stok sebesar selisih, lawan HPP. ALUR-1: porsi itu pindah dari kartu stok belum dinilai ke kartu stok
     * bernilai harga faktur, stok didebit penuh, SRNB pada harga pesanan.
     *
     * @param  list<array{sle: StockLedgerEntry, invoice: string, line: string, amount: float, rate: float, quantity: float, pending: bool}>  $corrections
     */
    public function reissue(array $corrections, string $documentId): void {
        foreach ($this->grouped($corrections) as $key => $group) {
            [$receiptId, $invoiceId] = explode('|', $key);
            $lines                   = [];
            foreach ($group as $correction) {
                ['sle' => $sle, 'rate' => $rate, 'quantity' => $quantity, 'amount' => $amount] = $correction;
                $delta                                                                         = $correction['pending'] ? $rate * $quantity : $amount;
                $lines[$correction['line']]                                                    = ($lines[$correction['line']] ?? 0.0) + $delta;
                if (! $correction['pending']) {
                    $this->revalueRow($correction, $amount);

                    continue;
                }
                $pending                     = StockLedgerEntry::query()->whereKey($sle->id)->lockForUpdate()->firstOrFail();
                $gone                        = $pending->replicate();
                $gone->quantity_change       = $quantity;
                $gone->change_in_stock_value = $delta;
                $gone->valuation_rate        = $rate;
                $gone->is_valuated           = true;
                $gone->save();
                $pending->update(['quantity_change' => (float) $pending->quantity_change - $quantity]);
            }
            $this->post($receiptId, $lines, -(float) $group->sum('amount'), "{$invoiceId}:{$documentId}");
        }
    }

    /** @param  list<array<string, mixed>>  $corrections */
    private function grouped(array $corrections): Collection {
        return collect($corrections)->groupBy(fn (array $c): string => "{$c['sle']->referenceable_id}|{$c['invoice']}");
    }

    /** @param  array<string, mixed>  $correction  baris nilai ulang dicatat di gudang tempat unitnya keluar atau kembali */
    private function revalueRow(array $correction, float $amount): void {
        if (abs($amount) >= 0.000001) {
            $sle = $correction['sle'];
            $this->revaluation($sle, Stock::where('item_variant_id', $sle->item_id)->where('warehouse_id', $correction['warehouse'])->first(), $amount);
        }
    }
}
