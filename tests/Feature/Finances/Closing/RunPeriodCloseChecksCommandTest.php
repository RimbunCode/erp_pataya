<?php

namespace Tests\Feature\Finances\Closing;

use App\Models\Core\GlPostingStatus;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 4.6: perintah `finance:run-close-checks {period}` (id atau nama periode, keluaran terstruktur,
 * kode keluar mengikuti ada tidaknya pemeriksaan blocking yang gagal).
 */
class RunPeriodCloseChecksCommandTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class, GlPostingStatus::class, SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class, DeliveryNote::class, PurchaseReceipt::class, StockEntry::class]);
        app(FiscalPeriodService::class)->generateYear(2026);
    }

    private function pendingPosting(): void {
        DB::table('gl_posting_statuses')->insert(['id' => (string) Str::ulid(), 'referenceable_type' => 'App\Models\Finances\SalesInvoice', 'referenceable_id' => (string) Str::ulid(), 'status' => 'pending', 'retry_count' => 0, 'created_at' => '2026-01-10 08:00:00', 'updated_at' => '2026-01-10 08:00:00']);
    }

    public function test_it_runs_the_checks_by_period_name_and_stores_the_run(): void {
        $this->artisan('finance:run-close-checks', ['period' => '2026-01'])->assertExitCode(0);

        $run = PeriodCloseRun::query()->firstOrFail();
        $this->assertSame('pass', $run->status);
        $this->assertNull($run->triggered_by_id, 'Perintah berjalan tanpa pengguna.');
        $this->assertSame(12, $run->items()->count());
    }

    public function test_it_refuses_a_hard_closed_period_without_storing_a_run(): void {
        DB::table('fiscal_periods')->where('name', '2026-01')->update(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);

        $this->artisan('finance:run-close-checks', ['period' => '2026-01'])
            ->expectsOutputToContain(__('finances/periodClose.errors.run_hard_closed'))
            ->assertExitCode(1);

        $this->assertSame(0, PeriodCloseRun::query()->count());
    }

    public function test_it_accepts_the_period_id(): void {
        $period = FiscalPeriod::query()->where('name', '2026-01')->firstOrFail();

        $this->artisan('finance:run-close-checks', ['period' => $period->id])->assertExitCode(0);

        $this->assertSame($period->id, PeriodCloseRun::query()->firstOrFail()->fiscal_period_id);
    }

    public function test_json_output_is_structured_and_carries_no_document_codes(): void {
        $this->pendingPosting();

        $exit = Artisan::call('finance:run-close-checks', ['period' => '2026-01', '--json' => true]);
        $data = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit, 'Blocking gagal: keluar non-nol.');
        $this->assertSame('fail', $data['status']);
        $this->assertSame('2026-01', $data['period']['name']);
        $this->assertSame(PeriodCloseRun::query()->firstOrFail()->id, $data['run_id']);
        $this->assertCount(12, $data['items']);
        $this->assertSame('posting_queue', $data['items'][0]['check']);
        $this->assertSame(['check', 'severity', 'status', 'message', 'details'], array_keys($data['items'][0]));
        $queue = collect($data['items'])->firstWhere('check', 'posting_queue');
        $this->assertSame('fail', $queue['status']);
        $this->assertSame(1, $queue['details']['count']);
    }

    public function test_only_blocking_failures_give_a_failing_exit_code(): void {
        $this->artisan('finance:run-close-checks', ['period' => '2026-03'])->assertExitCode(1);

        DB::table('fiscal_periods')->whereIn('name', ['2026-01', '2026-02'])->update(['status' => FiscalPeriod::STATUS_SOFT_CLOSED]);
        $this->artisan('finance:run-close-checks', ['period' => '2026-03'])->assertExitCode(0);
    }

    public function test_unknown_and_ambiguous_periods_are_refused_without_storing_a_run(): void {
        $this->artisan('finance:run-close-checks', ['period' => 'tidak-ada'])->assertExitCode(1);

        $other = FiscalYear::query()->create(['name' => '2099', 'start_date' => '2099-01-01', 'end_date' => '2099-12-31', 'status' => 'open']);
        FiscalPeriod::forceCreate(['fiscal_year_id' => $other->id, 'name' => '2026-01', 'start_date' => '2099-01-01', 'end_date' => '2099-01-31', 'status' => 'open']);
        $this->artisan('finance:run-close-checks', ['period' => '2026-01'])->assertExitCode(1);

        $this->assertSame(0, PeriodCloseRun::query()->count());
    }

    public function test_json_output_that_cannot_be_encoded_fails_instead_of_printing_nothing(): void {
        config(['finance.closing.checks' => [StubInvalidUtf8Check::class]]);

        $exit = Artisan::call('finance:run-close-checks', ['period' => '2026-01', '--json' => true]);

        $this->assertSame(1, $exit);
        $this->assertSame(1, PeriodCloseRun::query()->count(), 'Putaran tetap tersimpan.');
        $this->assertStringContainsString(__('finances/periodClose.command.json_failed'), Artisan::output());
    }
}

final class StubInvalidUtf8Check implements PeriodCloseCheck {
    public function key(): string {
        return 'stub_invalid_utf8';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        return CheckResult::pass('pesan rusak ' . chr(177) . '1');
    }
}
