<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Core\Branch;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\JournalBranchBackfillService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Report\Finance\FinanceReportExport;
use App\Services\Report\Finance\PartySearch;
use App\Services\Report\Finance\PartyStatementReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsLedgerReports;
use Tests\Support\BuildsPartyReports;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 7.2-7.3 (Requirement 7.5-7.6, 9.1, 11.2, dan 12.2): buku besar pelanggan dan pemasok.
 */
class PartyStatementReportTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLedgerReports, BuildsPartyReports, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const GRANTS = [SalesInvoice::class, PurchaseInvoice::class, Customer::class, Supplier::class, GeneralLedger::class];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpPartyReports();
        $this->withoutVite();
    }

    public function test_the_statement_lists_party_lines_with_opening_and_running_balance(): void {
        $this->invoice(1000, '2026-10-01');
        $invoice = $this->invoice(500, '2026-11-01');
        $this->receive($invoice, 200, '2026-11-10');
        $this->invoice(999, '2026-11-02', customerId: $this->namedCustomer('Pihak Lain'));

        $props = $this->statement(['date_from' => '2026-11-01', 'date_to' => '2026-11-30']);

        $this->assertSame(['id' => $this->customerId, 'name' => 'Andalas'], $props['party']);
        $this->assertSame(['1000.0000', '500.0000', '200.0000', '1300.0000'], [$props['opening'], $props['debit'], $props['credit'], $props['closing']]);
        $this->assertSame(['1500.0000', '1300.0000'], array_column($props['rows'], 'balance'));
        $this->assertSame(['1200', '1200'], array_column($props['rows'], 'accountNumber'));
        $this->assertSame(
            app(PartyLedgerService::class)->balance(['type' => Customer::class, 'id' => $this->customerId], '2026-11-30'),
            $props['closing'],
        );
        $this->assertNotContains('branch_incomplete', array_column($props['notices'], 'key'));
    }

    public function test_supplier_balances_are_positive_when_we_owe(): void {
        $this->bill(700, '2026-11-01');

        $props = $this->statement(['party_id' => $this->supplierId], 'reports.supplierStatement');

        $this->assertSame('700.0000', $props['closing']);
        $this->assertSame(['700.0000'], array_column($props['rows'], 'balance'));
        $this->assertSame(['700.0000'], array_column($props['rows'], 'credit'));
    }

    public function test_without_a_party_nothing_is_read_and_the_export_asks_for_one(): void {
        $this->invoice(100, '2026-11-01');

        $props = $this->statement(['party_id' => '']);

        $this->assertNull($props['party']);
        $this->assertSame([], $props['rows']);
        $this->assertSame([], $props['kpi']);
        $this->actingWithAccess(self::GRANTS)->get(route('reports.export', ['report' => 'customer_statement', 'format' => 'csv', 'party_id' => '']))
            ->assertSessionHasErrors('export');
    }

    public function test_an_unknown_party_or_the_other_party_type_is_rejected(): void {
        foreach ([$this->supplierId, 'tidak-ada', "' OR 1=1 --"] as $party) {
            $this->actingWithAccess(self::GRANTS)->get(route('reports.customerStatement', ['party_id' => $party]))->assertSessionHasErrors('party_id');
            $this->actingWithAccess(self::GRANTS)->get(route('reports.export', ['report' => 'customer_statement', 'format' => 'csv', 'party_id' => $party]))->assertSessionHasErrors('party_id');
        }
        $this->actingWithAccess(self::GRANTS)->get(route('reports.customerStatement', ['party_id' => ['x']]))->assertSessionHasErrors('party_id');

        // Jenis pihak dari request diabaikan.
        $props = $this->statement(['party_type' => Supplier::class]);
        $this->assertSame($this->customerId, $props['party']['id']);
    }

    public function test_lines_are_paged_with_a_carried_balance_and_exported_in_full(): void {
        for ($i = 1; $i <= 120; $i++) {
            // Dua baris per hari agar urutan pada tanggal yang sama ikut teruji.
            $this->book(null, $this->receivable, 1, [Customer::class, $this->customerId], sprintf('2026-%02d-%02d', 1 + intdiv($i - 1, 40), 1 + intdiv(($i - 1) % 40, 2)));
        }
        $this->book(null, $this->receivable, 5, [Customer::class, $this->customerId], '2025-12-31');

        $second = $this->statement(['page' => 2]);
        $third  = $this->statement(['page' => 3]);

        $this->assertSame([120, 50, 20], [$second['total'], \count($second['rows']), \count($third['rows'])]);
        $this->assertSame(['5.0000', '55.0000', '125.0000'], [$second['opening'], $second['carried'], $second['closing']]);
        $this->assertSame('56.0000', $second['rows'][0]['balance']);
        $this->assertSame('106.0000', $third['rows'][0]['balance']);
        $this->assertSame('125.0000', $third['rows'][19]['balance']);
        $this->assertSame([], $this->statement(['page' => 9])['rows']);

        $rows = $this->tableRows($this->actingWithAccess(self::GRANTS)->downloadCsv('customer_statement', $this->query()));
        $this->assertCount(122, $rows);
        $this->assertSame(__('report.finance.general_ledger.opening_row'), $rows[0][4]);
        $this->assertSame(array_map(fn (int $n) => number_format($n, 2, '.', ''), range(6, 125)), array_column(\array_slice($rows, 1, 120), 7));
        $this->assertSame(['120.00', '0.00', '125.00'], \array_slice($rows[121], 5, 3));
    }

    public function test_the_export_cursor_returns_the_same_lines_for_any_chunk_size(): void {
        for ($i = 1; $i <= 7; $i++) {
            $this->book(null, $this->receivable, $i, [Customer::class, $this->customerId], '2026-11-0' . (1 + intdiv($i, 3)));
        }
        $party    = ['type' => Customer::class, 'id' => $this->customerId];
        $expected = app(PartyLedgerService::class)->statementPage($party, null, null, null, 0, 100)['rows'];

        foreach ([1, 2, 3, 7] as $chunk) {
            $this->assertSame($expected, iterator_to_array(app(PartyLedgerService::class)->statementCursor($party, null, null, null, $chunk), false), "chunk {$chunk}");
        }
        $this->assertSame('28.0000', end($expected)['running_balance']);
    }

    public function test_the_default_range_starts_with_the_fiscal_year(): void {
        $this->book(null, $this->receivable, 5, [Customer::class, $this->customerId], '2025-12-31');
        $this->invoice(100, '2026-11-01');

        $props  = $this->statement(['date_from' => '', 'date_to' => '']);
        $fields = collect($props['filterFields'])->keyBy('key');

        $this->assertSame(['5.0000', '105.0000'], [$props['opening'], $props['closing']]);
        $this->assertSame(['2026-01-01', '2026-12-01'], [$fields['date_from']['default'], $fields['date_to']['default']]);
        // Tautan dari umur: hanya tanggal akhir, seluruh riwayat sampai tanggal itu.
        $linked = $this->statement(['date_from' => '', 'date_to' => '2026-12-01']);
        $this->assertSame(['0.0000', '105.0000', 2], [$linked['opening'], $linked['closing'], $linked['total']]);
    }

    public function test_a_fiscal_period_cannot_be_combined_with_dates(): void {
        $period = DB::table('fiscal_periods')->value('id');

        $this->actingWithAccess(self::GRANTS)->get(route('reports.customerStatement', ['fiscal_period_id' => $period, 'date_from' => '2026-01-01']))
            ->assertSessionHasErrors('date_from');
    }

    public function test_a_branch_statement_follows_the_journal_lines_and_warns(): void {
        $this->book(null, $this->receivable, 10, [Customer::class, $this->customerId], '2026-11-01', $this->north->id);
        $this->book(null, $this->receivable, 20, [Customer::class, $this->customerId], '2026-11-02', $this->south->id, 'Baris selatan');
        $this->invoice(1000, '2026-11-03', extra: ['branch_id' => $this->north->id]);

        $this->assertSame('1030.0000', $this->statement()['closing']);

        $props = $this->statement(['branch_id' => $this->south->id], current: $this->north, branches: [$this->north]);
        $this->assertSame('10.0000', $props['closing']);
        $this->assertCount(1, $props['rows']);
        // G1b (10 Desember 2026): peringatan bersyarat dengan jumlah jurnal otomatis tanpa cabang (jurnal faktur di atas), dan
        // kalimat "saldo tidak sama dengan umur" tidak lagi tetap tampil.
        $notices = array_column($props['notices'], 'message', 'key');
        $this->assertSame(__('report.finance.notice.branch_incomplete', ['count' => 1]), $notices['branch_incomplete']);
        $this->assertArrayNotHasKey('statement_branch', $notices);
        $this->assertNotContains('branch_id', array_column($props['filterFields'], 'key'));

        $csv = $this->actingWithAccess(self::GRANTS, $this->north, [$this->north])->downloadCsv('customer_statement', $this->query(['branch_id' => $this->south->id]));
        $this->assertStringNotContainsString('Baris selatan', $csv);
        $this->assertStringNotContainsString('20.00', $csv);

        $data = null;
        View::composer('reports.export', function ($view) use (&$data) {
            $data = $view->getData();
        });
        $this->actingWithAccess(self::GRANTS, $this->north, [$this->north])->get(route('reports.export', ['report' => 'customer_statement', 'format' => 'pdf'] + $this->query()))->assertOk();
        $this->assertContains(__('report.finance.notice.branch_incomplete', ['count' => 1]), $data['notes']);
    }

    public function test_a_branch_statement_without_unassigned_journals_has_no_incomplete_warning(): void {
        $this->book(null, $this->receivable, 10, [Customer::class, $this->customerId], '2026-11-01', $this->north->id);
        // Jurnal faktur yang sudah bercabang (setelah G1b atau sesudah backfill).
        $invoice = $this->invoice(1000, '2026-11-03', extra: ['branch_id' => $this->north->id]);
        DB::table('journals')->where('source_id', $invoice->id)->update(['branch_id' => $this->north->id]);
        DB::table('general_ledgers')->whereIn('journal_id', DB::table('journals')->where('source_id', $invoice->id)->pluck('id'))->update(['branch_id' => $this->north->id]);

        $props = $this->statement(['branch_id' => $this->north->id], current: $this->north, branches: [$this->north]);

        $this->assertSame('1010.0000', $props['closing']);
        $this->assertSame([], array_values(array_intersect(['branch_incomplete', 'statement_branch', 'branch_cross_allocation', 'branch_revaluation'], array_column($props['notices'], 'key'))));
    }

    public function test_a_branch_statement_warns_about_cross_branch_allocations_but_not_about_revaluation(): void {
        $invoice = $this->invoice(1000, '2026-11-03', extra: ['branch_id' => $this->south->id]);
        $payment = $this->receive($invoice, 400, '2026-11-10', $this->north->id);
        // Persetujuan Payment Entry (cabang Utara) atas faktur cabang Selatan membuat satu alokasi aktif.
        $this->assertSame(1, DB::table('payment_allocations')->where('payment_entry_id', $payment->id)->where('status', 'active')->count());
        app(JournalService::class)->post(new JournalDraft(CarbonImmutable::parse('2026-11-11 08:00:00', 'UTC'), [
            new JournalLineDraft($this->cash->id, debit: 5), new JournalLineDraft($this->sales->id, credit: 5),
        ], branchId: null, sourceType: FxRevaluation::class, sourceId: (string) Str::ulid(), isRevaluation: true));

        $props = $this->statement(['branch_id' => $this->north->id]);

        $notices = array_column($props['notices'], 'message', 'key');
        $this->assertSame(__('report.finance.notice.branch_cross_allocation', ['count' => 1]), $notices['branch_cross_allocation']);
        $this->assertArrayNotHasKey('branch_revaluation', $notices, 'Buku besar pihak tidak memuat jurnal revaluasi.');
    }

    /** Review putaran 3, M-4: hitungan alokasi lintas cabang hanya atas faktur sisi laporan dan pihak yang dipilih. */
    public function test_the_cross_branch_allocation_count_is_limited_to_the_report_side_and_the_selected_party(): void {
        $mine = $this->invoice(1000, '2026-11-03', extra: ['branch_id' => $this->south->id]);
        $this->receive($mine, 400, '2026-11-10', $this->north->id);
        // Pelanggan lain dengan alokasi lintas cabang yang sama.
        $other = $this->invoice(800, '2026-11-04', extra: ['branch_id' => $this->south->id], customerId: $this->namedCustomer('Pihak Lain'));
        $this->receive($other, 300, '2026-11-11', $this->north->id);
        // Alokasi atas faktur pembelian lintas cabang.
        $bill = $this->makeUnpaidPurchaseInvoice(100);
        DB::table('purchase_invoices')->where('id', $bill->id)->update(['branch_id' => $this->south->id, 'supplier_id' => $this->supplierId]);
        $payment = $this->makePaymentEntry($bill, 40, $this->cash, $this->payable, ['payment_method_id' => null, 'branch_id' => $this->north->id]);
        DB::table('payment_allocations')->insert([
            'id'     => (string) Str::ulid(), 'payment_entry_id' => $payment->id, 'allocatable_type' => PurchaseInvoice::class, 'allocatable_id' => $bill->id,
            'kind'   => 'invoice', 'allocated_amount' => 40, 'payment_amount' => 40, 'base_at_invoice_rate' => 40, 'base_at_payment_rate' => 40, 'realized_fx' => 0,
            'status' => 'active', 'allocated_at' => '2026-11-12', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $customer = array_column($this->statement(['branch_id' => $this->north->id])['notices'], 'message', 'key');
        $supplier = array_column($this->statement(['branch_id' => $this->north->id, 'party_id' => $this->supplierId], 'reports.supplierStatement')['notices'], 'message', 'key');

        $this->assertSame(__('report.finance.notice.branch_cross_allocation', ['count' => 1]), $customer['branch_cross_allocation'], 'Hanya faktur penjualan pelanggan yang dipilih.');
        $this->assertSame(__('report.finance.notice.branch_cross_allocation', ['count' => 1]), $supplier['branch_cross_allocation'], 'Hanya faktur pembelian pemasok yang dipilih.');
    }

    /** Review putaran 3, I-3: saldo awal pihak per cabang kurang bila jurnal tanpa cabang ada sebelum tanggal mulai. */
    public function test_a_branch_statement_warns_about_unassigned_journals_before_the_start_date(): void {
        app(JournalService::class)->post(new JournalDraft(CarbonImmutable::parse('2026-10-05 08:00:00', 'UTC'), [
            new JournalLineDraft($this->receivable->id, debit: 30), new JournalLineDraft($this->sales->id, credit: 30),
        ], branchId: null, sourceType: SalesInvoice::class, sourceId: (string) Str::ulid()));

        $props = $this->statement(['branch_id' => $this->north->id, 'date_from' => '2026-11-01', 'date_to' => '2026-11-30']);

        $this->assertSame(__('report.finance.notice.branch_opening', ['count' => 1]), array_column($props['notices'], 'message', 'key')['branch_opening']);
        $this->assertArrayNotHasKey('branch_opening', array_column($this->statement(['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])['notices'], 'message', 'key'));
    }

    /** Requirement 4.2: buku besar pihak semua cabang tidak berubah oleh backfill, dan peringatan cabang hilang. */
    public function test_the_all_branches_statement_does_not_change_after_the_backfill(): void {
        $invoice = $this->invoice(1000, '2026-11-03', extra: ['branch_id' => $this->north->id]);
        $strip   = function (array $props): array {
            unset($props['notices']);

            return $props;
        };
        $before = $strip($this->statement());
        $this->assertSame(__('report.finance.notice.branch_incomplete', ['count' => 1]), array_column($this->statement(['branch_id' => $this->north->id])['notices'], 'message', 'key')['branch_incomplete']);

        $report = app(JournalBranchBackfillService::class)->run();
        app(SourceBranchRegistry::class)->flush();

        $this->assertSame(1, $report['filled_journals']);
        $this->assertEquals($before, $strip($this->statement()));
        $this->assertArrayNotHasKey('branch_incomplete', array_column($this->statement(['branch_id' => $this->north->id])['notices'], 'message', 'key'));
        $this->assertSame('1000.0000', $this->statement(['branch_id' => $this->north->id])['closing'], 'Laporan cabang kini memuat jurnal faktur ' . $invoice->code);
    }

    public function test_access_follows_the_invoice_permission_of_each_side(): void {
        $this->actingWithAccess([SalesInvoice::class])->get(route('reports.customerStatement'))->assertOk();
        $this->actingWithAccess([SalesInvoice::class])->get(route('reports.supplierStatement'))->assertForbidden();
        $this->actingWithAccess([SalesInvoice::class])->get(route('reports.export', ['report' => 'supplier_statement', 'format' => 'csv', 'party_id' => $this->supplierId]))->assertForbidden();
        $this->actingWithAccess([PurchaseInvoice::class])->get(route('reports.customerStatement', ['party_id' => $this->customerId]))->assertForbidden();
        $this->actingWithAccess([GeneralLedger::class, Customer::class])->get(route('reports.customerStatement'))->assertForbidden();
        $this->actingWithAccess([SalesInvoice::class => [true]])->get(route('reports.customerStatement'))->assertForbidden();
        $this->actingWithAccess([SalesInvoice::class], $this->south, [$this->north])->get(route('reports.customerStatement'))->assertForbidden();
        $this->actingWithAccess([SalesInvoice::class], null, [])->get(route('reports.export', ['report' => 'customer_statement', 'format' => 'csv', 'party_id' => $this->customerId]))->assertForbidden();
    }

    public function test_names_links_and_choices_follow_the_permission_of_their_module(): void {
        $this->invoice(100, '2026-11-01');

        $bare   = $this->statement(grants: [SalesInvoice::class, GeneralLedger::class]);
        $fields = collect($bare['filterFields'])->keyBy('key');
        $this->assertNull($bare['party']['name']);
        $this->assertNull($bare['rows'][0]['journalUrl']);
        $this->assertSame([['value' => $this->customerId, 'label' => $this->customerId]], $fields['party_id']['options']);
        // Tanpa izin modul pihak tidak ada pencarian: isian tetap pilihan biasa.
        $this->assertSame('select', $fields['party_id']['type']);
        $this->assertArrayNotHasKey('searchUrl', $fields['party_id']);
        $this->assertSame('Sales Invoice', $bare['rows'][0]['source']['typeLabel']);

        $full = $this->statement(grants: [...self::GRANTS, Journal::class]);
        $this->assertNotNull($full['rows'][0]['journalUrl']);
        $this->assertNotNull($full['rows'][0]['source']['code']);
        $this->assertContains(['value' => $this->customerId, 'label' => 'Andalas'], collect($full['filterFields'])->keyBy('key')['party_id']['options']);
        $this->assertSame('search', collect($full['filterFields'])->keyBy('key')['party_id']['type']);

        $csv = $this->actingWithAccess([SalesInvoice::class])->downloadCsv('customer_statement', $this->query());
        $this->assertStringNotContainsString('Andalas', $csv);
    }

    public function test_a_party_without_ledger_lines_is_only_recognised_with_the_party_permission(): void {
        $quiet = $this->namedCustomer('Tanpa Transaksi');

        foreach ([$quiet, (string) Str::ulid()] as $party) {
            $this->actingWithAccess([SalesInvoice::class, GeneralLedger::class])->get(route('reports.customerStatement', $this->query(['party_id' => $party])))
                ->assertSessionHasErrors('party_id');
        }
        $this->assertSame([], $this->statement(['party_id' => $quiet])['rows']);
    }

    /**
     * Batas 500 pilihan pada daftar diganti pencarian di server (Task 14, U-5-37, disetujui pemilik produk 6 Desember 2026):
     * halaman hanya memuat beberapa pihak pertama, dan pihak di luarnya dicari lewat alamat pencarian (`PartySearchTest`).
     */
    public function test_the_party_choices_are_searched_but_a_linked_party_still_opens(): void {
        $this->book(null, $this->receivable, 1, [Customer::class, $this->customerId], '2026-11-01');
        $line      = (array) DB::table('general_ledgers')->where('partyable_id', $this->customerId)->first();
        $customers = [];
        $lines     = [];
        for ($i = 1; $i <= 520; $i++) {
            $id          = (string) Str::ulid();
            $customers[] = ['id' => $id, 'name' => sprintf('Z%04d', $i), 'created_at' => now(), 'updated_at' => now()];
            $lines[]     = [...$line, 'id' => (string) Str::ulid(), 'code' => "Z{$i}", 'line_no' => $i + 10, 'partyable_id' => $id];
        }
        foreach (array_chunk($customers, 100) as $batch) {
            DB::table('customers')->insert($batch);
        }
        foreach (array_chunk($lines, 50) as $batch) {
            DB::table('general_ledgers')->insert($batch);
        }
        $last = $customers[array_key_last($customers)]['id'];

        // Tanpa kata kunci hanya beberapa pihak pertama yang dimuat, dan ditandai terpotong.
        $field = collect($this->statement(['party_id' => ''])['filterFields'])->firstWhere('key', 'party_id');
        $this->assertSame('search', $field['type']);
        $this->assertCount(PartySearch::LIMIT, $field['options']);
        $this->assertTrue($field['truncated']);
        $this->assertNotContains($last, array_column($field['options'], 'value'));
        $this->assertSame(__('report.filter.receivable_party'), $field['label']);

        // Pihak yang dipilih lewat tautan tetap terbuka dengan namanya.
        $props = $this->statement(['party_id' => $last]);
        $field = collect($props['filterFields'])->firstWhere('key', 'party_id');
        $this->assertSame(['id' => $last, 'name' => 'Z0520'], $props['party']);
        $this->assertSame(['value' => $last, 'label' => 'Z0520'], $field['options'][array_key_last($field['options'])]);
    }

    public function test_user_text_is_neutralised_in_the_export(): void {
        $this->book(null, $this->receivable, 10, [Customer::class, $this->customerId], '2026-11-01', description: '=cmd|calc');

        $rows = $this->tableRows($this->actingWithAccess(self::GRANTS)->downloadCsv('customer_statement', $this->query()));

        $this->assertSame("'=cmd|calc", $rows[1][4]);
        $this->assertSame('1200', $rows[1][2]);
    }

    public function test_a_pdf_that_is_too_large_is_refused(): void {
        $now = now()->format('Y-m-d H:i:s');
        $this->book(null, $this->receivable, 1, [Customer::class, $this->customerId], '2026-11-01');
        $line = (array) DB::table('general_ledgers')->where('partyable_id', $this->customerId)->first();
        $rows = [];
        for ($i = 0; $i < PartyStatementReport::CHUNK; $i++) {
            $rows[] = [...$line, 'id' => (string) Str::ulid(), 'code' => "X{$i}", 'line_no' => $i + 10, 'created_at' => $now];
        }
        foreach (array_chunk($rows, 50) as $batch) {
            DB::table('general_ledgers')->insert($batch);
        }

        $this->actingWithAccess(self::GRANTS)->get(route('reports.export', ['report' => 'customer_statement', 'format' => 'pdf'] + $this->query()))
            ->assertSessionHasErrors('export');
        // Melewati batas PDF dan batas potongan CSV.
        $this->assertGreaterThanOrEqual(FinanceReportExport::MAX_PDF_ROWS, PartyStatementReport::CHUNK);
        $this->assertCount(PartyStatementReport::CHUNK + 3, $this->tableRows($this->actingWithAccess(self::GRANTS)->downloadCsv('customer_statement', $this->query())));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function query(array $query = []): array {
        // Filter tersimpan di sesi: setiap pemanggilan menyatakan seluruhnya.
        return $query + ['party_id' => $this->customerId, 'date_from' => '2026-01-01', 'date_to' => '2026-12-01', 'fiscal_period_id' => '', 'branch_id' => ''];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<class-string>  $grants
     * @param  list<Branch>|null  $branches
     * @return array<string, mixed>
     */
    private function statement(array $query = [], string $route = 'reports.customerStatement', array $grants = self::GRANTS, ?Branch $current = null, ?array $branches = null): array {
        return $this->actingWithAccess($grants, $current, $branches)->reportProps($route, $this->query($query));
    }

    /**
     * @return list<list<string>> baris sesudah judul kolom
     */
    private function tableRows(string $csv): array {
        $rows  = $this->csvRows($csv);
        $index = collect($rows)->search(fn (array $row) => ($row[0] ?? null) === __('report.finance.columns.date'));

        return \array_slice($rows, $index + 1);
    }
}
