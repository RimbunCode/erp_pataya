<?php

namespace Tests\Feature\Report\Finance;

use App\Enums\FormStatus;
use App\Events\Asset\AssetScrapped;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Events\Asset\AssetValueAdjustmentApproved;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Events\Inventory\DeliveryNoteGeneralLedgerPostingRequested;
use App\Events\Purchase\PurchaseReceiptGeneralLedgerPostingRequested;
use App\Listeners\Asset\Depreciation\PostScrapWriteOff;
use App\Listeners\Asset\Depreciation\PostValueAdjustmentEntry;
use App\Listeners\Asset\Rental\PostAssetDisposalGainLoss;
use App\Listeners\Finances\Ledger\PostPurchaseInvoiceGeneralLedger;
use App\Listeners\Finances\Ledger\PostSalesInvoiceGeneralLedger;
use App\Listeners\Inventory\Ledger\PostDeliveryNoteGeneralLedger;
use App\Listeners\Purchase\Ledger\PostPurchaseReceiptGeneralLedger;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Finances\PaymentEntryService;
use App\Services\Inventory\StockEntryService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Dasar peringatan laporan per cabang (Finance Fase 5, keputusan 6 Desember 2026): jurnal yang diposting otomatis dari
 * dokumen milik sebuah cabang tidak membawa cabang, sehingga hanya muncul pada laporan semua cabang. Reklasifikasi
 * alokasi diperiksa di `ReturnCreditAllocationTest`. Bila pengisian cabang pada posting otomatis dikerjakan, test ini
 * dan peringatannya harus diubah bersama.
 */
class AutomaticJournalBranchTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    /**
     * @return array<string, array{0: string}>
     */
    public static function postings(): array {
        return array_combine(
            $names = ['salesInvoice', 'purchaseInvoice', 'paymentEntry', 'deliveryNote', 'purchaseReceipt', 'stockEntry', 'depreciation', 'valueAdjustment', 'scrap', 'disposal'],
            array_map(fn (string $name) => [$name], $names),
        );
    }

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, GlPostingStatus::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockEntry::class, StockLedgerEntry::class, DeliveryNote::class, PurchaseReceipt::class]);
        // Seperti permintaan sungguhan: pengguna sedang berada di sebuah cabang.
        session(['currentBranch' => $this->branch->id]);
    }

    #[DataProvider('postings')]
    public function test_an_automatic_journal_carries_no_branch_so_a_branch_report_leaves_it_out(string $posting): void {
        $this->{"post{$posting}"}();

        $journals = Journal::query()->withoutGlobalScopes()->get();
        $this->assertNotEmpty($journals);
        $this->assertSame([], $journals->pluck('branch_id')->filter()->values()->all());
        $this->assertSame(0, DB::table('general_ledgers')->whereNotNull('branch_id')->count());

        $reader = app(BalanceReader::class);
        $this->assertSame([], $reader->trialBalance(new DateRange, $this->branch->id));
        $this->assertNotSame([], $reader->trialBalance(new DateRange, null));
        // Buku Besar membaca baris view yang sama.
        $this->assertSame(0, DB::table('report_ledger_line_view')->where('branch_id', $this->branch->id)->count());
        $this->assertGreaterThan(0, DB::table('report_ledger_line_view')->count());
    }

    private function postSalesInvoice(): void {
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $sales      = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->enableEnginePosting(['receivable' => $receivable, 'revenue' => $sales]);
        $invoice = $this->makeSalesInvoice($receivable, $sales);
        $this->assertOwnedByBranch($invoice);

        (new PostSalesInvoiceGeneralLedger)->handle(new SalesInvoiceGeneralLedgerPostingRequested($invoice, 500, false, now(), $receivable->id, $sales->id));
    }

    private function postPurchaseInvoice(): void {
        $expense = $this->makeAccount('5000', 'Beban', 'expense', 'debit');
        $payable = $this->makeAccount('2000', 'Utang', 'liability', 'credit', 'accounts_payable');
        $stock   = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $srnb    = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');
        $this->enableEnginePosting(['expense' => $expense, 'payable' => $payable, 'stock' => $stock, 'stock_received_but_not_billed' => $srnb]);
        $invoice = PurchaseInvoice::create(['date' => now(), 'expanse_head_account_id' => $expense->id, 'credit_account_id' => $payable->id, 'branch_id' => $this->branch->id, 'status' => [FormStatus::SUBMITTED]]);
        $this->assertOwnedByBranch($invoice);

        (new PostPurchaseInvoiceGeneralLedger)->handle(new PurchaseInvoiceGeneralLedgerPostingRequested($invoice, 300, 1000, false, now(), $expense->id, $payable->id));
    }

    private function postPaymentEntry(): void {
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->enableEnginePosting(['receivable' => $receivable]);
        $payment = $this->makePaymentEntry($this->makeUnpaidSalesInvoice(1_000_000), 400_000, $receivable, $cash);
        $this->assertOwnedByBranch($payment);

        app(PaymentEntryService::class)->onApproved($payment->fresh());
    }

    private function postDeliveryNote(): void {
        $stock = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $cogs  = $this->makeAccount('5100', 'HPP', 'expense', 'debit', 'cost_of_goods_sold');
        $this->enableEnginePosting(['cost_of_goods_sold' => $cogs, 'stock' => $stock]);
        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert(['id' => $permissionId, 'module' => 'inventory', 'name' => 'delivery_note_branch', 'model' => DeliveryNote::class, 'created_at' => now(), 'updated_at' => now()]);
        $id = (string) Str::ulid();
        DB::table('delivery_notes')->insert(['id' => $id, 'code' => 'DN-CBG', 'created_by_id' => $this->user->id, 'delivery_date' => now(), 'reference_to_id' => $permissionId, 'referenceable_type' => 'App\\Models\\Sales\\SalesOrder', 'referenceable_id' => (string) Str::ulid(), 'created_at' => now(), 'updated_at' => now()]);
        $note = $this->ownedByBranch(DeliveryNote::withoutEvents(fn () => DeliveryNote::findOrFail($id)));
        GlPostingStatus::create(['referenceable_type' => DeliveryNote::class, 'referenceable_id' => $id, 'status' => FormStatus::PENDING]);

        (new PostDeliveryNoteGeneralLedger)->handle(new DeliveryNoteGeneralLedgerPostingRequested($note->load('items'), 300, false, now()));
    }

    private function postPurchaseReceipt(): void {
        $stock = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $srnb  = $this->makeAccount('2100', 'SRNB', 'liability', 'credit', 'stock_received_but_not_billed');
        $this->enableEnginePosting(['stock' => $stock, 'stock_received_but_not_billed' => $srnb]);
        $id = (string) Str::ulid();
        DB::table('purchase_receipts')->insert(['id' => $id, 'code' => 'PR-CBG', 'created_by_id' => $this->user->id, 'date' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $receipt = $this->ownedByBranch(PurchaseReceipt::withoutEvents(fn () => PurchaseReceipt::findOrFail($id)));
        GlPostingStatus::create(['referenceable_type' => PurchaseReceipt::class, 'referenceable_id' => $id, 'status' => FormStatus::PENDING]);

        (new PostPurchaseReceiptGeneralLedger)->handle(new PurchaseReceiptGeneralLedgerPostingRequested($receipt, 1200, false, now()));
    }

    private function postStockEntry(): void {
        $stock      = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $difference = $this->makeAccount('5900', 'Selisih Stok', 'expense', 'debit', 'stock_adjustment');
        $this->enableEnginePosting(['stock' => $stock, 'stock_adjustment' => $difference]);
        ['warehouse' => $warehouse, 'variant' => $variant, 'itemUnit' => $itemUnit] = $this->makeInventoryFixture();
        $entry                                                                      = StockEntry::create(['code' => 'SE-CBG', 'date' => now(), 'type' => 'item_receipt', 'status' => [FormStatus::DRAFT], 'branch_id' => $this->branch->id, 'difference_account_id' => $difference->id]);
        $entry->items()->create(['item_id' => $variant->id, 'item_unit_id' => $itemUnit->id, 'conversion_factor' => 1, 'quantity' => 5, 'basic_rate' => 2000, 'target_warehouse_id' => $warehouse->id]);
        $this->assertOwnedByBranch($entry);

        app(StockEntryService::class)->onApproved($entry->fresh());
    }

    private function postDepreciation(): void {
        $this->enableEnginePosting();
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => now()->subDay(), 'depreciation_amount' => 500]);

        $this->artisan('assets:post-depreciation')->assertSuccessful();
    }

    private function postValueAdjustment(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts(['gross_purchase_amount' => 5000]);
        $difference         = $this->makeAccount('7200', 'Selisih Revaluasi', 'income', 'credit', 'revaluation_gain');
        $adjustment         = AssetValueAdjustment::factory()->create(['asset_id' => $asset->id, 'current_asset_value' => 5000, 'new_asset_value' => 6000, 'difference_account_id' => $difference->id]);
        GlPostingStatus::create(['referenceable_type' => AssetValueAdjustment::class, 'referenceable_id' => $adjustment->id, 'status' => FormStatus::PENDING]);
        $this->enableEnginePosting(['asset_revaluation' => $difference]);

        (new PostValueAdjustmentEntry)->handle(new AssetValueAdjustmentApproved($adjustment, now()));
    }

    private function postScrap(): void {
        $this->enableEnginePosting();
        ['asset' => $asset] = $this->makeAssetWithAccounts(['is_depreciable' => true]);

        (new PostScrapWriteOff)->handle(new AssetScrapped($asset, 1000.0, now()));
    }

    private function postDisposal(): void {
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $revenue    = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->enableEnginePosting(['receivable' => $receivable, 'revenue' => $revenue]);
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $item               = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 1500]);

        (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($item));
    }

    private function ownedByBranch(Model $document): Model {
        DB::table($document->getTable())->where('id', $document->getKey())->update(['branch_id' => $this->branch->id]);
        $this->assertOwnedByBranch($document);

        return $document->setAttribute('branch_id', $this->branch->id)->syncOriginal();
    }

    private function assertOwnedByBranch(Model $document): void {
        $this->assertSame($this->branch->id, DB::table($document->getTable())->where('id', $document->getKey())->value('branch_id'));
    }
}
