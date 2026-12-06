<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Inventory\StockEntry;
use App\Models\Sales\Customer;
use App\Services\Report\Finance\GeneralLedgerReport;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 4: Buku Besar (Requirement 2.4-2.7, 11.2, 12.2; P-4 dan P-10).
 */
class GeneralLedgerReportTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, RefreshDatabase;

    private const RANGE = ['date_from' => '2026-02-01', 'date_to' => '2026-03-31'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpLedgerReports();
        Customer::initPermissions();
        StockEntry::initPermissions();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = []): array {
        return $this->reportProps('reports.generalLedger', $query);
    }

    private function decimal(string $value): BigDecimal {
        return BigDecimal::of($value)->toScale(4);
    }

    /**
     * Baris legacy tanpa jurnal (`journal_code` dan `line_no` NULL).
     *
     * @param  list<array{0: float, 1: float, 2: string}>  $entries  debit, kredit, tanggal
     */
    private function insertLegacyLines(string $account, array $entries): void {
        $this->allowLegacyLedgerRows();
        $template = (array) DB::table('general_ledgers')->where('id', $this->makeLedger([StockEntry::class, (string) Str::ulid()], $this->coa[$account], $this->coa['4100'], 0, 0, $entries[0][2])->id)->first();
        DB::table('general_ledgers')->where('id', $template['id'])->delete();

        $rows = [];
        foreach ($entries as [$debit, $credit, $date]) {
            $id     = strtolower((string) Str::ulid());
            $rows[] = ['id' => $id, 'code' => "GL-{$id}", 'debit' => $debit, 'credit' => $credit, 'transaction_date' => $date] + $template;
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('general_ledgers')->insert($chunk);
        }
    }

    /** Banyak baris bertanggal sama, sebagian sebelum rentang, dan sebagian tanpa jurnal. */
    private function seedPagedLedger(): void {
        $random = new Randomizer(new Mt19937(23));
        $dates  = ['2026-01-15 05:00:00', '2026-02-01 05:00:00', '2026-02-10 05:00:00', '2026-03-31 05:00:00', '2026-04-02 05:00:00'];
        for ($i = 0; $i < 90; $i++) {
            [$debit, $credit] = $i % 3 === 0 ? ['4100', '1100'] : ['1100', '4100'];
            $this->postEntry($debit, $credit, $random->getInt(1, 100_000) / 100, $dates[$random->getInt(0, 4)]);
        }
        $legacy = [];
        for ($i = 0; $i < 30; $i++) {
            $legacy[] = [$i + 1.25, 0.0, $dates[1 + $i % 3]];
        }
        $this->insertLegacyLines('1100', $legacy);
    }

    /**
     * Menelusuri semua halaman dan memeriksa saldo berjalan per akun tersambung dari saldo awal sampai saldo akhir.
     *
     * @param  array<string, mixed>  $query
     * @return array{lines: array<string, list<array<string, mixed>>>, accounts: array<string, array<string, mixed>>, total: int}
     */
    private function walk(array $query): array {
        $lines    = [];
        $accounts = [];
        $running  = [];
        $page     = 1;
        do {
            $props = $this->actingWithAccess()->props($query + ['page' => $page]);
            foreach ($props['accounts'] as $account) {
                $id = $account['id'];
                if (! isset($running[$id])) {
                    $this->assertFalse($account['continuesBefore']);
                    $running[$id] = $this->decimal($account['opening']);
                } else {
                    $this->assertTrue($account['continuesBefore']);
                }
                $this->assertSame((string) $running[$id], $account['carried'], "Saldo pindahan halaman {$page}");

                foreach (array_filter($props['rows'], fn (array $row) => $row['accountId'] === $id) as $row) {
                    $delta        = $this->decimal($row['debit'])->minus($this->decimal($row['credit']));
                    $running[$id] = $running[$id]->plus($account['balanceType'] === 'credit' ? $delta->negated() : $delta);
                    $this->assertSame((string) $running[$id], $row['balance']);
                    $lines[$id][] = $row;
                }
                if (! $account['continuesAfter']) {
                    $this->assertSame($account['closing'], (string) $running[$id]);
                }
                $accounts[$id] = $account;
            }
            $page++;
        } while (($page - 1) * $props['perPage'] < $props['total']);

        return ['lines' => $lines, 'accounts' => $accounts, 'total' => $props['total']];
    }

    public function test_the_running_balance_continues_across_pages_and_ends_at_the_trial_balance(): void {
        $this->seedPagedLedger();

        $walk = $this->walk(self::RANGE);

        $all = array_merge(...array_values($walk['lines']));
        $this->assertGreaterThan(2 * GeneralLedgerReport::PER_PAGE, $walk['total']);
        $this->assertCount($walk['total'], $all);
        $this->assertCount($walk['total'], array_unique(array_column($all, 'id')));
        $this->assertContains(null, array_column($all, 'journalCode'), 'Baris tanpa jurnal ikut tampil.');
        foreach ($walk['lines'] as $lines) {
            $keys   = array_map(fn (array $row) => $row['date'] . '|' . ($row['journalCode'] ?? ''), $lines);
            $sorted = $keys;
            sort($sorted, SORT_STRING);
            $this->assertSame($sorted, $keys, 'Urutan tanggal lalu kode jurnal.');
        }

        // P-4: saldo akhir Buku Besar = saldo akhir Neraca Saldo untuk rentang yang sama.
        $trial = array_column($this->actingWithAccess()->reportProps('reports.trialBalance', self::RANGE)['rows'], null, 'id');
        foreach ($walk['accounts'] as $id => $account) {
            $this->assertSame($trial[$id]['closing'], $account['closing']);
            $this->assertSame($trial[$id]['opening'], $account['opening']);
        }
        $this->assertSame(['ok'], array_column($this->actingWithAccess()->props(self::RANGE)['checks'], 'status'));

        // Jalur proyeksi memberi angka yang sama persis.
        $this->artisan('finance:reconcile-balances');
        $this->assertSame($walk, $this->walk(self::RANGE));
    }

    public function test_the_csv_export_matches_the_pages(): void {
        $this->seedPagedLedger();
        $walk = $this->walk(self::RANGE);

        $rows = collect($this->csvRows($this->actingWithAccess()->downloadCsv('general_ledger', self::RANGE)))
            ->filter(fn (array $cells) => \count($cells) === 10)->values()->slice(1);

        $this->assertCount($walk['total'] + 2 * \count($walk['accounts']), $rows);
        $byAccount = $rows->groupBy(0);
        foreach ($walk['accounts'] as $id => $account) {
            $exported = $byAccount[$account['number']]->values();
            $this->assertSame(__('report.finance.general_ledger.opening_row'), $exported->first()[6]);
            $this->assertSame(
                array_map(fn (array $row) => (string) $this->decimal($row['balance'])->toScale(2), $walk['lines'][$id]),
                $exported->slice(1, -1)->pluck(9)->values()->all(),
            );
            $this->assertSame((string) $this->decimal($account['closing'])->toScale(2), $exported->last()[9]);
        }
    }

    public function test_the_export_reads_past_one_chunk_without_losing_or_repeating_lines(): void {
        $count   = 2 * GeneralLedgerReport::CHUNK + 37;
        $dates   = ['2026-02-01 05:00:00', '2026-02-02 05:00:00', '2026-02-03 05:00:00'];
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $entries[] = [1.0, 0.0, $dates[$i % 3]];
        }
        $this->insertLegacyLines('1251.1', $entries);
        $this->postEntry('1251.1', '4100', 5, '2026-02-02 05:00:00');
        $query = ['account_id' => $this->coa['1251.1']->id];

        $rows = collect($this->csvRows($this->actingWithAccess()->downloadCsv('general_ledger', $query)))
            ->filter(fn (array $cells) => \count($cells) === 10)->values()->slice(1)->values();

        $this->assertCount($count + 1 + 2, $rows);
        $this->assertSame('1251.1', $rows[0][0], 'Nomor akun bertitik tidak diformat sebagai angka.');
        $balances = $rows->slice(1, -1)->pluck(9)->map(fn (string $value) => (float) $value)->values();
        $this->assertSame($count + 1, $balances->unique()->count());
        $this->assertSame(number_format($count + 5, 2, '.', ''), $rows->last()[9]);

        $this->actingWithAccess()->get(route('reports.export', ['report' => 'general_ledger', 'format' => 'pdf'] + $query))
            ->assertSessionHasErrors('export');
    }

    public function test_the_pdf_export_carries_the_check_result(): void {
        $this->postEntry('1100', '4100', 1500, '2026-02-05 05:00:00', description: 'Penjualan tunai');
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $this->actingWithAccess()->get(route('reports.export', ['report' => 'general_ledger', 'format' => 'pdf', 'account_id' => $this->coa['1100']->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringContainsString(__('report.finance.check.gl_closing.name') . ': ' . __('report.finance.check.status.ok'), implode("\n", $data['notes']));
        $this->assertSame('1.500,00', $data['kpi'][__('report.finance.general_ledger.kpi.closing')]);
        $this->assertCount(3, $data['rows']);
    }

    public function test_a_projection_that_drifted_after_reconciliation_fails_the_check(): void {
        $this->postEntry('1100', '4100', 100, '2026-02-05 05:00:00');
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
        DB::table('account_balances')->where('account_id', $this->coa['1100']->id)->update(['debit_total' => 90]);

        $check = $this->actingWithAccess()->props()['checks'][0];

        $this->assertSame(['gl_closing', 'failed', '90.0000', '100.0000'], [$check['key'], $check['status'], $check['expected'], $check['actual']]);
        $this->assertStringContainsString('1100', $check['detail']);
    }

    public function test_a_selected_account_without_movement_still_shows_its_balance(): void {
        $this->postEntry('1100', '4100', 75, '2026-01-05 05:00:00');

        $props = $this->actingWithAccess()->props(self::RANGE + ['account_id' => $this->coa['4100']->id]);

        $this->assertSame([], $props['rows']);
        $this->assertSame(['75.0000', '75.0000'], [$props['accounts'][0]['opening'], $props['accounts'][0]['closing']]);
        $this->assertSame(['ok'], array_column($props['checks'], 'status'));
        $this->assertSame('75.0000', array_column($props['kpi'], 'value', 'key')['closing']);

        $beyond = $this->actingWithAccess()->props(['account_id' => '', 'page' => 99]);
        $this->assertSame([[], []], [$beyond['rows'], $beyond['accounts']]);
    }

    public function test_a_balance_type_written_in_another_case_or_with_trailing_space_is_presented_as_credit_normal(): void {
        $this->postEntry('1100', '4100', 75, '2026-01-05 05:00:00');
        $reference = $this->actingWithAccess()->props(self::RANGE + ['account_id' => $this->coa['4100']->id])['accounts'][0];

        foreach (['Credit', 'credit '] as $variant) {
            DB::table('accounts')->where('id', $this->coa['4100']->id)->update(['balance_type' => $variant]);

            $account = $this->actingWithAccess()->props(self::RANGE + ['account_id' => $this->coa['4100']->id])['accounts'][0];

            $this->assertSame('credit', $account['balanceType'], "'{$variant}' disajikan sebagai saldo normal kredit.");
            $this->assertSame([$reference['opening'], $reference['closing']], [$account['opening'], $account['closing']]);
        }
    }

    public function test_an_empty_ledger_renders(): void {
        $response = $this->actingWithAccess()->get(route('reports.generalLedger'));

        $response->assertOk()->assertInertia(fn ($page) => $page->component('Report/GeneralLedgerDetail')->where('total', 0)->where('rows', [])->where('accounts', []));
        $this->assertStringContainsString(__('report.finance.general_ledger.title'), $this->downloadCsv('general_ledger'));
    }

    public function test_party_and_source_filters_narrow_the_balances_and_skip_the_comparison(): void {
        $customer = Customer::create(['name' => 'PT Pelanggan']);
        $source   = $this->makeStockEntry();
        $this->postEntry('1100', '4100', 10, '2026-01-05 05:00:00', party: $customer);
        $this->postEntry('1100', '4100', 20, '2026-02-05 05:00:00', party: $customer);
        $this->postEntry('1100', '4100', 40, '2026-02-06 05:00:00', source: $source);

        $byParty = $this->actingWithAccess()->props(self::RANGE + ['party_type' => Customer::class, 'party_id' => $customer->id]);
        $this->assertSame(['10.0000', '30.0000'], [$byParty['accounts'][0]['opening'], $byParty['accounts'][0]['closing']]);
        $this->assertSame(['skipped'], array_column($byParty['checks'], 'status'));
        $this->assertContains('narrowed', array_column($byParty['notices'], 'key'));

        $bySource = $this->actingWithAccess()->props(['source_type' => StockEntry::class, 'source_id' => $source->id, 'account_id' => '']);
        $this->assertSame(2, $bySource['total']);
        $this->assertContains('source_id', array_column($bySource['filterFields'], 'key'));

        $injected = $this->actingWithAccess()->props(['source_type' => "x' OR 1=1 --", 'party_type' => 'App\\Models\\User\\User']);
        $this->assertSame(0, $injected['total']);
    }

    public function test_links_and_names_follow_the_permissions_of_the_owning_modules(): void {
        $customer = Customer::create(['name' => 'PT Rahasia']);
        $source   = $this->makeStockEntry();
        $journal  = $this->postEntry('1100', '4100', 10, '2026-02-05 05:00:00', party: $customer, source: $source);
        $cashRow  = fn (array $props) => collect($props['rows'])->firstWhere('accountId', $this->coa['1100']->id);

        $ledgerOnly = $this->actingWithAccess()->props();
        $row        = $cashRow($ledgerOnly);
        $this->assertNull($row['journalUrl']);
        $this->assertNull($row['source']['code']);
        $this->assertNull($row['source']['url']);
        $this->assertNull($row['party']['name']);
        $this->assertNotContains('party_type', array_column($ledgerOnly['filterFields'], 'key'));
        $this->assertStringNotContainsString('PT Rahasia', json_encode($ledgerOnly));
        $this->assertStringNotContainsString($source->code, $this->actingWithAccess()->downloadCsv('general_ledger'));

        $full = $this->actingWithAccess([GeneralLedger::class, Journal::class, StockEntry::class, Customer::class])->props(['party_type' => Customer::class]);
        $row  = $cashRow($full);
        $this->assertSame(route('journals.show', $journal->id), $row['journalUrl']);
        $this->assertSame([$source->code, route('stockEntries.show', $source->id)], [$row['source']['code'], $row['source']['url']]);
        $this->assertSame('PT Rahasia', $row['party']['name']);
        $parties = collect($full['filterFields'])->firstWhere('key', 'party_id')['options'];
        $this->assertSame([['value' => (string) $customer->id, 'label' => 'PT Rahasia']], $parties);

        $creatorOnly = $this->actingWithAccess([GeneralLedger::class => [false], Journal::class => [true], Customer::class => [true]])->props(['party_type' => '']);
        $this->assertNull($cashRow($creatorOnly)['journalUrl']);
        $this->assertNull($cashRow($creatorOnly)['party']['name']);
    }

    public function test_a_branch_user_only_ever_sees_the_active_branch(): void {
        $mine   = Customer::create(['name' => 'Pelanggan Utara']);
        $theirs = Customer::create(['name' => 'Pelanggan Selatan']);
        $this->postEntry('1100', '4100', 111, '2026-02-05 05:00:00', $this->north->id, 'baris utara', $mine);
        $this->postEntry('1100', '4100', 999, '2026-02-05 05:00:00', $this->south->id, 'baris selatan', $theirs, $this->makeStockEntry());
        $as = fn () => $this->actingWithAccess([GeneralLedger::class, Customer::class], current: $this->north, branches: [$this->north]);

        $as();
        $props = $this->props(['branch_id' => $this->south->id, 'party_type' => Customer::class]);
        $this->assertSame(1, $props['total']);
        $this->assertSame([], collect($props['filterFields'])->firstWhere('key', 'source_type')['options'], 'Jenis dokumen cabang lain tidak ditawarkan.');
        $this->assertSame('111.0000', array_column($props['kpi'], 'value', 'key')['debit']);
        $parties = collect($props['filterFields'])->firstWhere('key', 'party_id')['options'];
        $this->assertSame(['Pelanggan Utara'], array_column($parties, 'label'));
        $this->assertStringNotContainsString('Pelanggan Selatan', (string) json_encode($props));
        $this->assertStringNotContainsString('999', (string) json_encode([$props['rows'], $props['accounts']]));

        $as();
        $csv = $this->downloadCsv('general_ledger', ['branch_id' => $this->south->id, 'party_type' => '']);
        $this->assertStringContainsString('111.00', $csv);
        $this->assertStringNotContainsString('999.00', $csv);
        $this->assertStringNotContainsString('baris selatan', $csv);
    }

    /**
     * Parameter DataTable (`sort`, `with`, `filter`, `show`, `group`, `fid`, `id`) tidak dibaca sama sekali.
     */
    public function test_table_parameters_from_the_request_are_ignored(): void {
        $this->postEntry('1100', '4100', 10, '2026-02-05 05:00:00');
        $this->postEntry('1100', '4100', 20, '2026-02-06 05:00:00');
        $plain = $this->actingWithAccess()->props();

        $injected = $this->actingWithAccess()->props([
            'sort'    => '-debit;DROP TABLE general_ledgers',
            'with'    => ['truncate', 'delete'],
            'filter'  => '1=1',
            'search'  => 'x',
            'show'    => 1,
            'group'   => 'account_id',
            'fid'     => 'x',
            'id'      => 'x',
            'columns' => ['password'],
        ]);

        $this->assertSame($plain['rows'], $injected['rows']);
        $this->assertSame(4, DB::table('general_ledgers')->count());
    }
}
