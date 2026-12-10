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
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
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
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Posting\Rules\AssetDisposalRule;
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
 * Cabang pada jurnal posting otomatis (Finance G1b, keputusan pemilik produk 10 Desember 2026): jurnal yang diposting
 * otomatis dari dokumen milik sebuah cabang membawa cabang itu pada header dan setiap baris Buku Besar, sehingga muncul
 * pada laporan cabang tersebut. Sebelumnya (keputusan 6 Desember 2026, Fase 5) jurnal ini tidak membawa cabang dan hanya
 * muncul pada laporan semua cabang; test ini dibalik oleh G1b. Reklasifikasi alokasi diperiksa di
 * `ReturnCreditAllocationTest`.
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
    public function test_an_automatic_journal_carries_the_branch_of_its_document_so_a_branch_report_includes_it(string $posting): void {
        $this->{"post{$posting}"}();

        $journals = Journal::query()->withoutGlobalScopes()->get();
        $this->assertNotEmpty($journals);
        $this->assertSame([$this->branch->id], $journals->pluck('branch_id')->unique()->values()->all());
        $this->assertSame(0, DB::table('general_ledgers')->whereNull('branch_id')->count());
        $this->assertSame([$this->branch->id], DB::table('general_ledgers')->pluck('branch_id')->unique()->values()->all());

        $reader = app(BalanceReader::class);
        $this->assertNotSame([], $reader->trialBalance(new DateRange, $this->branch->id));
        $this->assertSame($reader->trialBalance(new DateRange, null), $reader->trialBalance(new DateRange, $this->branch->id));
        // Buku Besar membaca baris view yang sama.
        $this->assertSame(DB::table('report_ledger_line_view')->count(), DB::table('report_ledger_line_view')->where('branch_id', $this->branch->id)->count());
        $this->assertGreaterThan(0, DB::table('report_ledger_line_view')->count());
    }

    /**
     * Alokasi lintas cabang (U-G1b-3, risiko yang dicatat di spek): Payment Entry cabang A melunasi faktur cabang B; seluruh
     * jurnal pembayaran, termasuk baris akun kontrol piutang faktur cabang B, masuk ke cabang A. Cabang B tidak ikut berubah
     * saldonya; ini perilaku yang disetujui, bukan kesalahan.
     */
    public function test_a_payment_entry_settling_an_invoice_of_another_branch_posts_everything_to_the_payment_branch(): void {
        $other      = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->enableEnginePosting(['receivable' => $receivable]);
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['branch_id' => $other->id]);
        $payment = $this->makePaymentEntry($invoice, 400_000, $receivable, $cash);
        $this->assertOwnedByBranch($payment);

        app(PaymentEntryService::class)->onApproved($payment->fresh());

        $this->assertNotSame(0, DB::table('general_ledgers')->count());
        $this->assertSame([$this->branch->id], DB::table('general_ledgers')->pluck('branch_id')->unique()->values()->all());
        $this->assertSame([$this->branch->id], Journal::query()->withoutGlobalScopes()->pluck('branch_id')->unique()->values()->all());
    }

    /** Cabang milik dokumen sumber pada run ini; null untuk run "dokumen tanpa cabang". */
    private bool $documentsHaveBranch = true;

    private function documentBranch(): ?string {
        return $this->documentsHaveBranch ? $this->branch->id : null;
    }

    /**
     * Golden per jenis posting (Finance G1b, Requirement 4.1 dan 11.2): dokumen yang sama diposting dengan dan tanpa cabang
     * menghasilkan baris yang sama persis (akun, debit, kredit) dan hanya cabangnya yang berbeda; tanpa cabang jurnal tetap
     * terposting, tanpa cabang (tak tentu bukan kesalahan, Requirement 1.3).
     */
    #[DataProvider('postings')]
    public function test_the_same_document_without_a_branch_posts_identical_lines_and_no_branch(string $posting): void {
        $run = function (bool $withBranch) use ($posting): array {
            DB::beginTransaction();

            try {
                $this->documentsHaveBranch = $withBranch;
                if (! $withBranch) {
                    $this->stripBranchesOnWrite();
                }
                app(SourceBranchRegistry::class)->flush();
                $this->{"post{$posting}"}();
                $rows = DB::table('general_ledgers as gl')->join('accounts as a', 'a.id', '=', 'gl.account_id')->join('journals as j', 'j.id', '=', 'gl.journal_id')
                    ->orderBy('gl.journal_id')->orderBy('gl.line_no')
                    ->get([
                        'a.account_number as code', 'gl.debit', 'gl.credit', 'gl.branch_id', 'gl.line_no', 'gl.partyable_type', 'gl.partyable_id',
                        'gl.foreign_currency_code', 'gl.foreign_debit', 'gl.foreign_credit', 'gl.exchange_rate', 'gl.tax_rule_version_id',
                        'j.posting_key', 'j.transaction_date', 'j.fiscal_period_id', 'j.source_type',
                    ]);
            } finally {
                DB::rollBack();
            }

            return $rows->all();
        };

        $with    = $run(true);
        $without = $run(false);

        $this->assertNotEmpty($with);
        // Requirement 11.2 dan 4.1: akun, debit, kredit, pihak, asing, kurs, versi pajak, kunci posting, tanggal, periode, dan urutan baris
        // identik; hanya cabang yang berbeda. Id dokumen berbeda antar-run (dokumen dibuat ulang), jadi kunci posting dan id pihak
        // dinormalkan menjadi ada/tidak ada dan bentuk kuncinya.
        $ulid  = '/[0-9a-z]{26}/i';
        $strip = fn (array $rows): array => array_map(fn (object $row): array => [
            $row->code, (string) $row->debit, (string) $row->credit, $row->line_no, $row->partyable_type, $row->partyable_id !== null,
            $row->foreign_currency_code, $row->foreign_debit === null ? null : (string) $row->foreign_debit, $row->foreign_credit === null ? null : (string) $row->foreign_credit,
            $row->exchange_rate === null ? null : (string) $row->exchange_rate, $row->tax_rule_version_id !== null,
            $row->posting_key === null ? null : preg_replace($ulid, '#', $row->posting_key), substr((string) $row->transaction_date, 0, 10), $row->fiscal_period_id !== null, $row->source_type,
        ], $rows);
        $this->assertSame($strip($with), $strip($without));
        $this->assertSame([$this->branch->id], array_values(array_unique(array_map(fn (object $row) => $row->branch_id, $with))));
        // Jurnal aset non-pelepasan mengikuti lokasi aset (bukan dokumen), jadi tetap bercabang walau tanpa cabang dokumen;
        // pelepasan mengikuti Sales Invoice sehingga tak tentu. Stock Entry tanpa cabang memakai cabang gudang barisnya (U-G1b-7).
        $expected = in_array($posting, ['depreciation', 'valueAdjustment', 'scrap', 'stockEntry'], true) ? $this->branch->id : null;
        $this->assertSame([$expected], array_values(array_unique(array_map(fn (object $row) => $row->branch_id, $without))));
    }

    /**
     * Pelepasan aset ujung ke ujung (U-G1b-6): cabang Sales Invoice yang menjual berbeda dari cabang lokasi aset. Jurnal
     * mengikuti cabang faktur, tetap diposting, dan akun kategori aset tetap dipilih menurut lokasi aset.
     */
    public function test_a_disposal_follows_the_invoice_branch_when_the_asset_is_located_in_another_branch(): void {
        $other      = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $revenue    = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->enableEnginePosting(['receivable' => $receivable, 'revenue' => $revenue]);
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $item               = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 1500]);
        DB::table('sales_invoices')->where('id', $item->sales_invoice_id)->update(['branch_id' => $other->id]);
        $this->assertSame($this->branch->id, $asset->fresh()->branch()?->id);

        (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($item));

        $journal = Journal::query()->withoutGlobalScopes()->sole();
        $this->assertSame([$other->id], [$journal->branch_id]);
        // Kunci posting yang dibangun ulang pabrik aset (`{sourceType}:{sourceId}:{purpose}`) harus sama dengan yang ditulis
        // PostingService; bila bentuknya menyimpang, sumber cabang tak menemukan baris penjualan dan cabang jatuh ke lokasi aset.
        $this->assertSame(Asset::class . ':' . $asset->id . ':' . AssetDisposalRule::purpose((string) $item->id), $journal->posting_key);
        $this->assertSame([$other->id], DB::table('general_ledgers')->where('journal_id', $journal->id)->pluck('branch_id')->unique()->values()->all());
    }

    /**
     * Membuat semua dokumen sumber dalam run ini tanpa cabang, walau fixture bersama mengisinya: trigger
     * SQLite mengosongkannya setelah setiap tulis. DDL SQLite ikut transaksi sehingga hilang saat run di-rollback.
     */
    private function stripBranchesOnWrite(): void {
        $columns = ['sales_invoices' => 'branch_id', 'purchase_invoices' => 'branch_id', 'payment_entries' => 'branch_id', 'delivery_notes' => 'branch_id', 'purchase_receipts' => 'branch_id', 'stock_entries' => 'branch_id'];
        foreach ($columns as $table => $column) {
            foreach (['insert', 'update'] as $event) {
                DB::statement("create trigger strip_{$table}_{$event} after {$event} on {$table} when new.{$column} is not null begin update {$table} set {$column} = null where id = new.id; end");
            }
        }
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
        $invoice = PurchaseInvoice::create(['date' => now(), 'expanse_head_account_id' => $expense->id, 'credit_account_id' => $payable->id, 'branch_id' => $this->documentBranch(), 'status' => [FormStatus::SUBMITTED]]);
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
        $entry                                                                      = StockEntry::create(['code' => 'SE-CBG', 'date' => now(), 'type' => 'item_receipt', 'status' => [FormStatus::DRAFT], 'branch_id' => $this->documentBranch(), 'difference_account_id' => $difference->id]);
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
        // Pelepasan mengikuti cabang Sales Invoice sumber baris penjualan.
        $this->ownedByBranch(SalesInvoice::query()->withoutGlobalScopes()->findOrFail($item->sales_invoice_id));

        (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($item));
    }

    private function ownedByBranch(Model $document): Model {
        DB::table($document->getTable())->where('id', $document->getKey())->update(['branch_id' => $this->documentBranch()]);
        $this->assertOwnedByBranch($document);

        return $document->setAttribute('branch_id', $this->documentBranch())->syncOriginal();
    }

    private function assertOwnedByBranch(Model $document): void {
        $this->assertSame($this->documentBranch(), DB::table($document->getTable())->where('id', $document->getKey())->value('branch_id'));
    }
}
