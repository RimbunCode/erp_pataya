<?php

namespace Tests\Feature\Finances\Characterization;

use App\Enums\AccountRole;
use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Enums\PostingDocumentType;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Http\Controllers\Core\GlPostingStatusController;
use App\Http\Controllers\Finances\SalesInvoiceController;
use App\Listeners\Asset\Rental\PostAssetDisposalGainLoss;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategoryAccount;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Core\Branch;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileAccount;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Inventory\ItemVariant;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrderItem;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Posting\PostingExecutionResolver;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Inventory\DeliveryNoteService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Support\AssertsAccountBalances;
use Tests\Support\AssertsPostingParity;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\Support\StripsEventProperty;
use Tests\TestCase;

/**
 * Titik posting #10 (Lampiran B PRD): jurnal pelepasan aset (penjualan via invoice), bentuk baku T-7 (keputusan pemilik
 * produk 2026-11-22; opsi A 2026-11-23). Sebelumnya uji ini mengunci jurnal lama (hanya untung/rugi vs aset tetap, arah
 * terbalik, impas tidak diposting); parity terhadap jurnal lama sengaja berbeda seperti F-10.
 *
 * Jurnal pelepasan mendebit PENDAPATAN (membalik kredit Sales Invoice atas baris aset), bukan piutang. Gabungan dengan
 * jurnal Sales Invoice = Dr piutang (harga jual), Dr akumulasi penyusutan, Cr aset tetap (harga perolehan), untung di
 * kredit, rugi di debit. Fixture: perolehan 1.000, akumulasi awal 400 (nilai buku 600).
 */
class AssetDisposalGainLossPostingTest extends TestCase {
    use AssertsAccountBalances, AssertsPostingParity, BuildsAssetFixtures, BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase, StripsEventProperty;

