<?php

namespace Tests\Feature\Finances\Currency;

use App\Enums\FormStatus;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Listeners\Finances\Ledger\PostPurchaseInvoiceGeneralLedger;
use App\Models\Core\CoreSetting;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 4: Purchase Invoice valas (jurnal expense/utang dikonversi ke nilai dasar dengan jumlah asing + kurs
 * pada baris utang) dan jurnal `stock` yang TIDAK dikonversi ulang oleh pabrik konteks (nilai persediaan datang dari
 * penilaian stok yang sudah nilai dasar; keputusan pemilik produk 13 Desember 2026, lihat ForeignPurchaseStockBaseValuationTest).
 */
class DocumentFxPurchaseInvoiceTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private Account $expenseHead;
    private Account $payable;
    private Account $stock;
    private Account $srnb;
    private PurchaseOrder $purchaseOrder;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PurchaseInvoice::class, PurchaseOrder::class, PostingProfile::class, Journal::class, FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        $this->expenseHead = $this->makeAccount('5000', 'Beban Pembelian', 'expense', 'debit');
        $this->payable     = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->stock       = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $this->srnb        = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');
        $this->enableEnginePosting(['expense' => $this->expenseHead, 'payable' => $this->payable, 'stock' => $this->stock, 'stock_received_but_not_billed' => $this->srnb]);

        $this->purchaseOrder = BaseModel::withoutEvents(fn () => PurchaseOrder::create([
            'code'          => 'PO-FX-1',
            'date'          => now(),
            'status'        => [FormStatus::SUBMITTED],
            'created_by_id' => $this->user->id,
        ]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $itemAttributes
     */
    private function usdInvoice(array $attributes = [], array $itemAttributes = []): PurchaseInvoice {
        $invoice = PurchaseInvoice::create([
            'date'                    => now()->subDays(3),
            'expanse_head_account_id' => $this->expenseHead->id,
            'credit_account_id'       => $this->payable->id,
            'purchase_order_id'       => $this->purchaseOrder->id,
            'branch_id'               => $this->branch->id,
            'status'                  => [FormStatus::SUBMITTED],
            'currency_code'           => 'USD',
            'base_currency_code'      => 'IDR',
            'exchange_rate'           => 15000,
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

    public function test_foreign_purchase_invoice_posts_base_amounts_with_foreign_trace_on_the_payable_line(): void {
        $invoice = $this->usdInvoice();
        app(PurchaseInvoiceService::class)->onApproved($invoice);
        $invoice = $invoice->fresh();

        $payable = $this->ledgerOf($invoice)->firstWhere('account_id', $this->payable->id);
        $expense = $this->ledgerOf($invoice)->firstWhere('account_id', $this->expenseHead->id);

        $this->assertEqualsWithDelta((float) $payable->foreign_credit * 15000, $payable->credit, 0.011);
        $this->assertEqualsWithDelta($payable->credit, $expense->debit, 0.011);
        $this->assertSame('USD', $payable->foreign_currency_code);
        // Total faktur dibulatkan ke satuan terkecil (CLS-8); jejak valas jurnal menyimpan 4 desimal.
        $this->assertEqualsWithDelta($invoice->amount, (float) $payable->foreign_credit, 0.005);
        $this->assertEquals(15000, $payable->exchange_rate);
        $this->assertNull($expense->foreign_currency_code);

        app(JournalReversalService::class)->reverse(Journal::query()->where('source_id', $invoice->id)->firstOrFail());
        $this->assertTrue(true);
    }

    public function test_foreign_purchase_return_posts_foreign_debit_on_the_payable(): void {
        $original = $this->usdInvoice();
        app(PurchaseInvoiceService::class)->onApproved($original);
        $original = $original->fresh();

        $return = $this->usdInvoice(['return_against_id' => $original->id], ['quantity' => 1, 'return_against_item_id' => $original->items()->first()->id]);
        app(PurchaseInvoiceService::class)->onApproved($return);

        $payable = $this->ledgerOf($return->fresh())->firstWhere('account_id', $this->payable->id);
        $this->assertGreaterThan(0, (float) $payable->foreign_debit);
        $this->assertNull($payable->foreign_credit);
    }

    public function test_stock_total_passed_to_the_posting_context_is_already_base_and_not_converted_again(): void {
        $invoice = $this->usdInvoice();
        GlPostingStatus::create(['referenceable_type' => PurchaseInvoice::class, 'referenceable_id' => $invoice->id, 'status' => FormStatus::PENDING]);

        (new PostPurchaseInvoiceGeneralLedger)->handle(new PurchaseInvoiceGeneralLedgerPostingRequested($invoice, 500.0, 2000.0, false, now(), $this->expenseHead->id, $this->payable->id));

        $stockJournal = Journal::query()->where('posting_key', 'like', '%:stock')->firstOrFail();
        $stockLine    = $stockJournal->lines()->where('account_id', $this->stock->id)->first();
        $expenseLine  = $this->ledgerOf($invoice)->firstWhere('account_id', $this->expenseHead->id);

        // `stock_total` sudah nilai dasar dari penilaian stok: persediaan tetap 500 (tidak dikali kurs lagi), beban/utang 2.000 USD menjadi 30.000.000.
        $this->assertEqualsWithDelta(500.0, $stockLine->debit, 0.001);
        $this->assertEqualsWithDelta(30000000.0, $expenseLine->debit, 0.01);
    }
}
