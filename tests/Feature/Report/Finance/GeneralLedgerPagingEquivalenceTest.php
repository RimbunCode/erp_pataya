<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Inventory\StockEntry;
use App\Models\Sales\Customer;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Report\Finance\AccountBalanceSign;
use App\Services\Report\Finance\GeneralLedgerReport;
use App\Services\Report\Finance\LedgerFilter;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 9.1: kesetaraan paginasi dan ekspor Buku Besar setelah urutan dipindah dari satu ORDER BY atas
 * seluruh populasi ke urutan per akun. Hasil harus identik dengan urutan acuan `akun (nomor, id), tanggal, kode jurnal,
 * line_no, id` yang dihitung terpisah di sini dengan query langsung ke view.
 */
class GeneralLedgerPagingEquivalenceTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, RefreshDatabase;

    private PermissionChecker $permissions;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpLedgerReports();
        Customer::initPermissions();
        StockEntry::initPermissions();
        $this->permissions = new class extends PermissionChecker
        {
            public function __construct() {
                parent::__construct([]);
            }

            public function canAction(string $model, string $action, int $level = 0): bool {
                return true;
            }
        };
        $this->actingWithAccess([GeneralLedger::class], $this->branch);
    }

    /**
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

    /**
     * Akun 1100 tepat 50 baris (halaman pertama berakhir di batas akun), 1251.1 memuat lebih dari satu potongan ekspor
     * dengan tanggal yang sama (cabang cadangan ekspor), 1259 berukuran sedang, dan baris tanpa jurnal.
     */
    private function seedLedger(?Customer $customer = null): void {
        $dates = ['2026-02-01 05:00:00', '2026-02-02 05:00:00', '2026-02-02 05:00:00', '2026-03-01 05:00:00', '2026-03-15 05:00:00'];
        for ($i = 0; $i < 50; $i++) {
            $this->postEntry('1100', '4100', 10 + $i, $dates[$i % 5], party: $i % 4 === 0 ? $customer : null);
        }
        for ($i = 0; $i < 25; $i++) {
            $this->postEntry('1259', '4100', 5 + $i, $dates[($i + 1) % 5]);
        }
        for ($i = 0; $i < 10; $i++) {
            $this->postEntry('5100', '1251.1', 3 + $i, $dates[($i + 2) % 5]);
        }
        $legacy = [];
        for ($i = 0; $i < GeneralLedgerReport::CHUNK + 80; $i++) {
            $legacy[] = [1.0 + $i % 7, 0.0, '2026-02-02 05:00:00'];
        }
        $this->insertLegacyLines('1251.1', $legacy);
        $this->insertLegacyLines('5100', [[2.0, 0.0, '2026-02-01 05:00:00'], [0.0, 1.0, '2026-02-01 05:00:00']]);
    }

    /**
     * Seluruh baris acuan menurut urutan laporan, dengan syarat tambahan opsional.
     *
     * @param  array<string, string>  $where
     * @return list<object>
     */
    private function reference(array $where = [], ?array $window = null): array {
        $query = DB::table('report_ledger_line_view');
        foreach ($where as $column => $value) {
            $query->where($column, $value);
        }
        if ($window !== null) {
            $query->where('transaction_date', '>=', $window[0])->where('transaction_date', '<', $window[1]);
        }

        return $query->orderBy('account_number')->orderBy('account_id')->orderBy('transaction_date')
            ->orderByRaw("COALESCE(journal_code, '')")->orderByRaw('COALESCE(line_no, 0)')->orderBy('id')
            ->get()->all();
    }

    private function decimal(string $value): BigDecimal {
        return BigDecimal::of($value)->toScale(4);
    }

    /**
     * @param  array<string, string|null>  $values
     * @param  array<string, string>  $where  syarat acuan padanan filter
     * @param  array{0: string, 1: string}|null  $window  rentang tanggal simpan acuan (awal termasuk, akhir tidak)
     */
    private function assertEveryPageMatchesTheReference(array $values, array $where = [], int $minimum = 2 * GeneralLedgerReport::PER_PAGE, ?array $window = null): void {
        $report    = app(GeneralLedgerReport::class);
        $filter    = LedgerFilter::fromValues($values);
        $reference = $this->reference($where, $window);
        $this->assertGreaterThan($minimum, \count($reference));

        $summary = $report->summary($filter);
        $this->assertSame(\count($reference), $summary['total']);

        $running = [];
        $pages   = (int) ceil(\count($reference) / GeneralLedgerReport::PER_PAGE);
        for ($page = 1; $page <= $pages; $page++) {
            $offset   = ($page - 1) * GeneralLedgerReport::PER_PAGE;
            $expected = \array_slice($reference, $offset, GeneralLedgerReport::PER_PAGE);
            $result   = $report->page($filter, $page, $this->permissions);

            $this->assertSame(array_column($expected, 'id'), array_column($result['rows'], 'id'), "Halaman {$page}");
            $this->assertSame($summary['total'], $result['total']);

            // Saldo berjalan per baris dihitung ulang dari urutan acuan.
            $accounts = array_column($result['accounts'], null, 'id');
            foreach ($expected as $i => $row) {
                $running[$row->account_id] = ($running[$row->account_id] ?? BigDecimal::zero())->plus($this->decimal((string) $row->debit))->minus($this->decimal((string) $row->credit));
                $balance                   = AccountBalanceSign::present($running[$row->account_id], $row->balance_type);
                $this->assertSame((string) $balance->toScale(4), (string) $this->decimal($result['rows'][$i]['balance']), "Saldo baris {$row->id} halaman {$page} akun {$row->account_number} posisi {$i} offset {$offset} dari " . \count($reference));
            }

            // Penanda lanjutan: blok akun pertama bersambung dari halaman sebelumnya, blok terakhir ke halaman berikutnya.
            $first = $expected[0];
            $last  = $reference[$offset + GeneralLedgerReport::PER_PAGE] ?? null;
            foreach ($accounts as $id => $block) {
                $this->assertSame(
                    $offset > 0 && $id === $first->account_id && $reference[$offset - 1]->account_id === $id,
                    $block['continuesBefore'],
                    "continuesBefore halaman {$page} akun {$id}",
                );
                $this->assertSame($last !== null && $last->account_id === $id, $block['continuesAfter'], "continuesAfter halaman {$page} akun {$id}");
            }
            $this->assertSame(array_values(array_unique(array_column($expected, 'account_id'))), array_keys($accounts), "Blok akun halaman {$page}");
        }

        $this->assertSame([], $report->page($filter, $pages + 1, $this->permissions)['rows']);
    }

    /**
     * @param  array<string, string|null>  $values
     * @param  array<string, string>  $where
     */
    private function assertExportMatchesTheReference(array $values, array $where = []): void {
        $report  = app(GeneralLedgerReport::class);
        $filter  = LedgerFilter::fromValues($values);
        $summary = $report->summary($filter);

        $exported = [];
        $openings = 0;
        $totals   = 0;
        foreach ($report->export($filter, $summary, $this->permissions) as $entry) {
            match ($entry['kind']) {
                'opening' => $openings++,
                'total'   => $totals++,
                'line'    => $exported[$entry['account']['id']][] = $entry['line']['id'],
            };
        }

        $expected = [];
        foreach ($this->reference($where) as $row) {
            $expected[$row->account_id][] = $row->id;
        }

        $this->assertSame($expected, $exported);
        $this->assertSame(\count($expected), $openings);
        $this->assertSame(\count($expected), $totals);
    }

    public function test_every_page_matches_the_report_order_with_account_boundaries_and_ties(): void {
        $this->seedLedger();

        $this->assertEveryPageMatchesTheReference([]);
    }

    public function test_pages_match_for_a_date_range_an_account_and_a_party(): void {
        $customer = Customer::create(['name' => 'PT Pelanggan']);
        $this->seedLedger($customer);

        $this->assertEveryPageMatchesTheReference(['account_id' => $this->coa['1251.1']->id], ['account_id' => $this->coa['1251.1']->id]);
        $this->assertEveryPageMatchesTheReference(['party_type' => Customer::class, 'party_id' => $customer->id, 'date_from' => '2026-01-01'], ['partyable_id' => $customer->id], minimum: 10);
    }

    public function test_the_export_matches_the_report_order_past_one_chunk_of_identical_dates(): void {
        $this->seedLedger();

        $this->assertExportMatchesTheReference([]);
        $this->assertExportMatchesTheReference(['account_id' => $this->coa['1251.1']->id], ['account_id' => $this->coa['1251.1']->id]);
    }

    // ---------------------------------------------------------------- Task 9.2: ringkasan dari tabel dasar dan jendela tanggal

    /**
     * Populasi yang dirusak dengan segala cara yang membuat baris keluar dari view: baris dihapus lunak, jurnal batal
     * (`voided`), jurnal yang sudah dibalik (tetap masuk), jurnal legacy tak seimbang, dan baris tanpa jurnal. Tiga cabang.
     *
     * @return array{customer: Customer}
     */
    private function seedMixedLedger(): array {
        $customer = Customer::create(['name' => 'PT Campuran']);
        $dates    = ['2026-02-01 05:00:00', '2026-02-02 05:00:00', '2026-02-02 05:00:00', '2026-03-01 05:00:00', '2026-03-15 05:00:00', '2026-04-20 05:00:00'];
        $branches = [$this->branch->id, $this->north->id, $this->south->id];

        $journals = [];
        for ($i = 0; $i < 90; $i++) {
            $journals[] = $this->postEntry($i % 3 === 0 ? '1259' : '1100', '4100', 10 + $i * 1.25, $dates[$i % 6], $branches[$i % 3], party: $i % 4 === 0 ? $customer : null);
        }
        DB::table('journals')->where('id', $journals[5]->id)->update(['status' => 'voided']);
        DB::table('journals')->where('id', $journals[11]->id)->update(['status' => 'voided']);
        DB::table('journals')->where('id', $journals[17]->id)->update(['legacy_unbalanced' => true]);
        app(JournalReversalService::class)->reverse($journals[23], CarbonImmutable::parse('2026-03-20 05:00:00', 'UTC'));
        // Hapus lunak (kolom `deleted_at`) langsung di tabel: satu baris dari satu jurnal, dan seluruh baris jurnal lain.
        DB::table('general_ledgers')->where('journal_id', $journals[29]->id)->orderBy('id')->limit(1)->update(['deleted_at' => '2026-03-01 00:00:00']);
        DB::table('general_ledgers')->where('journal_id', $journals[41]->id)->update(['deleted_at' => '2026-03-01 00:00:00']);
        $this->insertLegacyLines('5100', [[2.5, 0.0, '2026-02-01 05:00:00'], [0.0, 1.5, '2026-03-01 05:00:00'], [4.0, 0.0, '2026-02-02 05:00:00']]);

        return ['customer' => $customer];
    }

    /**
     * Acuan mandiri: baris view dibaca apa adanya lalu disaring dan dijumlahkan di PHP (bukan lewat query laporan).
     *
     * @param  callable(object): bool  $keep
     * @return array<string, array{rows: int, debit: string, credit: string}>
     */
    private function referenceMovements(callable $keep): array {
        $movements = [];
        foreach (DB::table('report_ledger_line_view')->get() as $row) {
            if (! $keep($row)) {
                continue;
            }
            $movements[$row->account_id] ??= ['rows' => 0, 'debit' => BigDecimal::zero(), 'credit' => BigDecimal::zero()];
            $movements[$row->account_id]['rows']++;
            $movements[$row->account_id]['debit']  = $movements[$row->account_id]['debit']->plus($this->decimal((string) $row->debit));
            $movements[$row->account_id]['credit'] = $movements[$row->account_id]['credit']->plus($this->decimal((string) $row->credit));
        }
        ksort($movements);

        return array_map(fn (array $m) => ['rows' => $m['rows'], 'debit' => (string) $m['debit'], 'credit' => (string) $m['credit']], $movements);
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array<string, array{rows: int, debit: string, credit: string}>
     */
    private function reportMovements(array $values): array {
        $movements = app(GeneralLedgerReport::class)->summary(LedgerFilter::fromValues($values))['movements'];
        ksort($movements);

        return array_map(fn (array $m) => ['rows' => $m['rows'], 'debit' => (string) $m['debit']->toScale(4), 'credit' => (string) $m['credit']->toScale(4)], $movements);
    }

    /**
     * @return list<string> SQL yang dijalankan `summary()`
     */
    private function summaryQueries(array $values): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(GeneralLedgerReport::class)->summary(LedgerFilter::fromValues($values));
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }

    private function aggregatesFromBaseTables(array $queries): bool {
        foreach ($queries as $sql) {
            if (stripos($sql, 'count(*) as line_count') !== false) {
                $plain = str_replace(['"', '`'], '', $sql);

                return str_contains($plain, 'from general_ledgers as gl') && ! str_contains($plain, 'report_ledger_line_view');
            }
        }

        return false;
    }

    public function test_the_population_summary_read_from_the_base_tables_equals_the_view_for_every_filter(): void {
        ['customer' => $customer] = $this->seedMixedLedger();
        $this->assertSame(['posted', 'reversed', 'voided'], DB::table('journals')->distinct()->orderBy('status')->pluck('status')->all(), 'Fixture memuat jurnal batal dan dibalik.');
        $this->assertGreaterThan(0, DB::table('general_ledgers')->whereNotNull('deleted_at')->count());

        $range = ['date_from' => '2026-02-02', 'date_to' => '2026-03-15'];
        $cases = [
            'tanpa filter'        => [[], fn (object $r) => true],
            'rentang tanggal'     => [$range, fn (object $r) => $r->transaction_date >= '2026-02-02 00:00:00' && $r->transaction_date < '2026-03-16 00:00:00'],
            'akun'                => [['account_id' => $this->coa['1100']->id], fn (object $r) => $r->account_id === $this->coa['1100']->id],
            'pihak'               => [['party_type' => Customer::class, 'party_id' => $customer->id], fn (object $r) => $r->partyable_id === $customer->id],
            'cabang'              => [['branch_id' => $this->north->id], fn (object $r) => $r->branch_id === $this->north->id],
            'rentang dan cabang'  => [$range + ['branch_id' => $this->south->id], fn (object $r) => $r->branch_id === $this->south->id && $r->transaction_date >= '2026-02-02 00:00:00' && $r->transaction_date < '2026-03-16 00:00:00'],
            'tanpa jurnal legacy' => [['include_legacy' => '0'], fn (object $r) => (int) $r->legacy_unbalanced === 0],
        ];
        foreach ($cases as $name => [$values, $keep]) {
            $expected = $this->referenceMovements($keep);
            $this->assertNotSame([], $expected, $name);
            $this->assertSame($expected, $this->reportMovements($values), $name);
        }

        // Jalur tabel dasar benar-benar dipakai bila syaratnya dapat dipetakan, dan view dipakai bila tidak (syarat tidak dibuang).
        $this->assertTrue($this->aggregatesFromBaseTables($this->summaryQueries([])));
        $this->assertTrue($this->aggregatesFromBaseTables($this->summaryQueries($range + ['branch_id' => $this->north->id, 'account_id' => $this->coa['1100']->id])));
        $this->assertFalse($this->aggregatesFromBaseTables($this->summaryQueries(['include_legacy' => '0'])), 'legacy_unbalanced hanya ada di view.');
        $this->assertFalse($this->aggregatesFromBaseTables($this->summaryQueries(['source_type' => Journal::class])), 'source_type hanya ada di view.');
    }

    public function test_the_population_summary_of_a_branch_restricted_user_stays_inside_their_branch(): void {
        $this->seedMixedLedger();
        $this->assertNotSame(
            $this->referenceMovements(fn (object $r) => true),
            $this->referenceMovements(fn (object $r) => $r->branch_id === $this->north->id),
            'Fixture memuat baris di cabang lain.',
        );

        $this->actingWithAccess([GeneralLedger::class], $this->north, [$this->north]);

        $this->assertSame($this->referenceMovements(fn (object $r) => $r->branch_id === $this->north->id), $this->reportMovements([]));
        $this->assertTrue($this->aggregatesFromBaseTables($this->summaryQueries([])), 'Batas cabang ikut dipetakan, bukan jatuh ke view.');
        // Cabang efektif pengguna terbatas selalu cabang aktifnya: penyaring cabang lain tidak melonggarkan batas itu.
        $this->assertSame($this->referenceMovements(fn (object $r) => $r->branch_id === $this->north->id), $this->reportMovements(['branch_id' => $this->south->id]));
    }

    public function test_every_page_matches_the_reference_when_the_population_has_deleted_lines_voided_journals_and_branches(): void {
        $customer = $this->seedMixedLedger()['customer'];

        $this->assertEveryPageMatchesTheReference([], minimum: 40);
        $this->assertEveryPageMatchesTheReference(['account_id' => $this->coa['1100']->id], ['account_id' => $this->coa['1100']->id], minimum: 20);
        $this->assertEveryPageMatchesTheReference(['party_type' => Customer::class, 'party_id' => $customer->id], ['partyable_id' => $customer->id], minimum: 10);
        $this->assertEveryPageMatchesTheReference(['branch_id' => $this->north->id], ['branch_id' => $this->north->id], minimum: 10);
        // Rentang yang berawal sebelum baris pertama (saldo awal nol, seperti pembanding saldo berjalan di atas) dan berakhir di tengah data.
        $this->assertEveryPageMatchesTheReference(['date_from' => '2026-01-01', 'date_to' => '2026-03-15'], minimum: 10, window: ['2026-01-01 00:00:00', '2026-03-16 00:00:00']);
    }

    public function test_a_page_in_a_large_account_matches_the_reference_from_both_ends_of_the_account(): void {
        // Satu akun besar dengan tanggal berulang (kelompok tanggal sama melintasi batas halaman) di kedua paruh akun.
        $dates = ['2026-02-01 05:00:00', '2026-02-01 05:00:00', '2026-02-02 05:00:00', '2026-02-03 05:00:00', '2026-02-03 05:00:00', '2026-02-03 05:00:00', '2026-02-04 05:00:00'];
        for ($i = 0; $i < 260; $i++) {
            $this->postEntry('1100', '4100', 5 + $i, $dates[($i * 3) % \count($dates)]);
        }

        $report    = app(GeneralLedgerReport::class);
        $filter    = LedgerFilter::fromValues(['account_id' => $this->coa['1100']->id]);
        $reference = $this->reference(['account_id' => $this->coa['1100']->id]);
        $this->assertCount(260, $reference);
        $pages = (int) ceil(\count($reference) / GeneralLedgerReport::PER_PAGE);

        // Halaman diminta tidak berurutan (awal, akhir, tengah) supaya tidak ada keadaan yang terbawa antarhalaman.
        foreach ([1, $pages, 3, $pages - 1, 2] as $page) {
            $expected = \array_slice($reference, ($page - 1) * GeneralLedgerReport::PER_PAGE, GeneralLedgerReport::PER_PAGE);
            $result   = $report->page($filter, $page, $this->permissions);

            $this->assertSame(array_column($expected, 'id'), array_column($result['rows'], 'id'), "Halaman {$page}");

            // Saldo awal halaman = jumlah baris acuan sebelum halaman (bukti `prior`).
            $before  = \array_slice($reference, 0, ($page - 1) * GeneralLedgerReport::PER_PAGE);
            $opening = BigDecimal::zero();
            foreach ($before as $row) {
                $opening = $opening->plus($this->decimal((string) $row->debit))->minus($this->decimal((string) $row->credit));
            }
            $this->assertSame((string) AccountBalanceSign::present($opening, 'debit')->toScale(4), (string) $this->decimal($result['accounts'][0]['carried']), "Saldo bawaan halaman {$page}");
        }
    }
}
