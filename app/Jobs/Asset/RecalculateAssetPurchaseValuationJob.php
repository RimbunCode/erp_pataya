<?php

namespace App\Jobs\Asset;

use App\Services\Asset\AssetPurchaseValuation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Hitung ulang nilai aset sesudah faktur batal (`invoiceId`) atau revisi aset dibuat (`receiptItemId`). Berjalan sesudah
 * commit: transaksinya harus mulai dari kunci baris PO, bukan dari snapshot transaksi pemicunya.
 */
class RecalculateAssetPurchaseValuationJob implements ShouldQueue {
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30, 60];

    public function __construct(public ?string $invoiceId = null, public ?string $receiptItemId = null) {}

    public function handle(AssetPurchaseValuation $valuation): void {
        if ($this->invoiceId !== null) {
            $valuation->recalculateForInvoice($this->invoiceId);
        }
        if ($this->receiptItemId !== null) {
            $valuation->recalculateForReceiptItem($this->receiptItemId);
        }
    }
}
