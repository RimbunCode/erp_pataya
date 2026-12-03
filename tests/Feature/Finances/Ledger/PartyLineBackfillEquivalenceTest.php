<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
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
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\ControlAccountSet;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PartyLineBackfillService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 5.4 (keputusan pemilik produk 2 Desember 2026, K3, K8, K9): tes lintas Task 5.1 dan 5.3.
 *
 * K3 mensyaratkan hasil posting baru SAMA dengan hasil backfill berbasis akun. Tes ini memposting dokumen lewat Posting
 * Engine (pihak terisi oleh Task 5.1), mengosongkan kolom pihak semua baris GL seolah data lama, menjalankan backfill, dan
 * membandingkan pihak tiap baris dengan keadaan semula. Juga melengkapi cakupan backfill untuk Payment Entry `pay` dan
 * kolom akun/pihak Payment Entry yang kosong.
 */
class PartyLineBackfillEquivalenceTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private Account $receivable;
    private Account $payable;
    private Account $sales;
    private Account $expenseHead;
    private Account $cash;
    private PurchaseOrder $purchaseOrder;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PurchaseOrder::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();

        $this->receivable  = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->payable     = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->sales       = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->expenseHead = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->cash        = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $stock             = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $srnb              = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');

        $this->enableEnginePosting([
            'receivable'                    => $this->receivable,
            'revenue'                       => $this->sales,
            'expense'                       => $this->expenseHead,
            'payable'                       => $this->payable,
            'stock'                         => $stock,
            'stock_received_but_not_billed' => $srnb,
        ]);

        $this->purchaseOrder = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-EQ-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $itemAttributes
     */
    private function approveSales(array $attributes = [], array $itemAttributes = []): SalesInvoice {
        $invoice = $this->makeSalesInvoice($this->receivable, $this->sales, $attributes, $itemAttributes);
        app(SalesInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $itemAttributes
     */
    private function approvePurchase(array $attributes = [], array $itemAttributes = []): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => now()->subDays(3),
            'expanse_head_account_id' => $this->expenseHead->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->purchaseOrder->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::SUBMITTED],
            ...$attributes,
        ]);

        PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $invoice->id,
            'item_id'             => ItemVariant::factory()->create()->id,
            'quantity'            => 2,
            'rate'                => 1000,
            'tax_rate'            => 10,
            ...$itemAttributes,
        ]);

        app(PurchaseInvoiceService::class)->onApproved($invoice->fresh());

        return $invoice->fresh();
    }

    /**
     * @return array<string, array{type: string|null, id: string|null}>
     */
    private function partyColumns(): array {
        return DB::table('general_ledgers')->orderBy('id')->get(['id', 'partyable_type', 'partyable_id'])
            ->mapWithKeys(fn (object $row) => [$row->id => ['type' => $row->partyable_type, 'id' => $row->partyable_id]])
            ->all();
    }

    public function test_backfill_reproduces_the_party_columns_of_new_postings_for_every_document_kind(): void {
        $customerId = $this->makeCustomerId();
        $supplierId = $this->makeSupplierId();
        $method     = $this->makeCashPaymentMethod($this->cash);

        $sales = $this->approveSales(['customer_id' => $customerId]);
        $this->approveSales(
            ['customer_id' => $customerId, 'return_against_id' => $sales->id],
            ['quantity' => 1, 'return_against_item_id' => $sales->items()->first()->id],
        );
        $purchase = $this->approvePurchase(['supplier_id' => $supplierId]);
        $this->approvePurchase(
            ['supplier_id' => $supplierId, 'return_against_id' => $purchase->id],
            ['quantity' => 1, 'return_against_item_id' => $purchase->items()->first()->id],
        );
        $this->approvePurchase(['supplier_id' => $supplierId, 'currency_code' => 'USD', 'base_currency_code' => 'IDR', 'exchange_rate' => 15000]);

        $receive = $this->makePaymentEntry($this->makeUnpaidSalesInvoice(1_000_000), 400_000, $this->receivable, $this->cash, ['payment_method_id' => $method->id, 'partyable_id' => $customerId]);
        app(PaymentEntryService::class)->onApproved($receive->fresh());
        $pay = $this->makePaymentEntry($this->makeUnpaidPurchaseInvoice(1_000_000), 250_000, $this->cash, $this->payable, ['payment_method_id' => $method->id, 'partyable_id' => $supplierId]);
        app(PaymentEntryService::class)->onApproved($pay->fresh());

        // Dibalik: jurnal pembalik menyalin pihak, dan backfill harus memberi hasil yang sama untuk barisnya.
        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $sales->id)->firstOrFail());

        // Dokumen tanpa pelanggan: tidak berpihak sebelum maupun sesudah backfill.
        $withoutParty = $this->approveSales();

        $expected             = $this->partyColumns();
        $withParty            = collect($expected)->filter(fn (array $columns) => $columns['type'] !== null);
        $controlRowsWithParty = GeneralLedger::query()->whereIn('account_id', [$this->receivable->id, $this->payable->id])->whereNotNull('partyable_type')->count();
        $this->assertSame($controlRowsWithParty, $withParty->count(), 'Pihak hanya pada baris akun kontrol.');
        // Satu baris kontrol berpihak per dokumen: SI, retur SI, pembalik SI, PI, retur PI, PI valas, PE receive, PE pay.
        $this->assertSame(8, $withParty->count());
        $this->assertGreaterThan(0, $this->ledgerOf($withoutParty)->count());

        // Seolah data lama: kolom pihak semua baris dikosongkan.
        DB::table('general_ledgers')->update(['partyable_type' => null, 'partyable_id' => null]);

        $report = app(PartyLineBackfillService::class)->run();

        $this->assertSame($withParty->count(), $report['filled']);
        $this->assertSame($expected, $this->partyColumns(), 'Pihak hasil backfill harus sama dengan hasil posting baru (K3).');
        // Satu-satunya baris kontrol tanpa pihak: piutang SI tanpa pelanggan.
        $this->assertSame(1, $report['unattributed_total']);
        $this->assertSame(1, $report['unattributed']['party_missing']);
    }

    /**
     * Jurnal dua baris tanpa pihak untuk Payment Entry (data sebelum Fase 4).
     */
    private function postLegacyPayment(PaymentEntry $payment, Account $control, float $signedAmount): string {
        $amount  = abs($signedAmount);
        $journal = app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-11-05 10:00:00', 'UTC'),
            [
                new JournalLineDraft($control->id, debit: $signedAmount > 0 ? $amount : 0, credit: $signedAmount < 0 ? $amount : 0, againstAccountId: $this->cash->id),
                new JournalLineDraft($this->cash->id, debit: $signedAmount < 0 ? $amount : 0, credit: $signedAmount > 0 ? $amount : 0, againstAccountId: $control->id),
            ],
            source: $payment,
            branchId: $this->branch->id,
        ));

        return (string) GeneralLedger::query()->where('journal_id', $journal->id)->where('account_id', $control->id)->value('id');
    }

    /**
     * Regresi temuan review S-1 (keputusan pemilik produk 3 Desember 2026): akun kas yang tercatat pada kolom akun
     * dokumen lama (penjualan tunai, dan isian otomatis form Payment Entry lama) bukan akun kontrol. Backfill tidak
     * boleh memberi pihak pada baris kas, termasuk baris kas posting baru, supaya saldo pihak tidak saling meniadakan.
     */
    public function test_cash_account_on_legacy_document_columns_never_gets_a_party(): void {
        $customerId = $this->makeCustomerId();
        $supplierId = $this->makeSupplierId();
        $method     = $this->makeCashPaymentMethod($this->cash);

        $cashSale = $this->makeUnpaidSalesInvoice(1000);
        DB::table('sales_invoices')->where('id', $cashSale->id)->update(['customer_id' => $customerId, 'debit_account_id' => $this->cash->id]);
        $legacyReceipt    = $this->makePaymentEntry($cashSale, 100, $this->cash, $this->cash, ['partyable_id' => $customerId]);
        $legacyReceiptRow = $this->postLegacyPayment($legacyReceipt, $this->cash, -100);

        // Payment Entry baru lewat engine: baris kas tanpa pihak (K1).
        $pay = $this->makePaymentEntry($this->makeUnpaidPurchaseInvoice(500), 500, $this->cash, $this->payable, ['payment_method_id' => $method->id, 'partyable_id' => $supplierId]);
        app(PaymentEntryService::class)->onApproved($pay->fresh());

        $this->assertNotContains($this->cash->id, app(ControlAccountSet::class)->ids(), 'Kas bukan akun kontrol.');

        $report = app(PartyLineBackfillService::class)->run();

        $this->assertSame(0, $report['filled']);
        $this->assertSame(0, DB::table('general_ledgers')->where('account_id', $this->cash->id)->whereNotNull('partyable_type')->count(), 'Baris kas tidak pernah berpihak.');
        $this->assertNull(DB::table('general_ledgers')->where('id', $legacyReceiptRow)->value('partyable_id'));
        // Utang pemasok berkurang 500 (debit), tidak saling meniadakan dengan baris kas.
        $this->assertSame('500.0000', app(PartyLedgerService::class)->balance(['type' => Supplier::class, 'id' => $supplierId], '2030-12-31'));
        $this->assertSame([$this->cash->id], array_column($report['excluded_document_accounts'], 'account_id'));
    }

    public function test_backfill_fills_a_pay_payment_entry_from_the_payee_side_and_reports_missing_side_or_party(): void {
        $supplierId = $this->makeSupplierId();
        $customerId = $this->makeCustomerId();
        $method     = $this->makeCashPaymentMethod($this->cash);

        // Piutang dan hutang termasuk himpunan akun kontrol lewat peta akun Posting Profile.
        $pay            = $this->makePaymentEntry($this->makeUnpaidPurchaseInvoice(1000), 400, $this->cash, $this->payable, ['payment_method_id' => $method->id, 'partyable_id' => $supplierId]);
        $receiveNoSide  = $this->makePaymentEntry($this->makeUnpaidSalesInvoice(1000), 400, $this->receivable, $this->cash, ['payment_method_id' => $method->id, 'partyable_id' => $customerId]);
        $receiveNoParty = $this->makePaymentEntry($this->makeUnpaidSalesInvoice(1000), 400, $this->receivable, $this->cash, ['payment_method_id' => $method->id, 'partyable_id' => null]);
        // Pembanding: receive biasa yang lengkap.
        $receiveKnown = $this->makePaymentEntry($this->makeUnpaidSalesInvoice(1000), 100, $this->receivable, $this->cash, ['payment_method_id' => $method->id, 'partyable_id' => $customerId]);

        DB::table('payment_entries')->where('id', $receiveNoSide->id)->update(['account_paid_from_id' => null]);

        $payRow     = $this->postLegacyPayment($pay, $this->payable, 400);
        $noSideRow  = $this->postLegacyPayment($receiveNoSide, $this->receivable, -400);
        $noPartyRow = $this->postLegacyPayment($receiveNoParty->refresh(), $this->receivable, -400);
        $knownRow   = $this->postLegacyPayment($receiveKnown, $this->receivable, -100);

        $report = app(PartyLineBackfillService::class)->run();

        $row = fn (string $id): object => DB::table('general_ledgers')->where('id', $id)->first(['partyable_type', 'partyable_id']);

        $this->assertSame([Supplier::class, $supplierId], [$row($payRow)->partyable_type, $row($payRow)->partyable_id], 'Payment Entry pay: pihak pemasok dari partyable_*.');
        $this->assertSame([Customer::class, $customerId], [$row($knownRow)->partyable_type, $row($knownRow)->partyable_id]);
        $this->assertNull($row($noSideRow)->partyable_id, 'Receive tanpa akun sisi pihak tidak diisi.');
        $this->assertNull($row($noPartyRow)->partyable_id, 'Entri tanpa pihak tidak diisi.');
        $this->assertSame(2, $report['filled']);
        $this->assertSame(1, $report['unattributed']['account_missing']);
        $this->assertSame(1, $report['unattributed']['party_missing']);
        $this->assertSame(2, $report['unattributed_total']);
    }
}
