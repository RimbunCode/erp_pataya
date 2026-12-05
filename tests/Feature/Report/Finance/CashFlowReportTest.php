<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Core\FormatingSeries;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Helpdesk\Ticket;
use App\Models\Report\LedgerLineRow;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Report\Finance\FinanceConsistencyChecker;
use App\Services\Report\Finance\FinancialStatementBuilder;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 6.2-6.3 (Requirement 6, 9, 11): Arus Kas metode tidak langsung, rekonsiliasi dengan saldo kas
 * (P-9), pembatasan cabang (P-10), izin, filter, ekspor, dan laporan masalah. Angka golden ada di
 * `FinancialStatementGoldenTest`.
 */
class CashFlowReportTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, RefreshDatabase;

    private const QUARTER = ['date_from' => '2026-01-01', 'date_to' => '2026-03-31'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpReportContext();
        $this->account('1000', 'Aset', null, 'asset', 'debit');
        $this->account('1100', 'Kas', '1000', 'asset', 'debit');
        $this->account('1200', 'Piutang', '1000', 'asset', 'debit');
        $this->account('1500', 'Peralatan', '1000', 'asset', 'debit');
        $this->account('2000', 'Liabilitas', null, 'liability', 'credit');
        $this->account('2100', 'Utang Bank', '2000', 'liability', 'credit');
        $this->account('3000', 'Modal', null, 'equity', 'credit');
        $this->account('4000', 'Pendapatan', null, 'income', 'credit');
        $this->account('4100', 'Penjualan', '4000', 'income', 'credit');
        $this->account('5000', 'Beban', null, 'expense', 'debit');
        $this->account('5100', 'Sewa', '5000', 'expense', 'debit');
        // Akun induk tidak dapat diposting.
        DB::table('accounts')->whereIn('account_number', ['1000', '2000', '4000', '5000'])->update(['is_group' => true]);

        $this->setAccount('1100', ['cash_flow_category' => 'cash']);
        $this->setAccount('1200', ['cash_flow_category' => 'operating']);
        $this->setAccount('1500', ['cash_flow_category' => 'investing']);
        $this->setAccount('2100', ['cash_flow_category' => 'financing']);
        $this->setAccount('3000', ['cash_flow_category' => 'financing']);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function setAccount(string $number, array $values): void {
        DB::table('accounts')->where('account_number', $number)->update($values);
    }

    /** Modal 1.000, penjualan kredit 500, tertagih 300, beli peralatan 200, utang bank 400, sewa 50. */
    private function seedEntries(?string $branchId = null): void {
        $this->postEntry('1100', '3000', 1000, '2026-01-05 05:00:00', $branchId);
        $this->postEntry('1200', '4100', 500, '2026-01-10 05:00:00', $branchId);
        $this->postEntry('1100', '1200', 300, '2026-02-01 05:00:00', $branchId);
        $this->postEntry('1500', '1100', 200, '2026-02-02 05:00:00', $branchId);
        $this->postEntry('1100', '2100', 400, '2026-03-01 05:00:00', $branchId);
        $this->postEntry('5100', '1100', 50, '2026-03-02 05:00:00', $branchId);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function cashFlow(array $query = self::QUARTER, ?array $grants = null): array {
        return $this->actingWithAccess($grants ?? [GeneralLedger::class])->reportProps('reports.cashFlow', $query + ['compare_from' => '', 'compare_to' => '']);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, string|null> id baris => jumlah
     */
    private function byId(array $props): array {
        return array_column($props['rows'], 'amount', 'id');
    }

    private function accountId(string $number): string {
        return (string) $this->coa[$number]->id;
    }

    public function test_the_activities_explain_the_change_in_cash(): void {
        $this->seedEntries();

        $props = $this->cashFlow();
        $rows  = $this->byId($props);

        $this->assertSame(
            ['450.0000', '-200.0000', '250.0000', '-200.0000', '1400.0000', '1450.0000', '1450.0000', '0.0000', '1450.0000'],
            array_map(fn (string $id) => $rows[$id], [
                'virtual:cf_net_profit', 'total:cf_working_capital', 'total:cf_operating', 'total:cf_investing', 'total:cf_financing',
                'result:cf_activities', 'result:cf_cash_change', 'total:cf_cash_opening', 'total:cf_cash_closing',
            ]),
        );
        $this->assertArrayNotHasKey('total:cf_unclassified', $rows);
        $this->assertNotContains('unclassified', array_column($props['kpi'], 'key'));
        $this->assertSame(['cf_cash_change' => 'ok', 'cf_unclassified_detail' => 'ok', 'cf_net_profit' => 'ok'], array_column($props['checks'], 'status', 'key'));
        // Tiap akun neraca yang bergerak tampil pada kelompoknya dan dapat ditelusuri ke Buku Besar.
        $parents = array_column($props['rows'], 'parentId', 'id');
        $this->assertSame(
            ['section:cf_working_capital', 'section:cf_investing', 'section:cf_financing', 'section:cf_financing', 'section:cf_cash_closing'],
            [$parents[$this->accountId('1200')], $parents[$this->accountId('1500')], $parents[$this->accountId('2100')], $parents[$this->accountId('3000')], $parents['closing:' . $this->accountId('1100')]],
        );
        $this->assertSame($this->accountId('1100'), collect($props['rows'])->firstWhere('id', 'opening:' . $this->accountId('1100'))['accountId']);
        $this->assertSame(\count($props['rows']), \count(array_unique(array_column($props['rows'], 'id'))));
        $this->assertSame('2026-01-01', $props['ledgerQuery']['date_from']);
    }

    public function test_unclassified_changes_that_cancel_each_other_are_still_shown(): void {
        $this->seedEntries();
        $this->setAccount('1100', ['cash_flow_category' => null]);
        $this->setAccount('1200', ['cash_flow_category' => null]);

        // Hanya penagihan piutang pada rentang ini: kas dan piutang sama-sama belum berkategori.
        $props = $this->cashFlow(['date_from' => '2026-02-01', 'date_to' => '2026-02-01']);
        $rows  = $this->byId($props);

        $this->assertSame(['-300.0000', '300.0000', '0.0000'], [$rows[$this->accountId('1100')], $rows[$this->accountId('1200')], $rows['total:cf_unclassified']]);
    }

    public function test_an_unbalanced_legacy_journal_is_shown_as_its_own_cause(): void {
        $this->seedEntries();
        $journal = $this->postEntry('1100', '4100', 100, '2026-03-10 05:00:00');
        DB::table('journals')->where('id', $journal->id)->update(['legacy_unbalanced' => true]);
        DB::table('general_ledgers')->where('journal_id', $journal->id)->where('account_id', $this->accountId('1100'))->update(['debit' => 130]);

        $props = $this->cashFlow();
        $rows  = $this->byId($props);

        $this->assertSame(['30.0000', '30.0000'], [$rows['virtual:cf_imbalance'], $rows['total:cf_unclassified']]);
        $check = collect($props['checks'])->firstWhere('key', 'cf_cash_change');
        $this->assertSame('failed', $check['status']);
        $this->assertStringContainsString('finance:audit-gl', $check['detail']);
        $this->assertSame(__('report.finance.statement.virtual.cf_imbalance'), collect($props['rows'])->firstWhere('id', 'virtual:cf_imbalance')['label']);
        $this->assertStringNotContainsString('lintas cabang', $check['detail']);
        $this->assertSame('ok', collect($props['checks'])->firstWhere('key', 'cf_unclassified_detail')['status']);

        $without = $this->cashFlow(self::QUARTER + ['include_legacy' => '0']);
        $this->assertArrayNotHasKey('total:cf_unclassified', $this->byId($without));
        $this->assertSame('ok', collect($without['checks'])->firstWhere('key', 'cf_cash_change')['status']);
    }

    /**
     * Rincian "belum terklasifikasi" yang tidak berjumlah sama dengan totalnya (di sini: saldo akhir akun kas tidak
     * sejalan dengan mutasinya) membuat pemeriksaannya gagal dan tercatat di log.
     */
    public function test_a_breakdown_that_does_not_add_up_to_the_unclassified_total_fails_and_is_logged(): void {
        $balance   = fn (string $debit, string $credit, string $closing) => ['opening_balance' => '0', 'debit' => $debit, 'credit' => $credit, 'closing_balance' => $closing];
        $statement = app(FinancialStatementBuilder::class)->cashFlow([[
            $this->accountId('1100') => $balance('100', '0', '130'),
            $this->accountId('4100') => $balance('0', '100', '-100'),
        ]]);
        $logged = $this->recordLogs();

        [$check] = app(FinanceConsistencyChecker::class)->unclassifiedDetail([[
            'label'    => 'Q1',
            'expected' => $statement->total('unclassified'),
            'actual'   => $statement->total('unclassified_detail'),
        ]]);

        $this->assertSame(['cf_unclassified_detail', 'failed', '30.0000', '0.0000'], [$check['key'], $check['status'], $check['expected'], $check['actual']]);
        $this->assertSame(['warning'], $logged('cf_unclassified_detail'));
    }

    public function test_a_failed_breakdown_check_can_be_reported(): void {
        config(['report.issue_role' => 'IT']);
        Role::create(['name' => 'IT', 'description' => 'Tim IT', 'is_disabled' => false]);
        FormatingSeries::ensureExists(Ticket::class, 'Ticket', '#@[yy]/@[iiii]');
        Notification::fake();

        $this->withCredentials();
        $this->actingWithAccess()->postJson(route('reports.issues.store'), [
            'report' => 'cash_flow', 'kpi_rows' => 3, 'table_rows' => 3, 'check' => 'cf_unclassified_detail', 'url' => 'https://erp.test/reports/cash-flow',
        ])->assertCreated();
    }

    /** Keadaan awal sesudah deploy: satu-satunya penyebab akun belum berkategori. Layar tetap gagal, log cukup sekali. */
    public function test_a_failure_caused_only_by_uncategorized_accounts_is_logged_once_a_day_without_a_warning(): void {
        $this->seedEntries();
        DB::table('accounts')->update(['cash_flow_category' => null]);
        $logged = $this->recordLogs();

        foreach ([1, 2] as $visit) {
            $check = collect($this->cashFlow()['checks'])->firstWhere('key', 'cf_cash_change');
            $this->assertSame('failed', $check['status'], "kunjungan {$visit}");
        }
        $this->assertSame(['info'], $logged('cf_cash_change'));

        $this->travel(2)->days();
        $this->cashFlow();
        $this->assertSame(['info', 'info'], $logged('cf_cash_change'));
    }

    /** Catatan log dan penanda sekali sehari tidak ikut di dalam transaksi pembacaan laporan. */
    public function test_the_cash_check_is_logged_and_marked_after_the_report_transaction(): void {
        $this->seedEntries();
        $this->setAccount('1200', ['cash_flow_category' => null]);
        $outside = DB::transactionLevel();
        $levels  = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$levels): void {
            if (str_contains($event->key, 'cf-uncategorized-logged')) {
                $levels[] = ['marker', DB::transactionLevel()];
            }
        });
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$levels): void {
            if (($message->context['check'] ?? null) === 'cf_cash_change') {
                $levels[] = [$message->level, DB::transactionLevel()];
            }
        });

        $this->cashFlow();
        $this->setAccount('1500', ['cash_flow_category' => 'none']);
        $this->cashFlow();

        $this->assertSame([['marker', $outside], ['info', $outside], ['warning', $outside]], $levels);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function otherCauses(): array {
        return [
            'kategori none'               => [['cash_flow_category' => 'none']],
            'jenis laporan tidak dikenal' => [['report_type' => 'lain', 'cash_flow_category' => null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('otherCauses')]
    public function test_a_failure_with_any_other_cause_is_still_a_warning_every_time(array $values): void {
        $this->seedEntries();
        $this->setAccount('1200', ['cash_flow_category' => null]);
        $this->setAccount('1500', $values);
        $logged = $this->recordLogs();

        $this->cashFlow();
        $this->cashFlow();

        $this->assertSame(['warning', 'warning'], $logged('cf_cash_change'));
    }

    /** Kolom laporan hanya akun belum berkategori, kolom pembanding memuat jurnal tidak seimbang: tetap peringatan. */
    public function test_an_unbalanced_journal_in_the_comparison_column_is_still_a_warning(): void {
        $this->seedEntries();
        $journal = $this->postEntry('1100', '4100', 100, '2025-12-10 05:00:00');
        DB::table('journals')->where('id', $journal->id)->update(['legacy_unbalanced' => true]);
        DB::table('general_ledgers')->where('journal_id', $journal->id)->where('account_id', $this->accountId('1100'))->update(['debit' => 130]);
        $this->setAccount('1200', ['cash_flow_category' => null]);
        $logged = $this->recordLogs();

        $this->actingWithAccess()->reportProps('reports.cashFlow', self::QUARTER + ['compare_from' => '2025-12-01', 'compare_to' => '2025-12-31']);

        $this->assertSame(['warning'], $logged('cf_cash_change'));
    }

    /**
     * Jurnal yang barisnya berada pada cabang berbeda (data di luar mesin posting) seimbang secara gabungan tetapi tidak
     * per cabang, sehingga label laporan per cabang menyebut kemungkinan itu.
     */
    public function test_a_branch_report_mentions_cross_branch_journals_for_an_imbalance(): void {
        $this->seedEntries($this->north->id);
        $journal = $this->postEntry('1100', '4100', 70, '2026-03-10 05:00:00', $this->north->id);
        DB::table('general_ledgers')->where('journal_id', $journal->id)->where('account_id', $this->accountId('1100'))->update(['branch_id' => $this->south->id]);

        $north = $this->cashFlow(self::QUARTER + ['branch_id' => $this->north->id]);
        $row   = collect($north['rows'])->firstWhere('id', 'virtual:cf_imbalance');

        $this->assertSame('-70.0000', $row['amount']);
        $this->assertSame(__('report.finance.statement.virtual.cf_imbalance_branch'), $row['label']);
        $this->assertStringContainsString('lintas cabang', $row['label']);
        $this->assertStringContainsString('lintas cabang', collect($north['checks'])->firstWhere('key', 'cf_cash_change')['detail']);
        $this->assertSame('ok', collect($north['checks'])->firstWhere('key', 'cf_unclassified_detail')['status']);
        $this->assertArrayNotHasKey('virtual:cf_imbalance', $this->byId($this->cashFlow(self::QUARTER + ['branch_id' => ''])));
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function uncategorizedCounts(): array {
        return ['tepat batas' => [20], 'melewati batas' => [25]];
    }

    #[DataProvider('uncategorizedCounts')]
    public function test_the_page_shortens_long_lists_of_accounts_but_the_export_does_not(int $count): void {
        $numbers = array_map(fn (int $i) => (string) (1600 + $i), range(1, $count));
        foreach ($numbers as $number) {
            $this->account($number, "Akun {$number}", '1000', 'asset', 'debit');
            $this->postEntry($number, '4100', 1, '2026-02-01 05:00:00');
        }
        $message = fn (string $accounts) => __('report.finance.notice.statement.cash_flow_uncategorized', ['accounts' => $accounts]);
        $causes  = fn (string $accounts) => __('report.finance.check.cf_cash_change.accounts', ['accounts' => $accounts]);

        $props  = $this->cashFlow();
        $shown  = array_column($props['notices'], 'message', 'key')['cash_flow_uncategorized'];
        $detail = collect($props['checks'])->firstWhere('key', 'cf_cash_change')['detail'];

        $expected = implode(', ', \array_slice($numbers, 0, 20));
        if ($count > 20) {
            $expected = __('report.finance.notice.more_accounts', ['accounts' => $expected, 'count' => $count - 20]);
            $this->assertStringContainsString('dan 5 lainnya', $expected);
        }
        $this->assertSame($message($expected), $shown);
        $this->assertStringContainsString($causes($expected), $detail);

        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $this->actingWithAccess()->get(route('reports.export', ['report' => 'cash_flow', 'format' => 'pdf'] + self::QUARTER + ['compare_from' => '', 'compare_to' => '']))->assertOk();

        $this->assertContains($message(implode(', ', $numbers)), $data['notes']);
        $this->assertStringContainsString($causes(implode(', ', $numbers)), implode("\n", $data['notes']));
    }

    /**
     * Mencatat pesan log; hasilnya fungsi yang memberi level tiap catatan satu pemeriksaan.
     *
     * @return Closure(string): list<string>
     */
    private function recordLogs(): Closure {
        $messages = new \ArrayObject;
        Event::listen(MessageLogged::class, fn (MessageLogged $message) => $messages->append($message));

        return fn (string $check): array => array_values(array_map(
            fn (MessageLogged $message) => $message->level,
            array_filter($messages->getArrayCopy(), fn (MessageLogged $message) => ($message->context['check'] ?? null) === $check),
        ));
    }

    public function test_classification_problems_are_reported_and_a_category_on_a_profit_account_is_ignored(): void {
        $this->seedEntries();
        $this->setAccount('5100', ['cash_flow_category' => 'non_cash_adjustment']);
        $this->setAccount('1500', ['report_type' => 'lain', 'cash_flow_category' => 'investing']);
        $this->setAccount('1200', ['cash_flow_category' => 'tidak-dikenal']);

        $props = $this->cashFlow();
        $rows  = $this->byId($props);

        $this->assertSame('450.0000', $rows['virtual:cf_net_profit']);
        $this->assertArrayNotHasKey($this->accountId('5100'), $rows);
        $this->assertSame(['-200.0000', '-200.0000', '-400.0000'], [$rows[$this->accountId('1200')], $rows[$this->accountId('1500')], $rows['total:cf_unclassified']]);
        $notices = array_column($props['notices'], 'message', 'key');
        $this->assertStringContainsString('5100', $notices['cash_flow_category_ignored']);
        $this->assertStringContainsString('1200', $notices['cash_flow_uncategorized']);
        $this->assertSame(__('report.finance.notice.statement.unknown_report_type.cash_flow', ['accounts' => '1500']), $notices['unknown_report_type']);
    }

    public function test_a_cash_category_on_a_parent_account_only_does_not_count_as_a_cash_account(): void {
        $this->seedEntries();
        $this->setAccount('1100', ['cash_flow_category' => null]);
        $this->setAccount('1000', ['cash_flow_category' => 'cash']);

        $props = $this->cashFlow();

        $this->assertContains('cash_flow_no_cash_account', array_column($props['notices'], 'key'));
        $this->assertSame('failed', collect($props['checks'])->firstWhere('key', 'cf_cash_change')['status']);
        $this->assertSame('0.0000', $this->byId($props)['result:cf_cash_change']);
    }

    public function test_the_link_to_the_chart_of_accounts_needs_permission_on_accounts(): void {
        $this->setAccount('1200', ['cash_flow_category' => null]);
        $notice = fn (array $props) => collect($props['notices'])->firstWhere('key', 'cash_flow_uncategorized');

        $this->assertNull($notice($this->cashFlow())['url']);
        $this->assertSame(route('accounts.index'), $notice($this->cashFlow(grants: [GeneralLedger::class, Account::class]))['url']);
    }

    /**
     * P-9: pada jurnal, kategori, dan rentang acak (seed tetap), ketiga aktivitas ditambah rincian belum terklasifikasi
     * selalu sama dengan perubahan saldo akun kas yang dijumlahkan langsung dari baris jurnal; hasil proyeksi sama dengan
     * view.
     */
    public function test_the_activities_plus_the_listed_causes_always_equal_the_change_in_cash(): void {
        $random   = new Randomizer(new Mt19937(60501));
        $postable = ['1100', '1200', '1500', '2100', '3000', '4100', '5100'];
        for ($i = 0; $i < 60; $i++) {
            [$debit, $credit] = array_map(fn (int $key) => $postable[$key], $random->pickArrayKeys($postable, 2));
            $this->postEntry($debit, $credit, $random->getInt(1, 999999) / 100, sprintf('2026-%02d-%02d 05:00:00', $random->getInt(1, 6), $random->getInt(1, 28)));
        }
        $categories = [null, 'operating', 'investing', 'financing', 'cash', 'non_cash_adjustment', 'none'];

        for ($round = 0; $round < 12; $round++) {
            foreach (['1100', '1200', '1500', '2100', '3000'] as $number) {
                // Putaran pertama lengkap: tanpa kategori kosong, "belum terklasifikasi" harus nol.
                $category = $round === 0 ? $categories[$random->getInt(1, 5)] : $categories[$random->getInt(0, 6)];
                $this->setAccount($number, ['cash_flow_category' => $category]);
            }
            $from  = $random->getInt(1, 5);
            $range = ['date_from' => sprintf('2026-%02d-05', $from), 'date_to' => sprintf('2026-%02d-20', $random->getInt($from, 6))];
            $props = $this->cashFlow($range);
            $rows  = $this->byId($props);

            $cashIds = DB::table('accounts')->where('cash_flow_category', 'cash')->pluck('id')->all();
            $change  = BigDecimal::zero()->toScale(4);
            foreach (DB::table('report_ledger_line_view')->whereIn('account_id', $cashIds)->where('transaction_date', '>=', $range['date_from'])->where('transaction_date', '<', date('Y-m-d', strtotime($range['date_to'] . ' +1 day')))->get(['debit', 'credit']) as $line) {
                $change = $change->plus((string) $line->debit)->minus((string) $line->credit);
            }
            $this->assertTrue($change->isEqualTo($rows['result:cf_cash_change']), "putaran {$round}: perubahan kas");

            $causes = BigDecimal::zero()->toScale(4);
            foreach ($props['rows'] as $row) {
                if ($row['parentId'] === 'section:cf_unclassified') {
                    $causes = $causes->plus($row['amount']);
                }
            }
            $this->assertSame($rows['result:cf_cash_change'], (string) $causes->plus($rows['result:cf_activities']), "putaran {$round}: rekonsiliasi");
            $this->assertSame((string) $causes, $rows['total:cf_unclassified'] ?? '0.0000', "putaran {$round}: total belum terklasifikasi");
            $this->assertSame($rows['result:cf_activities'], (string) BigDecimal::of($rows['total:cf_operating'])->plus($rows['total:cf_investing'])->plus($rows['total:cf_financing']));
            $this->assertSame($rows['total:cf_cash_closing'], (string) BigDecimal::of($rows['total:cf_cash_opening'])->plus($rows['result:cf_cash_change']));
            $this->assertSame('ok', collect($props['checks'])->firstWhere('key', 'cf_net_profit')['status']);
            $this->assertSame('ok', collect($props['checks'])->firstWhere('key', 'cf_unclassified_detail')['status'], "putaran {$round}: rincian");
            if ($round === 0) {
                $this->assertTrue($causes->isZero());
            }

            // Jalur proyeksi memberi angka yang sama.
            $this->assertSame(0, Artisan::call('finance:rebuild-balances'));
            $this->assertSame(0, Artisan::call('finance:reconcile-balances'));
            $this->assertSame($props['rows'], $this->cashFlow($range)['rows'], "putaran {$round}: proyeksi");
            DB::table('cache')->delete();
            app('cache')->store()->flush();
        }
    }

    public function test_a_branch_never_sees_the_figures_of_another_branch(): void {
        $this->seedEntries($this->north->id);
        $this->postEntry('1100', '4100', 77, '2026-01-07 05:00:00', $this->south->id);

        $north = $this->actingWithAccess(current: $this->north, branches: [$this->north])
            ->reportProps('reports.cashFlow', self::QUARTER + ['branch_id' => $this->south->id, 'compare_from' => '', 'compare_to' => '']);

        $this->assertSame('1450.0000', $this->byId($north)['result:cf_cash_change']);
        $this->assertNotContains('branch_id', array_column($north['filterFields'], 'key'));

        $csv = $this->actingWithAccess(current: $this->north, branches: [$this->north])->downloadCsv('cash_flow', self::QUARTER + ['branch_id' => $this->south->id]);
        $this->assertStringContainsString('1450.00', $csv);
        $this->assertStringNotContainsString('1527.00', $csv);

        // Cabang utama bebas memilih.
        $this->assertSame('1527.0000', $this->byId($this->cashFlow(self::QUARTER + ['branch_id' => '']))['result:cf_cash_change']);
        $this->assertSame('77.0000', $this->byId($this->cashFlow(self::QUARTER + ['branch_id' => $this->south->id]))['result:cf_cash_change']);
    }

    public function test_a_user_without_a_branch_or_with_a_foreign_active_branch_is_refused(): void {
        foreach ([[null, []], [$this->south, [$this->north]]] as [$current, $branches]) {
            $this->actingWithAccess(current: $current, branches: $branches)->get(route('reports.cashFlow'))->assertForbidden();
            foreach (['csv', 'pdf'] as $format) {
                $this->actingWithAccess(current: $current, branches: $branches)->get(route('reports.export', ['report' => 'cash_flow', 'format' => $format]))->assertForbidden();
            }
        }
    }

    /**
     * @return array<string, array{0: array<int|string, mixed>}>
     */
    public static function insufficientGrants(): array {
        return [
            'tanpa izin'                 => [[]],
            'hanya izin Journal'         => [[Journal::class]],
            'hanya izin Akun'            => [[Account::class]],
            'hanya izin model baris'     => [[LedgerLineRow::class]],
            'GeneralLedger only_creator' => [[GeneralLedger::class => [true]]],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $grants
     */
    #[DataProvider('insufficientGrants')]
    public function test_the_page_exports_and_issue_reports_require_select_on_the_general_ledger(array $grants): void {
        $this->actingWithAccess($grants)->get(route('reports.cashFlow'))->assertForbidden();
        foreach (['csv', 'pdf'] as $format) {
            $this->actingWithAccess($grants)->get(route('reports.export', ['report' => 'cash_flow', 'format' => $format]))->assertForbidden();
        }
        $this->withCredentials();
        $this->actingWithAccess($grants)->postJson(route('reports.issues.store'), [
            'report' => 'cash_flow', 'kpi_rows' => 1, 'table_rows' => 1, 'check' => 'cf_cash_change', 'url' => 'https://erp.test/reports/cash-flow',
        ])->assertForbidden();
    }

    public function test_there_is_no_recount_endpoint(): void {
        $entry       = fn (string $model, array $actions) => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($actions, true)]]];
        $permissions = [GeneralLedger::class => $entry(GeneralLedger::class, ['select']), User::class => $entry(User::class, ['manage_roles'])];

        $this->actingAs($this->user)->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0'])
            ->get(route('reports.recount', ['report' => 'cash_flow']))->assertNotFound();
    }

    public function test_a_failed_cash_check_can_be_reported(): void {
        config(['report.issue_role' => 'IT']);
        Role::create(['name' => 'IT', 'description' => 'Tim IT', 'is_disabled' => false]);
        FormatingSeries::ensureExists(Ticket::class, 'Ticket', '#@[yy]/@[iiii]');
        Notification::fake();

        $this->withCredentials();
        $this->actingWithAccess()->postJson(route('reports.issues.store'), [
            'report' => 'cash_flow', 'kpi_rows' => 3, 'table_rows' => 3, 'check' => 'cf_cash_change', 'url' => 'https://erp.test/reports/cash-flow',
        ])->assertCreated();

        $this->assertStringContainsString(__('report.finance.check.cf_cash_change.name'), (string) DB::table('ticket_responses')->value('content'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidFilters(): array {
        return [
            'tanggal tidak sah'   => [['date_from' => '2026-13-01'], 'date_from'],
            'tanggal terbalik'    => [['date_from' => '2026-02-01', 'date_to' => '2026-01-01'], 'date_to'],
            'pembanding'          => [['compare_from' => '2026-02-01', 'compare_to' => '2026-01-01'], 'compare_to'],
            'injeksi tanggal'     => [['compare_to' => "2026-01-01' OR 1=1 --"], 'compare_to'],
            'mata uang lain'      => [['currency' => 'XYZ'], 'currency'],
            'periode tak dikenal' => [['fiscal_period_id' => 'tidak-ada'], 'fiscal_period_id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     */
    #[DataProvider('invalidFilters')]
    public function test_invalid_filter_values_are_rejected_and_not_remembered(array $query, string $field): void {
        $this->actingWithAccess()->get(route('reports.cashFlow', $query))->assertSessionHasErrors($field);

        $this->actingWithAccess()->get(route('reports.cashFlow'))->assertOk();
    }

    public function test_a_fiscal_period_together_with_a_date_range_is_rejected(): void {
        $period = (string) FiscalPeriod::query()->orderBy('start_date')->value('id');
        $query  = ['fiscal_period_id' => $period, 'date_from' => '2026-01-01'];

        $this->actingWithAccess()->get(route('reports.cashFlow', $query))->assertSessionHasErrors('date_from');
        foreach (['csv', 'pdf'] as $format) {
            $this->actingWithAccess()->get(route('reports.export', ['report' => 'cash_flow', 'format' => $format] + $query))->assertSessionHasErrors('date_from');
        }
    }

    public function test_the_default_range_is_the_current_fiscal_year_up_to_today(): void {
        $this->seedEntries();
        $this->travelTo('2026-02-15 05:00:00');

        $props = $this->actingWithAccess()->reportProps('reports.cashFlow');

        $defaults = array_column($props['filterFields'], 'default', 'key');
        $this->assertSame(['2026-01-01', '2026-02-15'], [$defaults['date_from'], $defaults['date_to']]);
        $this->assertSame('1100.0000', $this->byId($props)['result:cf_cash_change']);
        $this->assertEmpty(array_filter($props['filterValues']));
    }

    public function test_the_exports_are_flat_and_the_pdf_carries_the_notes(): void {
        $this->seedEntries();
        $this->setAccount('1500', ['cash_flow_category' => null, 'account_name' => '=HYPERLINK("x")']);

        $csv  = $this->actingWithAccess()->downloadCsv('cash_flow', self::QUARTER + ['compare_from' => '2026-01-01', 'compare_to' => '2026-01-31']);
        $rows = collect($this->csvRows($csv))->filter(fn (array $cells) => \count($cells) === 7)->values();

        $this->assertSame(__('report.finance.columns.comparative'), $rows[0][4]);
        $this->assertSame(['1500', '\'  =HYPERLINK("x")', '1', '-200.00', '0.00', '-200.00', ''], $rows->firstWhere(0, '1500'));
        $byName = $rows->keyBy(1);
        $this->assertSame(['1450.00', '1000.00'], [$byName[__('report.finance.statement.result.cf_cash_change')][3], $byName[__('report.finance.statement.result.cf_cash_change')][4]]);
        $this->assertStringContainsString(__('report.finance.cash_flow.title'), $csv);
        $this->assertContains([__('report.finance.cash_flow.basic_version')], $this->csvRows($csv));
        $this->assertStringContainsString('Penjualan aset belum dipisah', __('report.finance.cash_flow.basic_version'));

        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $this->actingWithAccess()->get(route('reports.export', ['report' => 'cash_flow', 'format' => 'pdf'] + self::QUARTER + ['compare_from' => '', 'compare_to' => '']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $notes = implode("\n", $data['notes']);
        $this->assertStringContainsString(__('report.finance.cash_flow.basic_version'), $notes);
        $this->assertStringContainsString(__('report.finance.notice.statement.cash_flow_uncategorized', ['accounts' => '1500']), $notes);
        $this->assertStringContainsString(__('report.finance.check.cf_cash_change.name') . ': ' . __('report.finance.check.status.failed'), $notes);
        $this->assertSame('-200,00', $data['kpi'][__('report.finance.cash_flow.kpi.unclassified')]);
    }
}
