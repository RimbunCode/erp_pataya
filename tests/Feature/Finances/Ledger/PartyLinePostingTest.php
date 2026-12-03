<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Enums\PostingDocumentType;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Listeners\Finances\Ledger\PostPurchaseInvoiceGeneralLedger;
use App\Models\Core\CoreSetting;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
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
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Posting\AccountRoleResolver;
use App\Services\Finances\Posting\CanceledSourceGuard;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\PostingRuleRegistry;
use App\Services\Finances\Posting\PostingService;
use App\Services\Finances\Posting\RoleJournalDraft;
use App\Services\Finances\Posting\RoleLine;
use App\Services\Finances\Posting\Rules\PostingRule;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 5.1 (Requirement 4.1; keputusan pemilik produk 2 Desember 2026, K1 dan K3): posting baru membawa
 * pihak (`partyable_*`) pada baris kontrol `receivable`/`payable` Sales Invoice, Purchase Invoice, dan Payment Entry, dan
 * TIDAK pada baris lain. Dokumen tanpa pelanggan/pemasok tetap valid (pihak null). Kunci penggabungan baris tidak
 * memuat pihak: kelompok yang memuat baris berpihak membawa pihak seluruhnya, apa pun urutan barisnya.
 */
class PartyLinePostingTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private Account $receivable;
    private Account $sales;
    private Account $expenseHead;
    private Account $payable;
    private Account $stock;
    private Account $srnb;
    private Account $cash;
    private PurchaseOrder $purchaseOrder;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PurchaseOrder::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();

        $this->receivable  = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->sales       = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->expenseHead = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->payable     = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->stock       = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $this->srnb        = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');
        $this->cash        = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');

        $this->enableEnginePosting([
            'receivable'                    => $this->receivable,
            'revenue'                       => $this->sales,
            'expense'                       => $this->expenseHead,
            'payable'                       => $this->payable,
            'stock'                         => $this->stock,
            'stock_received_but_not_billed' => $this->srnb,
        ]);

        // `onApproved` Purchase Invoice selalu men-dispatch event PO (PO non-null).
        $this->purchaseOrder = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-PARTY-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $itemAttributes
     */
    private function salesInvoice(array $attributes = [], array $itemAttributes = []): SalesInvoice {
        return $this->makeSalesInvoice($this->receivable, $this->sales, $attributes, $itemAttributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $itemAttributes
     */
    private function purchaseInvoice(array $attributes = [], array $itemAttributes = []): PurchaseInvoice {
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

        return $invoice->fresh();
    }

    private function approveSales(SalesInvoice $invoice): SalesInvoice {
        app(SalesInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
    }

    private function approvePurchase(PurchaseInvoice $invoice): PurchaseInvoice {
        app(PurchaseInvoiceService::class)->onApproved($invoice);

        return $invoice->fresh();
    }

    /**
     * Setiap baris akun `$controlAccount` membawa pihak `[$type, $id]`; semua baris lain tanpa pihak.
     */
    private function assertPartyOnlyOn(iterable $rows, Account $controlAccount, string $type, string $id): void {
        $control = 0;
        foreach ($rows as $row) {
            if ($row->account_id === $controlAccount->id) {
                $control++;
                $this->assertSame($type, $row->partyable_type);
                $this->assertSame($id, $row->partyable_id);
            } else {
                $this->assertNull($row->partyable_type, 'Baris non-kontrol tidak boleh berpihak.');
                $this->assertNull($row->partyable_id, 'Baris non-kontrol tidak boleh berpihak.');
            }
        }
        $this->assertGreaterThan(0, $control, 'Harus ada baris akun kontrol.');
    }

    public function test_sales_invoice_receivable_row_carries_the_customer_and_other_rows_do_not(): void {
        $customerId = $this->makeCustomerId();
        $invoice    = $this->approveSales($this->salesInvoice(['customer_id' => $customerId]));

        $rows = $this->ledgerOf($invoice);
        $this->assertCount(2, $rows);
        $this->assertPartyOnlyOn($rows, $this->receivable, Customer::class, $customerId);
    }

    public function test_sales_return_carries_the_customer_on_the_swapped_receivable_row(): void {
        $customerId = $this->makeCustomerId();
        $original   = $this->approveSales($this->salesInvoice(['customer_id' => $customerId]));

        $return = $this->approveSales($this->salesInvoice(
            ['customer_id' => $customerId, 'return_against_id' => $original->id],
            ['quantity' => 1, 'return_against_item_id' => $original->items()->first()->id],
        ));

        $rows = $this->ledgerOf($return);
        $this->assertCount(2, $rows);
        // Retur menukar sisi: piutang di sisi kredit; pihak tetap menempel (blok retur membangun ulang RoleLine).
        $receivableRow = $rows->firstWhere('account_id', $this->receivable->id);
        $this->assertGreaterThan(0, (float) $receivableRow->credit);
        $this->assertPartyOnlyOn($rows, $this->receivable, Customer::class, $customerId);
    }

    public function test_sales_invoice_without_customer_posts_valid_rows_without_party(): void {
        $invoice = $this->approveSales($this->salesInvoice());

        $rows = $this->ledgerOf($invoice);
        $this->assertCount(2, $rows);
        $this->assertTrue($rows->every(fn ($row) => $row->partyable_type === null && $row->partyable_id === null));
        $this->assertSame(1, Journal::query()->where('source_id', $invoice->id)->count());
    }

    public function test_purchase_invoice_payable_row_carries_the_supplier_and_other_rows_do_not(): void {
        $supplierId = $this->makeSupplierId();
        $invoice    = $this->approvePurchase($this->purchaseInvoice(['supplier_id' => $supplierId]));

        $rows = $this->ledgerOf($invoice);
        $this->assertCount(2, $rows);
        $this->assertPartyOnlyOn($rows, $this->payable, Supplier::class, $supplierId);
    }

    public function test_purchase_return_carries_the_supplier_on_the_swapped_payable_row(): void {
        $supplierId = $this->makeSupplierId();
        $original   = $this->approvePurchase($this->purchaseInvoice(['supplier_id' => $supplierId]));

        $return = $this->approvePurchase($this->purchaseInvoice(
            ['supplier_id' => $supplierId, 'return_against_id' => $original->id],
            ['quantity' => 1, 'return_against_item_id' => $original->items()->first()->id],
        ));

        $rows       = $this->ledgerOf($return);
        $payableRow = $rows->firstWhere('account_id', $this->payable->id);
        $this->assertGreaterThan(0, (float) $payableRow->debit);
        $this->assertPartyOnlyOn($rows, $this->payable, Supplier::class, $supplierId);
    }

    public function test_purchase_stock_journal_has_no_party_while_the_payable_row_does(): void {
        $supplierId = $this->makeSupplierId();
        $invoice    = $this->purchaseInvoice(['supplier_id' => $supplierId]);
        GlPostingStatus::create(['referenceable_type' => PurchaseInvoice::class, 'referenceable_id' => $invoice->id, 'status' => FormStatus::PENDING]);

        (new PostPurchaseInvoiceGeneralLedger)->handle(new PurchaseInvoiceGeneralLedgerPostingRequested(
            $invoice,
            1500.0,
            2183.33,
            false,
            now(),
            $this->expenseHead->id,
            $this->payable->id,
        ));

        $rows = $this->ledgerOf($invoice);
        $this->assertCount(4, $rows);
        $this->assertPartyOnlyOn($rows, $this->payable, Supplier::class, $supplierId);
    }

    public function test_purchase_invoice_without_supplier_posts_valid_rows_without_party(): void {
        $invoice = $this->approvePurchase($this->purchaseInvoice());

        $rows = $this->ledgerOf($invoice);
        $this->assertCount(2, $rows);
        $this->assertTrue($rows->every(fn ($row) => $row->partyable_type === null && $row->partyable_id === null));
    }

    public function test_foreign_currency_purchase_invoice_carries_party_and_foreign_trace_on_the_same_payable_row(): void {
        $supplierId = $this->makeSupplierId();
        $invoice    = $this->approvePurchase($this->purchaseInvoice([
            'supplier_id'        => $supplierId,
            'currency_code'      => 'USD',
            'base_currency_code' => 'IDR',
            'exchange_rate'      => 15000,
        ]));

        $rows = $this->ledgerOf($invoice);
        $this->assertPartyOnlyOn($rows, $this->payable, Supplier::class, $supplierId);
        $this->assertSame('USD', $rows->firstWhere('account_id', $this->payable->id)->foreign_currency_code);
    }

    public function test_foreign_currency_sales_invoice_carries_party_and_foreign_trace_on_the_same_receivable_row(): void {
        $customerId = $this->makeCustomerId();
        $invoice    = $this->approveSales($this->salesInvoice([
            'customer_id'        => $customerId,
            'currency_code'      => 'USD',
            'base_currency_code' => 'IDR',
            'exchange_rate'      => 15000,
        ]));

        $rows = $this->ledgerOf($invoice);
        $this->assertPartyOnlyOn($rows, $this->receivable, Customer::class, $customerId);
        $this->assertSame('USD', $rows->firstWhere('account_id', $this->receivable->id)->foreign_currency_code);
    }

    public function test_receive_payment_entry_carries_the_party_on_the_receivable_row_only(): void {
        $customerId = $this->makeCustomerId();
        $invoice    = $this->makeUnpaidSalesInvoice(1_000_000);
        $method     = $this->makeCashPaymentMethod($this->cash);
        $payment    = $this->makePaymentEntry($invoice, 1_000_000, $this->receivable, $this->cash, ['payment_method_id' => $method->id, 'partyable_id' => $customerId]);

        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $this->assertPartyOnlyOn($this->ledgerOf($payment), $this->receivable, Customer::class, $customerId);
    }

    public function test_pay_payment_entry_carries_the_party_on_the_payable_row_only(): void {
        $supplierId = $this->makeSupplierId();
        $invoice    = $this->makeUnpaidPurchaseInvoice(1_000_000);
        $method     = $this->makeCashPaymentMethod($this->cash);
        $payment    = $this->makePaymentEntry($invoice, 1_000_000, $this->cash, $this->payable, ['payment_method_id' => $method->id, 'partyable_id' => $supplierId]);

        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $rows = $this->ledgerOf($payment);
        $this->assertGreaterThan(0, (float) $rows->firstWhere('account_id', $this->payable->id)->debit);
        $this->assertPartyOnlyOn($rows, $this->payable, Supplier::class, $supplierId);
    }

    public function test_payment_entry_without_party_posts_valid_rows_without_party(): void {
        $invoice = $this->makeUnpaidSalesInvoice(500);
        $method  = $this->makeCashPaymentMethod($this->cash);
        $payment = $this->makePaymentEntry($invoice, 500, $this->receivable, $this->cash, ['payment_method_id' => $method->id, 'partyable_type' => null, 'partyable_id' => null]);

        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $rows = $this->ledgerOf($payment);
        $this->assertCount(2, $rows);
        $this->assertTrue($rows->every(fn ($row) => $row->partyable_type === null && $row->partyable_id === null));
    }

    public function test_reversal_copies_party_to_the_reversing_lines(): void {
        $customerId = $this->makeCustomerId();
        $invoice    = $this->approveSales($this->salesInvoice(['customer_id' => $customerId]));
        $original   = Journal::query()->where('source_id', $invoice->id)->firstOrFail();

        $reversal = app(JournalReversalService::class)->reverse($original);

        $rows = $reversal->lines()->get();
        $this->assertCount(2, $rows);
        $this->assertPartyOnlyOn($rows, $this->receivable, Customer::class, $customerId);
        // Sisi dibalik: piutang kini di kredit.
        $this->assertGreaterThan(0, (float) $rows->firstWhere('account_id', $this->receivable->id)->credit);
    }

    /**
     * Rule uji: baris non-pihak (peran `stock`) dan baris berpihak (peran `payable`) dipetakan ke akun hutang yang sama
     * pada sisi kredit, sehingga keduanya tergabung satu kelompok. `$partyFirst` mengatur urutan datangnya.
     *
     * @param  array{type: string, id: string}|null  $party
     */
    private function mergingService(bool $partyFirst, ?array $party): PostingService {
        $rule = new class($partyFirst, $party) implements PostingRule
        {
            /** @param array{type: string, id: string}|null $party */
            public function __construct(private bool $partyFirst, private ?array $party) {}

            public function documentType(): PostingDocumentType {
                return PostingDocumentType::PurchaseInvoice;
            }

            public function build(PostingContext $ctx): array {
                $plain = RoleLine::credit('stock', 40);
                $owned = RoleLine::credit('payable', 60, party: $this->party);

                return [new RoleJournalDraft('default', [
                    RoleLine::debit('expense', 100),
                    ...($this->partyFirst ? [$owned, $plain] : [$plain, $owned]),
                ])];
            }
        };

        return new PostingService(new PostingRuleRegistry([$rule]), app(AccountRoleResolver::class), app(JournalService::class), app(CanceledSourceGuard::class));
    }

    /**
     * Profil aktif memetakan peran `stock` ke akun hutang yang sama dengan `payable` (baris tabel peta, langsung).
     */
    private function mapStockRoleToPayableAccount(): void {
        $updated = DB::table('posting_profile_accounts')->where('role', 'stock')->update(['account_id' => $this->payable->id]);
        $this->assertSame(1, $updated);
    }

    public function test_merged_group_carries_party_regardless_of_line_order(): void {
        // Profil uji: peran `stock` dan `payable` dijawab akun hutang yang sama (satu kelompok kredit, 100 = 40 + 60).
        $this->mapStockRoleToPayableAccount();

        $partyId = (string) Str::ulid();
        $party   = ['type' => Supplier::class, 'id' => $partyId];
        $ctx     = new PostingContext(PostingDocumentType::PurchaseInvoice, PurchaseInvoice::class, (string) Str::ulid(), now(), null, [], party: $party);

        foreach ([true, false] as $partyFirst) {
            $drafts = $this->mergingService($partyFirst, $party)->preview($ctx);
            $credit = collect($drafts[0]->lines)->filter(fn ($line) => (float) $line->credit > 0)->values();

            $this->assertCount(1, $credit, 'Baris peran stock dan payable pada akun sama harus tergabung.');
            $this->assertEqualsWithDelta(100.0, (float) $credit[0]->credit, 0.0001);
            $this->assertSame(Supplier::class, $credit[0]->partyType, $partyFirst ? 'Pihak lebih dulu' : 'Pihak belakangan');
            $this->assertSame($partyId, $credit[0]->partyId);

            $debit = collect($drafts[0]->lines)->firstWhere('accountId', $this->expenseHead->id);
            $this->assertNull($debit->partyType);
            $this->assertNull($debit->partyId);
        }
    }

    public function test_merged_group_without_any_party_line_stays_without_party(): void {
        $this->mapStockRoleToPayableAccount();

        $ctx    = new PostingContext(PostingDocumentType::PurchaseInvoice, PurchaseInvoice::class, (string) Str::ulid(), now(), null, []);
        $drafts = $this->mergingService(false, null)->preview($ctx);

        foreach ($drafts[0]->lines as $line) {
            $this->assertNull($line->partyType);
            $this->assertNull($line->partyId);
        }
    }

    public function test_party_account_date_index_exists_with_the_expected_columns(): void {
        $indexes = collect(Schema::getIndexes('general_ledgers'))->keyBy('name');

        $this->assertTrue($indexes->has('gl_party_account_date_index'));
        $this->assertSame(['partyable_type', 'partyable_id', 'account_id', 'transaction_date'], $indexes['gl_party_account_date_index']['columns']);
        $this->assertFalse($indexes['gl_party_account_date_index']['unique']);
    }

    public function test_party_account_date_index_migration_down_drops_only_that_index_and_up_restores_it(): void {
        $migration = require base_path('database/migrations/2026_11_29_100003_add_party_account_date_index_to_general_ledgers_table.php');

        $migration->down();
        $names = collect(Schema::getIndexes('general_ledgers'))->pluck('name')->all();
        $this->assertNotContains('gl_party_account_date_index', $names);
        $this->assertContains('partyable_index', $names, 'Indeks partyable_index lama dibiarkan.');

        $migration->up();
        $this->assertContains('gl_party_account_date_index', collect(Schema::getIndexes('general_ledgers'))->pluck('name')->all());
    }
}
