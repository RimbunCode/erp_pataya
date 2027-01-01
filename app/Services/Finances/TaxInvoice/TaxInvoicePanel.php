<?php

namespace App\Services\Finances\TaxInvoice;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceTaxInvoice;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\TaxInvoiceSerialAllocator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Prop `taxInvoice` halaman detail Sales Invoice dan Purchase Invoice (spek finance-tax-invoice-issue, design "Props halaman
 * detail"): Faktur Pajak aktif, riwayat, petunjuk aksi mana yang tersedia, batas dan bawaan tanggal, perkiraan nilai, dan
 * peringatan SPT. Flag `can_*` hanya petunjuk tampilan; server memeriksa ulang saat aksi dijalankan.
 */
class TaxInvoicePanel {
    private const RELATIONS = ['recordedBy:id,name', 'statusChangedBy:id,name', 'replaces:id,serial_number', 'replacedBy:id,replaces_id,serial_number'];

    public function __construct(
        private readonly SalesInvoiceTaxInvoiceService $sales,
        private readonly PurchaseInvoiceTaxInvoiceService $purchase,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forSales(SalesInvoice $invoice): array {
        $permitted = $this->permitted(SalesInvoice::class, 'issue_tax_invoice', $invoice);
        $own       = $this->sales->activeEntryOf($invoice);
        $hasLegacy = ! empty($invoice->getRawOriginal('tax_invoice_serial_number')) && $own === null;
        $eligible  = $this->sales->isRecordable($invoice);
        $target    = $permitted && $eligible ? $this->sales->replacementTarget($invoice) : ['entry' => null, 'invoice' => null, 'ambiguous' => false];

        $canRecord = $permitted && $eligible && $own === null && ! $hasLegacy;
        $canCancel = $permitted && $own !== null;
        // Faktur sasaran pada rantai amend bisa berada di cabang yang tidak dapat dijangkau; service menolaknya, jadi menu tidak ditawarkan.
        // Izin "hanya milik sendiri" berlaku juga untuk faktur sasaran: menu tidak ditawarkan bila sasaran dibuat orang lain.
        $targetReachable = $target['invoice'] === null
            || ($target['invoice']->getKey() === $invoice->getKey())
            || ($this->reaches($target['invoice'])
                && FinancePermission::allows(SalesInvoice::class, 'issue_tax_invoice', $target['invoice']));
        $canReplace = $permitted && $eligible && $target['entry'] !== null && $targetReachable;

        $history = SalesInvoiceTaxInvoice::query()
            ->with(self::RELATIONS)
            ->where('sales_invoice_id', $invoice->getKey())
            ->orderBy('recorded_at')->orderBy('id')
            ->get();
        $rows = $history->map(fn (SalesInvoiceTaxInvoice $entry) => $this->entryRow($entry, null))->all();

        $replaceTarget = null;
        if ($canReplace) {
            $entry         = $target['entry'];
            $targetInvoice = $target['invoice'];
            $isOwn         = $targetInvoice->getKey() === $invoice->getKey();
            $replaceTarget = [
                'serial_number' => $entry->serial_number,
                'own'           => $isOwn,
                'invoice_id'    => $isOwn ? null : (string) $targetInvoice->getKey(),
                'invoice_code'  => $isOwn ? null : $targetInvoice->code,
            ];
            if (! $isOwn) {
                $rows[] = $this->entryRow($entry->loadMissing(self::RELATIONS), $targetInvoice->code);
            }
        }

        [$min, $max] = TaxInvoiceRules::dateBounds($invoice->date);

        return [
            'active'                   => $own === null ? null : $this->entryRow($own->loadMissing(self::RELATIONS), null),
            'history'                  => $rows,
            'legacy_serial'            => $hasLegacy ? $invoice->getRawOriginal('tax_invoice_serial_number') : null,
            'can_record'               => $canRecord,
            'can_cancel'               => $canCancel,
            'can_replace'              => $canReplace,
            'replace_target'           => $replaceTarget,
            'default_date'             => min($min, $max),
            'min_date'                 => $min,
            'max_date'                 => $max,
            'replace_min_date'         => $canReplace ? $target['entry']->tax_invoice_date?->toDateString() : null,
            'replace_default_date'     => $max,
            'transaction_codes'        => TaxInvoiceSerialAllocator::TRANSACTION_CODES,
            'default_transaction_code' => '01',
            'estimate'                 => $canRecord || $canReplace ? $this->estimate($invoice) : null,
            'period_warning'           => substr($min, 0, 7) < substr($max, 0, 7),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forPurchase(PurchaseInvoice $invoice): array {
        $permitted = $this->permitted(PurchaseInvoice::class, 'record_tax_invoice', $invoice);
        $eligible  = $this->purchase->isRecordable($invoice);
        $recorded  = ! empty($invoice->getRawOriginal('tax_invoice_serial_number'));
        $max       = TaxInvoiceRules::dateBounds($invoice->date)[1];

        return [
            'active' => $recorded ? [
                'serial_number'    => $invoice->tax_invoice_serial_number,
                'transaction_code' => $invoice->tax_invoice_transaction_code,
                // Kolom disimpan sebagai awal hari zona perusahaan dalam zona simpan: kembalikan ke hari bisnisnya.
                'tax_invoice_date' => $invoice->tax_invoice_date === null ? null : app(FiscalPeriodService::class)->businessDay($invoice->tax_invoice_date),
                'dpp_amount'       => $invoice->tax_invoice_dpp_amount,
                'ppn_amount'       => $invoice->tax_invoice_ppn_amount,
            ] : null,
            'can_record'               => $permitted && $eligible,
            'default_date'             => $max,
            'max_date'                 => $max,
            'transaction_codes'        => TaxInvoiceSerialAllocator::TRANSACTION_CODES,
            'default_transaction_code' => '01',
            'estimate'                 => $permitted && $eligible ? $this->estimate($invoice) : null,
        ];
    }

    /**
     * Perkiraan DPP dan PPN (mata uang faktur) dan perkiraan rupiah dengan kurs faktur bila valas (U-FP-10).
     *
     * @return array<string, mixed>
     */
    private function estimate(SalesInvoice|PurchaseInvoice $invoice): array {
        $amounts  = TaxInvoiceRules::amounts($invoice);
        $currency = $invoice->currency_code;
        $base     = $invoice->base_currency_code;
        $rate     = $invoice->exchange_rate;
        $foreign  = $currency !== null && $base !== null && $currency !== $base && $rate !== null;

        return [
            'dpp'                => $amounts['dpp'],
            'ppn'                => $amounts['ppn'],
            'currency_code'      => $currency,
            'base_currency_code' => $base,
            'exchange_rate'      => $foreign ? (float) $rate : null,
            'dpp_base'           => $foreign ? round($amounts['dpp'] * (float) $rate, 2) : null,
            'ppn_base'           => $foreign ? round($amounts['ppn'] * (float) $rate, 2) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function entryRow(SalesInvoiceTaxInvoice $entry, ?string $otherInvoiceCode): array {
        return [
            'id'                 => (string) $entry->getKey(),
            'serial_number'      => $entry->serial_number,
            'transaction_code'   => $entry->transaction_code,
            'kind'               => $entry->kind,
            'status'             => $entry->status,
            'tax_invoice_date'   => $entry->tax_invoice_date?->toDateString(),
            'dpp_amount'         => $entry->dpp_amount,
            'ppn_amount'         => $entry->ppn_amount,
            'reason'             => $entry->reason,
            'recorded_at'        => $entry->recorded_at?->toIso8601String(),
            'recorded_by'        => $entry->recordedBy?->name,
            'status_changed_at'  => $entry->status_changed_at?->toIso8601String(),
            'status_changed_by'  => $entry->statusChangedBy?->name,
            'replaces_serial'    => $entry->replaces?->serial_number,
            'replaced_by_serial' => $entry->replacedBy?->serial_number,
            'invoice_code'       => $otherInvoiceCode,
        ];
    }

    /**
     * Izin aksi pada model (dengan "hanya milik sendiri") dan cabang aktif. Tanpa izin atau di luar cabang: false.
     */
    private function permitted(string $modelClass, string $action, Model $invoice): bool {
        try {
            $onlyCreator = $modelClass::_checkPermission($action);
        } catch (HttpException) {
            return false;
        }

        if ($onlyCreator && (string) $invoice->getAttribute('created_by_id') !== (string) Auth::id()) {
            return false;
        }

        return $this->reaches($invoice);
    }

    /** Pengguna cabang utama tidak dibatasi cabang aktifnya (Aturan Cabang butir 2 dan 3). */
    private function reaches(Model $invoice): bool {
        $branches = app(FinanceBranchAccess::class);

        return $branches->isUnrestricted() || $branches->canAccess($invoice->getAttribute('branch_id'));
    }
}
