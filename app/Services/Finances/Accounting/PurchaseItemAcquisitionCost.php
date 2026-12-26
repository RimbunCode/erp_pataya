<?php

namespace App\Services\Finances\Accounting;

use App\Enums\PostingDocumentType;
use App\Models\Finances\PurchaseInvoiceItem;

/**
 * Nilai perolehan satu baris Purchase Invoice dalam mata uang dasar: sama dengan yang didebit jurnal faktur ke akun
 * barangnya (keputusan pemilik produk 26 Desember 2026, no. 2). Pajak yang dipisah ke PPN Masukan tidak ikut; pajak yang
 * tertanam di jurnal (tidak dapat dikreditkan, atau faktur sebelum pemisahan pajak) tetap ikut.
 */
final class PurchaseItemAcquisitionCost {
    public function __construct(
        private readonly InvoiceTaxComponentsBuilder $taxComponents,
        private readonly TaxSplitResolver $taxSplit,
    ) {}

    public function of(PurchaseInvoiceItem $item): float {
        $invoice = $item->purchaseInvoice;
        $amount  = (float) $item->amount;

        // Bentuk jurnal faktur itu sendiri yang menentukan bila sudah terbit; bila belum, tanggal cutover hari ini.
        if ($invoice !== null && $this->taxSplit->isActiveForDocument(PostingDocumentType::PurchaseInvoice, now(), $invoice->getMorphClass(), (string) $invoice->getKey())) {
            foreach ($this->taxComponents->build([$item], true, $this->taxSplit->companyIsPkp()) as $component) {
                $amount -= $component->isSplittable(true) ? $component->amount : 0.0;
            }
        }

        return $item->toBaseAmount(round($amount, 6), $invoice);
    }
}
