<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\GeneralLedger;
use App\Models\Inventory\StockEntry;
use App\Models\Sales\Customer;
use App\Services\Core\PermissionChecker;
use App\Services\Report\Finance\AccountBalanceSign;
use App\Services\Report\Finance\GeneralLedgerReport;
use App\Services\Report\Finance\LedgerFilter;
use Brick\Math\BigDecimal;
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
    private function reference(array $where = []): array {
        $query = DB::table('report_ledger_line_view');
        foreach ($where as $column => $value) {
            $query->where($column, $value);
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
     */
    private function assertEveryPageMatchesTheReference(array $values, array $where = [], int $minimum = 2 * GeneralLedgerReport::PER_PAGE): void {
        $report    = app(GeneralLedgerReport::class);
        $filter    = LedgerFilter::fromValues($values);
        $reference = $this->reference($where);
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
                $this->assertSame((string) $balance->toScale(4), (string) $this->decimal($result['rows'][$i]['balance']), "Saldo baris {$row->id}");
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
}
