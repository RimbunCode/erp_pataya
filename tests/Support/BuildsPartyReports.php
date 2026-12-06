<?php

namespace Tests\Support;

use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\PaymentEntryService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sub-ledger pihak untuk test umur piutang/utang dan buku besar pihak (Finance Fase 5, Task 7). Dipakai bersama
 * `BuildsFinanceFixtures`, `BuildsLedgerReports`, `CreatesExchangeRates`, dan `EnablesEnginePosting`. Hari uji
 * 1 Desember 2026, zona perusahaan UTC. Jurnal invoice dibuat lewat `JournalService` TANPA cabang pada barisnya,
 * seperti jurnal otomatis (G1); cabang dokumen diisi pada dokumennya.
 */
trait BuildsPartyReports {
    protected Account $cash;
    protected Account $receivable;
    protected Account $payable;
    protected Account $sales;
    protected string $customerId;
    protected string $supplierId;

    protected function setUpPartyReports(): void {
        $this->setUpReportContext([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'UTC']);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'));

        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'receivable');
        $this->payable    = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'payable');
        $this->sales      = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->enableEnginePosting(['receivable' => $this->receivable, 'payable' => $this->payable, 'revenue' => $this->sales]);

        $this->customerId = $this->namedCustomer('Andalas');
        $this->supplierId = $this->namedSupplier('Bahari');
    }

    protected function namedCustomer(string $name): string {
        $id = $this->makeCustomerId();
        DB::table('customers')->where('id', $id)->update(['name' => $name]);

        return $id;
    }

    protected function namedSupplier(string $name): string {
        $id = $this->makeSupplierId();
        DB::table('suppliers')->where('id', $id)->update(['name' => $name]);

        return $id;
    }

    /**
     * Sales Invoice terbit pada `$date` dan jurnalnya.
     *
     * @param  list<array{0: string, 1: float}>|null  $terms  [jatuh tempo, jumlah]; null = tanpa termin
     * @param  array<string, mixed>  $extra  kolom dokumen
     */
    protected function invoice(float $amount, string $date, ?array $terms = null, array $extra = [], ?string $customerId = null, ?SalesInvoice $returnAgainst = null, ?float $baseAmount = null): SalesInvoice {
        $invoice = $this->makeUnpaidSalesInvoice($amount);
        DB::table('sales_invoices')->where('id', $invoice->id)->update([
            'customer_id' => $customerId ?? $this->customerId, 'date' => "{$date} 08:00:00", 'return_against_id' => $returnAgainst?->id, ...$extra,
        ]);
        $this->terms($invoice, $terms);
        $base = $baseAmount ?? $amount;
        $this->book($invoice, $this->receivable, $returnAgainst === null ? $base : -$base, [Customer::class, $customerId ?? $this->customerId], $date);

        return $invoice->fresh();
    }

    /**
     * @param  list<array{0: string, 1: float}>|null  $terms
     * @param  array<string, mixed>  $extra
     */
    protected function bill(float $amount, string $date, ?array $terms = null, array $extra = []): PurchaseInvoice {
        $invoice = $this->makeUnpaidPurchaseInvoice($amount);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['supplier_id' => $this->supplierId, 'date' => "{$date} 08:00:00", ...$extra]);
        $this->terms($invoice, $terms);
        $this->book($invoice, $this->payable, -$amount, [Supplier::class, $this->supplierId], $date);

        return $invoice->fresh();
    }

    /**
     * @param  list<array{0: string, 1: float}>|null  $terms
     */
    protected function terms(Model $invoice, ?array $terms): void {
        DB::table('payment_schedules')->where('payment_scheduleable_id', $invoice->getKey())->delete();
        foreach ($terms ?? [] as [$due, $amount]) {
            DB::table('payment_schedules')->insert([
                'id'                        => (string) Str::ulid(),
                'payment_scheduleable_type' => $invoice::class,
                'payment_scheduleable_id'   => $invoice->getKey(),
                'invoice_portion'           => 0,
                'payment_amount'            => $amount,
                'paid_amount'               => 0,
                'due_date'                  => \strlen($due) === 10 ? "{$due} 00:00:00" : $due,
                'for_internal'              => false,
                'created_at'                => now(),
                'updated_at'                => now(),
            ]);
        }
    }

    /**
     * Jurnal dua baris: akun kontrol (debit bila `$amount` positif) lawan penjualan.
     *
     * @param  array{0: class-string, 1: string}|null  $party
     */
    protected function book(?Model $source, Account $control, float $amount, ?array $party, string $date, ?string $branchId = null, ?string $description = null): void {
        $line = fn (Account $account, float $signed, ?array $owner) => new JournalLineDraft(
            $account->id,
            debit: $signed > 0 ? $signed : 0,
            credit: $signed < 0 ? -$signed : 0,
            partyType: $owner[0] ?? null,
            partyId: $owner[1] ?? null,
        );

        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse("{$date} 08:00:00", 'UTC'),
            [$line($control, $amount, $party), $line($this->sales, -$amount, null)],
            source: $source,
            branchId: $branchId,
            description: $description,
        ));
    }

    /** Penerimaan atas Sales Invoice lewat persetujuan sungguhan. */
    protected function receive(SalesInvoice $invoice, float $amount, string $date, ?string $branchId = null): PaymentEntry {
        $payment = $this->makePaymentEntry($invoice, $amount, $this->receivable, $this->cash, [
            'partyable_id' => $invoice->customer_id, 'date' => CarbonImmutable::parse("{$date} 08:00:00", 'UTC'),
            'branch_id'    => $branchId ?? $this->branch->id,
        ]);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        return $payment->fresh();
    }

    /**
     * Uang muka: Payment Entry tanpa dokumen beserta jurnalnya.
     */
    protected function advance(float $amount, string $date, ?string $branchId = null): PaymentEntry {
        $template = $this->makeUnpaidSalesInvoice(1);
        $payment  = $this->makePaymentEntry($template, $amount, $this->receivable, $this->cash, [
            'partyable_id'     => $this->customerId,
            'paymentable_type' => null,
            'paymentable_id'   => null,
            'date'             => CarbonImmutable::parse("{$date} 08:00:00", 'UTC'),
            'branch_id'        => $branchId ?? $this->branch->id,
        ]);
        $this->book($payment, $this->receivable, -$amount, [Customer::class, $this->customerId], $date);

        return $payment->fresh();
    }
}
