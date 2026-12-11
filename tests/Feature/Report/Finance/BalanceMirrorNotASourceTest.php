<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Services\Finances\Ledger\AccountBalanceReconciler;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Report\Finance\BalanceReader;
use App\Services\Report\Finance\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 10.3 (keputusan pemilik produk 12 Desember 2026): `accounts.balance_amount` bukan lagi sumber
 * angka apa pun. Saldo yang ditampilkan atau dilaporkan berasal dari `BalanceReader` (ledger/proyeksi); mengubah cermin
 * secara sengaja tidak mengubah saldo itu, hanya membuat rekonsiliasi cermin melaporkan selisih.
 */
class BalanceMirrorNotASourceTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    public function test_balance_reader_ignores_a_tampered_mirror(): void {
        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class]);
        app(FiscalPeriodService::class)->generateYear(2026);
        $cash  = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $sales = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');

        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-03-10 03:00:00'),
            lines: [
                new JournalLineDraft($cash->id, debit: '1500.00'),
                new JournalLineDraft($sales->id, credit: '1500.00'),
            ],
            branchId: $this->branch->id,
        ));

        $reader = app(BalanceReader::class);
        $range  = new DateRange(from: '2026-01-01', to: '2026-12-31');
        $before = $reader->trialBalance($range, null);

        $this->assertSame('1500.0000', $before[$cash->id]['closing_balance']);
        $this->assertSame('-1500.0000', $before[$sales->id]['closing_balance']);
        $this->assertEqualsWithDelta(1500.0, (float) DB::table('accounts')->where('id', $cash->id)->value('balance_amount'), 0.0001);

        DB::table('accounts')->where('id', $cash->id)->update(['balance_amount' => 999999]);
        DB::table('accounts')->where('id', $sales->id)->update(['balance_amount' => -42]);

        $this->assertSame($before, $reader->trialBalance($range, null));
        $this->assertSame('1500.0000', $reader->closingBalance($cash->id, CarbonImmutable::parse('2026-12-31'), null));

        $report = app(AccountBalanceReconciler::class)->run();
        $this->assertSame(2, $report['mirror_mismatches']);
    }

    public function test_account_serialization_never_exposes_the_mirror(): void {
        $this->setUpFinanceFixtures();
        $account = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash', 123.45);

        $this->assertArrayNotHasKey('balance_amount', $account->fresh()->toArray());
    }
}
