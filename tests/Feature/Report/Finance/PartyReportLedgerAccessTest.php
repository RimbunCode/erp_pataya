<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Helpdesk\Ticket;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\BuildsPartyReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, U-5-30 (diputuskan 6 Desember 2026): izin faktur cukup untuk umur dan daftar per pihak; saldo akun
 * kontrol dan rinciannya, nomor/nama akun, kode jurnal, dan deskripsi baris hanya dengan izin lihat Buku Besar. Tanpa
 * izin itu datanya tidak dikirim lewat jalur mana pun.
 */
class PartyReportLedgerAccessTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, BuildsPartyReports, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const INVOICE_ONLY = [SalesInvoice::class, PurchaseInvoice::class, Customer::class, Supplier::class, Journal::class];
    private const SECRET       = 'Rahasia saldo awal';

    protected function setUp(): void {
        parent::setUp();

        $this->setUpPartyReports();
        $this->withoutVite();
        $this->invoice(1000, '2026-11-01');
        // Saldo akun kontrol 1.028, total umur 1.000: 23 tanpa pihak dan 5 jurnal manual berpihak.
        $this->book(null, $this->receivable, 23, null, '2026-11-02');
        $this->book(null, $this->receivable, 5, [Customer::class, $this->customerId], '2026-11-03', description: self::SECRET);
    }

    /**
     * @return array<string, array{0: array<int|string, mixed>}>
     */
    public static function withoutLedger(): array {
        return [
            'tanpa izin Buku Besar' => [self::INVOICE_ONLY],
            'hanya-pembuat'         => [[...self::INVOICE_ONLY, GeneralLedger::class => [true]]],
        ];
    }

    /**
     * @param  array<int|string, mixed>  $grants
     */
    #[DataProvider('withoutLedger')]
    public function test_the_aging_page_sends_no_control_account_data(array $grants): void {
        $props = $this->aging($grants);

        $this->assertSame('1000.0000', $props['totals']['total']);
        $this->assertNull($props['reconciliation']);
        $this->assertSame(['total', 'not_due', 'overdue', 'advance', 'credit'], array_column($props['kpi'], 'key'));
        $this->assertSame(
            [['skipped', null, null, __('report.finance.check.aging_control.no_permission')]],
            array_map(fn (array $check) => [$check['status'], $check['expected'], $check['actual'], $check['detail']], $props['checks']),
        );
        $sent = json_encode(array_intersect_key($props, array_flip(['rows', 'totals', 'currencyTotals', 'kpi', 'reconciliation', 'checks', 'notices'])));
        foreach (['1028', '23.0000', __('report.finance.aging.component.unassigned')] as $hidden) {
            $this->assertStringNotContainsString($hidden, $sent, $hidden);
        }
    }

    public function test_the_aging_page_with_ledger_access_keeps_the_reconciliation(): void {
        $props = $this->aging([...self::INVOICE_ONLY, GeneralLedger::class]);

        $this->assertSame(['1028.0000', '28.0000'], [$props['reconciliation']['gl'], $props['reconciliation']['difference']]);
        $this->assertSame('failed', $props['checks'][0]['status']);
        $this->assertContains('gl', array_column($props['kpi'], 'key'));
    }

    /**
     * @param  array<int|string, mixed>  $grants
     */
    #[DataProvider('withoutLedger')]
    public function test_the_aging_exports_carry_no_control_account_data(array $grants): void {
        $csv = $this->actingWithAccess($grants)->downloadCsv('receivable_aging', $this->agingQuery());

        $this->assertStringContainsString('1000.00', $csv);
        $this->assertStringContainsString(__('report.finance.check.aging_control.no_permission'), $csv);
        foreach (['1028', '23.00', __('report.finance.aging.kpi.gl'), __('report.finance.aging.component.unassigned')] as $hidden) {
            $this->assertStringNotContainsString($hidden, $csv, $hidden);
        }

        $data = $this->pdfData($grants, ['report' => 'receivable_aging'] + $this->agingQuery());
        $this->assertStringContainsString(__('report.finance.check.aging_control.no_permission'), $this->joined($data['notes']));
        $sent = $this->joined([...array_values($data['kpi']), ...$data['notes'], ...array_merge(...$data['rows'])]);
        $this->assertStringContainsString('1.000,00', $sent);
        foreach (['1.028', '23,00', __('report.finance.aging.component.unassigned')] as $hidden) {
            $this->assertStringNotContainsString($hidden, $sent, $hidden);
        }
        $this->assertArrayNotHasKey(__('report.finance.aging.kpi.gl'), $data['kpi']);
        $this->assertArrayNotHasKey(__('report.finance.aging.kpi.difference'), $data['kpi']);
    }

    public function test_the_missing_control_account_banner_needs_ledger_access(): void {
        DB::table('posting_profile_accounts')->whereIn('role', ['payable', 'supplier_advance'])->delete();

        $with    = $this->aging([...self::INVOICE_ONLY, GeneralLedger::class], 'reports.payableAging');
        $without = $this->aging(self::INVOICE_ONLY, 'reports.payableAging');

        $this->assertContains('aging_no_control', array_column($with['notices'], 'key'));
        $this->assertNotContains('aging_no_control', array_column($without['notices'], 'key'));
    }

    /**
     * @param  array<int|string, mixed>  $grants
     */
    #[DataProvider('withoutLedger')]
    public function test_the_control_account_check_cannot_be_reported_without_ledger_access(array $grants): void {
        $payload = ['report' => 'receivable_aging', 'kpi_rows' => 1, 'table_rows' => 1, 'check' => 'aging_control', 'url' => 'http://localhost/reports/receivable-aging'];

        $this->actingWithAccess($grants)->post(route('reports.issues.store'), $payload, ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame(0, Ticket::query()->count());
    }

    /**
     * @param  array<int|string, mixed>  $grants
     */
    #[DataProvider('withoutLedger')]
    public function test_the_party_ledger_page_sends_no_account_or_journal_data(array $grants): void {
        $props = $this->actingWithAccess($grants)->reportProps('reports.customerStatement', $this->statementQuery());

        $this->assertFalse($props['ledgerDetail']);
        $this->assertSame('1005.0000', $props['closing']);
        foreach ($props['rows'] as $row) {
            $this->assertSame(['id', 'date', 'source', 'debit', 'credit', 'balance'], array_keys($row));
        }
        // Baris jurnal manual bersumber jurnalnya sendiri: nomor dan tautannya ikut disembunyikan walau boleh read Journal.
        $source = $props['rows'][1]['source'];
        $this->assertSame(['Journal', null, null, null], [$source['typeLabel'], $source['id'], $source['code'], $source['url']]);
        $sent = json_encode(array_intersect_key($props, array_flip(['party', 'rows', 'kpi', 'checks', 'notices', 'filterFields'])));
        foreach ([...$this->journalCodes(), ...$this->journalIds(), self::SECRET, 'Piutang Usaha', '"1200"'] as $hidden) {
            $this->assertStringNotContainsString(trim(json_encode($hidden), '"'), $sent, $hidden);
        }
    }

    public function test_the_party_ledger_page_with_ledger_access_keeps_account_and_journal_data(): void {
        $props = $this->actingWithAccess([...self::INVOICE_ONLY, GeneralLedger::class])->reportProps('reports.customerStatement', $this->statementQuery());

        $this->assertTrue($props['ledgerDetail']);
        $manual = $props['rows'][1];
        $this->assertSame([self::SECRET, '1200', 'Piutang Usaha'], [$manual['description'], $manual['accountNumber'], $manual['accountName']]);
        $this->assertContains($manual['journalCode'], $this->journalCodes());
        $this->assertContains($manual['source']['id'], $this->journalIds());
        $this->assertSame($manual['journalCode'], $manual['source']['code']);
        $this->assertNotNull($manual['journalUrl']);
    }

    /**
     * @param  array<int|string, mixed>  $grants
     */
    #[DataProvider('withoutLedger')]
    public function test_the_party_ledger_exports_carry_no_account_or_journal_data(array $grants): void {
        $columns = array_map(fn (string $column) => __("report.finance.columns.{$column}"), ['date', 'source', 'debit', 'credit', 'balance']);
        $csv     = $this->actingWithAccess($grants)->downloadCsv('customer_statement', $this->statementQuery());
        $rows    = $this->csvRows($csv);
        $header  = collect($rows)->search(fn (array $row) => ($row[0] ?? null) === $columns[0]);

        $this->assertSame($columns, $rows[$header]);
        $this->assertSame(__('report.finance.general_ledger.opening_row'), $rows[$header + 1][1]);
        $this->assertSame([__('report.finance.total'), '1005.00', '0.00', '1005.00'], \array_slice($rows[array_key_last($rows)], 1));
        foreach ([...$this->journalCodes(), ...$this->journalIds(), self::SECRET, 'Piutang Usaha', '1200'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $csv, $hidden);
        }

        $data = $this->pdfData($grants, ['report' => 'customer_statement'] + $this->statementQuery());
        $this->assertSame($columns, $data['columns']);
        $sent = $this->joined(array_merge(...$data['rows']));
        foreach ([...$this->journalCodes(), ...$this->journalIds(), self::SECRET, 'Piutang Usaha', '1200'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $sent, $hidden);
        }
    }

    public function test_the_party_ledger_export_with_ledger_access_keeps_every_column(): void {
        $csv = $this->actingWithAccess([...self::INVOICE_ONLY, GeneralLedger::class])->downloadCsv('customer_statement', $this->statementQuery());

        foreach ([...$this->journalCodes(), self::SECRET, '1200', __('report.finance.columns.journal_code')] as $shown) {
            $this->assertStringContainsString($shown, $csv, $shown);
        }
    }

    /**
     * Id jurnal yang memuat baris pihak ini.
     *
     * @return list<string>
     */
    private function journalIds(): array {
        return DB::table('journals')->join('general_ledgers', 'general_ledgers.journal_id', '=', 'journals.id')
            ->where('general_ledgers.partyable_id', $this->customerId)->distinct()->pluck('journals.id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Kode jurnal yang memuat baris pihak ini.
     *
     * @return list<string>
     */
    private function journalCodes(): array {
        return DB::table('journals')->join('general_ledgers', 'general_ledgers.journal_id', '=', 'journals.id')
            ->where('general_ledgers.partyable_id', $this->customerId)->distinct()->orderBy('journals.code')->pluck('journals.code')->all();
    }

    /**
     * @param  array<int|string, mixed>  $grants
     * @return array<string, mixed>
     */
    private function aging(array $grants, string $route = 'reports.receivableAging'): array {
        return $this->actingWithAccess($grants)->reportProps($route, $this->agingQuery());
    }

    /**
     * @return array<string, string>
     */
    private function agingQuery(): array {
        // Filter tersimpan di sesi: setiap pemanggilan menyatakan seluruhnya.
        return ['as_of' => '', 'fiscal_period_id' => '', 'branch_id' => ''];
    }

    /**
     * @return array<string, string>
     */
    private function statementQuery(): array {
        return ['party_id' => $this->customerId, 'date_from' => '2026-01-01', 'date_to' => '2026-12-01', 'fiscal_period_id' => '', 'branch_id' => ''];
    }

    /**
     * @param  array<int|string, mixed>  $grants
     * @param  array<string, mixed>  $query
     * @return array<string, mixed> data view PDF
     */
    private function pdfData(array $grants, array $query): array {
        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $this->actingWithAccess($grants)->get(route('reports.export', ['format' => 'pdf'] + $query))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        return $data;
    }

    /**
     * @param  array<int, string>  $values
     */
    private function joined(array $values): string {
        return implode("\n", $values);
    }
}