    private Account $revenue;
    private Account $discount;
    private Account $receivable;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, SalesInvoice::class, FiscalYear::class, FiscalPeriod::class]);

        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->revenue    = $this->makeAccount('4100', 'Penjualan', 'income', 'credit', 'sales');
        $this->discount   = $this->makeAccount('4900', 'Potongan Penjualan', 'income', 'debit');
        $this->enableEnginePosting(['receivable' => $this->receivable, 'revenue' => $this->revenue, 'discount' => $this->discount]);
    }

    /**
     * @param  array<string, mixed>  $assetAttributes
     * @return array{asset: Asset, fixed: Account, accum: Account, gainLoss: Account}
     */
    private function bookedAsset(array $assetAttributes = []): array {
        return $this->makeAssetWithAccounts(['opening_accumulated_depreciation' => 400, ...$assetAttributes]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function sell(Asset $asset, float $price, float $quantity = 1, array $attributes = [], ?CarbonInterface $invoiceDate = null): SalesInvoiceItem {
        $line = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => $quantity, 'price' => $price, ...$attributes]);

        (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($line, $invoiceDate));

        return $line->fresh();
    }

    /**
     * Jurnal pelepasan sebagai peta nomor akun => [debit, kredit] (baris pada akun sama sudah digabung engine).
     *
     * @return array<string, array{0: float, 1: float}>
     */
    private function disposalLines(Asset $asset, SalesInvoiceItem $line): array {
        $signature = $this->journalSignature($asset)["disposal:{$line->id}"] ?? null;
        $this->assertNotNull($signature, 'Jurnal pelepasan tidak terposting.');

        $lines = [];
        foreach ($signature['lines'] as [$account, $debit, $credit]) {
            $lines[$account] = [$debit, $credit];
        }
        ksort($lines);

        return $lines;
    }

    public function test_gain_debits_revenue_and_accumulated_depreciation_and_credits_fixed_asset_at_cost_and_gain(): void {
        ['asset' => $asset] = $this->bookedAsset();

        $line = $this->sell($asset, 700);

        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [400.0, 0.0],
            '4100' => [700.0, 0.0],
            '7100' => [0.0, 100.0],
        ], $this->disposalLines($asset, $line));
        $this->assertNotNull($line->processed_at);
        $this->assertPostingStatus($line, 'posted');
    }

    public function test_loss_debits_the_gain_loss_account(): void {
        ['asset' => $asset] = $this->bookedAsset();

        $line = $this->sell($asset, 500);

        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [400.0, 0.0],
            '4100' => [500.0, 0.0],
            '7100' => [100.0, 0.0],
        ], $this->disposalLines($asset, $line));
    }

    public function test_sale_at_book_value_still_posts_the_asset_removal_without_a_gain_loss_line(): void {
        ['asset' => $asset] = $this->bookedAsset();

        $line = $this->sell($asset, 600);

        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [400.0, 0.0],
            '4100' => [600.0, 0.0],
        ], $this->disposalLines($asset, $line));
        $this->assertNotNull($line->processed_at);
        $this->assertSame(FormStatus::POSTED, GlPostingStatus::where('referenceable_id', $line->id)->first()->status);
    }

    public function test_accumulated_depreciation_is_posted_schedules_plus_opening_balance(): void {
        ['asset' => $asset] = $this->bookedAsset(['is_depreciable' => true, 'opening_accumulated_depreciation' => 100]);
        AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => now()->subDay(), 'depreciation_amount' => 300]);
        $this->artisan('assets:post-depreciation')->assertSuccessful();
        // Jadwal yang belum terposting tidak ikut akumulasi.
        AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => now()->addMonth(), 'depreciation_amount' => 999]);

        $this->assertEqualsWithDelta(400.0, $asset->fresh()->accumulatedDepreciation(), 0.001);
        $this->assertEqualsWithDelta(600.0, $asset->fresh()->bookValue(), 0.001);

        $line = $this->sell($asset->fresh(), 700);

        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [400.0, 0.0],
            '4100' => [700.0, 0.0],
            '7100' => [0.0, 100.0],
        ], $this->disposalLines($asset, $line));
    }

    /**
     * @param  list<array{0: int, 1: float}>  $schedules  [selisih hari ke belakang, nilai], semuanya terposting
     */
    private function postedSchedules(Asset $asset, array $schedules): void {
        foreach ($schedules as [$daysAgo, $amount]) {
            $schedule = AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => now()->subDays($daysAgo), 'depreciation_amount' => $amount]);
            GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $schedule->id, 'status' => FormStatus::POSTED->value]);
        }
    }

    public function test_accumulated_depreciation_as_of_a_date_leaves_out_later_posted_schedules(): void {
        ['asset' => $asset] = $this->bookedAsset(['is_depreciable' => true, 'opening_accumulated_depreciation' => 100]);
        $this->postedSchedules($asset, [[60, 50.0], [30, 20.0], [5, 70.0]]);
        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate(now()->subDays(30));

        $this->assertEqualsWithDelta(240.0, $asset->fresh()->accumulatedDepreciation(), 0.001, 'Tanpa tanggal: semua jadwal terposting.');
        $this->assertEqualsWithDelta(170.0, $asset->fresh()->accumulatedDepreciation($bookingDate), 0.001, 'Sampai tanggal pembukuan.');
        $this->assertSame(now()->subDays(5)->toDateString(), $asset->fresh()->latestPostedDepreciationDateAfter($bookingDate));
        $this->assertNull($asset->fresh()->latestPostedDepreciationDateAfter($periods->bookingDate(now()->subDays(5))), 'Jadwal pada hari yang sama tidak dianggap sesudah.');
    }

    public function test_disposal_is_dated_on_the_invoice_booking_date_with_depreciation_up_to_that_date(): void {
        // D-21 (6 Desember 2026): jurnal pelepasan lewat invoice memakai tanggal pembukuan invoice (tanggal dokumen),
        // bukan waktu job; akumulasi penyusutan = saldo awal 100 + jadwal terposting sampai tanggal itu. Penyusutan
        // terposting sesudah tanggal faktur ditolak di approve (lihat tes berikutnya), jadi GL tidak menyisakan akumulasi.
        ['asset' => $asset] = $this->bookedAsset(['is_depreciable' => true, 'opening_accumulated_depreciation' => 100]);
        $this->postedSchedules($asset, [[60, 50.0], [30, 20.0]]);
        $periods     = app(FiscalPeriodService::class);
        $bookingDate = $periods->bookingDate(now()->subDays(30));

        $line = $this->sell($asset->fresh(), 700, invoiceDate: $bookingDate);

        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [170.0, 0.0],
            '4100' => [700.0, 0.0],
            '7100' => [130.0, 0.0],
        ], $this->disposalLines($asset, $line));
        $journal = Journal::query()->where('source_id', $asset->id)->firstOrFail();
        $this->assertSame($periods->businessDay($bookingDate), $periods->businessDay($journal->transaction_date));
        $this->assertNotSame($periods->businessDay(now()), $periods->businessDay($journal->transaction_date));
    }

    public function test_an_event_serialized_before_the_approver_property_existed_still_posts_the_disposal(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $line               = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 700]);
        $legacy             = $this->eventWithoutProperty(new AssetSoldViaInvoice($line, null, 'pengguna-lama'), 'approvedById');

        (new PostAssetDisposalGainLoss)->handle($legacy);

        $this->assertNotNull($line->fresh()->processed_at);
        $this->assertPostingStatus($line->fresh(), 'posted');
    }

    public function test_disposal_job_refuses_depreciation_posted_after_the_invoice_date(): void {
        // Penjaga terakhir untuk penyusutan yang terposting sesudah approve: tidak ada jurnal, baris tidak diproses.
        ['asset' => $asset] = $this->bookedAsset(['is_depreciable' => true, 'opening_accumulated_depreciation' => 100]);
        $this->postedSchedules($asset, [[60, 50.0], [5, 70.0]]);
        $bookingDate = app(FiscalPeriodService::class)->bookingDate(now()->subDays(30));
        $line        = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 700]);

        try {
            (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($line, $bookingDate));
            $this->fail('Job harus menolak penyusutan terposting sesudah tanggal faktur.');
        } catch (LogicException) {
            $this->assertNull($line->fresh()->processed_at);
            $this->assertSame(0, Journal::query()->where('source_id', $asset->id)->count());
        }
    }

    public function test_quantity_above_one_uses_the_line_total_not_the_unit_price(): void {
        // 4 unit senilai 1.000; jual 2 unit @ 2.000 (basic 4.000): perolehan 500, akumulasi 200, nilai buku 300, untung 3.700.
        ['asset' => $asset] = $this->bookedAsset(['asset_quantity' => 4, 'allow_bulk_quantity' => true]);

        $line = $this->sell($asset, 2000, 2);

        $this->assertSame([
            '1500' => [0.0, 500.0],
            '1590' => [200.0, 0.0],
            '4100' => [4000.0, 0.0],
            '7100' => [0.0, 3700.0],
        ], $this->disposalLines($asset, $line));
    }

    public function test_discount_reduces_proceeds_and_pre_cutover_form_stays_net(): void {
        ['asset' => $asset] = $this->bookedAsset();

        $line = $this->sell($asset, 700, 1, ['discount_amount' => 100]);

        // Hasil bersih 600 = nilai buku: impas; pendapatan dibalik sebesar bersih.
        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [400.0, 0.0],
            '4100' => [600.0, 0.0],
        ], $this->disposalLines($asset, $line));
    }

    public function test_discount_split_reverses_gross_revenue_and_credits_the_discount_account(): void {
        app(SettingsService::class)->update(FinanceSetting::class, [FinanceSetting::DISCOUNT_SPLIT_COLUMNS[PostingDocumentType::SalesInvoice->value] => '2020-01-01']);
        ['asset' => $asset] = $this->bookedAsset();

        $line = $this->sell($asset, 700, 1, ['discount_amount' => 100]);

        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [400.0, 0.0],
            '4100' => [700.0, 0.0],
            '4900' => [0.0, 100.0],
        ], $this->disposalLines($asset, $line));
    }

    public function test_return_invoice_line_posts_no_disposal_and_is_marked_skipped(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $original           = SalesInvoice::factory()->create();
        $returnInvoice      = SalesInvoice::factory()->create(['return_against_id' => $original->id]);

        $line = $this->sell($asset, 700, 1, ['sales_invoice_id' => $returnInvoice->id]);

        $this->assertSame([], $this->journalSignature($asset));
        $this->assertNull($line->processed_at);
        $this->assertPostingStatus($line, 'skipped');
    }

    /**
     * Setujui Sales Invoice satu baris aset (perolehan 10.000, akumulasi awal 4.000) dan kembalikan saldo bersih per akun
     * gabungan jurnal Sales Invoice + jurnal pelepasan (debit - kredit).
     *
     * @param  array<string, mixed>  $itemAttributes
     * @return array<string, float>
     */
    private function approveAndNetBalances(array $itemAttributes): array {
        ['asset' => $asset] = $this->bookedAsset(['gross_purchase_amount' => 10000, 'opening_accumulated_depreciation' => 4000]);
        $invoice            = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, ...$itemAttributes]);

        app(SalesInvoiceService::class)->onApproved($invoice);

        $net = [];
        foreach ([$this->journalSignature($invoice), $this->journalSignature($asset)] as $signatures) {
            foreach ($signatures as $journal) {
                foreach ($journal['lines'] as [$account, $debit, $credit]) {
                    $net[$account] = round(($net[$account] ?? 0.0) + $debit - $credit, 2);
                }
            }
        }
        ksort($net);

        return $net;
    }

    public function test_canceling_the_sales_invoice_voids_the_disposal_journal_and_restores_account_balances(): void {
        ['asset' => $asset] = $this->bookedAsset(['gross_purchase_amount' => 10000, 'opening_accumulated_depreciation' => 4000]);
        $invoice            = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        app(SalesInvoiceService::class)->onApproved($invoice);
        $this->assertNotSame([], $this->journalSignature($asset));
        $this->assertProjectionMatchesLedger();

        app(SalesInvoiceService::class)->cancel($invoice->fresh());
        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $journals = Journal::query()->withoutGlobalScopes()->where('source_type', $asset->getMorphClass())->get();
        $this->assertNotEmpty($journals);
        $this->assertSame([JournalStatus::Voided->value], $journals->pluck('status')->unique()->values()->all());
        $this->assertSame(0, GeneralLedger::query()->whereIn('journal_id', $journals->pluck('id'))->count());
        // Finance Fase 5 (P-7): void jurnal pelepasan ikut mengurangi proyeksi saldo, sekali saja.
        $this->assertProjectionMatchesLedger();
        $this->assertSame([], $this->projectionTotals());
    }

    public function test_reversing_the_disposal_journal_then_canceling_the_invoice_voids_both_and_nets_every_account_to_zero(): void {
        ['asset' => $asset] = $this->bookedAsset(['gross_purchase_amount' => 10000, 'opening_accumulated_depreciation' => 4000]);
        $invoice            = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        app(SalesInvoiceService::class)->onApproved($invoice);

        $disposal = Journal::query()->where('source_type', $asset->getMorphClass())->firstOrFail();
        $reversal = app(JournalReversalService::class)->reverse($disposal);

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $this->assertSame(JournalStatus::Voided->value, Journal::query()->withoutGlobalScopes()->find($disposal->id)->status);
        $this->assertSame(JournalStatus::Voided->value, Journal::query()->withoutGlobalScopes()->find($reversal->id)->status);

        $net = GeneralLedger::query()->get()->groupBy('account_id')->map(fn ($rows) => round((float) $rows->sum('debit') - (float) $rows->sum('credit'), 2));
        $this->assertSame([], $net->filter(fn ($value) => $value !== 0.0)->all());
        $this->assertProjectionMatchesLedger();
    }

    public function test_canceling_the_invoice_marks_the_asset_line_posting_status_skipped(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $invoice            = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        app(SalesInvoiceService::class)->onApproved($invoice);
        $line = $invoice->items()->first();
        $this->assertEquals(FormStatus::POSTED, GlPostingStatus::where('referenceable_id', $line->id)->first()->status);

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $this->assertEquals(FormStatus::SKIPPED, GlPostingStatus::where('referenceable_id', $line->id)->first()->status);
    }

    private function unpostedSchedule(Asset $asset, int $daysAgo = 1): AssetDepreciationSchedule {
        return AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => now()->subDays($daysAgo), 'depreciation_amount' => 100.0]);
    }

    public function test_full_quantity_disposal_posting_stops_unposted_schedules_without_a_delivery_note(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $posted             = $this->unpostedSchedule($asset);
        GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $posted->id, 'status' => FormStatus::POSTED->value]);
        $unposted = $this->unpostedSchedule($asset);

        $this->sell($asset, 700);
        $this->sell($asset->refresh(), 0); // idempoten: baris kedua tidak mengubah hasil

        $this->assertSoftDeleted($unposted);
        $this->assertNotSoftDeleted($posted);
        $this->assertTrue($asset->refresh()->isFullySold());

        $this->artisan('assets:post-depreciation')->assertSuccessful();
        $this->assertDatabaseMissing('gl_posting_statuses', ['referenceable_id' => $unposted->id]);
    }

    public function test_partial_quantity_disposal_keeps_the_schedules(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $unposted           = $this->unpostedSchedule($asset);

        $this->sell($asset, 700, 1);

        $this->assertNotSoftDeleted($unposted);
        $this->assertFalse($asset->refresh()->isFullySold());
    }

    public function test_invoice_then_delivery_note_keeps_schedules_stopped(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $unposted           = $this->unpostedSchedule($asset);

        $this->sell($asset, 700);
        $asset->refresh()->addSoldQuantity(1); // DN belakangan

        $this->assertSoftDeleted($unposted);
        $this->assertTrue($asset->refresh()->isFullySold());
    }

    public function test_a_canceled_disposal_no_longer_counts_as_fully_sold(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $invoice            = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        app(SalesInvoiceService::class)->onApproved($invoice);
        $this->assertTrue($asset->refresh()->isFullySold());

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $this->assertFalse($asset->refresh()->isFullySold());
    }

    /**
     * @return array{0: Asset, 1: SalesInvoice, 2: AssetDepreciationSchedule, 3: AssetDepreciationSchedule}
     */
    private function approvedAssetInvoice(array $assetAttributes = [], float $quantity = 1): array {
        ['asset' => $asset] = $this->bookedAsset($assetAttributes);
        // Jadwal terposting bertanggal sebelum tanggal faktur (5 hari lalu): approve menolak jadwal terposting sesudah tanggal faktur.
        $posted = $this->unpostedSchedule($asset, 10);
        GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $posted->id, 'status' => FormStatus::POSTED->value]);
        $unposted = $this->unpostedSchedule($asset);
        $invoice  = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => $quantity]);
        app(SalesInvoiceService::class)->onApproved($invoice);

        return [$asset->refresh(), $invoice, $posted, $unposted];
    }

    public function test_canceling_a_full_sale_invoice_restores_unposted_schedules_and_keeps_posted_ones_intact(): void {
        [$asset, $invoice, $posted, $unposted] = $this->approvedAssetInvoice();
        $this->assertSoftDeleted($unposted);

        app(SalesInvoiceService::class)->cancel($invoice->fresh());
        app(SalesInvoiceService::class)->cancel($invoice->fresh()); // idempoten

        $this->assertNotSoftDeleted($unposted);
        $this->assertNotSoftDeleted($posted);
        $this->assertFalse($asset->refresh()->isFullySold());
        $this->assertContains(FormStatus::ACTIVE, $asset->status);
    }

    public function test_a_replacement_invoice_can_be_approved_after_the_cancel_and_stops_the_schedules_again(): void {
        [$asset, $invoice, , $unposted] = $this->approvedAssetInvoice();
        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $replacement = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        app(SalesInvoiceService::class)->onApproved($replacement);

        $this->assertTrue($asset->refresh()->isFullySold());
        $this->assertSoftDeleted($unposted);
    }

    public function test_canceling_does_not_restore_schedules_of_a_scrapped_asset(): void {
        [$asset, $invoice, , $unposted] = $this->approvedAssetInvoice();
        $asset->update(['status' => [FormStatus::SCRAPPED]]);

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $this->assertSoftDeleted($unposted);
    }

    public function test_canceling_a_partial_sale_invoice_keeps_schedules_untouched(): void {
        [$asset, $invoice, , $unposted] = $this->approvedAssetInvoice(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $this->assertNotSoftDeleted($unposted);

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $this->assertNotSoftDeleted($unposted);
        $this->assertFalse($asset->refresh()->isFullySold());
    }

    /** QA W5B-32: aset yang sudah habis difakturkan tidak bisa difakturkan lagi (jurnal pelepasan dobel). */
    public function test_a_fully_billed_asset_cannot_be_invoiced_again(): void {
        [$asset] = $this->approvedAssetInvoice();
        $second  = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);

        $this->expectException(ValidationException::class);
        app(SalesInvoiceService::class)->onApproved($second);
    }

    public function test_canceling_is_rejected_without_changing_data_while_an_approved_delivery_note_covers_the_asset(): void {
        [$asset, $invoice, , $unposted] = $this->approvedAssetInvoice();
        $deliveryNote                   = DeliveryNote::factory()->create(['submitted_at' => now(), 'canceled_at' => null]);
        DeliveryNoteItem::factory()->create([
            'delivery_note_id'   => $deliveryNote->id, 'item_id' => null, 'asset_id' => $asset->id,
            'referenceable_type' => null, 'referenceable_id' => null,
            'processed_at'       => now(),
        ]);
        $asset->refresh()->addSoldQuantity(1);

        try {
            app(SalesInvoiceService::class)->cancel($invoice->fresh());
            $this->fail('Pembatalan seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('asset', $e->errors());
        }

        $this->assertSoftDeleted($unposted);
        $this->assertEquals(FormStatus::POSTED, GlPostingStatus::where('referenceable_id', $invoice->items()->first()->id)->first()->status);
        $this->assertSame(1.0, (float) $asset->refresh()->sold_quantity);
    }

    /** Spec asset-cancel-and-purchase-return 3: faktur dibatalkan dulu, lalu pengirimannya. */
    public function test_an_order_line_invoice_is_canceled_before_its_delivery_note(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $unposted           = $this->unpostedSchedule($asset);
        $orderItem          = $this->salesOrderItemForBulkTest();
        $approveInvoice     = function () use ($asset, $orderItem): SalesInvoice {
            $invoice = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id]);
            app(SalesInvoiceService::class)->onApproved($invoice);

            return $invoice->fresh();
        };

        $invoice = $approveInvoice();
        $this->deliverAsset($asset, $orderItem);
        $asset->refresh()->addSoldQuantity(1);
        $orderItem->update(['delivered_quantity' => 1]);
        $note = DeliveryNoteItem::query()->where('asset_id', $asset->id)->sole()->deliveryNote;
        $note->forceFill(['status' => [FormStatus::DELIVERED], 'referenceable_id' => $orderItem->sales_order_id])->saveQuietly();

        try {
            app(DeliveryNoteService::class)->cancel($note->fresh());
            $this->fail('Pengiriman tidak boleh dibatalkan selagi fakturnya berlaku.');
        } catch (ValidationException $e) {
            $this->assertSame(__('inventory/deliveryNote.cancel_blocked_by_invoice', ['invoices' => $invoice->code]), $e->errors()['status'][0]);
        }

        app(SalesInvoiceService::class)->cancel($invoice);

        $this->assertSame(1.0, (float) $asset->refresh()->sold_quantity);
        $this->assertSoftDeleted($unposted);
        $orderItem->refresh();
        $this->assertSame([1.0, 0.0], [(float) $orderItem->delivered_quantity, (float) $orderItem->billed_quantity]);

        $replacement = $approveInvoice();
        $this->assertSame(0.0, (float) $replacement->items()->first()->resold_quantity);
        app(SalesInvoiceService::class)->cancel($replacement);

        app(DeliveryNoteService::class)->cancel($note->fresh());

        $this->assertSame(0.0, (float) $asset->refresh()->sold_quantity);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function missingAccounts(): array {
        return ['tanpa baris akun cabang' => [true], 'kolom laba rugi pelepasan kosong' => [false]];
    }

    /** QA RT35A-2: ditolak 422 yang menyebut kategori, tanpa jurnal. */
    #[DataProvider('missingAccounts')]
    public function test_approving_an_asset_invoice_without_category_accounts_is_refused(bool $dropRow): void {
        ['asset' => $asset] = $this->bookedAsset();
        $rows               = AssetCategoryAccount::query()->where('asset_category_id', $asset->asset_category_id);
        $dropRow ? $rows->delete() : $rows->update(['gain_loss_disposal_account_id' => null]);
        PostingProfileAccount::query()->where('role', AccountRole::GainLossDisposal->value)->delete();
        $invoice = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 700]);

        try {
            app(SalesInvoiceService::class)->onApproved($invoice);
            $this->fail('Harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($asset->assetCategory->category_name, $e->errors()['asset'][0]);
        }
        $this->assertSame(0, Journal::query()->where('source_id', $asset->id)->count());
    }

    #[DataProvider('missingAccounts')]
    public function test_submitting_an_asset_invoice_without_category_accounts_is_refused(bool $dropRow): void {
        ['asset' => $asset] = $this->bookedAsset();
        $rows               = AssetCategoryAccount::query()->where('asset_category_id', $asset->asset_category_id);
        $dropRow ? $rows->delete() : $rows->update(['gain_loss_disposal_account_id' => null]);
        PostingProfileAccount::query()->where('role', AccountRole::GainLossDisposal->value)->delete();
        $invoice = $this->makeSalesInvoice($this->receivable, $this->revenue, ['status' => [FormStatus::DRAFT], 'customer_id' => Customer::query()->create(['name' => 'Pembeli', 'is_disabled' => false])->id], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 700]);

        try {
            app(SalesInvoiceService::class)->submit($invoice);
            $this->fail('Harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($asset->assetCategory->category_name, $e->errors()['asset'][0]);
        }
        $this->assertContains(FormStatus::DRAFT, (array) $invoice->fresh()->status);
    }

    /** QA RT35A-3: retur aktif disebut nomornya, juga saat status faktur asal sudah membuat `canCancel` false. */
    public function test_canceling_an_invoice_with_an_active_return_names_the_return(): void {
        $invoice = $this->makeSalesInvoice($this->receivable, $this->revenue, ['status' => [FormStatus::PAID]]);
        $return  = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $invoice->id, 'status' => [FormStatus::RETURNED]]);
        $return->forceFill(['code' => 'CN-AKTIF'])->saveQuietly();
        $reflection = new ReflectionClass(SalesInvoiceController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('model')->setValue($controller, SalesInvoice::class);

        try {
            $controller->cancel($invoice->id);
            $this->fail('Harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(__('finances/returnAgainst.cancel_blocked_by_return', ['returns' => 'CN-AKTIF']), $e->errors()['status'][0]);
        }
    }

    private function salesOrderItemForBulkTest(): SalesOrderItem {
        return SalesOrderItem::create([
            'sales_order_id' => DeliveryNote::factory()->create()->referenceable_id,
            'item_id'        => ItemVariant::factory()->create()->id,
            'quantity'       => 1,
            'price'          => 0,
        ]);
    }

    private function deliverAsset(Asset $asset, ?SalesOrderItem $orderItem, float $quantity = 1): void {
        $deliveryNote = DeliveryNote::factory()->create(['submitted_at' => now(), 'canceled_at' => null]);
        DeliveryNoteItem::factory()->create([
            'delivery_note_id'   => $deliveryNote->id, 'item_id' => null, 'asset_id' => $asset->id,
            'referenceable_type' => $orderItem ? SalesOrderItem::class : null, 'referenceable_id' => $orderItem?->id,
            'quantity'           => $quantity, 'processed_at' => now(),
        ]);
    }

    /**
     * @return array{0: Asset, 1: SalesInvoice, 2: SalesInvoice, 3: SalesOrderItem, 4: SalesOrderItem}
     */
    private function bulkAssetSoldToTwoCustomers(bool $fromOrder = true): array {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $orderItemA         = $this->salesOrderItemForBulkTest();
        $orderItemB         = $this->salesOrderItemForBulkTest();
        $invoiceA           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $fromOrder ? $orderItemA->id : null]);
        $invoiceB           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $fromOrder ? $orderItemB->id : null]);
        app(SalesInvoiceService::class)->onApproved($invoiceA);
        app(SalesInvoiceService::class)->onApproved($invoiceB);

        return [$asset->refresh(), $invoiceA->fresh(), $invoiceB->fresh(), $orderItemA, $orderItemB];
    }

    public function test_an_order_line_invoice_can_be_canceled_while_its_delivery_note_stands(): void {
        [$asset, , $invoiceB, , $orderItemB] = $this->bulkAssetSoldToTwoCustomers();
        $this->deliverAsset($asset, $orderItemB);
        $asset->refresh()->addSoldQuantity(1);

        app(SalesInvoiceService::class)->cancel($invoiceB);

        $this->assertContains(FormStatus::CANCELED, (array) $invoiceB->fresh()->status);
        $this->assertSame(1.0, (float) $asset->refresh()->sold_quantity);
        $line = $invoiceB->items()->first();
        $this->assertEquals(FormStatus::SKIPPED, GlPostingStatus::where('referenceable_id', $line->id)->first()->status);
        $this->assertSame(0.0, (float) $orderItemB->refresh()->billed_quantity);
    }

    public function test_bulk_asset_free_delivery_blocks_only_when_quantity_covers_the_invoice_units(): void {
        [$asset, $invoiceA] = $this->bulkAssetSoldToTwoCustomers(fromOrder: false);
        $this->deliverAsset($asset, null, 1); // 1 <= 2 - 1: unit SI-A bisa saja belum terkirim

        app(SalesInvoiceService::class)->cancel($invoiceA);
        $this->assertContains(FormStatus::CANCELED, (array) $invoiceA->fresh()->status);

        [$asset2, $invoiceC] = $this->bulkAssetSoldToTwoCustomers(fromOrder: false);
        $this->deliverAsset($asset2, null, 2); // 2 > 2 - 1: sebagian unit SI-C pasti sudah terkirim

        $this->expectException(ValidationException::class);
        app(SalesInvoiceService::class)->cancel($invoiceC);
    }

    public function test_a_canceled_delivery_note_no_longer_blocks_the_invoice_cancel(): void {
        [$asset, $invoice] = $this->approvedAssetInvoice();
        $deliveryNote      = DeliveryNote::factory()->create(['submitted_at' => now(), 'canceled_at' => now()]);
        DeliveryNoteItem::factory()->create([
            'delivery_note_id'   => $deliveryNote->id, 'item_id' => null, 'asset_id' => $asset->id,
            'referenceable_type' => null, 'referenceable_id' => null,
            'processed_at'       => now(),
        ]);

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $this->assertEquals(FormStatus::SKIPPED, GlPostingStatus::where('referenceable_id', $invoice->items()->first()->id)->first()->status);
    }

    public function test_a_rejected_or_pending_delivery_note_does_not_block_the_invoice_cancel(): void {
        foreach (['rejected' => FormStatus::REJECTED, 'pending' => FormStatus::PENDING] as $label => $status) {
            [$asset, $invoice] = $this->approvedAssetInvoice();
            $deliveryNote      = DeliveryNote::factory()->create(['submitted_at' => now(), 'canceled_at' => null, 'status' => $status]);
            DeliveryNoteItem::factory()->create([
                'delivery_note_id'   => $deliveryNote->id, 'item_id' => null, 'asset_id' => $asset->id,
                'referenceable_type' => null, 'referenceable_id' => null, 'processed_at' => null,
            ]);

            app(SalesInvoiceService::class)->cancel($invoice->fresh());

            $this->assertContains(FormStatus::CANCELED, (array) $invoice->fresh()->status, $label);
        }
    }

    public function test_canceling_an_invoice_without_asset_lines_leaves_other_disposal_journals_untouched(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $line               = $this->sell($asset, 700);
        $other              = $this->makeSalesInvoice($this->receivable, $this->revenue, [], []);

        app(SalesInvoiceService::class)->cancel($other->fresh());

        $this->assertArrayHasKey("disposal:{$line->id}", $this->journalSignature($asset));
    }

    public function test_combined_with_the_sales_invoice_journal_the_result_is_the_standard_disposal_form(): void {
        $net = $this->approveAndNetBalances(['price' => 7000, 'tax_rate' => 0]);

        // Piutang tepat harga jual (tidak ganda), pendapatan saling meniadakan, nilai buku keluar, untung 1.000 di kredit.
        $this->assertSame(['1200' => 7000.0, '1500' => -10000.0, '1590' => 4000.0, '4100' => 0.0, '7100' => -1000.0], $net);
        $this->assertSame(0.0, array_sum($net));
        $this->assertSame(2, Journal::query()->count());
    }

    public function test_combined_with_a_taxed_sales_invoice_leaves_only_the_tax_in_revenue(): void {
        // Harga 7.200: DPP baris 6.600 (basic x 11/12), pajak 10% = 660.
        $net = $this->approveAndNetBalances(['price' => 7200, 'tax_rate' => 10]);

        // F-03: pajak masih menyatu di pendapatan sampai Fase 3, jadi sisa pendapatan = pajak (660) di kredit; piutang
        // menanggung harga jual + pajak (7.860). Untung 1.200 = 7.200 + 4.000 - 10.000 (pajak tidak ikut hasil penjualan).
        $this->assertSame(['1200' => 7860.0, '1500' => -10000.0, '1590' => 4000.0, '4100' => -660.0, '7100' => -1200.0], $net);
        $this->assertSame(0.0, array_sum($net));
    }

    public function test_combined_with_discount_split_active_returns_both_revenue_and_discount_to_zero(): void {
        app(SettingsService::class)->update(FinanceSetting::class, [FinanceSetting::DISCOUNT_SPLIT_COLUMNS[PostingDocumentType::SalesInvoice->value] => '2020-01-01']);

        $net = $this->approveAndNetBalances(['price' => 7000, 'tax_rate' => 0, 'discount_amount' => 500]);

        // SI: Dr piutang 6.500, Dr diskon 500, Cr pendapatan 7.000; pelepasan membalik kotor: pendapatan dan diskon nol.
        $this->assertSame(['1200' => 6500.0, '1500' => -10000.0, '1590' => 4000.0, '4100' => 0.0, '4900' => 0.0, '7100' => -500.0], $net);
        $this->assertSame(0.0, array_sum($net));
    }

    public function test_disposal_form_follows_the_invoice_approval_date_not_the_job_run_date(): void {
        // Cutover hari ini; SI disetujui kemarin (jurnal bersih, sebelum cutover) tetapi job pelepasan baru berjalan hari
        // ini: pelepasan harus tetap bersih agar pendapatan dan diskon baris aset kembali nol.
        app(SettingsService::class)->update(FinanceSetting::class, [FinanceSetting::DISCOUNT_SPLIT_COLUMNS[PostingDocumentType::SalesInvoice->value] => app(FiscalPeriodService::class)->businessDay(now())]);
        ['asset' => $asset] = $this->bookedAsset();

        $line = $this->sell($asset, 700, 1, ['discount_amount' => 100], now()->subDay());

        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [400.0, 0.0],
            '4100' => [600.0, 0.0],
        ], $this->disposalLines($asset, $line));
    }

    public function test_disposal_form_is_split_when_the_invoice_was_approved_after_cutover(): void {
        // Kebalikannya: SI disetujui hari ini (setelah cutover kemarin) sehingga jurnalnya bentuk kotor.
        app(SettingsService::class)->update(FinanceSetting::class, [FinanceSetting::DISCOUNT_SPLIT_COLUMNS[PostingDocumentType::SalesInvoice->value] => app(FiscalPeriodService::class)->businessDay(now()->subDay())]);
        ['asset' => $asset] = $this->bookedAsset();

        $line = $this->sell($asset, 700, 1, ['discount_amount' => 100], now());

        $this->assertSame([
            '1500' => [0.0, 1000.0],
            '1590' => [400.0, 0.0],
            '4100' => [700.0, 0.0],
            '4900' => [0.0, 100.0],
        ], $this->disposalLines($asset, $line));
    }

    // ---- Retur membalik pelepasan (keputusan pemilik produk 31 Desember 2026) -------------------------------------

    private function returnLine(Asset $asset, SalesInvoiceItem $origin, float $price, float $quantity = 1): SalesInvoiceItem {
        $return = SalesInvoice::factory()->create(['return_against_id' => $origin->sales_invoice_id]);

        return $this->sell($asset, $price, $quantity, ['sales_invoice_id' => $return->id, 'return_against_item_id' => $origin->id]);
    }

    public function test_a_return_posts_the_disposal_with_swapped_sides_at_the_return_price(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $origin             = $this->sell($asset, 700);

        $line = $this->returnLine($asset, $origin, 500);

        $this->assertSame([
            '1500' => [1000.0, 0.0],
            '1590' => [0.0, 400.0],
            '4100' => [0.0, 500.0],
            '7100' => [0.0, 100.0],
        ], $this->disposalLines($asset, $line));
        $this->assertPostingStatus($line, 'posted');
        $this->assertSame(0.0, $asset->refresh()->postedDisposalQuantity());
    }

    public function test_a_partial_bulk_return_reverses_the_returned_share_of_cost(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $origin             = $this->sell($asset, 1400, 2);

        $line = $this->returnLine($asset, $origin, 700);

        $this->assertSame([500.0, 0.0], $this->disposalLines($asset, $line)['1500']);
        $this->assertSame(1.0, $asset->refresh()->postedDisposalQuantity());
    }

    public function test_a_return_waits_for_the_original_disposal_to_be_posted(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $origin             = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 700]);

        $this->expectException(LogicException::class);
        $this->returnLine($asset, $origin, 700);
    }

    /**
     * @return array{0: Asset, 1: SalesInvoice, 2: SalesInvoice, 3: DeliveryNoteItem, 4: SalesOrderItem}
     */
    private function approvedDeliveredReturn(): array {
        ['asset' => $asset] = $this->bookedAsset();
        $orderItem          = $this->salesOrderItemForBulkTest();
        $line               = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id];
        $original           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $line);
        app(SalesInvoiceService::class)->onApproved($original);
        // Retur memakai pihak faktur asal (kosong di keduanya) dan pajak baris yang sama.
        $this->deliverAsset($asset, $orderItem);
        $asset->refresh()->addSoldQuantity(1);

        $return = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$line, 'return_against_item_id' => $original->items()->sole()->id]);
        app(SalesInvoiceService::class)->onApproved($return);

        return [$asset->refresh(), $original->fresh(), $return->fresh(), DeliveryNoteItem::query()->where('asset_id', $asset->id)->sole(), $orderItem];
    }

    public function test_a_return_frees_the_asset_and_canceling_it_sells_the_asset_again(): void {
        [$asset, $original, $return, $delivered] = $this->approvedDeliveredReturn();
        $this->assertSame([0.0, 1.0], [(float) $asset->sold_quantity, (float) $delivered->returned_quantity]);
        $this->assertContains(FormStatus::ACTIVE, $asset->status);

        try {
            app(SalesInvoiceService::class)->cancel($original);
            $this->fail('Faktur dengan retur aktif tidak boleh dibatalkan.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        app(SalesInvoiceService::class)->cancel($return);

        $this->assertSame([1.0, 0.0], [(float) $asset->fresh()->sold_quantity, (float) $delivered->fresh()->returned_quantity]);
        $this->assertContains(FormStatus::SOLD, $asset->fresh()->status);
        $this->assertSame(1.0, $asset->fresh()->postedDisposalQuantity());
        $this->assertEquals(FormStatus::SKIPPED, GlPostingStatus::where('referenceable_id', $return->items()->sole()->id)->first()->status);
    }

    public function test_a_returned_asset_can_be_billed_again_and_then_the_return_cannot_be_canceled(): void {
        [$asset, , $return] = $this->approvedDeliveredReturn();
        $again              = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        app(SalesInvoiceService::class)->onApproved($again);
        $this->assertSame(1.0, $asset->fresh()->postedDisposalQuantity());

        $this->expectException(ValidationException::class);
        app(SalesInvoiceService::class)->cancel($return);
    }

    public function test_a_discounted_return_nets_revenue_and_discount_to_zero(): void {
        app(SettingsService::class)->update(FinanceSetting::class, [FinanceSetting::DISCOUNT_SPLIT_COLUMNS[PostingDocumentType::SalesInvoice->value] => '2020-01-01']);
        ['asset' => $asset] = $this->bookedAsset(['gross_purchase_amount' => 10000, 'opening_accumulated_depreciation' => 4000]);
        $row                = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $this->salesOrderItemForBulkTest()->id, 'price' => 7000, 'tax_rate' => 0, 'discount_amount' => 500];
        $original           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        $return = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]);
        app(SalesInvoiceService::class)->onApproved($return);

        $net = GeneralLedger::query()->get()->groupBy('account_id')->map(fn ($rows) => round((float) $rows->sum('debit') - (float) $rows->sum('credit'), 2));

        $this->assertSame([], $net->filter(fn ($value) => $value !== 0.0)->all());
    }

    public function test_canceling_a_return_is_refused_once_the_undelivered_asset_is_scrapped(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $row                = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $this->salesOrderItemForBulkTest()->id];
        $original           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        $return = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]);
        app(SalesInvoiceService::class)->onApproved($return);
        $asset->forceFill(['status' => [FormStatus::SCRAPPED]])->saveQuietly();

        $this->expectException(ValidationException::class);
        app(SalesInvoiceService::class)->cancel($return->fresh());
    }

    public function test_a_canceled_return_posts_nothing(): void {
        // Harga perolehan 0: jalur tanpa jurnal, yang tidak melewati penjaga dokumen batal di gateway.
        ['asset' => $asset] = $this->bookedAsset(['gross_purchase_amount' => 0, 'opening_accumulated_depreciation' => 0]);
        $origin             = $this->sell($asset, 700);
        $this->assertPostingStatus($origin, 'posted');
        $return = SalesInvoice::factory()->create(['return_against_id' => $origin->sales_invoice_id, 'status' => [FormStatus::CANCELED]]);

        $line = $this->sell($asset, 700, 1, ['sales_invoice_id' => $return->id, 'return_against_item_id' => $origin->id]);

        $this->assertPostingStatus($line, 'skipped');
        $this->assertSame(1.0, $asset->refresh()->postedDisposalQuantity());
    }

    public function test_an_invoice_posted_before_the_return_stays_bound_to_the_delivery(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $orderItem          = $this->salesOrderItemForBulkTest();
        $orderItem->update(['quantity' => 2]);
        $row    = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id];
        $first  = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        $second = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($first);
        app(SalesInvoiceService::class)->onApproved($second);
        $this->deliverAsset($asset, $orderItem, 2);
        $asset->refresh()->addSoldQuantity(2);
        app(SalesInvoiceService::class)->onApproved($this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $first->id], [...$row, 'return_against_item_id' => $first->items()->sole()->id]));

        app(SalesInvoiceService::class)->cancel($second->fresh());

        $this->assertDeliveredUnitUnbilled($asset, $second);
    }

    /** Batal faktur atas unit yang masih terkirim (spec asset-cancel-and-purchase-return 3.1): DN tetap memegang unitnya. */
    private function assertDeliveredUnitUnbilled(Asset $asset, SalesInvoice $invoice): void {
        $line = $invoice->items()->sole();
        $this->assertContains(FormStatus::CANCELED, $invoice->fresh()->status);
        $this->assertSame(1.0, (float) $asset->fresh()->sold_quantity);
        $this->assertSame(1.0, (float) DeliveryNoteItem::query()->where('asset_id', $asset->id)->sum('returned_quantity'));
        $this->assertSame(0.0, $line->resold_quantity);
        $this->assertSame(0.0, $asset->fresh()->postedDisposalQuantity());
        // Bukan `assertPostingStatus`: pelepasannya pernah diposting, jadi `posted_at` tetap terisi.
        $this->assertSame('skipped', GlPostingStatus::where('referenceable_type', $line::class)->where('referenceable_id', $line->id)->sole()->status->value);
        $journals = Journal::query()->withoutGlobalScopes()->where('posting_key', "{$asset->getMorphClass()}:{$asset->id}:disposal:{$line->id}")->get();
        $this->assertSame([JournalStatus::Voided->value], $journals->pluck('status')->map(fn ($status) => $status instanceof JournalStatus ? $status->value : $status)->all());
    }

    /** DN dibatalkan lebih dulu membiarkan status terjual selama jurnal pelepasan berlaku; batal faktur memulihkannya. */
    public function test_canceling_the_delivery_first_and_then_the_invoice_restores_a_sold_asset(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $schedule           = $this->unpostedSchedule($asset);
        $invoice            = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        app(SalesInvoiceService::class)->onApproved($invoice);
        // Delivery Note menjual lalu dibatalkan.
        $asset->refresh()->addSoldQuantity(1);
        $asset->refresh()->reduceSoldQuantity(1);
        $this->assertContains(FormStatus::SOLD, $asset->fresh()->status);

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $asset = $asset->fresh();
        $this->assertSame([FormStatus::ACTIVE], array_values($asset->status));
        $this->assertSame(0.0, (float) $asset->sold_quantity);
        $this->assertNull($asset->disposal_date);
        $this->assertNotSoftDeleted($schedule);
    }

    /** Satu unit kirimannya dibatalkan, faktur atas dua unit dibatalkan: unit yang masih terkirim tetap terjual. */
    public function test_canceling_the_invoice_keeps_a_partially_delivered_asset_partially_sold(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $schedule           = $this->unpostedSchedule($asset);
        $invoice            = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 2]);
        app(SalesInvoiceService::class)->onApproved($invoice);
        $asset->refresh()->addSoldQuantity(1);
        $asset->refresh()->addSoldQuantity(1);
        $asset->refresh()->reduceSoldQuantity(1);
        // Kolom cabang DN dibuat saat runtime; pembatalan menyaringnya bagi pengguna terbatas.
        DeliveryNote::initPermissions();
        // Cabang lokasi aset pindah; pengguna dibatasi ke cabang faktur, jadi scope cabang berlaku.
        $asset->fresh()->forceFill(['branch_id' => Branch::factory()->create()->id])->saveQuietly();
        $invoice->forceFill(['branch_id' => $this->branch->id])->saveQuietly();
        $this->useUnaffiliatedUser();
        $this->user->branches()->attach($this->branch->id);
        session(['currentBranch' => $this->branch->id]);
        $this->assertNull(Asset::find($asset->id));

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $asset = Asset::withoutGlobalScope('branch')->findOrFail($asset->id);
        $this->assertContains(FormStatus::PARTIALLY_SOLD, $asset->status);
        $this->assertNotContains(FormStatus::SOLD, $asset->status);
        $this->assertSame(1.0, (float) $asset->sold_quantity);
        $this->assertNotSoftDeleted($schedule);
    }

    /** Sisa unit disewa: status `sold` dan tanggal pelepasannya sah, tidak diubah batal faktur. */
    public function test_canceling_the_invoice_leaves_a_sold_asset_whose_other_unit_is_rented(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $invoice            = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1]);
        app(SalesInvoiceService::class)->onApproved($invoice);
        $asset->refresh()->addRentedQuantity(1);
        $asset->refresh()->addSoldQuantity(1);
        $disposedAt = $asset->fresh()->disposal_date;

        app(SalesInvoiceService::class)->cancel($invoice->fresh());

        $this->assertContains(FormStatus::SOLD, $asset->fresh()->status);
        $this->assertEquals($disposedAt, $asset->fresh()->disposal_date);
    }

    public function test_a_return_restores_depreciation_and_canceling_it_reverses_the_caught_up_months(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $missed             = $this->unpostedSchedule($asset);
        $row                = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $this->salesOrderItemForBulkTest()->id];
        $original           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        $this->assertSoftDeleted($missed);
        $returnOf = fn (): SalesInvoice => $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]);

        foreach (['retur pertama', 'retur kedua'] as $round) {
            $return = $returnOf();
            app(SalesInvoiceService::class)->onApproved($return);
            $this->artisan('assets:post-depreciation')->assertSuccessful();
            $this->assertSame(500.0, $asset->fresh()->accumulatedDepreciation(), $round);

            app(SalesInvoiceService::class)->cancel($return->fresh());
            $this->assertSame(400.0, $asset->fresh()->accumulatedDepreciation(), $round);
            $this->assertSame(0, $asset->depreciationSchedules()->count(), $round);
        }
    }

    public function test_an_order_line_can_be_billed_again_after_its_delivered_asset_was_returned(): void {
        [$asset, , $return, $delivered, $orderItem] = $this->approvedDeliveredReturn();
        $second                                     = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id]);
        $state                                      = fn (): array => [(float) $asset->fresh()->sold_quantity, (float) $delivered->fresh()->returned_quantity];

        app(SalesInvoiceService::class)->onApproved($second);
        $this->assertSame([1.0, 0.0], $state());
        $this->assertContains(FormStatus::SOLD, $asset->fresh()->status);

        app(SalesInvoiceService::class)->cancel($second->fresh());
        $this->assertSame([0.0, 1.0], $state());

        app(SalesInvoiceService::class)->cancel($return->fresh());
        $this->assertSame([1.0, 0.0], $state());
    }

    public function test_billing_the_unit_still_with_the_customer_does_not_resell_the_returned_one(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $orderItem          = $this->salesOrderItemForBulkTest();
        $orderItem->update(['quantity' => 2]);
        $row      = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id];
        $invoice  = fn (): SalesInvoice => $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        $original = $invoice();
        app(SalesInvoiceService::class)->onApproved($original);
        $this->deliverAsset($asset, $orderItem, 2);
        $asset->refresh()->addSoldQuantity(2);
        app(SalesInvoiceService::class)->onApproved($this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]));
        $state = fn (): array => [(float) $asset->fresh()->sold_quantity, (float) DeliveryNoteItem::query()->where('asset_id', $asset->id)->sum('returned_quantity')];
        // Unit yang kembali sedang disewakan: tagihan untuk unit di pelanggan tetap sah.
        $asset->refresh()->addRentedQuantity(1);

        $second = $invoice();
        app(SalesInvoiceService::class)->onApproved($second);
        $this->assertSame(0.0, $second->items()->sole()->resold_quantity);
        $this->assertSame([1.0, 1.0], $state());
        app(SalesInvoiceService::class)->cancel($second->fresh());
        $this->assertDeliveredUnitUnbilled($asset, $second);
        // Unit di pelanggan bisa ditagih lagi.
        $replacement = $invoice();
        app(SalesInvoiceService::class)->onApproved($replacement);
        $this->assertSame(0.0, $replacement->items()->sole()->resold_quantity);
        $this->assertSame([1.0, 1.0], $state());

        $third = $invoice();
        try {
            app(SalesInvoiceService::class)->onApproved($third);
            $this->fail('Unit teretur yang disewakan tidak boleh ditagih ulang.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('items', $e->errors());
        }
        $asset->refresh()->removeRentedQuantity(1);
        app(SalesInvoiceService::class)->onApproved($third->fresh());
        $this->assertSame([2.0, 0.0], $state());

        app(SalesInvoiceService::class)->cancel($third->fresh());
        $this->assertSame([1.0, 1.0], $state());
    }

    public function test_canceling_a_rebilled_invoice_before_its_job_runs_releases_the_reservation(): void {
        [$asset, , , $delivered, $orderItem] = $this->approvedDeliveredReturn();
        Event::fake([AssetSoldViaInvoice::class]);
        $second = $this->makeSalesInvoice($this->receivable, $this->revenue, [], ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id]);
        $state  = fn (): array => [(float) $asset->fresh()->sold_quantity, (float) $delivered->fresh()->returned_quantity];

        app(SalesInvoiceService::class)->onApproved($second);
        $this->assertSame([1.0, 0.0], $state());

        app(SalesInvoiceService::class)->cancel($second->fresh());
        $this->assertSame([0.0, 1.0], $state());
    }

    public function test_a_second_delivery_within_tolerance_does_not_block_the_next_invoice(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $orderItem          = $this->salesOrderItemForBulkTest();
        $row                = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id];
        $original           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        $this->deliverAsset($asset, $orderItem);
        $asset->refresh()->addSoldQuantity(1);
        app(SalesInvoiceService::class)->onApproved($this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]));
        $this->deliverAsset($asset, $orderItem);
        $asset->refresh()->addSoldQuantity(1);

        $second = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($second);

        $this->assertSame(0.0, $second->items()->sole()->resold_quantity);
        $this->assertSame(1.0, (float) $asset->fresh()->sold_quantity);
    }

    public function test_canceling_a_return_is_refused_with_a_message_when_the_period_is_closed(): void {
        $this->travelTo(now()->setDate(now()->year + 1, 6, 15)->setTime(5, 0));
        ['asset' => $asset] = $this->bookedAsset();
        $this->unpostedSchedule($asset);
        $row      = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $this->salesOrderItemForBulkTest()->id];
        $original = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        $return = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]);
        app(SalesInvoiceService::class)->onApproved($return);
        foreach (array_unique([now()->subDay()->year, now()->year]) as $year) {
            app(FiscalPeriodService::class)->generateYear($year);
        }
        $this->artisan('assets:post-depreciation')->assertSuccessful();
        app(FiscalPeriodService::class)->resolve(now())
            // Soft closed: lolos penjaga void (`JournalVoidGuard`), tetapi jurnal balik penyusutan ditolak.
            ->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $this->switchPeriodEnforcement();

        try {
            app(SalesInvoiceService::class)->cancel($return->fresh());
            $this->fail('Batal retur pada periode tertutup harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('date', $e->errors());
        }

        $this->assertNotContains(FormStatus::CANCELED, (array) $return->fresh()->status);
        $this->assertSame(500.0, $asset->fresh()->accumulatedDepreciation());
    }

    public function test_an_unposted_return_blocks_the_next_invoice_until_it_is_posted(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $orderItem          = $this->salesOrderItemForBulkTest();
        $row                = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id];
        $original           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        $this->deliverAsset($asset, $orderItem);
        $asset->refresh()->addSoldQuantity(1);
        Event::fake([AssetSoldViaInvoice::class]);
        $return = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]);
        app(SalesInvoiceService::class)->onApproved($return);
        $returnLine = $return->items()->sole();
        $second     = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        $refused    = function () use ($second): void {
            try {
                app(SalesInvoiceService::class)->onApproved($second->fresh());
                $this->fail('Faktur tidak boleh disetujui selama retur belum terposting.');
            } catch (ValidationException $e) {
                $this->assertSame([__('finances/salesInvoice.validation.asset_return_not_posted')], $e->errors()['items']);
            }
        };

        $refused(); // antre
        GlPostingStatus::where('referenceable_id', $returnLine->id)->sole()->update(['status' => FormStatus::FAILED]);
        $refused(); // gagal

        (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($returnLine->fresh()));
        app(SalesInvoiceService::class)->onApproved($second->fresh());
        $this->assertSame(1.0, $second->items()->sole()->resold_quantity);
        $this->assertSame(1.0, (float) $asset->fresh()->sold_quantity);
    }

    public function test_a_canceled_unposted_return_does_not_block_the_next_invoice(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $orderItem          = $this->salesOrderItemForBulkTest();
        $orderItem->update(['quantity' => 2]);
        $row      = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id];
        $original = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        Event::fake([AssetSoldViaInvoice::class]);
        $return = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]);
        app(SalesInvoiceService::class)->onApproved($return);
        app(SalesInvoiceService::class)->cancel($return->fresh());

        $second = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($second);

        $this->assertSame(0.0, $second->items()->sole()->resold_quantity);
    }

    public function test_a_lost_queued_return_job_can_be_retried_from_posting_status(): void {
        ['asset' => $asset] = $this->bookedAsset();
        $row                = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $this->salesOrderItemForBulkTest()->id];
        $original           = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        $return  = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $original->items()->sole()->id]);
        $execute = function (string $mode): void {
            app(SettingsService::class)->updateInternal(FinanceSetting::class, ['posting_executions' => array_fill_keys(PostingDocumentType::values(), $mode)]);
            PostingExecutionResolver::forget();
        };
        $execute('queue');
        Queue::fake(); // job tidak pernah jalan
        app(SalesInvoiceService::class)->onApproved($return);

        $status = GlPostingStatus::where('referenceable_id', $return->items()->sole()->id)->sole();
        $this->assertSame(FormStatus::PENDING, $status->status);
        $this->assertTrue($status->canRetry);

        $execute('inline');
        (new ReflectionClass(GlPostingStatusController::class))->newInstanceWithoutConstructor()->retry($status);

        $this->assertSame(FormStatus::POSTED, $status->fresh()->status);
        $this->assertSame(0.0, $asset->fresh()->postedDisposalQuantity());
        // Tujuan temuannya: faktur berikutnya atas baris SO yang sama tidak lagi tertahan.
        app(SalesInvoiceService::class)->onApproved($this->makeSalesInvoice($this->receivable, $this->revenue, [], $row));
    }

    public function test_a_skipped_return_does_not_block_the_next_invoice(): void {
        ['asset' => $asset] = $this->bookedAsset(['allow_bulk_quantity' => true, 'asset_quantity' => 2]);
        $orderItem          = $this->salesOrderItemForBulkTest();
        $orderItem->update(['quantity' => 2]);
        $row      = ['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'sales_order_item_id' => $orderItem->id];
        $original = $this->makeSalesInvoice($this->receivable, $this->revenue, [], $row);
        app(SalesInvoiceService::class)->onApproved($original);
        // Baris asal tanpa pelepasan: retur atasnya berakhir `skipped`, tidak batal, tanpa `processed_at`.
        $originLine = $original->items()->sole();
        GlPostingStatus::where('referenceable_id', $originLine->id)->sole()->update(['status' => FormStatus::SKIPPED]);
        $return = $this->makeSalesInvoice($this->receivable, $this->revenue, ['return_against_id' => $original->id], [...$row, 'return_against_item_id' => $originLine->id]);
        app(SalesInvoiceService::class)->onApproved($return);
        $returnLine = $return->items()->sole();
        $this->assertNull($returnLine->processed_at);
        $this->assertPostingStatus($returnLine, 'skipped');

        app(SalesInvoiceService::class)->onApproved($this->makeSalesInvoice($this->receivable, $this->revenue, [], $row));
    }
}
