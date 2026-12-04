<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\PartyLedgerService;
use App\Services\Finances\Settlement\SubledgerReconciliationService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 9.2 dan 9.3 (Requirement 9.1-9.3; P-5): rekonsiliasi sub-ledger.
 */
class SubledgerReconciliationTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLegacySettlementData, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_data_recorded_while_the_switch_is_off_is_green(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($invoice, 400));
        $this->bookedPurchaseInvoice(500, null, null);

        [$exit, $output] = $this->runConsole('finance:reconcile-subledger');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Sub-ledger cocok.', $output);
    }

    public function test_p5_holds_on_migrated_and_new_data_together(): void {
        // Data lama: dibayar sebagian dalam mata uang dasar, plus satu retur, lalu dipindahkan.
        $old = $this->bookedSalesInvoice(1000, null, null);
        $this->legacyPayment($this->receipt($old, 400));
        $this->bookedSalesReturn($old->fresh(), 100);
        $oldPurchase = $this->bookedPurchaseInvoice(500, null, null);
        $this->legacyPayment($this->disbursement($oldPurchase, 500));
        // Faktur valas lama yang pembayarannya harus dibatalkan lalu dicatat ulang.
        $foreign = $this->bookedSalesInvoice(1000, '15500');
        $mixed   = $this->legacyPayment($this->receipt($foreign, 1000, '15800'));

        $before = $this->report();
        $this->assertGreaterThan(0, $before['checks']['totals']['count'], 'Sebelum backfill total dokumen belum punya alokasi.');

        $this->backfill();

        $migrated = $this->report();
        $this->assertSame(0, $migrated['checks']['totals']['count']);
        $this->assertSame(0, $migrated['checks']['journals']['count']);
        $this->assertSame(0, $migrated['checks']['ledger']['count']);
        $this->assertSame(1, $migrated['checks']['open_items']['count'], 'Faktur valas beriwayat campuran menyisakan saldo tanpa open item (Q-T7-1).');

        app(PaymentEntryService::class)->cancel($mixed->fresh());
        $this->enableSettlement();
        $this->approve($this->receipt($foreign->fresh(), 600, '15800'));
        $this->approve($this->receipt($old->fresh(), 500));
        $new = $this->bookedSalesInvoice(300, '15600');
        $this->bookedSalesReturn($new, 100, '15700');

        [$exit, $output] = $this->runConsole('finance:reconcile-subledger');

        $this->assertSame(0, $exit, $output);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function violations(): array {
        $cases = [
            'baris aktif milik jurnal voided'   => 'ledger',
            'baris lepas dari dokumennya'       => 'open_items',
            'total terbayar diubah'             => 'totals',
            'total nota kredit diubah'          => 'totals',
            'alokasi tanpa dokumen tujuan'      => 'totals',
            'alokasi tanpa jurnal'              => 'journals',
            'jurnal alokasi tidak lagi posted'  => 'journals',
            'jurnal alokasi milik dokumen lain' => 'journals',
            'alokasi melebihi nilai dokumen'    => 'over_document',
        ];

        return array_combine(array_keys($cases), array_map(fn (string $name, string $check): array => [$name, $check], array_keys($cases), $cases));
    }

    #[DataProvider('violations')]
    public function test_an_injected_violation_is_detected(string $violation, string $check): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->approve($this->receipt($invoice, 1000));
        $this->assertFalse($this->report()['failed']);

        $this->inject($violation, $invoice, $payment);

        $report = $this->report();
        $this->assertGreaterThan(0, $report['checks'][$check]['count'], json_encode($report['checks']));
        $this->assertTrue($report['failed']);
        [$exit, $output] = $this->runConsole('finance:reconcile-subledger');
        $this->assertSame(1, $exit);
        $this->assertStringContainsString(__("finances/paymentAllocation.reconciliation.checks.{$check}"), $output);
    }

    public function test_a_difference_below_one_minor_unit_is_ignored(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($invoice, 400));

        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 400.0099]);
        $this->assertSame(0, $this->report()['checks']['totals']['count']);

        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 400.01]);
        $this->assertSame(1, $this->report()['checks']['totals']['count']);

        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 399.99]);
        $this->assertSame(1, $this->report()['checks']['totals']['count']);
    }

    public function test_returns_without_a_credit_note_are_information_while_off_and_a_violation_once_on(): void {
        $return = $this->bookedSalesReturn($this->bookedSalesInvoice(1000, null, null), 300);

        $off = $this->report();

        $this->assertSame(1, $off['returns']['blocking']['count']);
        $this->assertFalse($off['failed']);
        [$exit, $output] = $this->runConsole('finance:reconcile-subledger');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('INFO (menghalangi aktivasi)', $output);
        $this->assertStringContainsString($return->code, $output);

        $this->enableSettlement();

        $this->assertTrue($this->report()['failed']);
        [$exit] = $this->runConsole('finance:reconcile-subledger');
        $this->assertSame(1, $exit);
    }

    public function test_a_failure_logs_one_warning_that_explains_the_switch_is_off(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->legacyPayment($this->receipt($invoice, 400));
        Log::spy();

        [$exit, $output] = $this->runConsole('finance:reconcile-subledger');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Sakelar jurnal pelunasan masih mati', $output);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => str_contains($message, 'masih mati')
            && $context['switch_on'] === false && $context['violations']['totals'] === 1);
    }

    public function test_a_green_run_logs_nothing(): void {
        Log::spy();

        [$exit] = $this->runConsole('finance:reconcile-subledger');

        $this->assertSame(0, $exit);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_the_date_limits_the_balance_check_only(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($invoice, 400));
        $this->inject('baris aktif milik jurnal voided', $invoice, null);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['paid_amount' => 500]);

        $past = $this->report(now()->subYear()->format('Y-m-d'));

        $this->assertSame(0, $past['checks']['ledger']['count']);
        $this->assertSame(1, $past['checks']['totals']['count']);
        $now = $this->report()['checks']['ledger'];
        $this->assertSame(1, $now['count']);
        $this->assertStringContainsString('1200 Piutang Usaha', $now['samples'][0]);
    }

    public function test_every_party_is_read_when_read_in_small_groups(): void {
        $this->bookedSalesInvoice(100, null, null);
        $this->bookedPurchaseInvoice(200, null, null);
        $this->customerId = $this->makeCustomerId();
        $this->bookedSalesInvoice(300, null, null);
        $day = now()->format('Y-m-d');

        $all = iterator_to_array(app(PartyLedgerService::class)->partiesWithEntries($day), false);

        $this->assertCount(3, $all);
        foreach ([1, 2, 3] as $chunk) {
            $this->assertSame($all, iterator_to_array(app(PartyLedgerService::class)->partiesWithEntries($day, $chunk), false), (string) $chunk);
        }
    }

    public function test_samples_are_limited_while_counts_stay_complete(): void {
        foreach ([100, 200, 300] as $amount) {
            $this->legacyPayment($this->receipt($this->bookedSalesInvoice($amount, null, null), $amount));
        }

        $report = app(SubledgerReconciliationService::class)->run(limit: 1);

        $this->assertSame(3, $report['checks']['totals']['count']);
        $this->assertCount(1, $report['checks']['totals']['samples']);
        [, $output] = $this->runConsole('finance:reconcile-subledger', ['--limit' => '1']);
        $this->assertStringContainsString(__('finances/paymentAllocation.activation.more', ['count' => 2]), $output);
    }

    public function test_the_run_writes_nothing(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->legacyPayment($this->receipt($invoice, 400));
        $this->bookedSalesReturn($invoice->fresh(), 100);
        $before = $this->historySnapshot() . DB::table('payment_allocations')->get()->toJson();

        $this->runConsole('finance:reconcile-subledger');

        $this->assertSame($before, $this->historySnapshot() . DB::table('payment_allocations')->get()->toJson());
    }

    public function test_invalid_options_are_rejected(): void {
        foreach ([['--as-of' => '2026-13-01'], ['--as-of' => 'kemarin'], ['--limit' => '0'], ['--limit' => 'x']] as $options) {
            [$exit] = $this->runConsole('finance:reconcile-subledger', $options);
            $this->assertSame(2, $exit, json_encode($options));
        }
    }

    public function test_it_is_scheduled_daily_without_overlapping(): void {
        $this->app->make(Kernel::class)->bootstrap();

        $event = collect($this->app->make(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'finance:reconcile-subledger'));

        $this->assertSame('0 4 * * *', $event->expression);
        $this->assertSame('Asia/Jakarta', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(?string $asOf = null): array {
        return app(SubledgerReconciliationService::class)->run($asOf);
    }

    private function inject(string $violation, SalesInvoice $invoice, ?PaymentEntry $payment): void {
        $invoiceRow = fn () => DB::table('sales_invoices')->where('id', $invoice->id);
        $receivable = fn () => DB::table('general_ledgers')->where('account_id', $this->receivable->id)->where('referenceable_id', $invoice->id);

        match ($violation) {
            'baris aktif milik jurnal voided'   => DB::table('journals')->where('source_id', $invoice->id)->update(['status' => 'voided']),
            'baris lepas dari dokumennya'       => $receivable()->update(['referenceable_type' => 'App\\Models\\Finances\\JournalVoucher']),
            'total terbayar diubah'             => $invoiceRow()->update(['paid_amount' => 900]),
            'total nota kredit diubah'          => $invoiceRow()->update(['credited_amount' => 5]),
            'alokasi tanpa dokumen tujuan'      => DB::table('payment_allocations')->update(['allocatable_id' => (string) Str::ulid()]),
            'alokasi tanpa jurnal'              => DB::table('payment_allocations')->update(['journal_id' => null]),
            'jurnal alokasi tidak lagi posted'  => DB::table('journals')->where('id', PaymentAllocation::query()->sole()->journal_id)->update(['status' => 'reversed']),
            'jurnal alokasi milik dokumen lain' => DB::table('journals')->where('id', PaymentAllocation::query()->sole()->journal_id)->update(['source_id' => (string) $invoice->id]),
            'alokasi melebihi nilai dokumen'    => $invoiceRow()->update(['amount' => 900]),
        };
    }
}
