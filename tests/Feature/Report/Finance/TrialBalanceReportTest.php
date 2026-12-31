<?php

namespace Tests\Feature\Report\Finance;

use App\Enums\FormStatus;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Helpdesk\Ticket;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Model;
use App\Models\Report\LedgerLineRow;
use App\Models\Sales\Customer;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use App\Services\Report\Finance\FinancialStatementBuilder;
use App\Services\Report\Finance\StatementNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 4: Neraca Saldo (Requirement 2.1-2.3, 2.7, 9, 11.2; P-1 dan P-10).
 */
class TrialBalanceReportTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, RefreshDatabase;

    private const FEBRUARY = ['date_from' => '2026-02-01', 'date_to' => '2026-02-28'];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpLedgerReports();
    }

    private function seedBasicEntries(): void {
        $this->postEntry('1100', '4100', 1000, '2026-01-10 05:00:00', $this->north->id);
        $this->postEntry('1251.1', '1100', 400, '2026-02-05 05:00:00', $this->north->id);
        $this->postEntry('5100', '1259', 30, '2026-02-20 05:00:00', $this->south->id);
        $this->postEntry('1100', '4100', 250, '2026-02-21 05:00:00', $this->south->id);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = []): array {
        return $this->reportProps('reports.trialBalance', $query);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, array<string, mixed>> nomor akun => baris
     */
    private function byNumber(array $props): array {
        return array_column($props['rows'], null, 'number');
    }

    /**
     * @param  array<string, mixed>  $props
     * @return list<string> nomor akun terurut
     */
    private function numbers(array $props): array {
        $numbers = array_column($props['rows'], 'number');
        sort($numbers, SORT_STRING);

        return $numbers;
    }

    private function amounts(array $row): array {
        return [$row['opening'], $row['debit'], $row['credit'], $row['closing']];
    }

    private function pendingPosting(string $status, string $createdAt, ?string $type = null, ?string $id = null): void {
        $row = GlPostingStatus::create([
            'referenceable_type' => $type ?? 'App\\Models\\Tidak\\Ada',
            'referenceable_id'   => $id ?? (string) Str::ulid(),
            'status'             => $status,
        ]);
        DB::table('gl_posting_statuses')->where('id', $row->id)->update(['created_at' => $createdAt]);
    }

    public function test_balances_roll_up_the_tree_and_debits_equal_credits(): void {
        $this->seedBasicEntries();

        $response = $this->actingWithAccess()->get(route('reports.trialBalance', self::FEBRUARY));
        $response->assertOk()->assertInertia(fn ($page) => $page->component('Report/TrialBalance'));
        $props = $response->viewData('page')['props'];
        $rows  = $this->byNumber($props);

        $this->assertSame(['1000.0000', '250.0000', '400.0000', '850.0000'], $this->amounts($rows['1100']));
        $this->assertSame(['0.0000', '400.0000', '0.0000', '400.0000'], $this->amounts($rows['1251.1']));
        // Akun kontra disajikan menurut saldo normalnya (kredit) dan mengurangi induk yang bersaldo normal debit.
        $this->assertSame(['0.0000', '0.0000', '30.0000', '30.0000'], $this->amounts($rows['1259']));
        $this->assertSame(['0.0000', '400.0000', '30.0000', '370.0000'], $this->amounts($rows['1250']));
        $this->assertSame(['1000.0000', '650.0000', '430.0000', '1220.0000'], $this->amounts($rows['1000']));
        $this->assertSame(['1000.0000', '0.0000', '250.0000', '1250.0000'], $this->amounts($rows['4000']));
        $this->assertSame([2, true, $rows['1250']['id']], [$rows['1251.1']['level'], $rows['1250']['hasChildren'], $rows['1251.1']['parentId']]);

        $this->assertSame([
            'opening_debit' => '1000.0000', 'opening_credit' => '1000.0000',
            'debit'         => '680.0000', 'credit' => '680.0000',
            'closing_debit' => '1280.0000', 'closing_credit' => '1280.0000',
        ], $props['totals']);
        $this->assertSame(['ok', 'ok'], array_column($props['checks'], 'status'));
        $this->assertSame('', $props['ledgerQuery']['account_id']);
        $this->assertSame('2026-02-01', $props['ledgerQuery']['date_from']);
    }

    /**
     * Akun grup dengan baris lamanya sendiri: angkanya di Neraca Saldo mencakup turunan, jadi bagian akun itu sendiri
     * dikirim terpisah dan harus sama dengan Buku Besarnya.
     */
    public function test_a_group_account_with_its_own_lines_reports_them_so_they_match_its_ledger(): void {
        $this->postEntry('1250', '4100', 7, '2026-01-10 05:00:00');
        $this->postEntry('1250', '4100', 5, '2026-02-10 05:00:00');
        $this->postEntry('1100', '1259', 3, '2026-02-11 05:00:00');
        $this->postEntry('1251.1', '4100', 100, '2026-02-12 05:00:00');

        $rows = $this->byNumber($this->actingWithAccess()->props(self::FEBRUARY));

        $this->assertSame(['opening' => '7.0000', 'debit' => '5.0000', 'credit' => '0.0000', 'closing' => '12.0000'], $rows['1250']['own']);
        $this->assertSame(['7.0000', '105.0000', '3.0000', '109.0000'], $this->amounts($rows['1250']));
        // Induk tanpa baris sendiri dan akun tanpa anak tidak membawanya.
        $this->assertNull($rows['1000']['own']);
        $this->assertNull($rows['1251.1']['own']);

        $ledger = $this->actingWithAccess()->reportProps('reports.generalLedger', self::FEBRUARY + ['account_id' => $rows['1250']['id']]);
        $block  = $ledger['accounts'][0];
        $this->assertSame($rows['1250']['own'], array_intersect_key($block, $rows['1250']['own']));
    }

    /**
     * Induk bernomor titik dengan baris sendiri, di atas satu anak.
     */
    private function seedGroupWithItsOwnLines(): void {
        $this->account('1251.10', 'Suku Cadang', '1251.1', 'asset', 'debit');
        $this->postEntry('1251.1', '4100', 7, '2026-01-10 05:00:00');
        $this->postEntry('1251.1', '4100', 5, '2026-02-10 05:00:00');
        $this->postEntry('1251.10', '4100', 100, '2026-02-12 05:00:00');
    }

    public function test_the_csv_export_shows_a_group_accounts_own_amounts_without_counting_them_twice(): void {
        $this->seedGroupWithItsOwnLines();

        $csv   = $this->actingWithAccess()->downloadCsv('trial_balance', self::FEBRUARY);
        $table = array_values(array_filter($this->csvRows($csv), fn (array $cells) => \count($cells) === 8));
        $at    = array_search(['1251.1', '    Peralatan', '2', 'Debit', '7.00', '105.00', '0.00', '112.00'], $table, true);

        $this->assertNotFalse($at);
        // Tepat di bawah induknya, sebelum anaknya; nomor akun utuh.
        $this->assertSame(['1251.1', '      Peralatan (akun ini sendiri)', '3', 'Debit', '7.00', '5.00', '0.00', '12.00'], $table[$at + 1]);
        $this->assertSame(['1251.10', '      Suku Cadang', '3', 'Debit', '0.00', '100.00', '0.00', '100.00'], $table[$at + 2]);
        // Induk tanpa baris sendiri dan akun tanpa anak tidak mendapat baris tambahan.
        $this->assertSame(1, substr_count($csv, '(akun ini sendiri)'));
        // Total tidak menghitung baris itu lagi.
        $total = $table[array_key_last($table)];
        $this->assertSame([__('report.finance.total'), '105.00', '105.00'], [$total[1], $total[5], $total[6]]);
    }

    public function test_the_pdf_export_shows_a_group_accounts_own_amounts_without_counting_them_twice(): void {
        $this->seedGroupWithItsOwnLines();
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $this->actingWithAccess()->get(route('reports.export', ['report' => 'trial_balance', 'format' => 'pdf'] + self::FEBRUARY))->assertOk();

        // Indentasi PDF memakai spasi tak terpisah; spasi biasa dilipat di HTML.
        $indent = fn (int $level) => str_repeat("\u{00A0}", $level * 4);
        $names  = array_column($data['rows'], 1);
        $at     = array_search($indent(3) . 'Peralatan (akun ini sendiri)', $names, true);
        $this->assertNotFalse($at);
        $this->assertSame(['1251.1', $indent(2) . 'Peralatan', '2', 'Debit', '7,00', '105,00', '0,00', '112,00'], $data['rows'][$at - 1]);
        $this->assertSame(['1251.1', $indent(3) . 'Peralatan (akun ini sendiri)', '3', 'Debit', '7,00', '5,00', '0,00', '12,00'], $data['rows'][$at]);
        $total = $data['rows'][array_key_last($data['rows'])];
        $this->assertSame(['105,00', '105,00'], [$total[5], $total[6]]);
        $this->assertSame('105,00', $data['kpi'][__('report.finance.trial_balance.kpi.debit')]);
    }

    public function test_it_lists_every_account_unless_only_transacting_ones_are_requested(): void {
        $this->postEntry('1100', '4100', 10, '2026-02-05 05:00:00');
        $this->account('6000', 'Dihapus Tanpa Transaksi', null, 'expense', 'debit');
        DB::table('accounts')->where('id', $this->coa['6000']->id)->update(['deleted_at' => now()]);
        $this->account('6100', 'Dihapus Bertransaksi', null, 'expense', 'debit');
        $this->postEntry('6100', '1100', 4, '2026-02-06 05:00:00');
        DB::table('accounts')->where('id', $this->coa['6100']->id)->update(['deleted_at' => now()]);

        $all = $this->actingWithAccess()->props();
        $this->assertSame(['1000', '1100', '1250', '1251.1', '1259', '4000', '4100', '5100', '6100'], $this->numbers($all));
        $this->assertSame('4.0000', $this->byNumber($all)['6100']['closing']);

        $active = $this->actingWithAccess()->props(['only_active' => '1']);
        $this->assertSame(['1000', '1100', '4000', '4100', '6100'], $this->numbers($active));
        $this->assertSame('14.0000', $active['totals']['debit']);
        $this->assertArrayHasKey(__('report.filter.only_active'), $active['filters']);
    }

    public function test_an_empty_ledger_is_balanced(): void {
        $props = $this->actingWithAccess()->props();

        $this->assertSame('0.0000', $props['totals']['debit']);
        $this->assertSame(['ok', 'ok'], array_column($props['checks'], 'status'));
        $this->assertSame('0.0000', $this->byNumber($props)['1000']['closing']);

        $this->assertSame([], $this->actingWithAccess()->props(['only_active' => '1'])['rows']);
    }

    /**
     * P-1 pada data acak (benih tetap), lewat agregasi langsung dan lewat proyeksi.
     */
    public function test_random_journals_stay_balanced_on_both_sources(): void {
        $random   = new Randomizer(new Mt19937(11));
        $postable = ['1100', '1251.1', '1259', '4100', '5100', '1250'];
        for ($i = 0; $i < 60; $i++) {
            [$debit, $credit] = array_slice($random->shuffleArray($postable), 0, 2);
            $date             = sprintf('2026-%02d-%02d 05:00:00', $random->getInt(1, 12), $random->getInt(1, 28));
            $this->postEntry($debit, $credit, $random->getInt(1, 9_999_999) / 100, $date, [$this->north, $this->south][$random->getInt(0, 1)]->id);
        }
        $range = ['date_from' => '2026-03-15', 'date_to' => '2026-09-10'];

        $direct = $this->actingWithAccess()->props($range);
        $this->assertContains('projection', array_column($direct['notices'], 'key'));
        $this->artisan('finance:reconcile-balances')->assertSuccessful();
        $projected = $this->actingWithAccess()->props($range);

        $this->assertNotContains('projection', array_column($projected['notices'], 'key'));
        $this->assertSame($direct['rows'], $projected['rows']);
        $this->assertSame($projected['totals']['debit'], $projected['totals']['credit']);
        $this->assertSame($projected['totals']['closing_debit'], $projected['totals']['closing_credit']);
        $this->assertSame(['ok', 'ok'], array_column($projected['checks'], 'status'));
    }

    public function test_an_unbalanced_legacy_journal_fails_the_check_and_is_noted(): void {
        $this->seedBasicEntries();
        $journal = $this->postEntry('1100', '4100', 5, '2026-02-22 05:00:00');
        DB::table('journals')->where('id', $journal->id)->update(['legacy_unbalanced' => true]);
        DB::table('general_ledgers')->where('journal_id', $journal->id)->where('debit', '>', 0)->update(['debit' => 7]);

        $props = $this->actingWithAccess()->props(self::FEBRUARY);
        $this->assertSame(['failed', 'failed'], array_column($props['checks'], 'status'));
        $this->assertContains('legacy_unbalanced', array_column($props['notices'], 'key'));

        $without = $this->actingWithAccess()->props(self::FEBRUARY + ['include_legacy' => '0']);
        $this->assertSame(['ok', 'ok'], array_column($without['checks'], 'status'));
        $this->assertStringContainsString(__('report.finance.notice.legacy_excluded'), implode(' ', array_column($without['notices'], 'message')));
    }

    public function test_the_posting_lag_banner_counts_pending_and_failed_postings_up_to_the_end(): void {
        $this->assertNotContains('posting_lag', array_column($this->actingWithAccess()->props(self::FEBRUARY)['notices'], 'key'));

        $this->pendingPosting(FormStatus::PENDING->value, '2026-02-10 00:00:00');
        $this->pendingPosting(FormStatus::FAILED->value, '2026-02-28 16:59:59'); // 23.59 WIB hari terakhir
        $this->pendingPosting(FormStatus::PENDING->value, '2026-02-28 17:00:00'); // sudah 1 Maret WIB
        $this->pendingPosting(FormStatus::COMPLETED->value, '2026-02-10 00:00:00');

        $notice = collect($this->actingWithAccess()->props(self::FEBRUARY)['notices'])->firstWhere('key', 'posting_lag');
        $this->assertSame(__('report.finance.notice.posting_lag', ['total' => 2, 'pending' => 1, 'failed' => 1]), $notice['message']);
        $this->assertNull($notice['url'], 'Tanpa izin monitoring tidak ada tautan.');

        $linked = collect($this->actingWithAccess([GeneralLedger::class, GlPostingStatus::class])->props(self::FEBRUARY)['notices'])->firstWhere('key', 'posting_lag');
        $this->assertSame(route('gl-posting-statuses.index'), $linked['url']);
    }

    public function test_the_posting_lag_of_a_branch_report_skips_documents_of_other_branches(): void {
        // Tanpa event model: hook audit memuat relasi aset yang tidak diperlukan di sini.
        $document = fn (string $branchId): string => Model::withoutEvents(fn () => AssetValueAdjustment::factory()
            ->create(['branch_id' => $branchId, 'difference_account_id' => $this->coa['5100']->id]))
            ->id;
        $message    = fn (array $props) => collect($props['notices'])->firstWhere('key', 'posting_lag')['message'] ?? null;
        $northProps = fn () => $this->actingWithAccess(current: $this->north, branches: [$this->north])->props();
        $own        = __('report.finance.notice.posting_lag', ['total' => 1, 'pending' => 1, 'failed' => 0]);
        $unknown    = __('report.finance.notice.posting_lag_undetermined');

        $this->pendingPosting('pending', '2026-02-10 00:00:00', AssetValueAdjustment::class, $document($this->south->id));
        $this->assertNull($message($northProps()), 'Posting milik cabang lain tidak terbaca.');

        $this->pendingPosting('pending', '2026-02-10 00:00:00', AssetValueAdjustment::class, $document($this->north->id));
        $this->assertSame($own, $message($northProps()));

        // Cabang yang tidak dapat ditentukan: diperingatkan tanpa jumlah.
        $this->pendingPosting('failed', '2026-02-10 00:00:00');
        $this->assertSame("{$own} {$unknown}", $message($northProps()));
        $this->assertSame(__('report.finance.notice.posting_lag', ['total' => 3, 'pending' => 2, 'failed' => 1]), $message($this->actingWithAccess()->props()));
    }

    public function test_the_posting_lag_of_an_invoice_line_follows_the_branch_of_its_invoice(): void {
        $line = fn (string $branchId): string => SalesInvoiceItem::factory()
            ->create(['sales_invoice_id' => SalesInvoice::factory()->create(['branch_id' => $branchId])->id])
            ->id;
        $this->pendingPosting('pending', '2026-02-10 00:00:00', SalesInvoiceItem::class, $line($this->south->id));
        $this->pendingPosting('pending', '2026-02-10 00:00:00', SalesInvoiceItem::class, $line($this->north->id));

        $props = $this->actingWithAccess(current: $this->north, branches: [$this->north])->props();

        $this->assertSame(
            __('report.finance.notice.posting_lag', ['total' => 1, 'pending' => 1, 'failed' => 0]),
            collect($props['notices'])->firstWhere('key', 'posting_lag')['message'],
        );
    }

    /**
     * @return array<string, array{0: array<int|string, mixed>}>
     */
    public static function insufficientGrants(): array {
        return [
            'tanpa izin'                 => [[]],
            'hanya izin Journal'         => [[Journal::class]],
            'hanya izin model baris'     => [[LedgerLineRow::class]],
            'GeneralLedger only_creator' => [[GeneralLedger::class => [true]]],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $grants
     */
    #[DataProvider('insufficientGrants')]
    public function test_page_and_export_require_select_on_the_general_ledger(array $grants): void {
        $this->seedBasicEntries();

        foreach (['reports.trialBalance', 'reports.generalLedger'] as $route) {
            $this->actingWithAccess($grants)->get(route($route))->assertForbidden();
        }
        foreach (['trial_balance', 'general_ledger'] as $report) {
            foreach (['csv', 'pdf'] as $format) {
                $this->actingWithAccess($grants)->get(route('reports.export', ['report' => $report, 'format' => $format]))->assertForbidden();
            }
        }
    }

    public function test_finance_reports_have_no_recount_endpoint(): void {
        $entry       = fn (string $model, array $actions) => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($actions, true)]]];
        $permissions = [GeneralLedger::class => $entry(GeneralLedger::class, ['select']), User::class => $entry(User::class, ['manage_roles'])];

        $this->actingWithAccess([GeneralLedger::class])->get(route('reports.recount', ['report' => 'general_ledger']))->assertForbidden();
        foreach (['trial_balance', 'general_ledger'] as $report) {
            $this->actingAs($this->user)->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0'])
                ->get(route('reports.recount', ['report' => $report]))->assertNotFound();
        }
    }

    public function test_a_branch_user_only_ever_sees_the_active_branch(): void {
        $this->seedBasicEntries();
        $query = ['branch_id' => $this->south->id];

        $props = $this->actingWithAccess(current: $this->north, branches: [$this->north])->props($query);
        $this->assertSame('1400.0000', $props['totals']['debit']);
        $this->assertNotContains('branch_id', array_column($props['filterFields'], 'key'));
        $this->assertSame('Utara', $props['filters'][__('report.filter.branch')]);

        $csv = $this->downloadCsv('trial_balance', $query);
        $this->assertStringContainsString('1400.00', $csv);
        $this->assertStringNotContainsString('250.00', $csv);

        $free = $this->actingWithAccess()->props($query);
        $this->assertSame('280.0000', $free['totals']['debit']);
        $this->assertContains('branch_id', array_column($free['filterFields'], 'key'));
    }

    public function test_a_foreign_or_missing_active_branch_is_rejected_on_page_and_export(): void {
        foreach ([[$this->south, [$this->north]], [null, [$this->north]], [$this->branch, []]] as [$current, $branches]) {
            $this->actingWithAccess(current: $current, branches: $branches)->get(route('reports.trialBalance'))->assertForbidden();
            $this->actingWithAccess(current: $current, branches: $branches)->get(route('reports.generalLedger'))->assertForbidden();
            $this->actingWithAccess(current: $current, branches: $branches)->get(route('reports.export', ['report' => 'trial_balance', 'format' => 'csv']))->assertForbidden();
            $this->actingWithAccess(current: $current, branches: $branches)->get(route('reports.export', ['report' => 'general_ledger', 'format' => 'pdf']))->assertForbidden();
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableDefaultKinds(): array {
        return ['nonaktif' => ['disabled'], 'alamat pelanggan' => ['customer'], 'bukan miliknya' => ['foreign']];
    }

    /**
     * SEC-16: cabang bawaan yang nonaktif, alamat pelanggan/pemasok, atau bukan milik pengguna tidak dihitung sebagai
     * cabang terpilih; laporan ditolak seperti aksi pelunasan, walau middleware memasang cabang cadangan.
     */
    #[DataProvider('unusableDefaultKinds')]
    public function test_an_unusable_default_branch_does_not_open_the_report(string $kind): void {
        $this->seedBasicEntries();
        [$default, $members] = match ($kind) {
            'disabled' => [Branch::create(['name' => 'Nonaktif', 'code' => 'NA', 'is_disabled' => true]), [$this->north]],
            'customer' => [Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]), [$this->north]],
            default    => [$this->south, [$this->north]],
        };
        if ($kind !== 'foreign') {
            $members[] = $default;
        }
        $this->user->forceFill(['default_branch_id' => $default->id])->save();

        $this->actingWithAccess(current: null, branches: $members)->get(route('reports.trialBalance'))->assertForbidden();
        $this->assertSame($this->north->id, session('currentBranch'));
    }

    public function test_a_usable_default_branch_opens_the_report_for_its_branch(): void {
        $this->seedBasicEntries();
        $this->user->forceFill(['default_branch_id' => $this->north->id])->save();

        $props = $this->actingWithAccess(current: null, branches: [$this->north, $this->south])->props();

        $this->assertSame('1400.0000', $props['totals']['debit']);
    }

    public function test_invalid_filter_values_are_rejected_and_not_remembered(): void {
        $this->actingWithAccess()->get(route('reports.trialBalance', ['date_from' => '2026-02-30']))->assertSessionHasErrors('date_from');
        $this->assertNull(session('report_filters.trial_balance'));

        $this->actingWithAccess()->get(route('reports.trialBalance', ['currency' => 'USD']))->assertSessionHasErrors('currency');
        $this->actingWithAccess()->get(route('reports.trialBalance') . '?date_to[]=2026-01-01')->assertSessionHasErrors('date_to');
        $this->actingWithAccess()->get(route('reports.trialBalance'))->assertOk();
    }

    public function test_the_csv_export_keeps_account_numbers_and_neutralises_formulas(): void {
        $this->seedBasicEntries();
        DB::table('accounts')->where('id', $this->coa['5100']->id)->update(['account_name' => '=HYPERLINK("x")']);

        $csv  = $this->actingWithAccess()->downloadCsv('trial_balance', self::FEBRUARY);
        $rows = collect($this->csvRows($csv))->filter(fn (array $cells) => \count($cells) === 8)->keyBy(0);

        $this->assertSame(['1251.1', '    Peralatan', '2', 'Debit', '0.00', '400.00', '0.00', '400.00'], $rows['1251.1']);
        $this->assertSame('\'=HYPERLINK("x")', $rows['5100'][1]);
        $this->assertSame(['680.00', '680.00'], [$rows[''][5], $rows[''][6]]);
        $this->assertStringContainsString(__('report.finance.trial_balance.title'), $csv);
    }

    public function test_the_pdf_export_carries_the_banner_and_the_check_results(): void {
        $this->seedBasicEntries();
        $this->pendingPosting('pending', '2026-02-10 00:00:00');
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });

        $response = $this->actingWithAccess()->get(route('reports.export', ['report' => 'trial_balance', 'format' => 'pdf'] + self::FEBRUARY));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $notes = implode("\n", $data['notes']);
        $this->assertStringContainsString(__('report.finance.notice.posting_lag', ['total' => 1, 'pending' => 1, 'failed' => 0]), $notes);
        $this->assertStringContainsString(__('report.finance.check.tb_movement.name') . ': ' . __('report.finance.check.status.ok'), $notes);
        $this->assertSame('680,00', $data['kpi'][__('report.finance.trial_balance.kpi.debit')]);
        $this->assertContains('1251.1', array_column($data['rows'], 0));
    }

    public function test_a_failed_check_can_be_reported(): void {
        config(['report.issue_role' => 'IT']);
        Role::create(['name' => 'IT', 'description' => 'Tim IT', 'is_disabled' => false]);
        FormatingSeries::ensureExists(Ticket::class, 'Ticket', '#@[yy]/@[iiii]');
        Notification::fake();
        $payload = [
            'report'     => 'trial_balance',
            'kpi_rows'   => 8,
            'table_rows' => 8,
            'filter'     => [__('report.filter.only_active') => __('report.filter.only_active_value')],
            'url'        => 'https://erp.test/reports/trial-balance',
        ];

        // `withCredentials`: tanpa cookie bahasa, permintaan JSON ikut dialihkan ke pemilihan bahasa.
        $this->withCredentials();
        $this->actingWithAccess()->postJson(route('reports.issues.store'), $payload + ['check' => '<script>'])->assertJsonValidationErrors('check');
        $this->actingWithAccess()->postJson(route('reports.issues.store'), $payload + ['check' => 'tb_movement'])->assertCreated();

        $this->assertDatabaseCount('tickets', 1);
        $this->assertStringContainsString(__('report.finance.check.tb_movement.name'), (string) DB::table('ticket_responses')->value('content'));
    }

    public function test_the_builder_survives_a_cycle_in_the_account_tree(): void {
        DB::table('accounts')->where('id', $this->coa['1000']->id)->update(['parent_id' => $this->coa['1250']->id]);
        $this->postEntry('1251.1', '4100', 9, '2026-02-05 05:00:00');

        $statement = app(FinancialStatementBuilder::class)->trialBalance(app(BalanceReader::class)->trialBalance(new DateRange, null));

        $this->assertContains('1251.1', array_map(fn (StatementNode $node) => $node->code, $statement->nodes()));
        $this->assertCount(8, $statement->nodes());
        $this->assertTrue($statement->treeInconsistent);
    }
}
