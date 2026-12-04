<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Finances\Account;
use App\Models\Finances\Journal;
use App\Models\Finances\JournalVoucher;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\Settlement\SettlementReadiness;
use App\Services\Finances\Settlement\SubledgerReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 9 (keputusan 4 Desember 2026, U-9-2): saldo pihak dari jurnal di luar faktur, pembayaran, dan
 * retur dilaporkan tersendiri dan tidak menghalangi aktivasi; selisih sungguhan tetap tertangkap.
 */
class OutsideSubledgerBalanceTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLegacySettlementData, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_party_balances_of_other_journals_are_reported_without_blocking(): void {
        $this->bookedSalesInvoice(1000, null, null);
        $this->postManual($this->receivable, 250, $this->customer());
        $this->postVoucher($this->payable, -400, $this->supplier());

        $report = $this->report();

        $this->assertFalse($report['failed'], (string) json_encode($report['checks']));
        $this->assertSame(2, $report['outside']['count']);
        $samples = implode("\n", $report['outside']['samples']);
        $this->assertStringContainsString('250.0000', $samples);
        $this->assertStringContainsString('-400.0000', $samples);
        $this->assertSame([], app(SettlementReadiness::class)->blockers());

        [$exit, $output] = $this->runConsole('finance:reconcile-subledger');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString(__('finances/paymentAllocation.reconciliation.checks.outside_subledger'), $output);
        $this->assertStringContainsString('250.0000', $output);
    }

    public function test_a_real_difference_next_to_such_a_journal_is_still_caught(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->postManual($this->receivable, 250, $this->customer());
        // Baris jurnal faktur yang rujukannya menyimpang: jurnalnya tetap bersumber faktur, jadi tidak dikecualikan.
        DB::table('general_ledgers')->where('referenceable_id', $invoice->id)->where('account_id', $this->receivable->id)
            ->update(['referenceable_type' => (new JournalVoucher)->getMorphClass()]);

        $this->assertCaught('1250.0000', '250.0000', '1000.0000');
    }

    public function test_a_line_that_does_not_point_to_its_own_journal_source_is_still_compared(): void {
        $journal = $this->postVoucher($this->receivable, 250, $this->customer());
        $this->postManual($this->receivable, 100, $this->customer());
        DB::table('general_ledgers')->where('journal_id', $journal->id)->update(['referenceable_id' => (string) Str::ulid()]);

        $this->assertCaught('350.0000', '100.0000', '250.0000');
    }

    public function test_the_date_applies_to_the_outside_balance(): void {
        $this->postManual($this->receivable, 250, $this->customer());

        $this->assertSame(0, app(SubledgerReconciliationService::class)->run(now()->subYear()->format('Y-m-d'))['outside']['count']);
    }

    public function test_outside_balances_are_read_in_one_query_and_labels_only_for_kept_samples(): void {
        $this->postManual($this->receivable, 100, $this->customer());
        $this->postManual($this->payable, -200, $this->supplier());
        $this->customerId = $this->makeCustomerId();
        $this->postManual($this->receivable, 300, $this->customer());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $report  = app(SubledgerReconciliationService::class)->run(limit: 1);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame(3, $report['outside']['count']);
        $this->assertCount(1, $report['outside']['samples']);
        $this->assertCount(1, array_filter($queries, fn (string $sql): bool => str_contains($sql, '"j"."source_type"')));
        $this->assertCount(1, array_filter($queries, fn (string $sql): bool => (bool) preg_match('/^select \* from "(customers|suppliers)" where "id" = \?/', $sql)));
    }

    private function assertCaught(string $balance, string $outside, string $difference): void {
        $report = $this->report();

        $this->assertTrue($report['failed']);
        $this->assertSame(1, $report['checks']['open_items']['count']);
        $expected = __('finances/paymentAllocation.reconciliation.party_line', [
            'party' => '@', 'balance' => $balance, 'other' => $outside, 'open' => '0.0000', 'difference' => $difference,
        ]);
        $this->assertStringEndsWith(Str::after($expected, '@'), $report['checks']['open_items']['samples'][0]);
        $this->assertStringContainsString(__('finances/paymentAllocation.reconciliation.checks.open_items'), implode("\n", app(SettlementReadiness::class)->blockers()));
    }

    /**
     * @return array{type: string, id: string}
     */
    private function customer(): array {
        return ['type' => (new Customer)->getMorphClass(), 'id' => $this->customerId];
    }

    /**
     * @return array{type: string, id: string}
     */
    private function supplier(): array {
        return ['type' => (new Supplier)->getMorphClass(), 'id' => $this->supplierId];
    }

    /**
     * Jurnal manual tanpa sumber (barisnya merujuk jurnal itu sendiri), akun kontrol berpihak.
     *
     * @param  array{type: string, id: string}  $party
     */
    private function postManual(Account $control, float $amount, array $party): Journal {
        return $this->postParty($control, $amount, $party, null);
    }

    /**
     * Jurnal bersumber Journal Voucher. Form Journal Voucher belum punya kolom pihak, jadi barisnya diposting langsung.
     *
     * @param  array{type: string, id: string}  $party
     */
    private function postVoucher(Account $control, float $amount, array $party): Journal {
        return $this->postParty($control, $amount, $party, (string) Str::ulid());
    }

    /**
     * @param  array{type: string, id: string}  $party
     */
    private function postParty(Account $control, float $amount, array $party, ?string $voucherId): Journal {
        $value = abs($amount);

        return app(JournalService::class)->post(new JournalDraft(
            transactionDate: now(),
            lines: [
                new JournalLineDraft($control->id, debit: $amount > 0 ? $value : 0, credit: $amount < 0 ? $value : 0, partyType: $party['type'], partyId: $party['id']),
                new JournalLineDraft($this->sales->id, debit: $amount < 0 ? $value : 0, credit: $amount > 0 ? $value : 0),
            ],
            branchId: $this->branch->id,
            sourceType: $voucherId === null ? null : (new JournalVoucher)->getMorphClass(),
            sourceId: $voucherId,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array {
        return app(SubledgerReconciliationService::class)->run();
    }
}
