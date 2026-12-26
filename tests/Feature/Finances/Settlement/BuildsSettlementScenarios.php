<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Enums\PostingDocumentType;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Accounting\DocumentFxScaler;
use App\Services\Finances\Accounting\PaymentEntryLedgerPoster;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Posting\Contexts\LineAttributes;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\Contexts\TaxComponentLine;
use App\Services\Finances\Posting\PostingService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PaymentAllocationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Fixture bersama test jurnal pelunasan (Finance Fase 4, Task 7): mata uang dasar IDR, profil posting lengkap, invoice
 * yang diposting sungguhan (dasar kurs invoice ada di buku besar), dan pembayarannya.
 *
 * Dipakai bersama `BuildsFinanceFixtures`, `CreatesExchangeRates`, dan `EnablesEnginePosting`.
 */
trait BuildsSettlementScenarios {
    use EnablesPaymentSettlement;

    protected Account $cash;
    protected Account $receivable;
    protected Account $payable;
    protected Account $sales;
    protected Account $expenseHead;
    protected Account $fxGain;
    protected Account $fxLoss;
    protected Account $customerAdvance;
    protected Account $supplierAdvance;
    protected Account $difference;
    protected Account $withholding;
    protected string $customerId;
    protected string $supplierId;
    protected PurchaseOrder $purchaseOrder;

