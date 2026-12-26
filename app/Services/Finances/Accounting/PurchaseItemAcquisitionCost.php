<?php

namespace App\Services\Finances\Accounting;

use App\Enums\PostingDocumentType;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Services\Finances\Ledger\FiscalPeriodService;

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
        return $this->ofMany([$item])[(string) $item->getKey()];
    }

    /**
     * Data per faktur (bentuk jurnal, kurs, status PKP) dibaca sekali per panggilan, tidak disimpan antar-panggilan:
     * status posting dapat berubah dalam satu request.
     *
     * @param  iterable<int, PurchaseInvoiceItem>  $items
     * @return array<string, float> id baris => nilai perolehan
     */
    public function ofMany(iterable $items): array {
        $items    = collect($items);
        $invoices = [];
        $scalers  = [];
        foreach ($items as $item) {
            $key = (string) $item->purchase_invoice_id;
            if (isset($invoices[$key])) {
                continue;
            }
            $invoice = $item->purchaseInvoice;
            // Bentuk jurnal faktur itu sendiri yang menentukan bila sudah terbit; bila belum, tanggal pembukuan jurnalnya.
            $split = $invoice !== null && $this->taxSplit->isActiveForDocument(
                PostingDocumentType::PurchaseInvoice,
                app(FiscalPeriodService::class)->bookingDate($invoice->date ?? now()),
                $invoice->getMorphClass(),
                (string) $invoice->getKey(),
            );
            $fx = null;
            if ($invoice !== null) {
                $rateKey = "{$invoice->currency_code}|{$invoice->exchange_rate}";
                $fx      = \array_key_exists($rateKey, $scalers) ? $scalers[$rateKey] : ($scalers[$rateKey] = DocumentFxScaler::fromDocument($invoice));
            }
            $invoices[$key] = [$split, $fx];
        }

        // Komponen pajak seluruh baris dibangun sekali; bagian tiap baris dibaca dari `lineShares`.
        $splitItems = $items->filter(fn (PurchaseInvoiceItem $item) => $invoices[(string) $item->purchase_invoice_id][0]);
        $deductions = [];
        if ($splitItems->isNotEmpty()) {
            foreach ($this->taxComponents->build($splitItems, true, $this->taxSplit->companyIsPkp()) as $component) {
                if ($component->isSplittable(true)) {
                    foreach ($component->lineShares as $id => $share) {
                        $deductions[$id] = ($deductions[$id] ?? 0.0) + $share;
                    }
                }
            }
        }

        $costs = [];
        foreach ($items as $item) {
            $id         = (string) $item->getKey();
            $fx         = $invoices[(string) $item->purchase_invoice_id][1];
            $amount     = round((float) $item->amount - ($deductions[$id] ?? 0.0), 6);
            $costs[$id] = $fx === null ? $amount : $fx->base($amount);
        }

        return $costs;
    }
}
