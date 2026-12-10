<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Listeners\Asset\Rental\PostAssetDisposalGainLoss;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetLocation;
use App\Models\Core\Branch;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\Warehouse;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Closing\Checks\BalanceProjectionCheck;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\Branch\DocumentBranchReader;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalBranchBackfillLog;
use App\Services\Finances\Ledger\JournalBranchBackfillService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\PostsAutomaticJournals;
use Tests\TestCase;

/**
 * Backfill cabang jurnal lama (Finance G1b, Task 6; Requirement 5, 6, 11.4). Jurnal "lama" dibuat lewat `JournalService`
 * tanpa cabang (persis data sebelum G1b) dengan dokumen sumber sungguhan, atau lewat posting otomatis yang cabangnya
 * dikosongkan dengan query builder.
 */
class JournalBranchBackfillTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, EnablesEnginePosting, PostsAutomaticJournals, RefreshDatabase;

    private Account $cash;
    private Account $revenue;
    private Branch $other;

    /** @var array<string, mixed>|null */
    private ?array $inventory = null;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([...self::automaticJournalModels(), FiscalYear::class, FiscalPeriod::class]);
        $this->cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        $this->other   = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
        app(FiscalPeriodService::class)->generateYear(2026);
    }

    private function service(): JournalBranchBackfillService {
        return app(JournalBranchBackfillService::class);
    }

    private function invoice(?string $branchId): SalesInvoice {
        return SalesInvoice::create(['date' => now(), 'amount' => 100, 'status' => [FormStatus::UNPAID], 'branch_id' => $branchId, 'code' => 'SI-' . Str::upper(Str::random(8))]);
    }

    /**
     * Jurnal dua baris. Tanpa `branch` = jurnal lama tanpa cabang.
     *
     * @param  list<JournalLineDraft>|null  $lines
     */
    private function legacy(?string $type, ?string $id, string $date = '2026-11-05 10:00:00', ?string $branch = null, ?array $lines = null, bool $revaluation = false, bool $closing = false, ?string $key = null): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse($date, 'UTC'),
            $lines ?? [
                new JournalLineDraft($this->cash->id, 1000, 0, againstAccountId: $this->revenue->id),
                new JournalLineDraft($this->revenue->id, 0, 1000, againstAccountId: $this->cash->id),
            ],
            postingKey: $key,
            branchId: $branch,
            sourceType: $type,
            sourceId: $id,
            isRevaluation: $revaluation,
            isClosing: $closing,
        ));
    }

    private function invoiceJournal(?string $branchId, string $date = '2026-11-05 10:00:00'): Journal {
        return $this->legacy(SalesInvoice::class, (string) $this->invoice($branchId)->id, $date);
    }

    /**
     * @return array{header: string|null, lines: list<string|null>}
     */
    private function branchesOf(Journal $journal): array {
        return [
            'header' => DB::table('journals')->where('id', $journal->id)->value('branch_id'),
            'lines'  => DB::table('general_ledgers')->where('journal_id', $journal->id)->orderBy('line_no')->pluck('branch_id')->all(),
        ];
    }

    private function assertAllBranch(?string $expected, Journal $journal): void {
        $this->assertSame(['header' => $expected, 'lines' => [$expected, $expected]], $this->branchesOf($journal));
    }

    /**
     * @return array{journals: list<array<string, mixed>>, lines: list<array<string, mixed>>}
     */
    private function snapshot(): array {
        return [
            'journals' => DB::table('journals')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            'lines'    => DB::table('general_ledgers')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ];
    }

    /**
     * @param  array{journals: list<array<string, mixed>>, lines: list<array<string, mixed>>}  $snapshot
     * @return array{journals: list<array<string, mixed>>, lines: list<array<string, mixed>>}
     */
    private function withoutBranchColumns(array $snapshot): array {
        $strip = fn (array $rows): array => array_map(fn (array $row): array => array_diff_key($row, ['branch_id' => 1, 'updated_at' => 1]), $rows);

        return ['journals' => $strip($snapshot['journals']), 'lines' => $strip($snapshot['lines'])];
    }

    private function recordProjection(): void {
        app(BalanceProjectionStatus::class)->record(false, 0, [], app(FiscalPeriodService::class)->companyTimezone());
    }

    private function companyTimezone(string $timezone): void {
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => $timezone]);
    }

    /**
     * @return array<string, int>
     */
    private function emptyUnresolved(): array {
        return array_fill_keys(['document_missing', 'document_without_branch', 'not_company_branch', 'asset_without_location', 'asset_history_unclear', 'mixed_warehouses', 'manual_without_source', 'closing', 'revaluation', 'unknown_source'], 0);
    }

    // ---- Pengisian dasar ----

    public function test_it_fills_header_and_lines_from_the_document_branch_and_writes_the_log(): void {
        $main  = $this->invoiceJournal($this->branch->id);
        $other = $this->invoiceJournal($this->other->id);

        $report = $this->service()->run();

        $this->assertAllBranch($this->branch->id, $main);
        $this->assertAllBranch($this->other->id, $other);
        $this->assertFalse($report['dry_run']);
        $this->assertSame(2, $report['examined']);
        $this->assertSame(2, $report['filled_journals']);
        $this->assertSame(4, $report['filled_lines']);
        $this->assertSame([SalesInvoice::class => 2], $report['filled_by_source']);
        $this->assertSame([SalesInvoice::class => 4], $report['filled_lines_by_source']);
        $this->assertSame($this->emptyUnresolved(), $report['unresolved']);
        $this->assertSame(0, $report['unresolved_total']);
        $this->assertSame(0, $report['lines_without_journal']);
        $this->assertFalse($report['limit_reached']);

        $this->assertNotNull($report['log_path']);
        $entries = array_map(fn (string $line): array => json_decode($line, true), file($report['log_path'], FILE_IGNORE_NEW_LINES));
        $logged  = array_values(array_filter($entries, fn (array $entry): bool => isset($entry['id'])));
        $this->assertEqualsCanonicalizing([$main->id, $other->id], array_column($logged, 'id'));
        $this->assertSame([2, 2], array_column($logged, 'lines'));
        $this->assertContains(['committed_chunk' => 1], $entries);
        $this->assertStringNotContainsString($this->branch->name, (string) file_get_contents($report['log_path']), 'Log hanya memuat id.');
    }

    public function test_a_dry_run_writes_nothing_and_reports_what_a_real_run_does(): void {
        $this->invoiceJournal($this->branch->id);
        $this->invoiceJournal($this->other->id);
        $this->legacy(null, null);
        $this->recordProjection();
        $before = $this->snapshot();

        $dry = $this->service()->run(dryRun: true);

        $this->assertSame($before, $this->snapshot());
        $this->assertNull($dry['log_path']);
        $this->assertTrue($dry['dry_run']);
        $this->assertNotNull(app(BalanceProjectionStatus::class)->current(), 'Dry-run tidak menghapus status proyeksi.');
        $this->assertSame([], glob($this->backfillLogDirectory . DIRECTORY_SEPARATOR . 'backfill-journal-branches-*') ?: []);

        $real = $this->service()->run();

        $this->assertSame(array_diff_key($real, ['dry_run' => 1, 'log_path' => 1]), array_diff_key($dry, ['dry_run' => 1, 'log_path' => 1]));
        $this->assertSame(2, $dry['filled_journals']);
        $this->assertSame(1, $dry['unresolved']['manual_without_source']);
    }

    public function test_a_second_run_changes_nothing(): void {
        $this->invoiceJournal($this->branch->id);
        $this->invoiceJournal($this->other->id);
        $this->service()->run();
        $after = $this->snapshot();

        $second = $this->service()->run();

        $this->assertSame(0, $second['filled_journals']);
        $this->assertSame(0, $second['filled_lines']);
        $this->assertSame(2, $second['already_assigned']);
        $this->assertNull($second['log_path']);
        $this->assertSame($after, $this->snapshot(), 'Jalan kedua tidak mengubah baris mana pun, termasuk updated_at.');
    }

    public function test_an_existing_branch_is_never_overwritten(): void {
        $invoice = $this->invoice($this->branch->id);
        $kept    = $this->legacy(SalesInvoice::class, (string) $invoice->id, branch: $this->other->id);

        $report = $this->service()->run();

        $this->assertAllBranch($this->other->id, $kept);
        $this->assertSame(1, $report['already_assigned']);
        $this->assertSame(0, $report['filled_journals']);
        $this->assertSame(0, $report['inconsistent']);
    }

    public function test_only_branch_and_updated_at_change_and_debit_credit_stay(): void {
        $this->invoiceJournal($this->branch->id);
        $this->invoiceJournal($this->other->id);
        $before = $this->snapshot();

        $this->travel(5)->minutes();
        $this->service()->run();
        $this->travelBack();
        $after = $this->snapshot();

        $this->assertSame($this->withoutBranchColumns($before), $this->withoutBranchColumns($after));
        foreach ($after['journals'] as $index => $row) {
            $this->assertNotNull($row['branch_id']);
            $this->assertNotSame($before['journals'][$index]['updated_at'], $row['updated_at']);
        }
        foreach ($after['lines'] as $row) {
            $this->assertNotNull($row['branch_id']);
        }
    }

    public function test_soft_deleted_lines_are_filled_too(): void {
        $journal = $this->invoiceJournal($this->other->id);
        $deleted = DB::table('general_ledgers')->where('journal_id', $journal->id)->orderBy('line_no')->value('id');
        DB::table('general_ledgers')->where('id', $deleted)->update(['deleted_at' => now()]);

        $report = $this->service()->run();

        $this->assertSame(2, $report['filled_lines']);
        $this->assertSame($this->other->id, DB::table('general_ledgers')->where('id', $deleted)->value('branch_id'));
        $this->assertAllBranch($this->other->id, $journal);
    }

    public function test_voided_and_reversed_journals_are_included(): void {
        $voided = $this->invoiceJournal($this->other->id);
        DB::table('journals')->where('id', $voided->id)->update(['status' => 'voided']);

        $report = $this->service()->run();

        $this->assertSame(1, $report['filled_journals']);
        $this->assertAllBranch($this->other->id, $voided);
    }

    public function test_inconsistent_journals_are_skipped_and_reported(): void {
        // Header terisi tetapi satu barisnya kosong.
        $partial = $this->legacy(SalesInvoice::class, (string) $this->invoice($this->branch->id)->id, branch: $this->other->id);
        DB::table('general_ledgers')->where('journal_id', $partial->id)->where('line_no', 1)->update(['branch_id' => null]);
        // Header kosong tetapi satu barisnya bercabang.
        $orphan = $this->invoiceJournal($this->branch->id);
        DB::table('general_ledgers')->where('journal_id', $orphan->id)->where('line_no', 1)->update(['branch_id' => $this->other->id]);
        $before = $this->snapshot();

        $report = $this->service()->run();

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(2, $report['inconsistent']);
        $this->assertSame(1, $report['already_assigned']);
        $this->assertSame(0, $report['filled_journals']);
    }

    public function test_closing_and_revaluation_journals_are_classified_without_a_consistency_check(): void {
        $closing = $this->legacy(null, null, closing: true);
        // Revaluasi multi-cabang sah berheader kosong dengan baris bercabang (Requirement 3.2).
        $revaluation = $this->legacy('App\\Models\\Finances\\FxRevaluation', (string) Str::ulid(), revaluation: true, lines: [
            new JournalLineDraft($this->cash->id, 100, 0, againstAccountId: $this->revenue->id, branchId: $this->branch->id),
            new JournalLineDraft($this->revenue->id, 0, 100, againstAccountId: $this->cash->id, branchId: $this->branch->id),
            new JournalLineDraft($this->cash->id, 50, 0, againstAccountId: $this->revenue->id, branchId: $this->other->id),
            new JournalLineDraft($this->revenue->id, 0, 50, againstAccountId: $this->cash->id, branchId: $this->other->id),
        ]);
        $reversal = app(JournalReversalService::class)->reverse($revaluation);
        $before   = $this->snapshot();

        $report = $this->service()->run();

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, $report['inconsistent']);
        $this->assertSame(0, $report['filled_journals']);
        $this->assertSame(1, $report['unresolved']['closing']);
        $this->assertSame(2, $report['unresolved']['revaluation'], 'Revaluasi dan pembaliknya.');
        $this->assertNull($closing->fresh()->branch_id);
        $this->assertNull($reversal->fresh()->branch_id);
    }

    // ---- Cabang tak tentu ----

    public function test_every_undetermined_reason_is_counted_and_nothing_is_written(): void {
        $home = $this->locationIn($this->branch);

        // document_missing
        $this->legacy(SalesInvoice::class, (string) Str::ulid());
        // document_without_branch
        $this->invoiceJournal(null);
        // not_company_branch: cabang alamat pelanggan
        $customerBranch = Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'is_main_branch' => false]);
        DB::table('branches')->where('id', $customerBranch->id)->update(['branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
        $this->invoiceJournal($customerBranch->id);
        // asset_without_location
        $noLocation = $this->assetOf();
        DB::table('assets')->where('id', $noLocation->id)->update(['asset_location_id' => null]);
        $this->legacy(Asset::class, (string) $noLocation->id);
        // asset_history_unclear: pindah ke lokasi lain tetapi lokasi aset sekarang bukan tujuan terakhir
        $unclear = $this->assetOf();
        $this->movement($unclear, $unclear->assetLocation, $home, '2026-11-01');
        $this->legacy(Asset::class, (string) $unclear->id);
        // mixed_warehouses
        $note = $this->deliveryNote(null);
        $this->deliveryNoteLine($note, $this->warehouse($this->other, 'WH-A'));
        $this->deliveryNoteLine($note, $this->warehouse($this->branch, 'WH-B'));
        $this->legacy(DeliveryNote::class, $note);
        // manual_without_source
        $this->legacy(null, null);
        // closing dan revaluation
        $this->legacy(null, null, closing: true);
        $this->legacy('App\\Models\\Finances\\FxRevaluation', (string) Str::ulid(), revaluation: true);
        // unknown_source
        $this->legacy(Account::class, (string) Str::ulid());
        $before = $this->snapshot();

        $report = $this->service()->run();

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, $report['filled_journals']);
        $this->assertSame(array_fill_keys(array_keys($this->emptyUnresolved()), 1), $report['unresolved']);
        $this->assertSame(10, $report['unresolved_total']);
    }

    public function test_a_stock_document_without_a_branch_falls_back_to_a_single_warehouse_branch_and_counts_it(): void {
        $note = $this->deliveryNote(null);
        $this->deliveryNoteLine($note, $this->warehouse($this->other, 'WH-A'));
        // Baris dihapus dan baris tanpa jumlah tidak dihitung (Requirement 2.2).
        $this->deliveryNoteLine($note, $this->warehouse($this->branch, 'WH-B'));
        DB::table('delivery_note_items')->where('delivery_note_id', $note)->where('source_warehouse_id', DB::table('warehouses')->where('code', 'WH-B')->value('id'))->update(['deleted_at' => now()]);
        $this->deliveryNoteLine($note, null, 0);
        $journal = $this->legacy(DeliveryNote::class, $note);

        $report = $this->service()->run();

        $this->assertAllBranch($this->other->id, $journal);
        $this->assertSame(1, $report['notes']['warehouse_fallback']);
    }

    // ---- Aset historis dan zona waktu ----

    /**
     * Aset di lokasi asal, dipindah 10 November 2026 ke lokasi di cabang lain, dan kini berada di lokasi tujuan.
     *
     * @return array{0: Asset, 1: AssetLocation}
     */
    private function movedAsset(): array {
        $asset   = $this->assetOf();
        $distant = $this->locationIn($this->other);
        $this->movement($asset, $asset->assetLocation, $distant, '2026-11-10');
        DB::table('assets')->where('id', $asset->id)->update(['asset_location_id' => $distant->id]);

        return [$asset->refresh(), $distant];
    }

    public function test_the_asset_branch_follows_the_location_on_the_journal_date(): void {
        [$asset] = $this->movedAsset();
        $before  = $this->legacy(Asset::class, (string) $asset->id, '2026-11-05 10:00:00');
        $after   = $this->legacy(Asset::class, (string) $asset->id, '2026-11-15 10:00:00');
        $sameDay = $this->legacy(Asset::class, (string) $asset->id, '2026-11-10 10:00:00');

        $this->service()->run();

        $this->assertAllBranch($this->branch->id, $before);
        $this->assertAllBranch($this->other->id, $after);
        $this->assertAllBranch($this->other->id, $sameDay);
    }

    public function test_the_journal_date_is_read_as_a_company_calendar_day_near_midnight(): void {
        $this->companyTimezone('Asia/Jakarta');
        [$asset]   = $this->movedAsset();
        $beforeDay = $this->legacy(Asset::class, (string) $asset->id, '2026-11-09 16:59:00'); // 9 Nov 23:59 WIB: sebelum perpindahan
        $midnight  = $this->legacy(Asset::class, (string) $asset->id, '2026-11-09 17:00:00'); // 10 Nov 00:00 WIB: hari perpindahan
        $lateSame  = $this->legacy(Asset::class, (string) $asset->id, '2026-11-10 16:59:00'); // 10 Nov 23:59 WIB
        $nextDay   = $this->legacy(Asset::class, (string) $asset->id, '2026-11-10 17:00:00'); // 11 Nov 00:00 WIB

        $this->service()->run();

        $this->assertAllBranch($this->branch->id, $beforeDay);
        $this->assertAllBranch($this->other->id, $midnight);
        $this->assertAllBranch($this->other->id, $lateSame);
        $this->assertAllBranch($this->other->id, $nextDay);
    }

    public function test_the_same_instant_is_read_by_the_stored_day_when_the_company_zone_is_utc(): void {
        $this->companyTimezone('UTC');
        [$asset]  = $this->movedAsset();
        $midnight = $this->legacy(Asset::class, (string) $asset->id, '2026-11-09 17:00:00');

        $this->service()->run();

        $this->assertAllBranch($this->branch->id, $midnight);
    }

    public function test_a_movement_canceled_after_the_journal_date_makes_the_location_unclear(): void {
        $asset = $this->assetOf();
        $this->movement($asset, $asset->assetLocation, $this->locationIn($this->other), '2026-11-20', ['canceled']);
        $journal = $this->legacy(Asset::class, (string) $asset->id, '2026-11-15 10:00:00');

        $report = $this->service()->run();

        $this->assertAllBranch(null, $journal);
        $this->assertSame(1, $report['unresolved']['asset_history_unclear']);
    }

    // ---- Pembalik, hasil sama dengan posting baru, jendela ----

    public function test_a_reversal_gets_the_branch_of_its_original_per_line(): void {
        $original = $this->invoiceJournal($this->other->id);
        $reversal = app(JournalReversalService::class)->reverse($original, CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'));
        $this->assertNull($reversal->branch_id);

        $report = $this->service()->run(chunk: 1);

        $this->assertAllBranch($this->other->id, $original);
        $this->assertAllBranch($this->other->id, $reversal);
        $this->assertSame(2, $report['filled_journals']);
        $this->assertSame('reversed', DB::table('journals')->where('id', $original->id)->value('status'));
    }

    #[DataProvider('postings')]
    public function test_backfill_gives_the_same_branches_as_new_posting(string $posting): void {
        $this->{"post{$posting}"}();
        $expected = [
            'journals' => DB::table('journals')->orderBy('posting_key')->pluck('branch_id', 'posting_key')->all(),
            'lines'    => DB::table('general_ledgers')->orderBy('id')->pluck('branch_id', 'id')->all(),
        ];
        $this->assertNotEmpty($expected['journals']);
        $this->assertNotContains(null, $expected['journals']);

        DB::table('journals')->update(['branch_id' => null]);
        DB::table('general_ledgers')->update(['branch_id' => null]);
        app(SourceBranchRegistry::class)->flush();

        $report = $this->service()->run();

        $this->assertSame(\count($expected['journals']), $report['filled_journals']);
        $this->assertSame($expected['journals'], DB::table('journals')->orderBy('posting_key')->pluck('branch_id', 'posting_key')->all());
        $this->assertSame($expected['lines'], DB::table('general_ledgers')->orderBy('id')->pluck('branch_id', 'id')->all());
    }

    public function test_a_disposal_in_another_branch_than_the_asset_location_is_backfilled_like_new_posting_and_counted(): void {
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $revenue    = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->enableEnginePosting(['receivable' => $receivable, 'revenue' => $revenue]);
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $item               = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 1500]);
        DB::table('sales_invoices')->where('id', $item->sales_invoice_id)->update(['branch_id' => $this->other->id]);
        (new PostAssetDisposalGainLoss)->handle(new AssetSoldViaInvoice($item));
        $journal = Journal::query()->withoutGlobalScopes()->sole();
        $this->assertSame($this->other->id, $journal->branch_id);
        DB::table('journals')->update(['branch_id' => null]);
        DB::table('general_ledgers')->update(['branch_id' => null]);

        $report = $this->service()->run();

        $this->assertSame($this->other->id, DB::table('journals')->where('id', $journal->id)->value('branch_id'));
        $this->assertSame(1, $report['notes']['disposal_branch_differs']);
    }

    public function test_small_windows_give_the_same_result_as_one_window(): void {
        foreach ([$this->branch->id, $this->other->id, $this->branch->id, $this->other->id, $this->branch->id] as $branchId) {
            $this->invoiceJournal($branchId);
        }
        $reference = $this->service()->run(dryRun: true);
        $this->assertSame(5, $reference['filled_journals']);

        $real = $this->service()->run(chunk: 2);

        $this->assertSame(array_diff_key($reference, ['dry_run' => 1, 'log_path' => 1]), array_diff_key($real, ['dry_run' => 1, 'log_path' => 1]));
        $this->assertSame(0, DB::table('journals')->whereNull('branch_id')->count());
        $this->assertSame(0, DB::table('general_ledgers')->whereNull('branch_id')->count());
    }

    public function test_the_document_cache_is_flushed_after_every_window(): void {
        $first  = $this->invoiceJournal($this->branch->id);
        $second = $this->invoiceJournal($this->other->id);
        $third  = $this->invoiceJournal($this->branch->id);
        $reader = app(DocumentBranchReader::class);
        $loaded = new ReflectionProperty($reader, 'loaded');
        $seen   = [];
        $probe  = function () use ($loaded, $reader, &$seen): void {
            $seen[] = array_keys($loaded->getValue($reader)['sales_invoices'] ?? []);
        };
        $log = new class($this->backfillLogDirectory, $probe) extends JournalBranchBackfillLog
        {
            public function __construct(string $directory, private readonly \Closure $probe) {
                parent::__construct($directory);
            }

            public function recordJournals(int $chunk, array $journals): void {
                ($this->probe)();
                parent::recordJournals($chunk, $journals);
            }
        };

        $this->service()->run(chunk: 1, log: $log);

        $ordered = DB::table('journals')->orderBy('id')->pluck('source_id')->all();
        $this->assertCount(3, $seen);
        foreach ($seen as $index => $ids) {
            $this->assertSame([$ordered[$index]], $ids, 'Jendela ' . ($index + 1) . ' hanya memuat dokumennya sendiri.');
        }
        $this->assertSame([$first->id, $second->id, $third->id], DB::table('journals')->orderBy('id')->pluck('id')->all());
    }

    public function test_the_limit_stops_the_run_and_a_new_run_continues(): void {
        foreach (range(1, 3) as $ignored) {
            $this->invoiceJournal($this->other->id);
        }

        $first = $this->service()->run(limit: 2);

        $this->assertSame(2, $first['filled_journals']);
        $this->assertTrue($first['limit_reached']);
        $this->assertSame(1, DB::table('journals')->whereNull('branch_id')->count());

        $second = $this->service()->run();

        $this->assertSame(1, $second['filled_journals']);
        $this->assertFalse($second['limit_reached']);
        $this->assertSame(0, DB::table('journals')->whereNull('branch_id')->count());
    }

    /**
     * Proses lain mengisi header SESUDAH jendela dibaca dan SEBELUM jurnal dikunci (di MySQL kunci `FOR UPDATE` menahan
     * perubahan sesudahnya): jurnal itu terhitung `concurrent` lewat jalur kunci, tidak ditimpa, dan barisnya tidak disentuh.
     */
    public function test_a_journal_whose_header_was_filled_before_the_lock_is_not_overwritten_and_its_lines_are_left_alone(): void {
        $racing = $this->invoiceJournal($this->branch->id);
        $plain  = $this->invoiceJournal($this->branch->id);
        $fired  = false;
        DB::listen(function (QueryExecuted $query) use ($racing, &$fired): void {
            if (! $fired && str_contains($query->sql, 'with_branch')) {
                $fired = true;
                DB::table('journals')->where('id', $racing->id)->update(['branch_id' => $this->other->id]);
            }
        });

        $report = $this->service()->run();

        $this->assertTrue($fired);
        $this->assertSame(['header' => $this->other->id, 'lines' => [null, null]], $this->branchesOf($racing));
        $this->assertAllBranch($this->branch->id, $plain);
        $this->assertSame(1, $report['concurrent']);
        $this->assertSame(1, $report['filled_journals']);
        $this->assertSame(2, $report['filled_lines']);
        $this->assertSame($report['filled_journals'], array_sum($report['filled_by_source']), 'Hitungan per sumber hanya jurnal yang benar-benar berubah.');
        $this->assertSame($report['filled_lines'], array_sum($report['filled_lines_by_source']));
    }

    /**
     * Baris yang keburu bercabang lain sesudah jurnal dikunci tidak ditimpa (syarat `IS NULL` pada UPDATE baris, Requirement 5.3).
     */
    public function test_a_line_that_got_a_branch_meanwhile_is_not_overwritten(): void {
        $journal = $this->invoiceJournal($this->branch->id);
        $line    = (string) DB::table('general_ledgers')->where('journal_id', $journal->id)->where('line_no', 1)->value('id');
        $log     = new class($this->backfillLogDirectory, $line, $this->other->id) extends JournalBranchBackfillLog
        {
            public function __construct(string $directory, private readonly string $lineId, private readonly string $branchId) {
                parent::__construct($directory);
            }

            public function recordJournals(int $chunk, array $journals): void {
                DB::table('general_ledgers')->where('id', $this->lineId)->update(['branch_id' => $this->branchId]);
                parent::recordJournals($chunk, $journals);
            }
        };

        $report = $this->service()->run(log: $log);

        $this->assertSame($this->other->id, DB::table('general_ledgers')->where('id', $line)->value('branch_id'));
        $this->assertSame($this->branch->id, DB::table('general_ledgers')->where('journal_id', $journal->id)->where('line_no', 2)->value('branch_id'));
        $this->assertSame(1, $report['filled_lines']);
    }

    /**
     * Jurnal "header terisi cabang X, satu baris kosong" (tidak konsisten) berada di jendela yang sama dengan kandidat yang diisi
     * cabang X: baris kosong milik jurnal tidak konsisten itu tetap kosong (Requirement 5.6).
     */
    public function test_the_lines_of_an_inconsistent_journal_stay_untouched_next_to_a_filled_candidate(): void {
        $partial = $this->legacy(SalesInvoice::class, (string) $this->invoice($this->branch->id)->id, branch: $this->other->id);
        DB::table('general_ledgers')->where('journal_id', $partial->id)->where('line_no', 1)->update(['branch_id' => null]);
        $candidate = $this->invoiceJournal($this->other->id);

        $report = $this->service()->run();

        $this->assertSame(['header' => $this->other->id, 'lines' => [null, $this->other->id]], $this->branchesOf($partial));
        $this->assertAllBranch($this->other->id, $candidate);
        $this->assertSame(1, $report['inconsistent']);
        $this->assertSame(2, $report['filled_lines']);
    }

    /**
     * Ekor jalan: jendela terakhir tidak menulis apa pun, tetapi rekonsiliasi terjadwal selesai selama jendela itu diproses.
     * Status dihapus lagi sesudah loop.
     */
    public function test_a_reconciliation_recorded_during_a_window_that_writes_nothing_does_not_leave_a_green_status(): void {
        $this->invoiceJournal($this->other->id);
        $this->legacy(SalesInvoice::class, (string) $this->invoice($this->branch->id)->id, branch: $this->other->id);
        $timezone = app(FiscalPeriodService::class)->companyTimezone();
        $windows  = 0;
        DB::listen(function (QueryExecuted $query) use (&$windows, $timezone): void {
            if (str_contains($query->sql, 'with_branch') && ++$windows === 2) {
                app(BalanceProjectionStatus::class)->record(false, 0, [], $timezone);
            }
        });

        $report = $this->service()->run(chunk: 1);

        $this->assertSame(2, $windows);
        $this->assertSame(1, $report['filled_journals']);
        $this->assertNull(app(BalanceProjectionStatus::class)->current());
    }

    /**
     * Jalur cadangan `$changed` (basis data tanpa kunci baris): header diisi proses lain SESUDAH jurnal dikunci dan sebelum UPDATE;
     * UPDATE header tidak mengenai jurnal itu, sehingga barisnya tidak diisi dan header/baris tidak pernah berbeda cabang.
     */
    public function test_a_journal_whose_header_was_filled_after_the_lock_is_not_overwritten_and_its_lines_are_left_alone(): void {
        $racing = $this->invoiceJournal($this->branch->id);
        $plain  = $this->invoiceJournal($this->branch->id);
        $log    = new class($this->backfillLogDirectory, (string) $racing->id, $this->other->id) extends JournalBranchBackfillLog
        {
            public function __construct(string $directory, private readonly string $journalId, private readonly string $branchId) {
                parent::__construct($directory);
            }

            public function recordJournals(int $chunk, array $journals): void {
                DB::table('journals')->where('id', $this->journalId)->update(['branch_id' => $this->branchId]);
                parent::recordJournals($chunk, $journals);
            }
        };

        $report = $this->service()->run(log: $log);

        $this->assertSame(['header' => $this->other->id, 'lines' => [null, null]], $this->branchesOf($racing));
        $this->assertAllBranch($this->branch->id, $plain);
        $this->assertSame(1, $report['concurrent']);
        $this->assertSame(1, $report['filled_journals']);
        $this->assertSame(2, $report['filled_lines']);
        $this->assertSame($report['filled_journals'], array_sum($report['filled_by_source']));
    }

    /**
     * Rekonsiliasi terjadwal yang selesai di tengah backfill (membaca sebelum jendela pertama di-commit) mencatat status hijau
     * yang basi; status dihapus lagi sesudah setiap jendela yang di-commit (dan sesudah loop, lihat tes ekor jalan).
     */
    public function test_a_reconciliation_recorded_in_the_middle_of_the_run_does_not_leave_a_green_status(): void {
        $this->invoiceJournal($this->other->id);
        $this->invoiceJournal($this->other->id);
        $timezone = app(FiscalPeriodService::class)->companyTimezone();
        $log      = new class($this->backfillLogDirectory, fn () => app(BalanceProjectionStatus::class)->record(false, 0, [], $timezone)) extends JournalBranchBackfillLog
        {
            public function __construct(string $directory, private readonly \Closure $reconcile) {
                parent::__construct($directory);
            }

            public function markCommitted(int $chunk): void {
                parent::markCommitted($chunk);
                if ($chunk === 2) {
                    ($this->reconcile)(); // rekonsiliasi terjadwal selesai sesudah jendela terakhir di-commit
                }
            }
        };

        $this->service()->run(chunk: 1, log: $log);

        $this->assertNull(app(BalanceProjectionStatus::class)->current());
    }

    /**
     * Pembalik memakai subjek jurnal ASAL (Requirement 5.5): aset dipindah antara tanggal jurnal asal dan tanggal pembalik, tetapi
     * keduanya tetap bercabang lokasi pada tanggal jurnal asal.
     */
    public function test_a_reversal_of_an_asset_journal_uses_the_original_date_when_the_asset_moved_in_between(): void {
        [$asset]  = $this->movedAsset(); // dipindah 10 November ke cabang lain
        $original = $this->legacy(Asset::class, (string) $asset->id, '2026-11-05 10:00:00');
        $reversal = app(JournalReversalService::class)->reverse($original, CarbonImmutable::parse('2026-11-15 10:00:00', 'UTC'));

        $this->service()->run();

        $this->assertAllBranch($this->branch->id, $original);
        $this->assertAllBranch($this->branch->id, $reversal);
    }

    /**
     * Pembalik tidak diisi bila jurnal asalnya dilewati atau bercabang lain dari hasil penentu: keduanya tetap sama (kosong).
     */
    public function test_a_reversal_is_skipped_when_its_original_is_inconsistent_or_has_a_different_branch(): void {
        $reverser       = app(JournalReversalService::class);
        $broken         = $this->invoiceJournal($this->branch->id);
        $brokenReversal = $reverser->reverse($broken, CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'));
        DB::table('general_ledgers')->where('journal_id', $broken->id)->where('line_no', 1)->update(['branch_id' => $this->other->id]);
        $other         = $this->legacy(SalesInvoice::class, (string) $this->invoice($this->branch->id)->id);
        $otherReversal = $reverser->reverse($other, CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'));
        DB::table('journals')->where('id', $other->id)->update(['branch_id' => $this->other->id]);
        DB::table('general_ledgers')->where('journal_id', $other->id)->update(['branch_id' => $this->other->id]);

        $report = $this->service()->run();

        $this->assertAllBranch(null, $brokenReversal);
        $this->assertAllBranch(null, $otherReversal);
        $this->assertSame(0, $report['filled_journals']);
        $this->assertSame(3, $report['inconsistent'], 'Asal tidak konsisten, pembaliknya, dan pembalik dari asal bercabang lain.');
    }

    public function test_a_log_that_cannot_be_written_aborts_the_window_without_changing_journals(): void {
        $journal = $this->invoiceJournal($this->other->id);
        $log     = new class($this->backfillLogDirectory) extends JournalBranchBackfillLog
        {
            public function recordJournals(int $chunk, array $journals): void {
                throw new RuntimeException('disk penuh');
            }
        };

        try {
            $this->service()->run(log: $log);
            $this->fail('Galat log harus dilempar.');
        } catch (RuntimeException $e) {
            $this->assertSame('disk penuh', $e->getMessage());
        }

        $this->assertAllBranch(null, $journal);
    }

    // ---- Proyeksi saldo ----

    public function test_the_projection_status_is_forgotten_only_when_something_is_written(): void {
        $this->recordProjection();
        $this->service()->run();
        $this->assertNotNull(app(BalanceProjectionStatus::class)->current(), 'Tidak ada yang diisi: status tetap.');

        $this->invoiceJournal($this->other->id);
        $this->service()->run(dryRun: true);
        $this->assertNotNull(app(BalanceProjectionStatus::class)->current());

        $this->service()->run();
        $this->assertNull(app(BalanceProjectionStatus::class)->current());
    }

    public function test_the_projection_check_fails_until_balances_are_rebuilt_and_the_mirror_does_not_change(): void {
        $this->invoiceJournal($this->branch->id, '2026-11-05 10:00:00');
        $this->invoiceJournal($this->other->id, '2026-11-06 10:00:00');
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
        $period = FiscalPeriod::query()->where('name', '2026-11')->firstOrFail();
        $check  = app(BalanceProjectionCheck::class);
        $mirror = fn (): array => Account::query()->orderBy('account_number')->pluck('balance_amount', 'account_number')->map(fn ($value): string => (string) $value)->all();
        $before = $mirror();
        $this->assertSame('pass', $check->run($period)->status);

        $this->service()->run();

        $this->assertSame($before, $mirror(), 'Cermin balance_amount adalah total semua cabang.');
        $this->assertSame('fail', $check->run($period)->status, 'Baris pindah kelompok cabang; proyeksi belum dibangun ulang.');
        $this->assertSame(BalanceProjectionStatus::STATE_UNKNOWN, app(BalanceProjectionStatus::class)->state(app(FiscalPeriodService::class)->companyTimezone()));

        $this->artisan('finance:rebuild-balances')->assertSuccessful();
        $this->assertSame('pass', $check->run($period)->status);
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
        $this->assertSame(BalanceProjectionStatus::STATE_OK, app(BalanceProjectionStatus::class)->state(app(FiscalPeriodService::class)->companyTimezone()));
        $this->assertSame($before, $mirror());
    }

    // ---- Catatan laporan ----

    public function test_cross_branch_allocations_are_counted_from_the_document_branches(): void {
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $cash       = $this->makeAccount('1110', 'Bank', 'asset', 'debit', 'cash');
        $this->enableEnginePosting(['receivable' => $receivable]);
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 400_000, $receivable, $cash);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['branch_id' => $this->other->id]);
        DB::table('payment_entries')->where('id', $payment->id)->update(['branch_id' => $this->branch->id]);
        $allocation = fn (string $status): array => [
            'id'               => (string) Str::ulid(), 'payment_entry_id' => $payment->id, 'allocatable_type' => SalesInvoice::class, 'allocatable_id' => $invoice->id, 'kind' => 'invoice',
            'allocated_amount' => 100, 'payment_amount' => 100, 'base_at_invoice_rate' => 100, 'base_at_payment_rate' => 100, 'realized_fx' => 0, 'status' => $status,
            'allocated_at'     => '2026-11-05', 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('payment_allocations')->insert([$allocation('active'), $allocation('reversed')]);

        $report = $this->service()->run(dryRun: true);

        $this->assertSame(1, $report['notes']['cross_branch_allocations']);
    }

    /** Review putaran 3, I-1: alokasi nota kredit tidak punya Payment Entry; sisi pemberinya faktur retur. */
    public function test_credit_note_allocations_are_counted_from_the_return_invoice_branch(): void {
        $target = $this->makeUnpaidSalesInvoice(1_000_000);
        $return = $this->makeUnpaidSalesInvoice(300_000);
        $same   = $this->makeUnpaidSalesInvoice(300_000);
        DB::table('sales_invoices')->where('id', $target->id)->update(['branch_id' => $this->other->id]);
        DB::table('sales_invoices')->where('id', $return->id)->update(['branch_id' => $this->branch->id]);
        DB::table('sales_invoices')->where('id', $same->id)->update(['branch_id' => $this->other->id]);
        $credit = fn (string $returnId): array => [
            'id'               => (string) Str::ulid(), 'payment_entry_id' => null, 'source_type' => SalesInvoice::class, 'source_id' => $returnId,
            'allocatable_type' => SalesInvoice::class, 'allocatable_id' => $target->id, 'kind' => 'credit_note',
            'allocated_amount' => 100, 'payment_amount' => 100, 'base_at_invoice_rate' => 100, 'base_at_payment_rate' => 100, 'realized_fx' => 0, 'status' => 'active',
            'allocated_at'     => '2026-11-05', 'created_at' => now(), 'updated_at' => now(),
        ];
        // Retur cabang lain: lintas cabang. Retur cabang yang sama dengan faktur sasaran: tidak dihitung.
        DB::table('payment_allocations')->insert([$credit($return->id), $credit($same->id)]);

        $report = $this->service()->run(dryRun: true);

        $this->assertSame(1, $report['notes']['cross_branch_allocations']);
    }
    // ---- Perintah ----

    public function test_the_command_reports_a_dry_run_and_a_real_run_with_the_next_steps(): void {
        $journal = $this->invoiceJournal($this->other->id);

        $this->artisan('finance:backfill-journal-branches', ['--dry-run' => true])
            ->expectsOutputToContain('tidak ada data yang ditulis')
            ->assertSuccessful();
        $this->assertAllBranch(null, $journal);

        $this->artisan('finance:backfill-journal-branches', ['--chunk' => 10, '--limit' => 5])
            ->expectsOutputToContain('finance:rebuild-balances, lalu php artisan finance:reconcile-balances')
            ->assertSuccessful();
        $this->assertAllBranch($this->other->id, $journal);
    }

    /**
     * Usulan reviewer yang menunggu konfirmasi pemilik produk: hanya peringatan, jalan tidak ditolak.
     */
    public function test_the_command_warns_that_close_check_results_expire_and_about_soft_closed_periods_without_refusing(): void {
        $journal = $this->invoiceJournal($this->other->id, '2026-11-05 10:00:00');
        DB::table('fiscal_periods')->where('name', '2026-11')->update(['status' => 'soft_closed']);

        $this->artisan('finance:backfill-journal-branches')
            ->expectsOutputToContain('Hasil pemeriksaan tutup buku (putaran cek) yang sudah ada menjadi kedaluwarsa')
            ->expectsOutputToContain('periode berstatus soft close')
            ->assertSuccessful();

        $this->assertAllBranch($this->other->id, $journal);
    }

    public function test_the_command_prints_no_close_warning_when_nothing_was_filled(): void {
        $this->artisan('finance:backfill-journal-branches')
            ->doesntExpectOutputToContain('kedaluwarsa')
            ->assertSuccessful();
    }

    #[DataProvider('invalidOptions')]
    public function test_the_command_rejects_out_of_range_options(array $options): void {
        $journal = $this->invoiceJournal($this->other->id);

        $this->artisan('finance:backfill-journal-branches', $options)->assertExitCode(2);

        $this->assertAllBranch(null, $journal);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function invalidOptions(): array {
        return [
            'chunk nol'     => [['--chunk' => '0']],
            'chunk besar'   => [['--chunk' => '10001']],
            'chunk huruf'   => [['--chunk' => 'abc']],
            'limit nol'     => [['--limit' => '0']],
            'limit huruf'   => [['--limit' => 'x']],
            'limit berkoma' => [['--limit' => '1.5']],
        ];
    }

    public function test_the_command_is_not_reachable_over_http(): void {
        foreach (app('router')->getRoutes() as $route) {
            $this->assertStringNotContainsString('backfill-journal-branches', $route->uri());
            $this->assertStringNotContainsString('BackfillJournalBranches', (string) $route->getActionName());
        }
    }

    // ---- Fixture aset dan stok ----

    private function assetOf(): Asset {
        return $this->makeAssetWithAccounts()['asset'];
    }

    private function locationIn(Branch $branch): AssetLocation {
        return AssetLocation::factory()->create(['branch_id' => $branch->id, 'location_name' => 'Lokasi ' . Str::random(6)]);
    }

    /**
     * @param  list<string>  $status
     */
    private function movement(Asset $asset, ?AssetLocation $from, ?AssetLocation $to, string $date, array $status = ['submitted']): void {
        $id = (string) Str::ulid();
        DB::table('asset_movements')->insert(['id' => $id, 'code' => 'AM-' . Str::random(6), 'purpose' => 'transfer', 'transaction_date' => $date, 'status' => json_encode($status), 'created_at' => $date, 'updated_at' => now()]);
        DB::table('asset_movement_items')->insert(['id' => (string) Str::ulid(), 'asset_movement_id' => $id, 'asset_id' => $asset->id, 'source_location_id' => $from?->id, 'target_location_id' => $to?->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function deliveryNote(?string $branchId): string {
        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert(['id' => $permissionId, 'module' => 'inventory', 'name' => 'dn_' . Str::random(4), 'model' => DeliveryNote::class, 'created_at' => now(), 'updated_at' => now()]);
        $id = (string) Str::ulid();
        DB::table('delivery_notes')->insert(['id' => $id, 'code' => 'DN-' . Str::random(4), 'created_by_id' => $this->user->id, 'delivery_date' => now(), 'reference_to_id' => $permissionId, 'referenceable_type' => 'App\\Models\\Sales\\SalesOrder', 'referenceable_id' => (string) Str::ulid(), 'created_at' => now(), 'updated_at' => now()]);
        if (Schema::hasColumn('delivery_notes', 'branch_id')) {
            DB::table('delivery_notes')->where('id', $id)->update(['branch_id' => $branchId]);
        }

        return $id;
    }

    private function deliveryNoteLine(string $noteId, ?string $warehouseId, float $quantity = 1): void {
        ['variant' => $variant] = $this->inventory ??= $this->makeInventoryFixture('STK');
        DB::table('delivery_note_items')->insert([
            'id'                  => (string) Str::ulid(), 'referenceable_type' => 'App\\Models\\Sales\\SalesOrderItem', 'referenceable_id' => (string) Str::ulid(),
            'source_warehouse_id' => $warehouseId, 'delivery_note_id' => $noteId, 'item_id' => $variant->id, 'valuation_rates' => '[]', 'quantity' => $quantity,
            'created_at'          => now(), 'updated_at' => now(),
        ]);
    }

    private function warehouse(Branch $branch, string $code): string {
        return (string) Warehouse::create(['branch_id' => $branch->id, 'name' => "Gudang {$code}", 'code' => $code])->id;
    }
}
