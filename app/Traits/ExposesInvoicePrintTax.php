<?php

namespace App\Traits;

use App\Services\Finances\Tax\InvoicePrintTotals;

/**
 * Atribut tambahan untuk cetak invoice: `withholding_amount` (jumlah pajak potong) dan `printed_dpp_amount` (DPP baris
 * berfaktor selain 1/1, null bila tidak ada), serta `printed_subtotal_amount`,
 * `printed_discount_amount`, dan `printed_tax_amount` (jumlah `basic_amount`, `discount_amount`, dan `tax_amount` baris;
 * potongan sebelum pajak yang benar-benar dibukukan, supaya barisnya menjumlah ke Grand Total). Semuanya hanya terisi bila relasi `items` sudah dimuat.
 */
trait ExposesInvoicePrintTax {
    public function initializeExposesInvoicePrintTax(): void {
        foreach (['printed_subtotal_amount', 'printed_discount_amount', 'printed_tax_amount'] as $name) {
            $this->append($name);
            $this->configColumns[$name] = ['type' => 'currency', 'show' => false, 'dependsOn' => ['items']];
        }
    }

    public function getPrintedSubtotalAmountAttribute(): ?float {
        return $this->relationLoaded('items') ? round((float) $this->items->sum('basic_amount'), 6) : null;
    }

    public function getPrintedDiscountAmountAttribute(): ?float {
        return $this->relationLoaded('items') ? round((float) $this->items->sum('discount_amount'), 6) : null;
    }

    public function getPrintedTaxAmountAttribute(): ?float {
        return $this->relationLoaded('items') ? round((float) $this->items->sum('tax_amount'), 6) : null;
    }

    /** Nol dikembalikan sebagai null: nilai cetak sudah diformat ("Rp 0") sebelum `{{#if}}`, sehingga nol akan tetap tampil. */
    public function getWithholdingAmountAttribute(): ?float {
        if (! $this->relationLoaded('items')) {
            return null;
        }

        return app(InvoicePrintTotals::class)->withholding($this->items) ?: null;
    }

    public function getPrintedDppAmountAttribute(): ?float {
        if (! $this->relationLoaded('items')) {
            return null;
        }

        // Baris pajak item (pajak majemuk) dibaca dari pivot; dimuat sekali agar tidak N+1.
        $this->items->loadMissing('taxLines');

        return app(InvoicePrintTotals::class)->dpp($this->items);
    }
}
