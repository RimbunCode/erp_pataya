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
use Tests\Support\PostsAutomaticJournals;
use Tests\TestCase;

/**
 * Cabang pada jurnal posting otomatis (Finance G1b, keputusan pemilik produk 10 Desember 2026): jurnal yang diposting
 * otomatis dari dokumen milik sebuah cabang membawa cabang itu pada header dan setiap baris Buku Besar, sehingga muncul
 * pada laporan cabang tersebut. Sebelumnya (keputusan 6 Desember 2026, Fase 5) jurnal ini tidak membawa cabang dan hanya
 * muncul pada laporan semua cabang; test ini dibalik oleh G1b. Reklasifikasi alokasi diperiksa di
 * `ReturnCreditAllocationTest`.
 */
class AutomaticJournalBranchTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, EnablesEnginePosting, PostsAutomaticJournals, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures(self::automaticJournalModels());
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
}
