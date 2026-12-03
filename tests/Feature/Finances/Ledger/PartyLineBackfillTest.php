<?php

namespace Tests\Feature\Finances\Ledger;

use App\Exceptions\Finances\ImmutableLedgerException;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PartyLineBackfillService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 5.3 (Requirement 4.2, 10.4; keputusan pemilik produk 2 Desember 2026, K4 dan K8): backfill pihak
 * pada baris GL akun kontrol lama. Baris "legacy" dibuat lewat `JournalService` tanpa pihak (persis data sebelum Fase 4),
 * dengan dokumen sumber sungguhan (Sales Invoice, Purchase Invoice, Payment Entry).
 */
class PartyLineBackfillTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private Account $receivable;
    private Account $payable;
    private Account $sales;
    private Account $cash;
    private string $customerA;
    private string $customerB;
    private string $supplierA;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PostingProfile::class, FiscalYear::class, FiscalPeriod::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'UTC']);

        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->payable    = $this->makeAccount('2000', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->sales      = $this->makeAccount('4000', 'Penjualan', 'income', 'credit', 'sales');
        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');

        $this->enableEnginePosting(['receivable' => $this->receivable, 'payable' => $this->payable, 'revenue' => $this->sales]);

        $this->customerA = $this->makeCustomerId();
        $this->customerB = $this->makeCustomerId();
        $this->supplierA = $this->makeSupplierId();
    }

    private function service(): PartyLineBackfillService {
        return app(PartyLineBackfillService::class);
    }

    /**
     * Sales Invoice dengan pelanggan dan akun piutang tercatat pada dokumen.
     */
    private function salesInvoice(?string $customerId, ?Account $account = null): SalesInvoice {
        $invoice = $this->makeUnpaidSalesInvoice(1000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['customer_id' => $customerId, 'debit_account_id' => $account?->id]);

        return $invoice->refresh();
    }

    private function purchaseInvoice(?string $supplierId, ?Account $account = null): PurchaseInvoice {
        $invoice = $this->makeUnpaidPurchaseInvoice(1000);
        DB::table('purchase_invoices')->where('id', $invoice->id)->update(['supplier_id' => $supplierId, 'credit_account_id' => $account?->id]);

        return $invoice->refresh();
    }

    /**
     * Jurnal dua baris tanpa pihak (data sebelum Fase 4): akun kontrol dan lawannya, bersumber `$source`.
     *
     * @param  Model|array{0: string, 1: string}|null  $source  dokumen sumber; null = jurnal manual
     * @return list<string> id baris GL (akun kontrol lebih dulu)
     */
    private function postLegacy(Model|array|null $source, Account $control, float $amount, Account $counter, string $date = '2026-11-05 10:00:00'): array {
        $draft = new JournalDraft(
            CarbonImmutable::parse($date, 'UTC'),
            [
                new JournalLineDraft($control->id, debit: $amount > 0 ? $amount : 0, credit: $amount < 0 ? -$amount : 0, againstAccountId: $counter->id),
                new JournalLineDraft($counter->id, debit: $amount < 0 ? -$amount : 0, credit: $amount > 0 ? $amount : 0, againstAccountId: $control->id),
            ],
            source: $source instanceof Model ? $source : null,
            branchId: $this->branch->id,
            sourceType: \is_array($source) ? $source[0] : null,
            sourceId: \is_array($source) ? $source[1] : null,
        );

        $journal = app(JournalService::class)->post($draft);

        // Baris akun kontrol lebih dulu, lawannya sesudahnya.
        return GeneralLedger::query()
            ->where('journal_id', $journal->id)
            ->get()
            ->sortByDesc(fn (GeneralLedger $row) => $row->account_id === $control->id ? 1 : 0)
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * Foto semua kolom baris GL (termasuk yang soft-deleted), tanpa kolom yang boleh berubah oleh backfill.
     *
     * @return array<string, array<string, mixed>>
     */
    private function snapshot(): array {
        return DB::table('general_ledgers')->get()->map(function (object $row): array {
            $values = (array) $row;
            unset($values['partyable_type'], $values['partyable_id'], $values['updated_at']);

            return $values;
        })->keyBy('id')->all();
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function partyOf(string $glId): array {
        $row = DB::table('general_ledgers')->where('id', $glId)->first();

        return [$row->partyable_type, $row->partyable_id];
    }

    private function softDelete(string $glId): void {
        DB::table('general_ledgers')->where('id', $glId)->update(['deleted_at' => now()]);
    }

    public function test_it_fills_the_party_of_control_rows_from_the_source_document_and_leaves_everything_else(): void {
        $si = $this->salesInvoice($this->customerA, $this->receivable);
        $pi = $this->purchaseInvoice($this->supplierA, $this->payable);
        $pe = $this->makePaymentEntry($si, 400, $this->receivable, $this->cash, ['partyable_id' => $this->customerB]);

        $siRows = $this->postLegacy($si, $this->receivable, 1000, $this->sales);
        $piRows = $this->postLegacy($pi, $this->payable, -700, $this->cash);
        $peRows = $this->postLegacy($pe, $this->receivable, -400, $this->cash);

        $before = $this->snapshot();
        $report = $this->service()->run();

        $this->assertSame(3, $report['filled']);
        $this->assertSame(3, $report['examined']);
        $this->assertSame(0, $report['unattributed_total']);
        $this->assertSame([Customer::class, $this->customerA], $this->partyOf($siRows[0]));
        $this->assertSame([Supplier::class, $this->supplierA], $this->partyOf($piRows[0]));
        // Payment Entry: pihaknya dari `partyable_*` entri itu sendiri, bukan dari faktur yang dibayar.
        $this->assertSame([Customer::class, $this->customerB], $this->partyOf($peRows[0]));

        // Baris non-kontrol (penjualan, kas) tidak disentuh.
        $this->assertSame([null, null], $this->partyOf($siRows[1]));
        $this->assertSame([null, null], $this->partyOf($piRows[1]));
        $this->assertSame([null, null], $this->partyOf($peRows[1]));

        // Selain pihak dan updated_at, tidak ada kolom yang berubah (debit, credit, tanggal, kode, jurnal).
        $this->assertSame($before, $this->snapshot());
    }

    public function test_dry_run_writes_nothing_and_reports_the_same_counts_as_the_real_run(): void {
        $si = $this->salesInvoice($this->customerA, $this->receivable);
        $this->postLegacy($si, $this->receivable, 1000, $this->sales);
        $this->postLegacy($this->missingDocument(SalesInvoice::class), $this->receivable, 50, $this->sales);

        $rowsBefore = DB::table('general_ledgers')->orderBy('id')->get()->all();

        $dry = $this->service()->run(dryRun: true);

        $this->assertEquals($rowsBefore, DB::table('general_ledgers')->orderBy('id')->get()->all(), 'Dry-run tidak boleh menulis apa pun (termasuk updated_at).');
        $this->assertTrue($dry['dry_run']);
        $this->assertSame(1, $dry['filled']);
        $this->assertSame(1, $dry['unattributed']['document_missing']);

        $real = $this->service()->run();

        $this->assertSame($dry['filled'], $real['filled']);
        $this->assertSame($dry['unattributed'], $real['unattributed']);
        $this->assertSame($dry['examined'], $real['examined']);
    }

    public function test_it_is_idempotent(): void {
        $si = $this->salesInvoice($this->customerA, $this->receivable);
        $this->postLegacy($si, $this->receivable, 1000, $this->sales);

        $first          = $this->service()->run();
        $rowsAfterFirst = DB::table('general_ledgers')->orderBy('id')->get()->all();
        $second         = $this->service()->run();

        $this->assertSame(1, $first['filled']);
        $this->assertSame(0, $second['filled']);
        $this->assertSame(0, $second['examined']);
        $this->assertSame(1, $second['skipped']['already_assigned']);
        $this->assertEquals($rowsAfterFirst, DB::table('general_ledgers')->orderBy('id')->get()->all());
    }

    public function test_it_never_overwrites_a_row_that_already_has_a_party(): void {
        $si   = $this->salesInvoice($this->customerA, $this->receivable);
        $rows = $this->postLegacy($si, $this->receivable, 1000, $this->sales);
        DB::table('general_ledgers')->where('id', $rows[0])->update(['partyable_type' => Customer::class, 'partyable_id' => $this->customerB]);

        $report = $this->service()->run();

        $this->assertSame(0, $report['filled']);
        $this->assertSame(1, $report['skipped']['already_assigned']);
        $this->assertSame([Customer::class, $this->customerB], $this->partyOf($rows[0]));
    }

    public function test_it_skips_rows_that_were_given_a_party_between_selection_and_update(): void {
        $si   = $this->salesInvoice($this->customerA, $this->receivable);
        $rows = $this->postLegacy($si, $this->receivable, 1000, $this->sales);

        // Simulasi balapan: pihak terisi tepat setelah baris dipilih, sebelum UPDATE. Syarat whereNull di dalam UPDATE
        // harus membuatnya tidak ditimpa.
        $listener = false;
        DB::listen(function ($query) use (&$listener, $rows): void {
            if (! $listener && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"general_ledgers"') && str_contains($query->sql, 'order by "id"')) {
                $listener = true;
                DB::table('general_ledgers')->where('id', $rows[0])->update(['partyable_type' => Customer::class, 'partyable_id' => $this->customerB]);
            }
        });

        $report = $this->service()->run();

        $this->assertSame(0, $report['filled']);
        $this->assertSame(1, $report['skipped']['concurrent']);
        $this->assertSame([Customer::class, $this->customerB], $this->partyOf($rows[0]));
    }

    public function test_it_reports_rows_it_cannot_attribute_and_leaves_them_empty(): void {
        $withoutParty   = $this->salesInvoice(null, $this->receivable);
        $withoutAccount = $this->purchaseInvoice($this->supplierA, null);
        $transfer       = $this->makePaymentEntry($this->salesInvoice($this->customerA, $this->receivable), 100, $this->cash, $this->cash, ['payment_type' => 'internal_transfer']);
        $missing        = $this->missingDocument(PurchaseInvoice::class);

        $rows = [
            $this->postLegacy($withoutParty, $this->receivable, 100, $this->sales)[0],
            $this->postLegacy($withoutAccount, $this->payable, -200, $this->cash)[0],
            $this->postLegacy($transfer, $this->receivable, 100, $this->cash)[0],
            $this->postLegacy($missing, $this->payable, -300, $this->cash)[0],
            // Journal Voucher manual di akun kontrol (jurnal itu sendiri sebagai sumber).
            $this->postLegacy(null, $this->receivable, 400, $this->sales)[0],
        ];

        $report = $this->service()->run();

        $this->assertSame(0, $report['filled']);
        $this->assertSame(5, $report['unattributed_total']);
        $this->assertSame(1, $report['unattributed']['party_missing'], 'Dokumen tanpa pelanggan.');
        $this->assertSame(2, $report['unattributed']['account_missing'], 'Dokumen tanpa akun pihak dan Payment Entry internal_transfer.');
        $this->assertSame(1, $report['unattributed']['document_missing'], 'Dokumen sumber tidak ditemukan.');
        $this->assertSame(1, $report['unattributed']['other_source'], 'Journal Voucher manual.');
        foreach ($rows as $glId) {
            $this->assertSame([null, null], $this->partyOf($glId));
        }
    }

    public function test_it_fills_soft_deleted_rows_and_counts_them_separately(): void {
        $si   = $this->salesInvoice($this->customerA, $this->receivable);
        $rows = $this->postLegacy($si, $this->receivable, 1000, $this->sales);
        $this->softDelete($rows[0]);

        $report = $this->service()->run();

        $this->assertSame(1, $report['filled']);
        $this->assertSame(1, $report['soft_deleted_filled']);
        $this->assertSame([Customer::class, $this->customerA], $this->partyOf($rows[0]));
    }

    public function test_it_reads_soft_deleted_source_documents(): void {
        $si   = $this->salesInvoice($this->customerA, $this->receivable);
        $rows = $this->postLegacy($si, $this->receivable, 1000, $this->sales);
        DB::table('sales_invoices')->where('id', $si->id)->update(['deleted_at' => now()]);

        $report = $this->service()->run();

        $this->assertSame(1, $report['filled']);
        $this->assertSame([Customer::class, $this->customerA], $this->partyOf($rows[0]));
    }

    public function test_chunking_and_limit_process_every_row_exactly_once(): void {
        $expected = [];
        foreach ([$this->customerA, $this->customerB, $this->customerA, $this->customerB, $this->customerA] as $customerId) {
            $si                                                                        = $this->salesInvoice($customerId, $this->receivable);
            $expected[$this->postLegacy($si, $this->receivable, 100, $this->sales)[0]] = $customerId;
        }

        $limited = $this->service()->run(chunk: 2, limit: 3);
        $this->assertSame(3, $limited['filled']);
        $this->assertTrue($limited['limit_reached']);

        $rest = $this->service()->run(chunk: 2);
        $this->assertSame(2, $rest['filled']);
        $this->assertFalse($rest['limit_reached']);

        foreach ($expected as $glId => $customerId) {
            $this->assertSame([Customer::class, $customerId], $this->partyOf($glId));
        }
    }

    public function test_the_model_guard_is_untouched_and_still_rejects_updates_on_journaled_rows(): void {
        $si   = $this->salesInvoice($this->customerA, $this->receivable);
        $rows = $this->postLegacy($si, $this->receivable, 1000, $this->sales);

        $this->service()->run();

        $this->expectException(ImmutableLedgerException::class);
        $line = GeneralLedger::query()->findOrFail($rows[0]);
        $line->update(['partyable_id' => $this->customerB]);
    }

    public function test_party_balances_match_the_gl_after_backfill(): void {
        $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 1000, $this->sales);
        $this->postLegacy($this->salesInvoice($this->customerB, $this->receivable), $this->receivable, 250, $this->sales);
        $this->postLegacy($this->purchaseInvoice($this->supplierA, $this->payable), $this->payable, -600, $this->cash);
        $this->postLegacy(null, $this->receivable, 40, $this->sales);

        $ledger = app(PartyLedgerService::class);
        $this->assertSame('0.0000', $ledger->balance(['type' => Customer::class, 'id' => $this->customerA], '2026-12-31'));

        $this->service()->run();

        $ledger = app(PartyLedgerService::class);
        $this->assertSame('1000.0000', $ledger->balance(['type' => Customer::class, 'id' => $this->customerA], '2026-12-31'));
        $this->assertSame('250.0000', $ledger->balance(['type' => Customer::class, 'id' => $this->customerB], '2026-12-31'));
        $this->assertSame('-600.0000', $ledger->balance(['type' => Supplier::class, 'id' => $this->supplierA], '2026-12-31'));
        $this->assertSame('40.0000', $ledger->balanceUnassigned('2026-12-31'));
    }

    public function test_it_does_nothing_without_control_accounts(): void {
        DB::table('posting_profile_accounts')->delete();

        $report = $this->service()->run();

        $this->assertSame(0, $report['control_accounts']);
        $this->assertSame(0, $report['filled']);
    }

    // ------------------------------------------------------------------ baris berpihak setengah (S-2)

    public function test_rows_with_only_one_party_column_are_counted_and_never_filled(): void {
        $si       = $this->salesInvoice($this->customerA, $this->receivable);
        $typeOnly = $this->postLegacy($si, $this->receivable, 100, $this->sales)[0];
        $idOnly   = $this->postLegacy($si, $this->receivable, 200, $this->sales)[0];
        $manual   = $this->postLegacy(null, $this->receivable, 300, $this->sales)[0];
        $full     = $this->postLegacy($si, $this->receivable, 400, $this->sales)[0];
        DB::table('general_ledgers')->where('id', $typeOnly)->update(['partyable_type' => Customer::class]);
        DB::table('general_ledgers')->where('id', $idOnly)->update(['partyable_id' => $this->customerB]);
        DB::table('general_ledgers')->where('id', $manual)->update(['partyable_id' => $this->customerB]);
        DB::table('general_ledgers')->where('id', $full)->update(['partyable_type' => Customer::class, 'partyable_id' => $this->customerB]);

        $report = $this->service()->run();

        $this->assertSame(3, $report['inconsistent_party']);
        $this->assertSame(1, $report['skipped']['already_assigned']);
        $this->assertSame(0, $report['filled']);
        $this->assertSame(0, $report['unattributed_total']);
        $this->assertSame([Customer::class, null], $this->partyOf($typeOnly));
        $this->assertSame([null, $this->customerB], $this->partyOf($idOnly));
    }

    // ------------------------------------------------------------------ jendela primary key (S-4)

    public function test_batches_are_read_through_a_primary_key_window_without_other_filters(): void {
        foreach (range(1, 3) as $index) {
            $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 100 * $index, $this->sales);
        }

        $batches = [];
        DB::listen(function ($query) use (&$batches): void {
            if (str_contains($query->sql, 'from "general_ledgers"') && str_contains($query->sql, 'order by "id"')) {
                $batches[] = $query->sql;
            }
        });

        $report = $this->service()->run(chunk: 1);

        $this->assertSame(3, $report['examined']);
        $this->assertSame(3, $report['filled']);
        $this->assertCount(7, $batches, '6 baris GL dibaca satu per satu, ditambah satu putaran kosong penutup.');
        foreach ($batches as $sql) {
            $this->assertMatchesRegularExpression('/from "general_ledgers"( where "id" > \?)? order by "id" asc limit 1$/', $sql, 'Putaran hanya boleh menyaring primary key.');
        }
    }

    // ------------------------------------------------------------------ laporan: akun dikeluarkan dan Payment Entry tak cocok

    public function test_report_lists_excluded_document_accounts(): void {
        $cashSale = $this->salesInvoice($this->customerA, $this->cash);
        $row      = $this->postLegacy($cashSale, $this->cash, 100, $this->sales)[0];

        $report = $this->service()->run(dryRun: true);

        $this->assertSame([$this->cash->id], array_column($report['excluded_document_accounts'], 'account_id'));
        $this->assertSame('cash', $report['excluded_document_accounts'][0]['account_type']);
        $this->assertSame(['sales_invoices.debit_account_id'], $report['excluded_document_accounts'][0]['sources']);
        $this->assertSame([null, null], $this->partyOf($row));

        $this->artisan('finance:backfill-party-lines', ['--dry-run' => true])
            ->expectsOutputToContain('sales_invoices.debit_account_id')
            ->assertExitCode(0);
    }

    public function test_report_lists_payment_entries_whose_party_differs_from_the_invoice_owner(): void {
        $sales    = $this->salesInvoice($this->customerA, $this->receivable);
        $noOwner  = $this->salesInvoice(null, $this->receivable);
        $purchase = $this->purchaseInvoice($this->supplierA, $this->payable);
        $other    = $this->makeSupplierId();

        $wrongCustomer = $this->makePaymentEntry($sales, 10, $this->receivable, $this->cash, ['partyable_id' => $this->customerB]);
        $wrongSupplier = $this->makePaymentEntry($purchase, 10, $this->cash, $this->payable, ['partyable_id' => $other]);
        $deletedWrong  = $this->makePaymentEntry($sales, 10, $this->receivable, $this->cash, ['partyable_id' => $this->customerB]);
        DB::table('payment_entries')->where('id', $deletedWrong->id)->update(['deleted_at' => now()]);
        // Tidak dilaporkan: pihak cocok, invoice tanpa pemilik, tanpa pihak, dan internal_transfer.
        $this->makePaymentEntry($sales, 10, $this->receivable, $this->cash, ['partyable_id' => $this->customerA]);
        $this->makePaymentEntry($noOwner, 10, $this->receivable, $this->cash, ['partyable_id' => $this->customerB]);
        $this->makePaymentEntry($sales, 10, $this->receivable, $this->cash, ['partyable_type' => null, 'partyable_id' => null]);
        $this->makePaymentEntry($sales, 10, $this->cash, $this->cash, ['payment_type' => 'internal_transfer', 'partyable_id' => $this->customerB]);

        $expected = [$wrongCustomer->id, $wrongSupplier->id, $deletedWrong->id];
        sort($expected);
        $this->assertSame($expected, $this->service()->run(dryRun: true)['mismatched_payment_entries']);

        $this->artisan('finance:backfill-party-lines', ['--dry-run' => true])
            ->expectsOutputToContain('pihaknya tidak cocok dengan pemilik invoice: 3')
            ->expectsOutputToContain($wrongCustomer->id)
            ->assertExitCode(0);
    }

    // ------------------------------------------------------------------ berkas log perubahan

    /**
     * @return list<array<string, mixed>>
     */
    private function logLines(string $path): array {
        return array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
        );
    }

    /**
     * @return list<string> berkas log yang ada di folder log tes
     */
    private function logFiles(): array {
        return glob($this->backfillLogDirectory . DIRECTORY_SEPARATOR . '*') ?: [];
    }

    public function test_a_real_run_records_every_changed_row_in_a_log_file(): void {
        $first  = $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 100, $this->sales)[0];
        $second = $this->postLegacy($this->purchaseInvoice($this->supplierA, $this->payable), $this->payable, -200, $this->cash)[0];
        $this->postLegacy(null, $this->receivable, 300, $this->sales);

        $report = $this->service()->run(chunk: 1);

        $this->assertSame([$report['log_path']], $this->logFiles());
        $lines = collect($this->logLines($report['log_path']));
        $rows  = $lines->filter(fn (array $line) => isset($line['id']));

        $this->assertEqualsCanonicalizing([$first, $second], $rows->pluck('id')->all());
        foreach ($rows as $row) {
            $this->assertSame(['id', 'partyable_type', 'partyable_id', 'chunk'], array_keys($row), 'Hanya data yang perlu untuk membatalkan pengisian.');
            $this->assertSame($this->partyOf($row['id']), [$row['partyable_type'], $row['partyable_id']]);
        }
        $this->assertSame($rows->pluck('chunk')->unique()->values()->all(), $lines->pluck('committed_chunk')->filter()->values()->all(), 'Tiap kelompok yang tersimpan ditandai.');
    }

    public function test_dry_run_and_runs_without_changes_write_no_log_file(): void {
        $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 100, $this->sales);

        $this->assertNull($this->service()->run(dryRun: true)['log_path']);
        $this->assertSame([], $this->logFiles());

        $this->service()->run();
        $this->assertCount(1, $this->logFiles());

        $this->assertNull($this->service()->run()['log_path']);
        $this->assertCount(1, $this->logFiles());
    }

    public function test_a_rolled_back_group_may_be_over_recorded_but_is_never_marked_committed(): void {
        $glId = $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 100, $this->sales)[0];
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'update "general_ledgers"')) {
                throw new \RuntimeException('gagal sesudah UPDATE');
            }
        });

        try {
            $this->service()->run();
            $this->fail('Galat harus merambat.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('gagal sesudah UPDATE', $exception->getMessage());
        }

        $this->assertSame([null, null], $this->partyOf($glId), 'UPDATE tergulung.');
        $lines = $this->logLines($this->logFiles()[0]);
        $this->assertSame([$glId], array_column($lines, 'id'));
        $this->assertSame([], array_column($lines, 'committed_chunk'));
    }

    public function test_nothing_is_changed_when_the_log_cannot_be_written(): void {
        $glId = $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 100, $this->sales)[0];
        // Folder log sengaja berupa berkas biasa, sehingga berkas log tidak dapat dibuat.
        file_put_contents($this->backfillLogDirectory, 'bukan folder');

        try {
            $this->service()->run();
            $this->fail('Galat harus merambat.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('log', $exception->getMessage());
        } finally {
            @unlink($this->backfillLogDirectory);
        }

        $this->assertSame([null, null], $this->partyOf($glId));
    }

    public function test_rows_taken_by_another_process_are_not_recorded(): void {
        $si   = $this->salesInvoice($this->customerA, $this->receivable);
        $mine = $this->postLegacy($si, $this->receivable, 100, $this->sales)[0];
        $lost = $this->postLegacy($si, $this->receivable, 200, $this->sales)[0];

        $listened = false;
        DB::listen(function ($query) use (&$listened, $lost): void {
            if (! $listened && str_contains($query->sql, 'from "general_ledgers"') && str_contains($query->sql, 'order by "id"')) {
                $listened = true;
                DB::table('general_ledgers')->where('id', $lost)->update(['partyable_type' => Customer::class, 'partyable_id' => $this->customerB]);
            }
        });

        $report = $this->service()->run();

        $this->assertSame(1, $report['filled']);
        $this->assertSame(1, $report['skipped']['concurrent']);
        $this->assertSame([$mine], array_values(array_filter(array_column($this->logLines($report['log_path']), 'id'))));
    }

    public function test_command_prints_the_log_location_also_when_a_later_group_fails(): void {
        $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 100, $this->sales);
        $this->postLegacy($this->salesInvoice($this->customerB, $this->receivable), $this->receivable, 200, $this->sales);
        $updates = 0;
        DB::listen(function ($query) use (&$updates): void {
            if (str_starts_with($query->sql, 'update "general_ledgers"') && ++$updates === 2) {
                throw new \RuntimeException('gagal di kelompok kedua');
            }
        });

        $this->artisan('finance:backfill-party-lines', ['--chunk' => '1'])
            ->expectsOutputToContain('gagal di kelompok kedua')
            ->expectsOutputToContain($this->backfillLogDirectory)
            ->assertExitCode(1);
    }

    public function test_command_prints_the_log_location(): void {
        $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 100, $this->sales);

        $this->artisan('finance:backfill-party-lines')
            ->expectsOutputToContain($this->backfillLogDirectory)
            ->assertExitCode(0);
    }

    // ------------------------------------------------------------------ validasi opsi (K-S6)

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidOptions(): array {
        return [
            'chunk berakhiran huruf' => ['--chunk', '10abc'],
            'chunk nol'              => ['--chunk', '0'],
            'chunk negatif'          => ['--chunk', '-5'],
            'chunk pecahan'          => ['--chunk', '1.5'],
            'chunk kosong'           => ['--chunk', ''],
            'chunk di atas batas'    => ['--chunk', '10001'],
            'limit berakhiran huruf' => ['--limit', '10abc'],
            'limit nol'              => ['--limit', '0'],
            'limit di atas batas'    => ['--limit', '10000001'],
            'limit sangat besar'     => ['--limit', '99999999999999999999'],
        ];
    }

    #[DataProvider('invalidOptions')]
    public function test_command_rejects_invalid_options_without_writing(string $option, string $value): void {
        $glId = $this->postLegacy($this->salesInvoice($this->customerA, $this->receivable), $this->receivable, 100, $this->sales)[0];

        $this->artisan('finance:backfill-party-lines', [$option => $value])
            ->expectsOutputToContain('bilangan bulat')
            ->assertExitCode(2);

        $this->assertSame([null, null], $this->partyOf($glId));
    }

    public function test_command_accepts_the_upper_bounds(): void {
        $this->artisan('finance:backfill-party-lines', ['--chunk' => '10000', '--limit' => '10000000', '--dry-run' => true])->assertExitCode(0);
    }

    public function test_command_validates_options_and_reports(): void {
        $si   = $this->salesInvoice($this->customerA, $this->receivable);
        $rows = $this->postLegacy($si, $this->receivable, 1000, $this->sales);

        $this->artisan('finance:backfill-party-lines', ['--chunk' => '0'])->assertExitCode(2);
        $this->artisan('finance:backfill-party-lines', ['--limit' => 'abc'])->assertExitCode(2);

        $this->artisan('finance:backfill-party-lines', ['--dry-run' => true])
            ->expectsOutputToContain('Mode --dry-run')
            ->assertExitCode(0);
        $this->assertSame([null, null], $this->partyOf($rows[0]));

        $this->artisan('finance:backfill-party-lines')->assertExitCode(0);
        $this->assertSame([Customer::class, $this->customerA], $this->partyOf($rows[0]));

        $this->artisan('finance:backfill-party-lines')->assertExitCode(0);
        $this->assertSame([Customer::class, $this->customerA], $this->partyOf($rows[0]));
    }
}