    protected function setUpSettlement(): void {
        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PurchaseOrder::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, PaymentAllocation::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'UTC']);

        $this->cash            = $this->makeAccount('1100', 'Bank', 'asset', 'debit', 'cash');
        $this->receivable      = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'receivable');
        $this->supplierAdvance = $this->makeAccount('1400', 'Uang Muka Pemasok', 'asset', 'debit');
        $this->withholding     = $this->makeAccount('1500', 'PPh Dibayar Dimuka', 'asset', 'debit');
        $this->payable         = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'payable');
        $stock                 = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $received              = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');
        $this->customerAdvance = $this->makeAccount('2300', 'Uang Muka Pelanggan', 'liability', 'credit');
        $this->sales           = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->fxGain          = $this->makeAccount('4800', 'Untung Kurs', 'income', 'credit');
        $this->expenseHead     = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->fxLoss          = $this->makeAccount('5800', 'Rugi Kurs', 'expense', 'debit');
        $this->difference      = $this->makeAccount('5900', 'Selisih Pembayaran', 'expense', 'debit');

        $this->enableEnginePosting([
            'receivable'                    => $this->receivable,
            'payable'                       => $this->payable,
            'revenue'                       => $this->sales,
            'expense'                       => $this->expenseHead,
            'stock'                         => $stock,
            'stock_received_but_not_billed' => $received,
            'withholding_receivable'        => $this->withholding,
            'fx_gain'                       => $this->fxGain,
            'fx_loss'                       => $this->fxLoss,
            'customer_advance'              => $this->customerAdvance,
            'supplier_advance'              => $this->supplierAdvance,
            'payment_difference'            => $this->difference,
        ]);

        $this->customerId    = $this->makeCustomerId();
        $this->supplierId    = $this->makeSupplierId();
        $this->purchaseOrder = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-SETTLE-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));
    }

    /** Sales Invoice satu baris tanpa pajak yang disetujui dan diposting sungguhan pada kurs `$rate`. */
    protected function bookedSalesInvoice(float $amount, ?string $rate = '15500', ?string $currency = 'USD'): SalesInvoice {
        $invoice = $this->makeSalesInvoice($this->receivable, $this->sales, [
            'customer_id' => $this->customerId,
            'amount'      => $amount,
            ...$this->currencyAttributes($currency, $rate),
        ], ['quantity' => 1, 'price' => $amount, 'tax_rate' => 0]);

        app(SalesInvoiceService::class)->onApproved($invoice);

        return $this->asUnpaid($invoice, $amount);
    }

    protected function bookedPurchaseInvoice(float $amount, ?string $rate = '15500', ?string $currency = 'USD'): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => now()->subDays(3),
            'amount'                  => $amount,
            'expanse_head_account_id' => $this->expenseHead->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->purchaseOrder->id,
            'branch_id'               => $this->branch->id,
            'supplier_id'             => $this->supplierId,
            'status'                  => [FormStatus::SUBMITTED],
            ...$this->currencyAttributes($currency, $rate),
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $invoice->id,
            'item_id'             => ItemVariant::factory()->create()->id,
            'quantity'            => 1,
            'rate'                => $amount,
            'tax_rate'            => 0,
        ]);

        app(PurchaseInvoiceService::class)->onApproved($invoice->fresh());

        return $this->asUnpaid($invoice, $amount);
    }

    /**
     * Retur penjualan atas `$original` sebesar `$amount`, disetujui dan diposting sungguhan. Kurs default sama dengan
     * invoice asal. Satu jadwal pembayaran dibuat seperti yang dilakukan `submit`.
     */
    protected function bookedSalesReturn(SalesInvoice $original, float $amount, ?string $rate = null): SalesInvoice {
        $return = $this->draftSalesReturn($original, $amount, $rate);

        app(SalesInvoiceService::class)->onApproved($return);

        return $return->fresh();
    }

    /** Retur penjualan siap disetujui (status submitted). */
    protected function draftSalesReturn(SalesInvoice $original, float $amount, ?string $rate = null): SalesInvoice {
        $originalItem = $original->items()->firstOrFail();
        $return       = $this->makeSalesInvoice($this->receivable, $this->sales, [
            'customer_id'       => $original->customer_id,
            'amount'            => $amount,
            'return_against_id' => $original->id,
            ...$this->currencyAttributes($original->currency_code, $rate ?? $original->exchange_rate),
        ], [
            'quantity'               => $amount / (float) $originalItem->price,
            'price'                  => $originalItem->price,
            'tax_rate'               => 0,
            'return_against_item_id' => $originalItem->id,
        ]);
        $this->makeSchedule($return, $amount);

        return $return->fresh();
    }

    /** Retur pembelian atas `$original` sebesar `$amount`, disetujui dan diposting sungguhan. */
    protected function bookedPurchaseReturn(PurchaseInvoice $original, float $amount, ?string $rate = null): PurchaseInvoice {
        $return = $this->draftPurchaseReturn($original, $amount, $rate);

        app(PurchaseInvoiceService::class)->onApproved($return->fresh());

        return $return->fresh();
    }

    /** Retur pembelian siap disetujui (status submitted). */
    protected function draftPurchaseReturn(PurchaseInvoice $original, float $amount, ?string $rate = null): PurchaseInvoice {
        $originalItem = $original->items()->firstOrFail();
        $return       = PurchaseInvoice::create([
            'date'                    => now()->subDays(2),
            'amount'                  => $amount,
            'expanse_head_account_id' => $this->expenseHead->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->purchaseOrder->id,
            'branch_id'               => $this->branch->id,
            'supplier_id'             => $original->supplier_id,
            'return_against_id'       => $original->id,
            'status'                  => [FormStatus::SUBMITTED],
            ...$this->currencyAttributes($original->currency_code, $rate ?? $original->exchange_rate),
        ]);
        PurchaseInvoiceItem::create([
            'purchase_invoice_id'    => $return->id,
            'item_id'                => $originalItem->item_id,
            'quantity'               => $amount / (float) $originalItem->rate,
            'rate'                   => $originalItem->rate,
            'tax_rate'               => 0,
            'return_against_item_id' => $originalItem->id,
        ]);
        $this->makeSchedule($return, $amount);

        return $return->fresh();
    }

    protected function makeSchedule(SalesInvoice|PurchaseInvoice $invoice, float $amount, int $dueInDays = 30, ?float $portion = null): PaymentSchedule {
        return PaymentSchedule::create([
            'payment_scheduleable_type' => $invoice::class,
            'payment_scheduleable_id'   => $invoice->id,
            'invoice_portion'           => $portion ?? 100,
            'payment_amount'            => $amount,
            'paid_amount'               => 0,
            'for_internal'              => false,
            'due_date'                  => now()->addDays($dueInDays),
        ]);
    }

    /**
     * Sales Invoice valas dengan pajak potong, diposting lewat `PostingService` seperti konteks pabriknya: nilai dasar
     * piutang = total dikonversi dikurangi potongan dikonversi, sehingga dapat berbeda dari `jumlah x kurs`.
     */
    protected function bookedWithholdingInvoice(string $total, string $withheld, string $rate): SalesInvoice {
        $amount  = round((float) $total - (float) $withheld, 4);
        $invoice = $this->makeUnpaidSalesInvoice($amount);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['customer_id' => $this->customerId, 'currency_code' => 'USD', 'exchange_rate' => $rate]);

        $fx          = DocumentFxScaler::fromDocument((new SalesInvoice)->forceFill(['currency_code' => 'USD', 'exchange_rate' => $rate]));
        $totals      = $fx->totals((float) $total, (float) $withheld);
        $withholding = new TaxComponentLine(null, 'withholding_receivable', (float) $withheld, true, true, ['L1' => (float) $withheld], null, true);
        $line        = new LineAttributes(['amount' => (float) $total, 'gross_amount' => (float) $total, 'discount_amount' => 0], lineId: 'L1');
        $converted   = $fx->components([$withholding]);

        app(PostingService::class)->post(new PostingContext(
            documentType: PostingDocumentType::SalesInvoice,
            sourceType: $invoice->getMorphClass(),
            sourceId: (string) $invoice->id,
            transactionDate: CarbonImmutable::now()->subDays(2),
            branchId: null,
            amounts: ['total' => $totals['base'], 'withholding' => round($converted[0]->amount, 6)],
            flags: ['is_return' => false],
            lines: $fx->lines([$line], $totals['delta']),
            party: ['type' => Customer::class, 'id' => $this->customerId],
            taxComponents: $converted,
            controlForeign: $totals['control'],
        ), checkCanceled: false);

        return $invoice->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function currencyAttributes(?string $currency, ?string $rate): array {
        return $currency === null ? [] : ['currency_code' => $currency, 'base_currency_code' => CoreSetting::current()->default_currency_id, 'exchange_rate' => $rate];
    }

    /**
     * @template T of SalesInvoice|PurchaseInvoice
     *
     * @param  T  $invoice
     * @return T
     */
    private function asUnpaid(SalesInvoice|PurchaseInvoice $invoice, float $amount): SalesInvoice|PurchaseInvoice {
        DB::table($invoice->getTable())->where('id', $invoice->id)->update(['status' => json_encode([FormStatus::UNPAID->value]), 'amount' => $amount, 'paid_amount' => 0]);

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function receipt(SalesInvoice $invoice, float $amount, ?string $rate = null, array $extra = []): PaymentEntry {
        return $this->makePaymentEntry($invoice, $amount, $this->receivable, $this->cash, [
            'partyable_id' => $this->customerId,
            ...($rate === null ? [] : ['currency_code' => 'USD', 'exchange_rate' => $rate]),
            ...$extra,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function disbursement(PurchaseInvoice $invoice, float $amount, ?string $rate = null, array $extra = []): PaymentEntry {
        return $this->makePaymentEntry($invoice, $amount, $this->cash, $this->payable, [
            'partyable_id' => $this->supplierId,
            ...($rate === null ? [] : ['currency_code' => 'USD', 'exchange_rate' => $rate]),
            ...$extra,
        ]);
    }

    /**
     * Penerimaan tanpa `paymentable`: pemakai `allocate()`.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function unlinkedReceipt(float $amount, ?string $rate = null, array $extra = []): PaymentEntry {
        $template = $this->makeUnpaidSalesInvoice(1);

        return $this->receipt($template, $amount, $rate, ['paymentable_type' => null, 'paymentable_id' => null, ...$extra])->fresh();
    }

    protected function approve(PaymentEntry $payment): PaymentEntry {
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        return $payment->fresh();
    }

    /**
     * Pembayaran valas yang disetujui selagi sakelar mati, seperti data sebelum keputusan 26 Desember 2026 (no. 1) yang kini
     * menolaknya. Datanya masih ada, jadi jurnal, daftar riwayat campuran, dan pembatalannya tetap diuji.
     */
    protected function approveLegacy(PaymentEntry $payment): PaymentEntry {
        $service = new class extends PaymentEntryService
        {
            protected function assertCurrencyCanBePosted(PaymentEntry $paymentEntry): void {}
        };
        $service->onApproved($payment->fresh());

        return $payment->fresh();
    }

    /**
     * Persetujuan dengan alokasi eksplisit, seperti yang kelak dilakukan form alokasi (Task 10).
     *
     * @param  list<array{0: SalesInvoice|PurchaseInvoice, 1: string, 2?: string|null}>  $allocations  dokumen, jumlah, jumlah pembayaran
     */
    protected function approveWithAllocations(PaymentEntry $payment, array $allocations): PaymentEntry {
        $inputs = array_map(fn (array $row): AllocationInput => new AllocationInput($row[0]::class, (string) $row[0]->id, $row[1], $row[2] ?? null), $allocations);

        app(PaymentAllocationService::class)->allocate($payment, $inputs, function (PaymentEntry $locked, bool $settlement): void {
            $locked->update(['status' => [FormStatus::PAID]]);
            app(PaymentEntryLedgerPoster::class)->post($locked, $settlement);
        });

        return $payment->fresh();
    }

    protected function journalOf(PaymentEntry $payment, string $purpose = 'settlement'): Journal {
        return Journal::query()->withoutGlobalScopes()->where('posting_key', PaymentEntry::class . ":{$payment->id}:{$purpose}")->firstOrFail();
    }

    /**
     * Baris jurnal sebagai `[nomor akun, debit, kredit, jumlah asing]`, terurut.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    protected function linesOf(Journal $journal): array {
        $rows = DB::table('general_ledgers as gl')
            ->join('accounts as a', 'a.id', '=', 'gl.account_id')
            ->where('gl.journal_id', $journal->getKey())
            ->whereNull('gl.deleted_at')
            ->get(['a.account_number', 'gl.debit', 'gl.credit', 'gl.foreign_debit', 'gl.foreign_credit']);

        return $this->sortedLines($rows->map(fn (object $row): array => [
            (string) $row->account_number,
            number_format((float) $row->debit, 2, '.', ''),
            number_format((float) $row->credit, 2, '.', ''),
            $row->foreign_debit === null && $row->foreign_credit === null ? '' : number_format((float) $row->foreign_debit + (float) $row->foreign_credit, 4, '.', ''),
        ])->all());
    }

    /**
     * @param  list<array{0: Account, 1: float|int, 2: float|int, 3?: float|int|null}>  $expected  akun, debit, kredit, jumlah asing
     */
    protected function assertJournalLines(array $expected, Journal $journal): void {
        $this->assertSame($this->sortedLines(array_map(fn (array $line): array => [
            (string) $line[0]->account_number,
            number_format($line[1], 2, '.', ''),
            number_format($line[2], 2, '.', ''),
            isset($line[3]) ? number_format($line[3], 4, '.', '') : '',
        ], $expected)), $this->linesOf($journal));
    }

    /**
     * @param  array<int, array{0: string, 1: string, 2: string, 3: string}>  $lines
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private function sortedLines(array $lines): array {
        usort($lines, fn (array $a, array $b): int => $a <=> $b);

        return $lines;
    }

    protected function customerBalance(): string {
        return app(PartyLedgerService::class)->balance(['type' => Customer::class, 'id' => $this->customerId], now()->addDay()->format('Y-m-d'));
    }

    protected function supplierBalance(): string {
        return app(PartyLedgerService::class)->balance(['type' => Supplier::class, 'id' => $this->supplierId], now()->addDay()->format('Y-m-d'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function customerOpenItems(): array {
        return app(PartyLedgerService::class)->openItems(['type' => Customer::class, 'id' => $this->customerId], now()->addDay()->format('Y-m-d'));
    }
}
