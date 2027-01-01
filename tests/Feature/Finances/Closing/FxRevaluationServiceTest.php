<?php

namespace Tests\Feature\Finances\Closing;

use App\Enums\RateType;
use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PostingProfileAccount;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Closing\Checks\FxRevaluationPostedCheck;
use App\Services\Finances\Closing\Checks\RevaluationReversalPendingCheck;
use App\Services\Finances\Closing\Exceptions\RevaluationException;
use App\Services\Finances\Closing\FxRevaluationService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Settlement\SubledgerReconciliationService;
use App\Services\Report\Finance\AgingBuckets;
use App\Services\Report\Finance\AgingBuilder;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use App\Services\Report\Finance\FinancialStatementBuilder;
use App\Services\Report\Finance\LedgerEarnings;
use App\Services\Report\Finance\PartySide;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 6.1-6.3 dan 6.5: pratinjau, posting, dan pembalikan revaluasi unrealized FX, dengan nilai tangan
 * (golden G1 piutang, G2 utang, G3 kas/bank). Piutang dan utang dibukukan lewat jalur posting dan pelunasan sungguhan.
 */
class FxRevaluationServiceTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private FxRevaluationService $service;
    private FiscalPeriodService $periods;
    private Account $unrealizedGain;
    private Account $unrealizedLoss;
    private Account $usdBank;
    private Account $equity;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
        $this->travelTo(CarbonImmutable::parse('2026-01-10 09:00:00', 'UTC'));

        $this->unrealizedGain = $this->makeAccount('4900', 'Untung Kurs Belum Terealisasi', 'income', 'credit');
        $this->unrealizedLoss = $this->makeAccount('5900-U', 'Rugi Kurs Belum Terealisasi', 'expense', 'debit');
        $this->usdBank        = $this->makeAccount('1110', 'Bank USD', 'asset', 'debit', 'bank');
        $this->usdBank->forceFill(['currency_code' => 'USD'])->save();
        $this->equity = $this->makeAccount('3000', 'Modal', 'equity', 'credit');

        $this->mapUnrealizedRoles();
        $this->periods = app(FiscalPeriodService::class);
        $this->periods->generateYear(2026);
        $this->service = app(FxRevaluationService::class);
        $this->grantModelPermissions($this->user, FxRevaluation::class, ['select', 'read', 'post']);
    }

    private function mapUnrealizedRoles(): void {
        $profile = PostingProfile::query()->where('status', PostingProfile::STATUS_ACTIVE)->firstOrFail();
        foreach (['unrealized_fx_gain' => $this->unrealizedGain, 'unrealized_fx_loss' => $this->unrealizedLoss] as $role => $account) {
            PostingProfileAccount::forceCreate(['posting_profile_id' => $profile->id, 'role' => $role, 'account_id' => $account->id]);
        }
    }

    private function period(string $name): FiscalPeriod {
        return FiscalPeriod::query()->where('name', $name)->firstOrFail();
    }

    private function closingRate(string $rate, string $date = '2026-01-31'): void {
        $this->makeRate('USD', 'IDR', $rate, $date, RateType::Closing);
    }

    /**
     * @return array<string, mixed>
     */
    private function sole(array $positions): array {
        $this->assertCount(1, $positions);

        return $positions[0];
    }

    private function postBankLine(string $date, string $usd, string $rate, bool $withForeign = true, ?Account $bank = null): Journal {
        $base = number_format((float) $usd * (float) $rate, 2, '.', '');

        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date . ' 05:00:00', 'UTC'),
            lines: [
                new JournalLineDraft(($bank ?? $this->usdBank)->id, debit: $base, foreign: $withForeign ? new ForeignAmount('USD', $usd, $rate) : null),
                new JournalLineDraft($this->equity->id, credit: $base),
            ],
        ));
    }

    /** @return list<array{0: string, 1: string, 2: string}> nomor akun, debit, kredit */
    private function lines(Journal $journal): array {
        $rows = DB::table('general_ledgers as gl')->join('accounts as a', 'a.id', '=', 'gl.account_id')->where('gl.journal_id', $journal->id)->orderBy('a.account_number')->get(['a.account_number', 'gl.debit', 'gl.credit']);

        return $rows->map(fn (object $row): array => [(string) $row->account_number, number_format((float) $row->debit, 2, '.', ''), number_format((float) $row->credit, 2, '.', '')])->all();
    }

    // ------------------------------------------------------------------ G1: piutang, lewat pembalikan dan pelunasan sungguhan

    public function test_g1_receivable_revaluation_then_reversal_then_settlement_gives_the_economic_total(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');

        $position = $this->sole($this->service->preview($period)->positions);
        $this->assertSame(['receivable', 'USD', '1000.0000', '15500000.0000', '15700000.0000', '200000.0000'], [$position['kind'], $position['currency'], $position['foreign_amount'], $position['carrying_base'], $position['target_base'], $position['adjustment']]);
        $this->assertSame($invoice->code, $position['document_code']);

        $revaluation = $this->service->post($period, $this->user);

        $journal = $revaluation->journal;
        $this->assertTrue($journal->is_revaluation);
        $this->assertSame([['1200', '200000.00', '0.00'], ['4900', '0.00', '200000.00']], $this->lines($journal));
        $this->assertSame(['200000.0000', '0.0000', FxRevaluation::STATUS_POSTED, '2026-02-01'], [$revaluation->total_gain, $revaluation->total_loss, $revaluation->status, $revaluation->reverse_on->toDateString()]);
        $line = $revaluation->lines()->sole();
        $this->assertSame([$invoice->id, '15700.00000000'], [$line->document_id, $line->rate]);
        $this->assertSame('15700000.0000', app(PartyLedgerService::class)->balance(['type' => Customer::class, 'id' => $this->customerId], '2026-01-31'));
        // Sub-ledger tetap hijau dan pos tidak perlu disesuaikan lagi (keselarasan dengan pemeriksaan).
        $this->assertFalse(app(SubledgerReconciliationService::class)->run('2026-01-31')['failed']);
        $this->assertTrue($this->service->preview($period)->isComplete());

        // Pembalikan otomatis pada hari pertama periode berikutnya.
        $this->travelTo(CarbonImmutable::parse('2026-02-01 03:00:00', 'UTC'));
        $this->assertSame(1, $this->service->autoReverseDue(now()));
        $this->assertSame(0, $this->service->autoReverseDue(now()), 'Idempoten.');
        $revaluation->refresh();
        $this->assertSame(FxRevaluation::STATUS_REVERSED, $revaluation->status);
        $this->assertTrue($revaluation->reversalJournal->is_revaluation);
        $this->assertSame('15500000.0000', app(PartyLedgerService::class)->balance(['type' => Customer::class, 'id' => $this->customerId], '2026-02-05'));
        $this->assertTrue($this->service->preview($period)->isComplete(), 'Per akhir Januari penyesuaian masih berlaku.');

        // Pelunasan @15.800 sesudah pembalikan: selisih kurs terealisasi terhadap kurs invoice (300.000).
        $this->travelTo(CarbonImmutable::parse('2026-02-10 09:00:00', 'UTC'));
        $payment = $this->approve($this->receipt($invoice->fresh(), 1000, '15800'));
        $this->assertJournalLines([
            [$this->cash, 15_800_000, 0],
            [$this->receivable, 0, 15_500_000, 1000],
            [$this->fxGain, 0, 300_000],
        ], $this->journalOf($payment));
        $this->assertSame('0.0000', $this->customerBalance());

        $unrealized = (float) DB::table('general_ledgers')->where('account_id', $this->unrealizedGain->id)->sum('credit') - (float) DB::table('general_ledgers')->where('account_id', $this->unrealizedGain->id)->sum('debit');
        $realized   = (float) DB::table('general_ledgers')->where('account_id', $this->fxGain->id)->sum('credit');
        $this->assertSame(0.0, $unrealized, 'Unrealized +200.000 dan pembaliknya -200.000 saling meniadakan.');
        $this->assertSame(300_000.0, $unrealized + $realized, 'Total ekonomis = selisih kurs sebenarnya.');
    }

    // ------------------------------------------------------------------ G2: utang

    public function test_g2_payable_with_rising_rate_books_an_unrealized_loss(): void {
        $this->bookedPurchaseInvoice(1000, '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');

        $position = $this->sole($this->service->preview($period)->positions);
        $this->assertSame(['payable', '-1000.0000', '-15500000.0000', '-15700000.0000', '-200000.0000'], [$position['kind'], $position['foreign_amount'], $position['carrying_base'], $position['target_base'], $position['adjustment']]);

        $revaluation = $this->service->post($period, $this->user);

        $this->assertSame([['2000', '0.00', '200000.00'], ['5900-U', '200000.00', '0.00']], $this->lines($revaluation->journal));
        $this->assertSame(['0.0000', '200000.0000'], [$revaluation->total_gain, $revaluation->total_loss]);
        $this->assertSame('-15700000.0000', app(PartyLedgerService::class)->balance(['type' => Supplier::class, 'id' => $this->supplierId], '2026-01-31'));
        $this->assertFalse(app(SubledgerReconciliationService::class)->run('2026-01-31')['failed']);
    }

    // ------------------------------------------------------------------ G3: kas/bank valas

    public function test_g3_foreign_bank_account_is_revalued_from_its_foreign_trail(): void {
        $this->postBankLine('2026-01-05', '1000', '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');

        $position = $this->sole($this->service->preview($period)->positions);
        $this->assertSame(['cash_bank', '1000.0000', '15500000.0000', '200000.0000'], [$position['kind'], $position['foreign_amount'], $position['carrying_base'], $position['adjustment']]);

        $revaluation = $this->service->post($period, $this->user);

        $this->assertSame([['1110', '200000.00', '0.00'], ['4900', '0.00', '200000.00']], $this->lines($revaluation->journal));
        $this->assertTrue($this->service->preview($period)->isComplete());
    }

    /**
     * P-5 (properti, seed tetap): untuk jejak asing acak pada akun bank valas, jurnal revaluasi seimbang dan sama dengan
     * penyesuaian pratinjau, posting ulang ditolak, dan pembalikan menolkan akun untung/rugi belum terealisasi serta
     * mengembalikan saldo bank ke nilai tercatat semula. Pengacak sendiri (bukan `mt_rand` global).
     */
    public function test_p5_random_foreign_bank_trail_gives_a_balanced_idempotent_and_net_zero_revaluation(): void {
        $random  = new Randomizer(new Mt19937(20261207));
        $foreign = 0;
        $carry   = 0;
        for ($step = 0; $step < 9; $step++) {
            $usd  = $random->getInt(100, 5000);
            $rate = $random->getInt(15000, 16500);
            $date = sprintf('2026-01-%02d', $random->getInt(2, 28));
            if ($step % 3 === 2) {
                $base = (string) ($usd * $rate);
                app(JournalService::class)->post(new JournalDraft(
                    CarbonImmutable::parse($date . ' 05:00:00', 'UTC'),
                    [new JournalLineDraft($this->equity->id, debit: $base), new JournalLineDraft($this->usdBank->id, credit: $base, foreign: new ForeignAmount('USD', (string) $usd, (string) $rate))],
                ));
                $foreign -= $usd;
                $carry -= $usd * $rate;
            } else {
                $this->postBankLine($date, (string) $usd, (string) $rate);
                $foreign += $usd;
                $carry += $usd * $rate;
            }
        }
        $closing = $random->getInt(15000, 16500);
        $this->closingRate((string) $closing);
        $period = $this->period('2026-01');

        $position = $this->sole($this->service->preview($period)->positions);
        $expected = $foreign * $closing - $carry;
        $this->assertEqualsWithDelta($expected, (float) $position['adjustment'], 0.005);
        $this->assertNotSame(0, $expected, 'Seed ini harus menghasilkan penyesuaian bukan nol.');

        $revaluation = $this->service->post($period, $this->user);

        // Seimbang: jurnal dan baris bukunya.
        $this->assertEqualsWithDelta(0.0, (float) DB::table('general_ledgers')->where('journal_id', $revaluation->journal_id)->sum('debit') - (float) DB::table('general_ledgers')->where('journal_id', $revaluation->journal_id)->sum('credit'), 0.005);
        $this->assertEqualsWithDelta((float) $revaluation->journal->total_debit, (float) $revaluation->journal->total_credit, 0.005);
        $this->assertTrue($this->service->preview($period)->isComplete());

        // Idempoten: posting ulang periode yang sama ditolak tanpa jurnal baru.
        try {
            $this->service->post($period, $this->user);
            $this->fail('Revaluasi ganda harus ditolak.');
        } catch (RevaluationException $e) {
            $this->assertSame('already_posted', $e->reason);
        }
        $this->assertSame(1, Journal::query()->where('is_revaluation', true)->whereNull('reverses_journal_id')->count());

        // Jurnal sama dengan penyesuaian pratinjau: bank pada nilai penutupan, selisihnya di akun untung atau rugi belum terealisasi.
        $net = fn (Account $account): float => (float) DB::table('general_ledgers')->where('account_id', $account->id)->whereNull('deleted_at')->sum('debit')
            - (float) DB::table('general_ledgers')->where('account_id', $account->id)->whereNull('deleted_at')->sum('credit');
        $this->assertEqualsWithDelta((float) ($foreign * $closing), $net($this->usdBank), 0.005, 'Saldo bank sesudah revaluasi = jumlah asing x kurs penutupan.');
        $this->assertEqualsWithDelta((float) -$expected, $net($this->unrealizedGain) + $net($this->unrealizedLoss), 0.005, 'Selisih revaluasi masuk ke akun belum terealisasi.');
        $this->assertEqualsWithDelta(0.0, $expected > 0 ? $net($this->unrealizedLoss) : $net($this->unrealizedGain), 0.005, 'Sisi akun yang tidak sesuai arah selisih tetap nol.');

        // Net nol sesudah pembalikan.
        $this->service->reverse($revaluation, $this->user, 'uji properti');
        $this->assertEqualsWithDelta(0.0, $net($this->unrealizedGain), 0.005);
        $this->assertEqualsWithDelta(0.0, $net($this->unrealizedLoss), 0.005);
        $this->assertEqualsWithDelta((float) $carry, $net($this->usdBank), 0.005, 'Saldo bank kembali ke nilai tercatat semula.');
        $this->assertSame(FxRevaluation::STATUS_REVERSED, $revaluation->fresh()->status);
    }

    public function test_a_foreign_account_with_a_line_lacking_the_foreign_amount_is_reported_not_guessed(): void {
        $this->postBankLine('2026-01-05', '1000', '15500', withForeign: false);
        $this->closingRate('15700');

        $preview = $this->service->preview($this->period('2026-01'));

        $this->assertSame([], $preview->positions);
        $this->assertSame(['lines_without_foreign', 'cash_bank', 1], [$preview->nonRevaluable[0]['reason'], $preview->nonRevaluable[0]['kind'], $preview->nonRevaluable[0]['count']]);
        $this->assertTrue($preview->isComplete(), 'Pos yang tidak dapat direvaluasi dilaporkan, tidak menahan.');
    }

    public function test_a_negative_foreign_balance_is_revalued_with_the_right_sign(): void {
        $this->postBankLine('2026-01-05', '1000', '15500');
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-01-06 05:00:00', 'UTC'),
            [new JournalLineDraft($this->equity->id, debit: '23250000'), new JournalLineDraft($this->usdBank->id, credit: '23250000', foreign: new ForeignAmount('USD', '1500', '15500'))],
        ));
        $this->closingRate('15700');

        $position = $this->sole($this->service->preview($this->period('2026-01'))->positions);

        $this->assertSame(['-500.0000', '-7750000.0000', '-7850000.0000', '-100000.0000'], [$position['foreign_amount'], $position['carrying_base'], $position['target_base'], $position['adjustment']]);
    }

    // ------------------------------------------------------------------ penolakan dan idempotensi

    /**
     * U-6-28 (diubah 12 Desember 2026): kurs penutup = kurs `closing` terbaru pada atau sebelum akhir periode dalam batas
     * `fx_max_age_days`. 31 Januari 2026 jatuh pada hari Sabtu, jadi kurs hari Jumat (30 Januari) yang dipakai. Tes lama
     * "kurs harus bertanggal tepat akhir periode" sengaja dilonggarkan oleh keputusan itu; perilaku tanpa kurs tetap gagal tertutup.
     */
    public function test_a_rate_dated_exactly_the_period_end_is_used_without_a_warning(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $this->closingRate('15600', '2026-01-30');

        $preview = $this->service->preview($this->period('2026-01'));

        $this->assertSame('15700.00000000', $this->sole($preview->positions)['rate']);
        $this->assertSame(['USD' => '2026-01-31'], $preview->rateDates);
        $this->assertSame([], $preview->staleRates());
    }

    public function test_the_latest_earlier_closing_rate_is_used_recorded_and_audited_when_the_period_end_has_none(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15600', '2026-01-28');
        $this->closingRate('15700', '2026-01-30');
        $period = $this->period('2026-01');

        $preview  = $this->service->preview($period);
        $position = $this->sole($preview->positions);
        $this->assertSame(['15700.00000000', '2026-01-30', '200000.0000'], [$position['rate'], $position['rate_date'], $position['adjustment']]);
        $this->assertSame(['USD' => '2026-01-30'], $preview->staleRates());
        $this->assertSame(7, $preview->rateMaxAgeDays);
        $this->assertTrue($preview->canPost());

        $audited = null;
        Event::listen(AuditableModelSaved::class, function (AuditableModelSaved $event) use (&$audited): void {
            if ($event->action === FxRevaluationService::ACTION_POSTED) {
                $audited = $event->dataAfter;
            }
        });
        $revaluation = $this->service->post($period, $this->user, $preview->fingerprint());

        $line = $revaluation->lines()->sole();
        $this->assertSame('2026-01-30', $line->rate_date->toDateString());
        $this->assertSame(['USD' => '2026-01-30'], $audited['rate_dates'] ?? null);
        // Tanggal akhir periode tetap menjadi tanggal revaluasi dan jurnal.
        $this->assertSame('2026-01-31', $revaluation->as_of_date->toDateString());

        // Pemeriksaan penutupan selaras: lulus sesudah posting dengan kurs yang lebih lama.
        $this->assertTrue($this->service->preview($period)->isComplete());
        $this->assertSame('pass', app(FxRevaluationPostedCheck::class)->run($period)->status);
    }

    public function test_a_posted_revaluation_keeps_its_rate_date_when_a_newer_rate_is_entered_later(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700', '2026-01-30');
        $period      = $this->period('2026-01');
        $revaluation = $this->service->post($period, $this->user);

        $this->closingRate('15800');

        $this->assertSame('2026-01-30', $revaluation->lines()->sole()->rate_date->toDateString());
        $this->assertSame('15700000.0000', app(PartyLedgerService::class)->balance(['type' => Customer::class, 'id' => $this->customerId], '2026-01-31'));
    }

    public function test_a_rate_exactly_at_the_maximum_age_is_used_and_an_older_one_blocks_posting(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $period = $this->period('2026-01');

        // Batas bawaan 7 hari: 24 Januari masih dipakai, 23 Januari tidak.
        $this->closingRate('15700', '2026-01-24');
        $this->assertSame([], $this->service->preview($period)->missingCurrencies);
        $this->assertSame(['USD' => '2026-01-24'], $this->service->preview($period)->rateDates);

        DB::table('exchange_rates')->where('rate_type', 'closing')->update(['rate_date' => '2026-01-23']);
        $preview = $this->service->preview($period);
        $this->assertSame(['USD'], $preview->missingCurrencies);
        $this->assertFalse($preview->canPost());
        $this->assertSame('fail', app(FxRevaluationPostedCheck::class)->run($period)->status);

        try {
            $this->service->post($period, $this->user);
            $this->fail('Kurs lebih lama dari batas umur harus menahan posting.');
        } catch (RevaluationException $e) {
            $this->assertSame('missing_rates', $e->reason);
        }
        $this->assertSame(0, FxRevaluation::query()->count());
    }

    public function test_no_closing_rate_or_only_a_rate_after_the_period_end_blocks_posting(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $period = $this->period('2026-01');

        $this->assertSame(['USD'], $this->service->preview($period)->missingCurrencies, 'Tanpa kurs.');

        // Kurs bertanggal sesudah akhir periode tidak pernah dipakai, juga kurs tipe lain pada tanggal itu.
        $this->closingRate('15900', '2026-02-01');
        $this->makeRate('USD', 'IDR', '15650', '2026-01-31', RateType::Transaction);
        $preview = $this->service->preview($period);
        $this->assertSame(['USD'], $preview->missingCurrencies);
        $this->assertFalse($preview->canPost());

        $this->expectException(RevaluationException::class);
        $this->expectExceptionMessage('USD');
        $this->service->post($period, $this->user);
    }

    public function test_a_rate_after_the_period_end_is_ignored_when_an_earlier_one_exists(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700', '2026-01-30');
        $this->closingRate('15900', '2026-02-02');

        $position = $this->sole($this->service->preview($this->period('2026-01'))->positions);

        $this->assertSame(['15700.00000000', '2026-01-30'], [$position['rate'], $position['rate_date']]);
    }

    public function test_a_rerevaluation_after_reversal_uses_the_newly_entered_rate_and_its_date(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700', '2026-01-30');
        $period = $this->period('2026-01');
        $first  = $this->service->post($period, $this->user);

        $this->service->reverse($first, $this->user, 'koreksi kurs');
        $this->closingRate('15800');
        $second = $this->service->post($period, $this->user);

        $this->assertSame('100000.0000', $second->total_gain);
        $this->assertSame('2026-01-31', $second->lines()->sole()->rate_date->toDateString());
        $this->assertSame('2026-01-30', $first->lines()->sole()->rate_date->toDateString());
    }

    public function test_second_posting_of_the_same_period_is_refused_until_the_first_is_reversed(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');
        $first  = $this->service->post($period, $this->user);

        try {
            $this->service->post($period, $this->user);
            $this->fail('Revaluasi ganda harus ditolak.');
        } catch (RevaluationException $e) {
            $this->assertSame('already_posted', $e->reason);
        }
        $this->assertSame(1, FxRevaluation::query()->count());

        // Pembalikan manual, lalu revaluasi ulang dengan kurs baru (penyesuaian tambahan saja).
        $this->service->reverse($first, $this->user, 'koreksi kurs');
        $this->assertSame(FxRevaluation::STATUS_REVERSED, $first->fresh()->status);
        DB::table('exchange_rates')->where('rate_type', 'closing')->update(['rate' => '15800']);
        $second = $this->service->post($period, $this->user);
        $this->assertSame(['100000.0000', '2'], [$second->total_gain, (string) DB::table('journals')->where('posting_key', 'like', "fx_revaluation:{$period->id}:all:%")->where('posting_key', 'not like', '%:reversal')->count()]);
    }

    public function test_the_preview_reports_a_revaluation_that_is_still_posted(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');
        $this->assertNotContains('already_posted', $this->service->preview($period)->blockers);

        $this->service->post($period, $this->user);

        $this->assertContains('already_posted', $this->service->preview($period)->blockers);
    }

    public function test_preview_changed_after_a_new_foreign_document_is_refused(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $period      = $this->period('2026-01');
        $fingerprint = $this->service->preview($period)->fingerprint();
        $this->bookedSalesInvoice(500, '15500');

        $this->expectException(RevaluationException::class);
        $this->expectExceptionMessage(__('finances/fxRevaluation.errors.preview_changed'));
        $this->service->post($period, $this->user, $fingerprint);
    }

    public function test_actor_without_the_post_permission_is_refused_and_nothing_is_written(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $viewer = User::factory()->create();
        $this->grantModelPermissions($viewer, FxRevaluation::class, ['select', 'read']);
        $creatorOnly = User::factory()->create();
        $this->grantModelPermissions($creatorOnly, FxRevaluation::class, ['post'], onlyCreator: true);

        foreach ([null, $viewer, $creatorOnly] as $actor) {
            try {
                $this->service->post($this->period('2026-01'), $actor);
                $this->fail('Harus ditolak.');
            } catch (AuthorizationException) {
                $this->assertSame(0, FxRevaluation::query()->count());
            }
        }
        $this->assertSame(0, Journal::query()->where('is_revaluation', true)->count());
    }

    public function test_unmapped_unrealized_roles_and_unavailable_next_period_block_posting(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');

        // Periode berikutnya tidak open.
        $this->softClosePeriodForTest($this->period('2026-02'));
        $preview = $this->service->preview($period);
        $this->assertSame(['next_period_not_open'], $preview->blockers);
        try {
            $this->service->post($period, $this->user);
            $this->fail('Harus ditolak.');
        } catch (RevaluationException $e) {
            $this->assertSame('next_period_not_open', $e->reason);
        }

        // Peran belum dipetakan.
        PostingProfileAccount::query()->whereIn('role', ['unrealized_fx_gain', 'unrealized_fx_loss'])->forceDelete();
        $this->assertContains('role_unmapped', $this->service->preview($period)->blockers);
        $this->assertSame(['unrealized_fx_gain', 'unrealized_fx_loss'], $this->service->preview($period)->unmappedRoles);

        // Tanpa periode berikutnya (Desember: tahun berikutnya belum ada).
        $this->assertContains('next_period_missing', $this->service->preview($this->period('2026-12'))->blockers);
    }

    public function test_hard_closed_period_is_refused_whatever_the_enforcement_setting(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        DB::table('fiscal_periods')->where('name', '2026-01')->update(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);

        $this->assertContains('period_hard_closed', $this->service->preview($this->period('2026-01'))->blockers);
        $this->expectException(RevaluationException::class);
        $this->service->post($this->period('2026-01'), $this->user);
    }

    public function test_soft_closed_period_accepts_the_revaluation_even_with_enforcement_on(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $this->switchPeriodEnforcement();
        $this->softClosePeriodForTest($this->period('2026-01'));

        $revaluation = $this->service->post($this->period('2026-01'), $this->user);

        $this->assertTrue($revaluation->journal->posted_in_soft_closed);
    }

    public function test_nothing_to_post_when_the_rate_equals_the_carrying_rate(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15500');
        $preview = $this->service->preview($this->period('2026-01'));

        $this->assertTrue($preview->isComplete());
        $this->expectException(RevaluationException::class);
        $this->service->post($this->period('2026-01'), $this->user);
    }

    // ------------------------------------------------------------------ pembalikan

    public function test_auto_reversal_skips_a_target_period_that_is_not_open_and_manual_reversal_can_proceed(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $revaluation = $this->service->post($this->period('2026-01'), $this->user);
        $this->softClosePeriodForTest($this->period('2026-02'));

        $this->travelTo(CarbonImmutable::parse('2026-02-02 03:00:00', 'UTC'));
        $this->assertSame(0, $this->service->autoReverseDue(now()));
        $this->assertSame(FxRevaluation::STATUS_POSTED, $revaluation->fresh()->status);
        $this->assertSame('fail', app(RevaluationReversalPendingCheck::class)->run($this->period('2026-02'))->status);

        $this->service->reverse($revaluation, $this->user, 'dibalik manual');
        $this->assertSame(FxRevaluation::STATUS_REVERSED, $revaluation->fresh()->status);
        $this->assertSame('pass', app(RevaluationReversalPendingCheck::class)->run($this->period('2026-02'))->status);
    }

    public function test_manual_reversal_needs_the_permission_a_reason_and_a_target_that_is_not_hard_closed(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $revaluation = $this->service->post($this->period('2026-01'), $this->user);

        try {
            $this->service->reverse($revaluation, $this->user, '   ');
            $this->fail('Alasan wajib.');
        } catch (RevaluationException $e) {
            $this->assertSame('reason_invalid', $e->reason);
        }
        $this->assertSame(FxRevaluation::STATUS_POSTED, $revaluation->fresh()->status);

        DB::table('fiscal_periods')->where('name', '2026-02')->update(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);
        try {
            $this->service->reverse($revaluation, $this->user, 'alasan');
            $this->fail('Periode tujuan hard close.');
        } catch (RevaluationException $e) {
            $this->assertSame('reverse_period_closed', $e->reason);
        }
        $this->assertSame(0, Journal::query()->whereNotNull('reverses_journal_id')->count());

        $this->expectException(AuthorizationException::class);
        $this->service->reverse($revaluation, User::factory()->create(), 'alasan');
    }

    public function test_a_journal_reversed_from_the_journal_page_is_synced_instead_of_reversed_twice(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $revaluation = $this->service->post($this->period('2026-01'), $this->user);
        $reversal    = app(JournalReversalService::class)->reverse($revaluation->journal, CarbonImmutable::parse('2026-02-01 12:00:00', 'UTC'));

        $this->travelTo(CarbonImmutable::parse('2026-02-01 03:00:00', 'UTC'));
        $this->service->autoReverseDue(now());
        $this->assertSame(1, Journal::query()->whereNotNull('reverses_journal_id')->count(), 'Hanya disamakan, tanpa jurnal pembalik baru.');
        $revaluation->refresh();
        $this->assertSame([FxRevaluation::STATUS_REVERSED, $reversal->id], [$revaluation->status, $revaluation->reversal_journal_id]);
        $this->assertTrue((bool) $reversal->fresh()->is_revaluation, 'Penanda ikut ke pembaliknya.');
    }

    public function test_reversal_with_enforcement_on_does_not_pass_through_a_hard_closed_period(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $revaluation = $this->service->post($this->period('2026-01'), $this->user);
        $this->switchPeriodEnforcement();
        DB::table('fiscal_periods')->where('name', '2026-02')->update(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);

        $this->expectException(ClosedPeriodException::class);
        app(JournalReversalService::class)->reverse($revaluation->journal, CarbonImmutable::parse('2026-02-01 12:00:00', 'UTC'), null, allowSoftClosed: true);
    }

    // ------------------------------------------------------------------ keselarasan pemeriksaan penutupan (M-9)

    public function test_close_check_passes_exactly_when_the_revaluation_is_complete(): void {
        $check = app(FxRevaluationPostedCheck::class);
        $this->assertSame('pass', $check->run($this->period('2026-01'))->status, 'Tanpa saldo valas.');

        $this->bookedSalesInvoice(1000, '15500');
        $this->assertSame('fail', $check->run($this->period('2026-01'))->status, 'Kurs closing belum diisi.');

        $this->closingRate('15700');
        $this->assertSame('fail', $check->run($this->period('2026-01'))->status, 'Penyesuaian belum diposting.');

        $this->service->post($this->period('2026-01'), $this->user);
        $this->assertSame('pass', $check->run($this->period('2026-01'))->status);

        // Dokumen valas baru sesudah revaluasi membuatnya tidak lengkap lagi.
        $this->bookedSalesInvoice(500, '15500');
        $this->assertSame('fail', $check->run($this->period('2026-01'))->status);
    }

    // ------------------------------------------------------------------ penyerapan pembulatan tidak tersentuh

    public function test_an_active_revaluation_does_not_touch_the_document_balance_used_by_settlement(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $before  = app(PartyLedgerService::class)->documentBalance($invoice);
        $this->closingRate('15700');
        $this->service->post($this->period('2026-01'), $this->user);

        $this->assertSame($before, app(PartyLedgerService::class)->documentBalance($invoice));
        $item = app(PartyLedgerService::class)->openItems(['type' => Customer::class, 'id' => $this->customerId], '2026-01-31')[0];
        $this->assertSame('15500000.0000', $item['outstanding_base']);
        $this->assertSame(['200000.0000'], array_values(app(PartyLedgerService::class)->revaluationAdjustments('2026-01-31')[Customer::class]));
    }

    // ------------------------------------------------------------------ laporan: umur (6.4) dan Laba Rugi (6.7)

    public function test_aging_shows_the_revaluation_adjustment_in_its_own_column_and_keeps_the_total(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $this->service->post($this->period('2026-01'), $this->user);

        $ledger = app(PartyLedgerService::class);
        $rows   = iterator_to_array(app(AgingBuilder::class)->parties($ledger, PartySide::Receivable, [$this->customerId], '2026-01-31', null, new AgingBuckets(AgingBuckets::DEFAULT), 'IDR'), false);

        $this->assertCount(1, $rows);
        $amounts = $rows[0]['base']->toArray();
        $this->assertSame(['200000.0000', '15700000.0000'], [$amounts['revaluation'], $amounts['total']]);
        $this->assertSame('15500000.0000', (string) array_reduce(AgingBuckets::COLUMNS, fn (BigDecimal $sum, string $column) => $sum->plus($amounts[$column]), BigDecimal::zero()->toScale(4)));
        $this->assertSame('15700000.0000', $ledger->balance(['type' => Customer::class, 'id' => $this->customerId], '2026-01-31'), 'Σ umur = saldo akun kontrol.');

        // Sesudah dibalik, kolom penyesuaian kembali nol.
        $this->travelTo(CarbonImmutable::parse('2026-02-01 03:00:00', 'UTC'));
        $this->service->autoReverseDue(now());
        $after = iterator_to_array(app(AgingBuilder::class)->parties(app(PartyLedgerService::class), PartySide::Receivable, [$this->customerId], '2026-02-05', null, new AgingBuckets(AgingBuckets::DEFAULT), 'IDR'), false);
        $this->assertSame(['0.0000', '15500000.0000'], [$after[0]['base']->toArray()['revaluation'], $after[0]['base']->toArray()['total']]);
    }

    public function test_income_statement_shows_unrealized_fx_in_a_separate_section_and_keeps_the_net_profit(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $this->service->post($this->period('2026-01'), $this->user);

        $balances  = app(BalanceReader::class)->trialBalance(new DateRange('2026-01-01', '2026-01-31'), null, true);
        $statement = app(FinancialStatementBuilder::class)->incomeStatement([$balances]);

        $ids = array_map(fn ($line) => $line->id, $statement->lines);
        $this->assertContains('section:unrealized_fx', $ids);
        $this->assertSame('200000.0000', (string) $statement->total('unrealized_fx')->toScale(4));
        // Penjualan 15.500.000 (pendapatan) ditambah untung belum terealisasi 200.000, masing-masing pada bagiannya.
        $this->assertSame('15500000.0000', (string) $statement->total('revenue')->toScale(4));
        $this->assertSame('15700000.0000', (string) $statement->total('net_profit')->toScale(4));
        $this->assertSame((string) app(LedgerEarnings::class)->net(new DateRange('2026-01-01', '2026-01-31'), null, true), (string) $statement->total('net_profit'), 'Pembanding Laba Rugi tetap sama dengan laba bersih.');
    }

    // ------------------------------------------------------------------ kurs kebalikan, retur, dan dokumen lunas (M-4, M-6)

    public function test_an_inverse_closing_rate_gives_the_same_result_as_the_direct_division(): void {
        $this->bookedSalesInvoice(1000, '15500');
        // Hanya kurs kebalikan yang tersimpan (IDR ke USD): 1 / 0,0000625 = 16.000.
        $this->makeRate('IDR', 'USD', '0.0000625', '2026-01-31', RateType::Closing);

        $position = $this->sole($this->service->preview($this->period('2026-01'))->positions);

        $this->assertSame(['1000.0000', '15500000.0000', '16000000.0000', '500000.0000'], [$position['foreign_amount'], $position['carrying_base'], $position['target_base'], $position['adjustment']]);
        $revaluation = $this->service->post($this->period('2026-01'), $this->user);
        $this->assertSame('500000.0000', $revaluation->total_gain);
        $this->assertTrue($this->service->preview($this->period('2026-01'))->isComplete());
    }

    public function test_a_sales_return_is_revalued_with_the_opposite_sign_of_its_invoice(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        // Tanpa nota kredit otomatis, retur tetap menjadi open item `credit` tersendiri.
        app(PaymentSettlementSwitch::class)->disable();
        $return = $this->bookedSalesReturn($invoice, 400);
        $this->closingRate('15700');

        $positions = collect($this->service->preview($this->period('2026-01'))->positions)->keyBy('document_code');

        $this->assertCount(2, $positions);
        $this->assertSame(['receivable', '1000.0000', '200000.0000'], [$positions[$invoice->code]['kind'], $positions[$invoice->code]['foreign_amount'], $positions[$invoice->code]['adjustment']]);
        $this->assertSame(['receivable', '-400.0000', '-6200000.0000', '-6280000.0000', '-80000.0000'], [$positions[$return->code]['kind'], $positions[$return->code]['foreign_amount'], $positions[$return->code]['carrying_base'], $positions[$return->code]['target_base'], $positions[$return->code]['adjustment']]);

        $revaluation = $this->service->post($this->period('2026-01'), $this->user);
        $this->assertSame(['200000.0000', '80000.0000'], [$revaluation->total_gain, $revaluation->total_loss]);
        $this->assertTrue($this->service->preview($this->period('2026-01'))->isComplete());
        $this->assertFalse(app(SubledgerReconciliationService::class)->run('2026-01-31')['failed']);
    }

    public function test_a_purchase_return_is_revalued_with_the_opposite_sign_of_its_invoice(): void {
        $invoice = $this->bookedPurchaseInvoice(1000, '15500');
        app(PaymentSettlementSwitch::class)->disable();
        $return = $this->bookedPurchaseReturn($invoice, 400);
        $this->closingRate('15700');

        $positions = collect($this->service->preview($this->period('2026-01'))->positions)->keyBy('document_id');

        $this->assertCount(2, $positions);
        $this->assertSame(['payable', '-1000.0000', '-200000.0000'], [$positions[$invoice->id]['kind'], $positions[$invoice->id]['foreign_amount'], $positions[$invoice->id]['adjustment']]);
        $this->assertSame(['payable', '400.0000', '6200000.0000', '6280000.0000', '80000.0000'], [$positions[$return->id]['kind'], $positions[$return->id]['foreign_amount'], $positions[$return->id]['carrying_base'], $positions[$return->id]['target_base'], $positions[$return->id]['adjustment']]);
        $this->assertTrue($this->service->post($this->period('2026-01'), $this->user)->journal->is_revaluation);
        $this->assertTrue($this->service->preview($this->period('2026-01'))->isComplete());
    }

    public function test_a_document_settled_back_dated_into_a_revalued_period_leaves_no_unrealized_difference(): void {
        // 3 USD @100,0049 dibukukan 300,01; tiga pelunasan 1 USD @100,0049 dengan baris penyerapan pembulatan di yang terakhir.
        $invoice = $this->bookedSalesInvoice(3, '100.0049');
        $this->closingRate('101');
        $period = $this->period('2026-01');
        $first  = $this->service->post($period, $this->user);
        $this->assertSame('2.9900', $first->total_gain);

        foreach (range(1, 3) as $ignored) {
            $this->approve($this->receipt($invoice, 1, '100.0049', ['date' => '2026-01-20']));
        }
        // Prasyarat (sekaligus kontrak dengan `PaymentSettlementRule`): satu-satunya baris piutang tanpa jumlah asing pada
        // jurnal `settlement` adalah baris penyerapan pembulatan, dan kunci jurnalnya berakhiran `:settlement`.
        $untraced = DB::table('general_ledgers as gl')->join('journals as j', 'j.id', '=', 'gl.journal_id')
            ->where('gl.account_id', $this->receivable->id)->whereNull('gl.foreign_currency_code')->where('j.posting_key', 'like', '%:settlement')
            ->get(['gl.debit', 'gl.credit']);
        $this->assertCount(1, $untraced, 'Baris penyerapan pembulatan harus terbentuk pada pelunasan terakhir.');
        $this->assertSame('0.01', number_format((float) $untraced[0]->debit + (float) $untraced[0]->credit, 2, '.', ''));

        // Lunas tetapi masih membawa revaluasi aktif: sasaran nol, bukan "tidak dapat direvaluasi".
        $preview = $this->service->preview($period);
        $this->assertSame([], $preview->nonRevaluable);
        $position = $this->sole($preview->positions);
        $this->assertSame(['0.0000', '2.9900', '0.0000', '-2.9900'], [$position['foreign_amount'], $position['carrying_base'], $position['target_base'], $position['adjustment']]);
        $this->assertSame('fail', app(FxRevaluationPostedCheck::class)->run($period)->status);

        // Dibalik lalu direvaluasi ulang: tidak ada untung/rugi belum terealisasi yang tersisa pada akhir periode.
        $this->service->reverse($first, $this->user, 'pelunasan bertanggal mundur');
        $second = $this->service->post($period, $this->user);
        $this->assertSame(['0.0000', '2.9900'], [$second->total_gain, $second->total_loss]);
        $this->assertTrue($this->service->preview($period)->isComplete());
        $this->assertSame('pass', app(FxRevaluationPostedCheck::class)->run($period)->status);
        $this->assertSame('0.0000', app(PartyLedgerService::class)->balance(['type' => Customer::class, 'id' => $this->customerId], '2026-01-31'));
    }

    public function test_a_settled_document_with_a_zero_target_does_not_overwrite_the_real_rate_date(): void {
        // Akhir periode Sabtu 31 Januari, kurs hanya 30 Januari; bank USD bersaldo dan satu piutang lunas yang masih membawa
        // revaluasi aktif (pos bersasaran nol, bertanggal akhir periode semu) tidak boleh menimpa tanggal kurs sungguhan.
        $invoice = $this->bookedSalesInvoice(3, '100.0049');
        $this->postBankLine('2026-01-05', '1000', '15500');
        $this->closingRate('101', '2026-01-30');
        $period = $this->period('2026-01');
        $first  = $this->service->post($period, $this->user);
        foreach (range(1, 3) as $ignored) {
            $this->approve($this->receipt($invoice, 1, '100.0049', ['date' => '2026-01-20']));
        }
        $this->service->reverse($first, $this->user, 'pelunasan bertanggal mundur');

        $preview = $this->service->preview($period);
        $kinds   = array_column($preview->positions, 'kind');
        $this->assertContains('cash_bank', $kinds);
        $this->assertContains('receivable', $kinds);
        $this->assertSame(['USD' => '2026-01-30'], $preview->rateDates);
        $this->assertSame(['USD' => '2026-01-30'], $preview->staleRates());

        $audited = null;
        Event::listen(AuditableModelSaved::class, function (AuditableModelSaved $event) use (&$audited): void {
            if ($event->action === FxRevaluationService::ACTION_POSTED) {
                $audited = $event->dataAfter;
            }
        });
        $this->service->post($period, $this->user, $preview->fingerprint());
        $this->assertSame(['USD' => '2026-01-30'], $audited['rate_dates'] ?? null);
    }

    // ------------------------------------------------------------------ pos tanpa jejak jumlah asing menurut nilai bersih (I-3, U-6-30)

    /**
     * Jurnal manual tanpa kolom asing yang merujuk `$invoice` pada akun piutang (sisi lawan: akun selisih, tanpa pihak).
     */
    private function postUntracedDocumentLine(SalesInvoice $invoice, string $amount, string $postingKey, string $date = '2026-01-20'): Journal {
        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse($date . ' 05:00:00', 'UTC'),
            lines: [
                new JournalLineDraft($this->receivable->id, credit: $amount),
                new JournalLineDraft($this->difference->id, debit: $amount),
            ],
            postingKey: $postingKey,
            sourceType: $invoice->getMorphClass(),
            sourceId: $invoice->id,
        ));
    }

    public function test_a_line_without_foreign_amount_on_a_document_is_reported_unless_it_is_a_settlement_rounding_line_or_a_reversed_pair(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');

        // Satu baris tanpa jumlah asing yang nilainya tidak nol: dilaporkan, tidak dinilai ulang.
        $stray   = $this->postUntracedDocumentLine($invoice, '1.00', 'tes:stray');
        $preview = $this->service->preview($period);
        $this->assertSame([], $preview->positions);
        $this->assertSame(['lines_without_foreign', 1, $invoice->code], [$preview->nonRevaluable[0]['reason'], $preview->nonRevaluable[0]['count'], $preview->nonRevaluable[0]['document_code']]);

        // Pasangan yang sudah dibalik saling meniadakan: dokumen dapat dinilai ulang lagi.
        app(JournalReversalService::class)->reverse($stray, CarbonImmutable::parse('2026-01-21 05:00:00', 'UTC'));
        $preview = $this->service->preview($period);
        $this->assertSame([], $preview->nonRevaluable);
        $this->assertSame('200000.0000', $this->sole($preview->positions)['adjustment']);

        // Baris penyerapan pembulatan pelunasan (jurnal `settlement`) bukan tanda data rusak.
        $this->postUntracedDocumentLine($invoice, '0.01', 'tes:payment:settlement');
        $preview = $this->service->preview($period);
        $this->assertSame([], $preview->nonRevaluable);
        $this->assertSame('200000.0000', $this->sole($preview->positions)['adjustment']);
    }

    public function test_a_foreign_bank_account_with_a_reversed_pair_of_untraced_lines_is_still_revalued(): void {
        $this->postBankLine('2026-01-05', '1000', '15500');
        $stray = $this->postBankLine('2026-01-06', '200', '15500', withForeign: false);
        $this->closingRate('15700');
        $period = $this->period('2026-01');

        $this->assertSame('lines_without_foreign', $this->service->preview($period)->nonRevaluable[0]['reason']);

        app(JournalReversalService::class)->reverse($stray, CarbonImmutable::parse('2026-01-07 05:00:00', 'UTC'));
        $preview = $this->service->preview($period);

        $this->assertSame([], $preview->nonRevaluable);
        $position = $this->sole($preview->positions);
        $this->assertSame(['1000.0000', '15500000.0000', '200000.0000'], [$position['foreign_amount'], $position['carrying_base'], $position['adjustment']]);
    }

    // ------------------------------------------------------------------ pembalikan tertunda, peran, duplikat, dan batas cabang

    public function test_posting_is_blocked_while_the_previous_period_reversal_is_still_pending(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $this->service->post($this->period('2026-01'), $this->user);
        $this->makeRate('USD', 'IDR', '15800', '2026-02-28', RateType::Closing);

        // Revaluasi Januari belum dibalik (pembalikan otomatis belum berjalan): Februari tidak boleh direvaluasi dulu.
        $preview = $this->service->preview($this->period('2026-02'));
        $this->assertContains('previous_reversal_pending', $preview->blockers);
        try {
            $this->service->post($this->period('2026-02'), $this->user);
            $this->fail('Harus ditolak.');
        } catch (RevaluationException $e) {
            $this->assertSame('previous_reversal_pending', $e->reason);
        }

        $this->travelTo(CarbonImmutable::parse('2026-02-01 03:00:00', 'UTC'));
        $this->assertSame(1, $this->service->autoReverseDue(now()));
        $this->assertNotContains('previous_reversal_pending', $this->service->preview($this->period('2026-02'))->blockers);
        $this->assertSame('pass', app(RevaluationReversalPendingCheck::class)->run($this->period('2026-02'))->status);
    }

    public function test_unmapped_roles_are_a_business_refusal_when_posting_directly(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        PostingProfileAccount::query()->whereIn('role', ['unrealized_fx_gain', 'unrealized_fx_loss'])->forceDelete();

        try {
            $this->service->post($this->period('2026-01'), $this->user);
            $this->fail('Harus ditolak.');
        } catch (RevaluationException $e) {
            $this->assertSame('role_unmapped', $e->reason);
            $this->assertStringContainsString('unrealized_fx_gain', $e->getMessage());
        }
        $this->assertSame(0, Journal::query()->where('is_revaluation', true)->count());
    }

    public function test_a_posting_key_already_in_use_is_reported_as_already_posted(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');
        // Kunci urutan pertama sudah terpakai (mis. oleh posting lain yang bersamaan): bukan galat tak tertangani.
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::parse('2026-01-31 05:00:00', 'UTC'),
            [new JournalLineDraft($this->difference->id, debit: '1.00'), new JournalLineDraft($this->equity->id, credit: '1.00')],
            postingKey: "fx_revaluation:{$period->id}:all:1",
        ));

        try {
            $this->service->post($period, $this->user);
            $this->fail('Harus ditolak.');
        } catch (RevaluationException $e) {
            $this->assertSame('already_posted', $e->reason);
        }
        $this->assertSame(0, FxRevaluation::query()->count());
    }

    public function test_a_branch_limited_actor_can_neither_post_nor_reverse(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $revaluation = $this->service->post($this->period('2026-01'), $this->user);
        $this->assertTrue($this->service->mayPost($this->user));

        $this->user->branches()->detach();
        $this->actingAs($this->user);
        $this->app->forgetInstance(FinanceBranchAccess::class);
        BranchScopeCache::forget();

        $this->assertFalse($this->service->mayPost($this->user));
        foreach ([fn () => $this->service->post($this->period('2026-01'), $this->user), fn () => $this->service->reverse($revaluation, $this->user, 'alasan')] as $attempt) {
            try {
                $attempt();
                $this->fail('Harus ditolak.');
            } catch (AuthorizationException $e) {
                $this->assertSame(__('finances/fxRevaluation.errors.branch_limited'), $e->getMessage());
            }
        }
        $this->assertSame(FxRevaluation::STATUS_POSTED, $revaluation->fresh()->status);
    }

    public function test_untraced_lines_are_read_as_of_the_period_end_not_over_all_time(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $period = $this->period('2026-01');

        // Baris tanpa jumlah asing di Januari yang baru dibalik pada Februari: per akhir Januari nilai bersihnya tidak nol.
        $stray = $this->postUntracedDocumentLine($invoice, '1.00', 'tes:stray-jan');
        app(JournalReversalService::class)->reverse($stray, CarbonImmutable::parse('2026-02-03 05:00:00', 'UTC'));
        $preview = $this->service->preview($period);
        $this->assertSame([], $preview->positions);
        $this->assertSame(['lines_without_foreign', 1], [$preview->nonRevaluable[0]['reason'], $preview->nonRevaluable[0]['count']]);
    }

    public function test_an_untraced_line_dated_after_the_period_does_not_skip_the_document(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        $this->postUntracedDocumentLine($invoice, '1.00', 'tes:stray-feb', '2026-02-10');

        $preview = $this->service->preview($this->period('2026-01'));

        $this->assertSame([], $preview->nonRevaluable);
        $this->assertSame('200000.0000', $this->sole($preview->positions)['adjustment']);
    }

    public function test_the_branch_limit_is_read_for_the_given_actor_not_for_the_logged_in_user(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        // Pelaku lain: hanya terafiliasi ke cabang biasa yang menjadi cabang bawaannya (berbatas cabang).
        $limited = User::factory()->create();
        $other   = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $limited->branches()->attach($other->id);
        $limited->forceFill(['default_branch_id' => $other->id])->save();
        $this->grantModelPermissions($limited, FxRevaluation::class, ['post']);
        BranchScopeCache::forget();

        // Pengguna login ($this->user) tanpa batas cabang, tetapi pelaku yang dikirim berbatas cabang.
        $this->assertTrue($this->service->mayPost($this->user));
        $this->assertFalse($this->service->mayPost($limited));
        try {
            $this->service->post($this->period('2026-01'), $limited);
            $this->fail('Harus ditolak.');
        } catch (AuthorizationException $e) {
            $this->assertSame(__('finances/fxRevaluation.errors.branch_limited'), $e->getMessage());
        }
        $this->assertSame(0, FxRevaluation::query()->count());
    }

    /**
     * Keterbatasan: tes ini berjalan di dalam transaksi pembungkus `RefreshDatabase`, jadi `post()` berada di dalam transaksi
     * luar: Laravel tidak mencoba ulang dan tidak me-rollback savepoint, dan `post()` melempar ulang galat konkurensi aslinya
     * (pemetaan `lock_conflict` dan retry diuji di `FxRevaluationLockConflictTest`, tanpa transaksi pembungkus). Deadlock
     * disimulasikan saat posting jurnal (event audit jurnal revaluasi), bukan di akhir transaksi `post()`.
     */
    public function test_a_deadlock_inside_an_outer_transaction_is_rethrown_unchanged(): void {
        $this->bookedSalesInvoice(1000, '15500');
        $this->closingRate('15700');
        Event::listen(AuditableModelSaved::class, fn () => throw new DeadlockException('Deadlock found when trying to get lock; try restarting transaction'));

        $this->expectException(DeadlockException::class);
        $this->service->post($this->period('2026-01'), $this->user);
    }
}
