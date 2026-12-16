<?php

namespace Tests\Feature\Finances\Closing;

use App\Enums\FormStatus;
use App\Enums\RateType;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Core\CoreSetting;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Finances\Tax;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\Checks\BalanceProjectionCheck;
use App\Services\Finances\Closing\Checks\DepreciationPostedCheck;
use App\Services\Finances\Closing\Checks\FxRevaluationPostedCheck;
use App\Services\Finances\Closing\Checks\LedgerIntegrityCheck;
use App\Services\Finances\Closing\Checks\LegacyUnbalancedCheck;
use App\Services\Finances\Closing\Checks\PendingDocumentsCheck;
use App\Services\Finances\Closing\Checks\PostingQueueCheck;
use App\Services\Finances\Closing\Checks\PreviousPeriodsClosedCheck;
use App\Services\Finances\Closing\Checks\RevaluationReversalPendingCheck;
use App\Services\Finances\Closing\Checks\SubledgerCheck;
use App\Services\Finances\Closing\Checks\SuspenseBalanceCheck;
use App\Services\Finances\Closing\Checks\TrialBalanceCheck;
use App\Services\Finances\Closing\Checks\UnclassifiedTaxCheck;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Closing\PeriodCloseService;
use App\Services\Finances\Ledger\BalanceProjectionStatus;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Posting\PostingProfileService;
use Carbon\CarbonImmutable;
use Database\Factories\Finances\TaxFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 4.2, 4.3, dan 4.5: tiap pemeriksaan pra-penutupan dengan kasus lulus dan kasus gagal yang
 * disuntikkan. Pemeriksaan dipanggil langsung (bukan lewat `PeriodCloseService`), jadi tiap kasus menilai satu check;
 * pelanggaran disuntikkan lewat query builder karena model dan guard ledger menolak ubahan langsung.
 */
class PeriodCloseChecksTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, CreatesExchangeRates, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FiscalPeriodService $periods;
    private JournalService $journals;
    private Account $cash;
    private Account $revenue;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, GlPostingStatus::class, SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class, DeliveryNote::class, PurchaseReceipt::class, StockEntry::class]);
        $this->cash     = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->revenue  = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        $this->periods  = app(FiscalPeriodService::class);
        $this->journals = app(JournalService::class);
        $this->periods->generateYear(2026);
    }

    private function period(string $name): FiscalPeriod {
        return FiscalPeriod::query()->where('name', $name)->firstOrFail();
    }

    private function postJournal(string $date, float $amount = 1000): Journal {
        return $this->journals->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft($this->cash->id, $amount, 0, againstAccountId: $this->revenue->id),
                new JournalLineDraft($this->revenue->id, 0, $amount, againstAccountId: $this->cash->id),
            ],
            branchId: $this->branch->id,
        ));
    }

    private function check(PeriodCloseCheck $check, string $period = '2026-01'): CheckResult {
        return $check->run($this->period($period));
    }

    private function assertLinksExist(CheckResult $result): void {
        $this->assertNotSame([], $result->links, 'Hasil bermasalah memuat tautan ke daftar penyebab.');
        foreach ($result->links as $link) {
            $this->assertTrue(\Route::has($link['route']), "Rute {$link['route']} harus ada.");
        }
    }

    private function assertFails(CheckResult $result): void {
        $this->assertSame('fail', $result->status, $result->message);
    }

    /* ------------------------------------------------------------------ kerangka kontrak */

    public function test_every_registered_check_has_a_unique_key_and_the_documented_severity(): void {
        $blocking = ['posting_queue', 'ledger_integrity', 'trial_balance', 'balance_projection', 'subledger', 'depreciation_posted', 'fx_revaluation_posted', 'previous_periods_closed', 'revaluation_reversal_pending'];
        $warning  = ['pending_documents', 'unclassified_tax', 'legacy_unbalanced', 'suspense_balance'];

        $keys = [];
        foreach ((array) config('finance.closing.checks') as $class) {
            $check = app($class);
            $this->assertInstanceOf(PeriodCloseCheck::class, $check);
            $keys[$check->key()] = $check->severity();
            $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $check->key());
            $this->assertNotSame("finances/periodClose.checks.{$check->key()}.name", __("finances/periodClose.checks.{$check->key()}.name"), 'Nama check harus punya terjemahan.');
        }

        $this->assertSame([...$blocking, ...$warning], array_keys($keys));
        foreach ($blocking as $key) {
            $this->assertSame(CheckSeverity::Blocking, $keys[$key]);
        }
        foreach ($warning as $key) {
            $this->assertSame(CheckSeverity::Warning, $keys[$key]);
        }
        $this->assertArrayNotHasKey('posting_date_mismatch', $keys, 'PostingDateMismatchCheck tidak dibuat (D-21).');
    }

    /* ------------------------------------------------------------------ blocking */

    public function test_posting_queue_blocks_on_every_pending_or_failed_posting_whatever_its_date(): void {
        $check = app(PostingQueueCheck::class);
        $this->assertSame('pass', $this->check($check)->status);

        $make = function (string $status, string $createdAt): string {
            $id = (string) Str::ulid();
            DB::table('gl_posting_statuses')->insert(['id' => $id, 'referenceable_type' => 'App\\Models\\Finances\\SalesInvoice', 'referenceable_id' => (string) Str::ulid(), 'status' => $status, 'retry_count' => 0, 'created_at' => $createdAt, 'updated_at' => $createdAt]);

            return $id;
        };

        $make('posted', '2026-01-10 08:00:00');
        $make('skipped', '2026-01-11 08:00:00');
        $this->assertSame('pass', $this->check($check)->status, 'Posted dan skipped tidak menahan.');

        // Keputusan 7 Desember 2026: seluruh antrean menahan, juga yang dibuat sesudah akhir periode.
        $later = $make('pending', '2026-02-02 08:00:00');
        $this->assertFails($this->check($check));
        $this->assertFails($this->check($check, '2026-03'), 'Antrean menahan periode mana pun.');
        DB::table('gl_posting_statuses')->where('id', $later)->delete();

        $pending = $make('pending', '2026-01-31 08:00:00');
        $failed  = $make('failed', '2026-01-05 08:00:00');
        $result  = $this->check($check);

        $this->assertFails($result);
        $this->assertSame(2, $result->details['count']);
        $this->assertSame(['failed' => 1, 'pending' => 1], $result->details['by_status']);
        $this->assertEqualsCanonicalizing([$pending, $failed], $result->details['sample_ids']);
        $this->assertSame([['route' => 'gl-posting-statuses.index']], $result->links);
        $this->assertLinksExist($result);
    }

    public function test_ledger_integrity_blocks_only_on_violations_inside_the_period(): void {
        $check   = app(LedgerIntegrityCheck::class);
        $january = $this->postJournal('2026-01-10');
        $this->postJournal('2026-02-10');
        $this->assertSame('pass', $this->check($check)->status);

        DB::table('journals')->where('id', $january->id)->update(['total_debit' => 999]);
        $result = $this->check($check);

        $this->assertFails($result);
        $this->assertSame(1, $result->details['counts']['b_total_mismatch']);
        $this->assertSame([$january->id], $result->details['sample_ids']['b_total_mismatch']);
        $this->assertSame('pass', $this->check($check, '2026-02')->status, 'Pelanggaran Januari tidak menghalangi Februari.');

        DB::table('journals')->where('id', $january->id)->update(['total_debit' => 1000]);
        DB::table('general_ledgers')->where('journal_id', $january->id)->where('debit', '>', 0)->update(['debit' => 1500]);
        $this->assertFails($this->check($check));
    }

    public function test_ledger_integrity_scopes_posted_journals_without_active_lines_to_the_period(): void {
        $check = app(LedgerIntegrityCheck::class);
        $this->postJournal('2026-01-10');

        // Jurnal terposting tanpa baris aktif bertanggal Maret.
        $march = $this->postJournal('2026-03-10');
        DB::table('general_ledgers')->where('journal_id', $march->id)->update(['deleted_at' => now()]);
        $this->assertSame('pass', $this->check($check, '2026-01')->status);
        $result = $this->check($check, '2026-03');
        $this->assertFails($result);
        $this->assertSame([$march->id], $result->details['sample_ids']['d_posted_without_lines']);
    }

    public function test_trial_balance_blocks_when_debits_and_credits_differ_and_ignores_legacy_unbalanced_journals(): void {
        $check   = app(TrialBalanceCheck::class);
        $january = $this->postJournal('2026-01-10');
        $this->assertSame('pass', $this->check($check)->status);

        DB::table('general_ledgers')->where('journal_id', $january->id)->where('debit', '>', 0)->update(['debit' => 1500]);
        $this->assertFails($this->check($check));

        // Jurnal lama tak seimbang tidak ikut Neraca Saldo blocking (peringatan sendiri, U-6-12).
        DB::table('journals')->where('id', $january->id)->update(['legacy_unbalanced' => true]);
        $this->assertSame('pass', $this->check($check)->status);
    }

    public function test_trial_balance_reads_up_to_the_period_end_only(): void {
        $check = app(TrialBalanceCheck::class);
        $this->postJournal('2026-01-10');
        $february = $this->postJournal('2026-02-10');
        DB::table('general_ledgers')->where('journal_id', $february->id)->where('debit', '>', 0)->update(['debit' => 1500]);

        $this->assertSame('pass', $this->check($check, '2026-01')->status);
        $this->assertFails($this->check($check, '2026-02'));
    }

    public function test_balance_projection_blocks_only_on_differences_inside_the_period(): void {
        $check = app(BalanceProjectionCheck::class);
        $this->postJournal('2026-01-10');
        $february = $this->postJournal('2026-02-10');
        $this->assertSame('pass', $this->check($check)->status);
        $this->assertSame('pass', $this->check($check, '2026-02')->status);

        DB::table('account_balances')->where('fiscal_period_id', $february->fiscal_period_id)->update(['debit_total' => 1]);

        $this->assertSame('pass', $this->check($check)->status, 'Selisih Februari tidak menghalangi Januari.');
        $result = $this->check($check, '2026-02');
        $this->assertFails($result);
        $this->assertGreaterThan(0, $result->details['mismatches']);
        $this->assertSame(['account_id', 'branch_id'], array_keys($result->details['samples'][0]), 'Contoh hanya id.');
    }

    public function test_balance_projection_does_not_touch_the_recorded_reconciliation_status(): void {
        $this->postJournal('2026-01-10');
        $status = app(BalanceProjectionStatus::class);
        $status->forget();

        $this->check(app(BalanceProjectionCheck::class));

        $this->assertNull($status->current(), 'Pemeriksaan penutupan hanya membaca.');
    }

    public function test_subledger_passes_when_reconciled_and_blocks_on_violations(): void {
        $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->assertSame('pass', $this->check(app(SubledgerCheck::class))->status);

        $invoice = $this->makeUnpaidSalesInvoice(1000);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 400]);

        $result = $this->check(app(SubledgerCheck::class));

        $this->assertFails($result);
        $this->assertGreaterThan(0, $result->details['counts']['totals'], 'Dibayar tanpa alokasi tercatat.');
        $this->assertStringNotContainsString($invoice->code, (string) json_encode($result), 'Contoh bertulis (kode, pihak) tidak disimpan.');
    }

    public function test_depreciation_posted_blocks_on_unposted_schedules_due_up_to_the_period_end(): void {
        $check              = app(DepreciationPostedCheck::class);
        ['asset' => $asset] = $this->makeAssetWithAccounts(['is_depreciable' => true]);
        $this->assertSame('pass', $this->check($check)->status);

        $schedule = fn (string $date) => AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => $date, 'depreciation_amount' => 100]);
        $status   = fn (AssetDepreciationSchedule $row, string $state) => GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $row->id, 'status' => $state]);

        $later = $schedule('2026-02-15');
        $this->assertSame('pass', $this->check($check)->status, 'Jadwal sesudah akhir periode tidak dihitung.');

        $posted = $schedule('2026-01-10');
        $status($posted, 'posted');
        $this->assertSame('pass', $this->check($check)->status);

        $unposted = $schedule('2026-01-31');
        $result   = $this->check($check);
        $this->assertFails($result);
        $this->assertSame([$unposted->id], $result->details['sample_ids']);

        $status($unposted, 'pending');
        $this->assertFails($this->check($check), 'Antrean pending belum dihitung terposting.');

        $unposted->glPostingStatus()->update(['status' => 'posted']);
        $this->assertSame('pass', $this->check($check)->status);

        $deleted = $schedule('2026-01-20');
        $deleted->delete();
        $this->assertSame('pass', $this->check($check)->status, 'Jadwal yang dihapus (aset terlepas) tidak dihitung.');
        $this->assertNotNull($later->id);
    }

    public function test_depreciation_posted_ignores_fully_sold_assets(): void {
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => '2026-01-10', 'depreciation_amount' => 100]);
        $check = app(DepreciationPostedCheck::class);
        $this->assertFails($this->check($check));

        DB::table('assets')->where('id', $asset->id)->update(['sold_quantity' => $asset->asset_quantity]);

        $this->assertSame('pass', $this->check($check)->status, 'Syarat sama dengan perintah posting depresiasi.');
    }

    /**
     * Saldo valas dalam cakupan revaluasi (Task 6.1, M-9): akun bank bermata uang asing dengan jejak `foreign_*` lengkap.
     */
    private function postForeignBankLine(string $date, string $usd, string $rate, bool $credit = false, bool $revaluation = false): Journal {
        $bank = Account::query()->where('account_number', '1110')->first() ?? $this->makeAccount('1110', 'Bank USD', 'asset', 'debit', 'bank');
        $bank->forceFill(['currency_code' => 'USD'])->save();
        $base = number_format((float) $usd * (float) $rate, 2, '.', '');

        return $this->journals->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date . ' 05:00:00', 'UTC'),
            lines: [
                new JournalLineDraft($bank->id, debit: $credit ? 0 : $base, credit: $credit ? $base : 0, foreign: new ForeignAmount('USD', $usd, $rate)),
                new JournalLineDraft($this->revenue->id, debit: $credit ? $base : 0, credit: $credit ? 0 : $base),
            ],
            isRevaluation: $revaluation,
        ));
    }

    private function useBaseCurrencyIdr(): void {
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
    }

    public function test_fx_revaluation_blocks_a_period_with_foreign_balances_until_the_revaluation_is_complete(): void {
        $this->useBaseCurrencyIdr();
        $check = app(FxRevaluationPostedCheck::class);
        $this->assertSame('pass', $this->check($check)->status, 'Tanpa saldo valas tidak perlu revaluasi.');

        $this->postForeignBankLine('2026-01-10', '1000', '15500');
        $result = $this->check($check);
        $this->assertFails($result);
        $this->assertSame(1, $result->details['missing_rates'], 'Kurs closing akhir periode belum diisi.');
        $this->assertLinksExist($result);

        $this->makeRate('USD', 'IDR', '15700', '2026-01-31', RateType::Closing);
        $result = $this->check($check);
        $this->assertFails($result);
        $this->assertSame(1, $result->details['pending'], 'Penyesuaian belum diposting.');

        // Penyesuaian diposting (jurnal revaluasi pada akun bank): nilai tercatat sudah memuatnya, jadi lengkap.
        $this->journals->post(new JournalDraft(
            CarbonImmutable::parse('2026-01-31 05:00:00', 'UTC'),
            [new JournalLineDraft(Account::query()->where('account_number', '1110')->value('id'), debit: '200000'), new JournalLineDraft($this->revenue->id, credit: '200000')],
            isRevaluation: true,
        ));
        $this->assertSame('pass', $this->check($check)->status);

        // Dokumen valas baru sesudah revaluasi membuatnya tidak lengkap lagi.
        $this->postForeignBankLine('2026-01-20', '500', '15500');
        $this->assertSame('fail', $this->check($check)->status);
    }

    public function test_fx_revaluation_ignores_a_zero_net_foreign_balance_and_accounts_in_the_base_currency(): void {
        $this->useBaseCurrencyIdr();
        $check = app(FxRevaluationPostedCheck::class);
        $this->postForeignBankLine('2026-01-10', '1000', '15500');
        $this->postForeignBankLine('2026-01-11', '1000', '15500', credit: true);
        $this->assertSame('pass', $this->check($check)->status, 'Saldo asing bersih nol dan nilai dasar nol.');

        // Akun bermata uang dasar bukan saldo valas: saldo asing ada (10 USD), tetapi akunnya lalu diubah ke mata uang dasar
        // (`postForeignBankLine()` selalu mengisi USD, jadi pengubahan harus sesudah posting).
        $this->postForeignBankLine('2026-01-12', '10', '15500');
        Account::query()->where('account_number', '1110')->update(['currency_code' => 'IDR']);
        $this->assertSame('pass', $this->check($check)->status);
    }

    public function test_previous_periods_closed_follows_the_sequence_setting(): void {
        $check = app(PreviousPeriodsClosedCheck::class);
        $this->assertSame('pass', $this->check($check, '2026-01')->status, 'Periode pertama tidak punya pendahulu.');

        $result = $this->check($check, '2026-03');
        $this->assertFails($result);
        $this->assertSame(2, $result->details['count']);

        $this->setCloseSequential(false);
        $this->assertSame('pass', $this->check($check, '2026-03')->status, 'Setting dimatikan: tidak diwajibkan.');
        $this->setCloseSequential(true);

        foreach (['2026-01', '2026-02'] as $name) {
            DB::table('fiscal_periods')->where('name', $name)->update(['status' => FiscalPeriod::STATUS_SOFT_CLOSED]);
        }
        $this->assertSame('pass', $this->check($check, '2026-03')->status);

        // Hanya periode tahun fiskal yang sama.
        $this->periods->generateYear(2027);
        $this->assertSame('pass', $this->check($check, '2027-01')->status);
    }

    public function test_revaluation_reversal_pending_blocks_a_period_with_an_overdue_unreversed_revaluation(): void {
        $check   = app(RevaluationReversalPendingCheck::class);
        $journal = $this->postJournal('2026-01-10');
        $this->assertSame('pass', $this->check($check, '2026-02')->status);

        $revaluation = $this->insertRevaluation($this->period('2026-01'), $journal, 'posted', '2026-02-01');
        $this->assertSame('pass', $this->check($check, '2026-01')->status, 'Revaluasi periode ini dibalik di awal periode berikutnya.');

        $result = $this->check($check, '2026-02');
        $this->assertFails($result);
        $this->assertSame([$revaluation], $result->details['sample_ids']);

        $this->assertSame('fxRevaluations.index', $result->links[0]['route']);

        DB::table('fx_revaluations')->where('id', $revaluation)->update(['status' => 'reversed']);
        $this->assertSame('pass', $this->check($check, '2026-02')->status);

        // Dibalik lewat halaman Jurnal (barisnya belum disamakan): tidak dihitung tertunda.
        DB::table('fx_revaluations')->where('id', $revaluation)->update(['status' => 'posted']);
        $this->assertFails($this->check($check, '2026-02'));
        DB::table('journals')->where('id', $journal->id)->update(['reversed_by_journal_id' => $this->postJournal('2026-02-01')->id]);
        $this->assertSame('pass', $this->check($check, '2026-02')->status);
    }

    /* ------------------------------------------------------------------ warning */

    public function test_pending_documents_warns_about_drafts_dated_in_the_period_for_the_configured_types(): void {
        $check      = app(PendingDocumentsCheck::class);
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $this->assertSame('pass', $this->check($check)->status);

        $make = fn (string $date, array $status) => $this->makeSalesInvoice($receivable, $this->revenue, ['date' => $date, 'status' => $status]);

        $inPeriod = $make('2026-01-15', [FormStatus::DRAFT]);
        $make('2026-01-16', [FormStatus::UNPAID]);
        $make('2026-02-03', [FormStatus::DRAFT]);
        $deleted = $make('2026-01-17', [FormStatus::DRAFT]);
        $deleted->delete();
        $waiting = $make('2026-01-18', [FormStatus::NEED_APPROVAL]);
        $make('2026-01-19', [FormStatus::SUBMITTED]);

        $result = $this->check($check);
        $this->assertSame('warn', $result->status);
        $this->assertSame(['sales_invoice' => 2], $result->details['counts'], 'Draf dan menunggu persetujuan; submitted bukan belum disetujui.');
        $this->assertEqualsCanonicalizing([$inPeriod->id, $waiting->id], $result->details['sample_ids']['sales_invoice']);
        $this->assertSame([['route' => 'salesInvoices.index']], $result->links);
        $this->assertLinksExist($result);
        $this->assertStringNotContainsString('posted', strtolower($result->message), 'Pesan netral: tanpa janji periode jurnal.');
        $settings = app(SettingsService::class);
        $settings->update(FinanceSetting::class, ['pending_doc_check_types' => ['purchase_invoice']]);
        $this->assertSame('pass', $this->check($check)->status, 'Jenis yang tidak dipilih tidak diperiksa.');

        $settings->update(FinanceSetting::class, ['pending_doc_check_types' => []]);
        $this->assertSame('pass', $this->check($check)->status, 'Daftar kosong: tidak ada yang diperiksa.');

        $settings->update(FinanceSetting::class, ['pending_doc_check_types' => ['sales_invoice', 'asset_scrap']]);
        $this->assertSame('warn', $this->check($check)->status, 'Jenis tanpa dokumen berdraf dilewati tanpa galat.');
    }

    public function test_unclassified_tax_warns_about_invoices_of_the_period_that_use_it(): void {
        $check      = app(UnclassifiedTaxCheck::class);
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $this->assertSame('pass', $this->check($check)->status);

        $classified   = TaxFactory::new()->create();
        $unclassified = TaxFactory::new()->create();
        DB::table('taxes')->where('id', $classified->id)->update(['category' => Tax::CATEGORY_PPN_STANDARD]);
        $this->assertSame(Tax::CATEGORY_UNCLASSIFIED, DB::table('taxes')->where('id', $unclassified->id)->value('category'));

        $viaItem = $this->makeSalesInvoice($receivable, $this->revenue, ['date' => '2026-01-12']);
        $viaItem->items()->update(['tax_id' => $classified->id]);
        $this->assertSame('pass', $this->check($check)->status, 'Pajak terklasifikasi tidak diperingatkan.');

        $viaItem->items()->update(['tax_id' => $unclassified->id]);
        $result = $this->check($check);
        $this->assertSame('warn', $result->status);
        $this->assertSame(['sales_invoice' => 1], $result->details['counts']);
        $this->assertSame([$viaItem->id], $result->details['sample_ids']['sales_invoice']);

        // Pivot pajak (majemuk) menggantikan kolom item lama.
        $itemId = $viaItem->items()->value('id');
        $viaItem->items()->update(['tax_id' => $classified->id]);
        DB::table('sales_invoice_item_taxes')->insert(['id' => (string) Str::ulid(), 'sales_invoice_item_id' => $itemId, 'tax_id' => $unclassified->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('warn', $this->check($check)->status);

        // Di luar periode, dibatalkan, atau terhapus: tidak dihitung.
        $viaItem->forceFill(['date' => '2026-03-01'])->save();
        $this->assertSame('pass', $this->check($check)->status);
        $viaItem->forceFill(['date' => '2026-01-12', 'status' => [FormStatus::CANCELED]])->save();
        $this->assertSame('pass', $this->check($check)->status);
    }

    public function test_legacy_unbalanced_warns_about_journals_dated_in_the_period(): void {
        $check    = app(LegacyUnbalancedCheck::class);
        $january  = $this->postJournal('2026-01-10');
        $february = $this->postJournal('2026-02-10');
        $this->assertSame('pass', $this->check($check)->status);

        DB::table('journals')->whereIn('id', [$january->id, $february->id])->update(['legacy_unbalanced' => true]);

        $result = $this->check($check);
        $this->assertSame('warn', $result->status);
        $this->assertSame(1, $result->details['count']);
        $this->assertSame([$january->id], $result->details['sample_ids']);
    }

    public function test_depreciation_treats_skipped_as_done_and_ignores_assets_fully_disposed_through_a_posted_invoice(): void {
        $check              = app(DepreciationPostedCheck::class);
        ['asset' => $asset] = $this->makeAssetWithAccounts(['is_depreciable' => true]);
        $schedule           = AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => '2026-01-10', 'depreciation_amount' => 100]);
        $this->assertFails($this->check($check));

        $status = GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $schedule->id, 'status' => 'skipped']);
        $this->assertSame('pass', $this->check($check)->status, 'Status skipped dianggap selesai.');

        $status->update(['status' => 'failed']);
        $this->assertFails($this->check($check));

        // Aset terlepas penuh lewat Sales Invoice yang disposalnya terposting: perintah posting tidak menyusutkannya lagi.
        $line = SalesInvoiceItem::factory()->create(['item_id' => null, 'asset_id' => $asset->id, 'quantity' => $asset->asset_quantity]);
        GlPostingStatus::create(['referenceable_type' => SalesInvoiceItem::class, 'referenceable_id' => $line->id, 'status' => 'pending']);
        $this->assertFails($this->check($check), 'Disposal belum terposting: aset masih disusutkan.');

        GlPostingStatus::query()->where('referenceable_id', $line->id)->update(['status' => 'posted']);
        $this->assertSame('pass', $this->check($check)->status);
    }

    public function test_unclassified_tax_ignores_soft_deleted_items_and_samples_are_limited(): void {
        $check        = app(UnclassifiedTaxCheck::class);
        $receivable   = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');
        $unclassified = TaxFactory::new()->create();
        config(['finance.closing.sample_limit' => 2]);

        $invoices = [];
        foreach (['2026-01-02', '2026-01-03', '2026-01-04'] as $date) {
            $invoice = $this->makeSalesInvoice($receivable, $this->revenue, ['date' => $date]);
            $invoice->items()->update(['tax_id' => $unclassified->id]);
            $invoices[] = $invoice;
        }

        $result = $this->check($check);
        $this->assertSame(['sales_invoice' => 3], $result->details['counts'], 'Hitungan penuh walau contoh dibatasi.');
        $this->assertCount(2, $result->details['sample_ids']['sales_invoice']);
        $this->assertLinksExist($result);

        $invoices[0]->items()->delete();
        $this->assertSame(['sales_invoice' => 2], $this->check($check)->details['counts'], 'Item terhapus lunak tidak dihitung.');
    }

    public function test_failing_results_link_to_existing_routes(): void {
        $january = $this->postJournal('2026-01-10');
        DB::table('journals')->where('id', $january->id)->update(['total_debit' => 999, 'legacy_unbalanced' => true]);
        DB::table('general_ledgers')->where('journal_id', $january->id)->where('debit', '>', 0)->update(['debit' => 1500]);

        foreach ([[LedgerIntegrityCheck::class, '2026-01'], [LegacyUnbalancedCheck::class, '2026-01'], [PreviousPeriodsClosedCheck::class, '2026-03']] as [$class, $period]) {
            $this->assertLinksExist($this->check(app($class), $period));
        }

        $this->postJournal('2026-02-10');
        $other = DB::table('journals')->where('transaction_date', '>=', '2026-01-31 17:00:00')->first();
        DB::table('general_ledgers')->where('journal_id', $other->id)->where('debit', '>', 0)->update(['debit' => 1500]);
        $this->assertLinksExist($this->check(app(TrialBalanceCheck::class), '2026-02'));
    }

    /* ------------------------------------------------------------------ batas zona waktu perusahaan */

    public function test_period_boundaries_follow_the_company_timezone_not_utc(): void {
        // Zona perusahaan bawaan Asia/Jakarta: 00.30 WIB tanggal 1 Februari = 17.30 UTC 31 Januari, jadi masuk Februari.
        $this->assertSame('Asia/Jakarta', $this->periods->companyTimezone());
        $receivable = $this->makeAccount('1200', 'Piutang', 'asset', 'debit', 'accounts_receivable');

        $journal = $this->journals->post(new JournalDraft(CarbonImmutable::parse('2026-01-31 17:30:00', 'UTC'), [
            new JournalLineDraft($this->cash->id, 10, 0, againstAccountId: $this->revenue->id),
            new JournalLineDraft($this->revenue->id, 0, 10, againstAccountId: $this->cash->id),
        ], branchId: $this->branch->id));
        DB::table('journals')->where('id', $journal->id)->update(['legacy_unbalanced' => true]);
        $draft = $this->makeSalesInvoice($receivable, $this->revenue, ['date' => '2026-01-31 17:30:00', 'status' => [FormStatus::DRAFT]]);
        $this->assertSame($this->period('2026-02')->id, $journal->fresh()->fiscal_period_id);

        foreach ([LegacyUnbalancedCheck::class, PendingDocumentsCheck::class] as $class) {
            $this->assertSame('pass', $this->check(app($class), '2026-01')->status, class_basename($class) . ': bukan Januari.');
            $this->assertSame('warn', $this->check(app($class), '2026-02')->status, class_basename($class) . ': Februari.');
        }

        // Tepat pada batas (00.00 WIB 1 Februari = 17.00 UTC 31 Januari, inklusif) sudah Februari.
        $draft->forceFill(['date' => '2026-01-31 17:00:00'])->save();
        $this->assertSame('pass', $this->check(app(PendingDocumentsCheck::class), '2026-01')->status);
        $this->assertSame('warn', $this->check(app(PendingDocumentsCheck::class), '2026-02')->status);

        // Tepat sebelum batas (23.59 WIB 31 Januari = 16.59 UTC) masih Januari.
        $draft->forceFill(['date' => '2026-01-31 16:59:00'])->save();
        $this->assertSame('warn', $this->check(app(PendingDocumentsCheck::class), '2026-01')->status);
        $this->assertSame('pass', $this->check(app(PendingDocumentsCheck::class), '2026-02')->status);
    }

    public function test_date_only_documents_use_the_period_days_in_a_negative_timezone(): void {
        // UTC-5: batas datetime periode Januari adalah 2026-01-01 05:00:00; kolom DATE 2026-01-01 tidak boleh terbuang.
        app(SettingsService::class)->update(CoreSetting::class, ['timezone' => 'America/New_York']);
        $this->assertSame('America/New_York', $this->periods->companyTimezone());
        app(SettingsService::class)->update(FinanceSetting::class, ['pending_doc_check_types' => ['asset_value_adjustment']]);

        ['asset' => $asset, 'gainLoss' => $account] = $this->makeAssetWithAccounts();
        $insert                                     = fn (string $date) => DB::table('asset_value_adjustments')->insert([
            'id'                  => (string) Str::ulid(), 'code' => 'AVA-' . Str::random(6), 'asset_id' => $asset->id, 'date' => $date,
            'current_asset_value' => 100, 'new_asset_value' => 90, 'difference_account_id' => $account->id,
            'status'              => json_encode(['draft']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $insert('2026-01-01');
        $insert('2026-01-31');
        $insert('2026-02-01');

        $result = $this->check(app(PendingDocumentsCheck::class), '2026-01');
        $this->assertSame('warn', $result->status);
        $this->assertSame(['asset_value_adjustment' => 2], $result->details['counts'], 'Hari pertama dan terakhir periode ikut, 1 Februari tidak.');
        $this->assertLinksExist($result);
    }

    private function insertRevaluation(FiscalPeriod $period, Journal $journal, string $status, string $reverseOn): string {
        $id = (string) Str::ulid();
        DB::table('fx_revaluations')->insert([
            'id'     => $id, 'fiscal_period_id' => $period->id, 'as_of_date' => $period->end_date->toDateString(), 'rate_type' => 'closing', 'scope' => 'all',
            'status' => $status, 'journal_id' => $journal->id, 'reverse_on' => $reverseOn, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /* ------------------------------------------------------------------ akun penampung (Requirement 12) */

    private function mapSuspense(Account $account, bool $activate = true): void {
        $profiles = app(PostingProfileService::class);
        $profile  = $profiles->createDraft('Profil penampung', '2020-01-01', null, ['suspense' => $account->id]);
        if ($activate) {
            $profiles->activate($profile);
        }
    }

    private function postSuspense(string $date, float $debit, float $credit = 0, ?Account $suspense = null): void {
        $suspense ??= Account::query()->where('account_number', '2900')->firstOrFail();
        $this->journals->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date),
            lines: [
                new JournalLineDraft($suspense->id, $debit, $credit, againstAccountId: $this->revenue->id),
                new JournalLineDraft($this->revenue->id, $credit, $debit, againstAccountId: $suspense->id),
            ],
            branchId: $this->branch->id,
        ));
    }

    public function test_suspense_balance_is_skipped_not_failed_while_the_role_is_unmapped(): void {
        $check = app(SuspenseBalanceCheck::class);

        $result = $this->check($check);
        $this->assertSame('pass', $result->status);
        $this->assertTrue($result->details['skipped']);
        $this->assertSame('role_unmapped', $result->details['reason']);
        $this->assertStringContainsString('suspense', $result->message);
        $this->assertSame(CheckSeverity::Warning, $check->severity());

        // Peran yang hanya ada pada profil draft belum berlaku.
        $account = $this->makeAccount('2900', 'Akun Penampung', 'liability', 'credit');
        $this->mapSuspense($account, activate: false);
        $this->assertTrue($this->check($check)->details['skipped']);
    }

    public function test_suspense_balance_passes_at_zero_and_warns_with_a_link_when_it_is_not(): void {
        $check   = app(SuspenseBalanceCheck::class);
        $account = $this->makeAccount('2900', 'Akun Penampung', 'liability', 'credit');
        $this->mapSuspense($account);

        $result = $this->check($check);
        $this->assertSame('pass', $result->status);
        $this->assertArrayNotHasKey('skipped', $result->details);
        $this->assertSame($account->id, $result->details['account_id']);

        $this->postSuspense('2026-01-10', 500);
        $result = $this->check($check);
        $this->assertSame('warn', $result->status);
        $this->assertSame('debit', $result->details['side']);
        $this->assertSame($account->id, $result->details['account_id']);
        $this->assertArrayNotHasKey('amount', $result->details, 'Hasil tidak memuat jumlah (U-6-15).');
        $this->assertLinksExist($result);

        // Dikliring ke nol oleh jurnal berikutnya: lulus lagi.
        $this->postSuspense('2026-01-20', 0, 500);
        $this->assertSame('pass', $this->check($check)->status);

        $this->postSuspense('2026-01-25', 0, 300);
        $this->assertSame('credit', $this->check($check)->details['side']);
    }

    public function test_suspense_balance_is_cumulative_to_the_period_end_and_ignores_later_entries(): void {
        $check   = app(SuspenseBalanceCheck::class);
        $account = $this->makeAccount('2900', 'Akun Penampung', 'liability', 'credit');
        $this->mapSuspense($account);

        $this->postSuspense('2026-02-10', 500);
        $this->assertSame('pass', $this->check($check, '2026-01')->status, 'Entri Februari tidak masuk saldo akhir Januari.');
        $this->assertSame('warn', $this->check($check, '2026-02')->status);
        $this->assertSame('warn', $this->check($check, '2026-03')->status, 'Saldo yang belum dikliring terbawa ke periode berikutnya.');
    }

    public function test_suspense_balance_is_a_warning_that_never_blocks_the_close_gate(): void {
        $this->assertNotContains('suspense_balance', app(PeriodCloseService::class)->blockingKeys());
        $this->assertContains(SuspenseBalanceCheck::class, config('finance.closing.checks'));
    }
}
