<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Core\CoreSetting;
use App\Models\Finances\PaymentAllocation;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\AllocationBackfillService;
use App\Services\Finances\Settlement\MixedSettlementHistory;
use App\Services\Finances\Settlement\PartyLineBackfillService;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Settlement\ReturnCreditAudit;
use App\Services\Finances\Settlement\SettlementReadiness;
use App\Services\Finances\Settlement\SubledgerReconciliationService;
use App\Services\Finances\Settlement\VerifiedSettlementReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 9 (Requirement 12.2): syarat aktivasi sakelar jurnal pelunasan yang asli, gagal-tertutup.
 */
class SettlementReadinessTest extends TestCase {
    use BuildsFinanceFixtures, BuildsLegacySettlementData, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_the_application_uses_the_verified_readiness(): void {
        $this->assertInstanceOf(VerifiedSettlementReadiness::class, app(SettlementReadiness::class));
    }

    public function test_old_data_blocks_activation_until_it_is_migrated(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->legacyPayment($this->receipt($invoice, 400));
        $return  = $this->bookedSalesReturn($invoice->fresh(), 100);

        $blockers = $this->blockers();

        $this->assertStringContainsString(__('finances/paymentAllocation.activation.legacy_payments', ['count' => 1]), $blockers);
        $this->assertStringContainsString($payment->code, $blockers);
        $this->assertStringContainsString(__('finances/paymentAllocation.activation.returns', ['count' => 1]), $blockers);
        $this->assertStringContainsString($return->code, $blockers);
        $this->assertStringContainsString(__('finances/paymentAllocation.reconciliation.checks.totals'), $blockers);
        $this->assertActivationRejected();

        $this->backfill();

        $this->assertSame([], app(SettlementReadiness::class)->blockers());
        app(PaymentSettlementSwitch::class)->enable();
        $this->assertTrue(app(PaymentSettlementSwitch::class)->isEnabled());
        [$exit, $output] = $this->runConsole('finance:reconcile-subledger');
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_foreign_invoice_with_old_payments_stays_blocked_until_they_are_canceled_and_recorded_again(): void {
        $invoice = $this->bookedSalesInvoice(1000, '15500');
        $payment = $this->legacyPayment($this->receipt($invoice, 1000, '15800'));

        $before = $this->blockers();

        $this->assertStringContainsString(__('finances/paymentAllocation.activation.legacy_payments', ['count' => 1]), $before);

        $this->backfill();
        $migrated = $this->blockers();

        $this->assertStringNotContainsString(__('finances/paymentAllocation.activation.legacy_payments', ['count' => 1]), $migrated);
        $this->assertStringContainsString(__('finances/paymentAllocation.activation.mixed_history', ['count' => 1]), $migrated, 'Faktur lunas pun menghalangi (A1).');
        $this->assertStringContainsString($payment->code, $migrated);
        $this->assertActivationRejected();

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertSame('', $this->blockers());
        app(PaymentSettlementSwitch::class)->enable();
        $this->approve($this->receipt($invoice->fresh(), 1000, '15800'));
        $this->assertSame('300000.0000', PaymentAllocation::query()->where('status', PaymentAllocation::STATUS_ACTIVE)->sole()->realized_fx);
        [$exit, $output] = $this->runConsole('finance:reconcile-subledger');
        $this->assertSame(0, $exit, $output);
    }

    public function test_an_unfinished_party_backfill_blocks(): void {
        $this->bookedSalesInvoice(1000, null, null);
        DB::table('general_ledgers')->where('account_id', $this->receivable->id)->update(['partyable_type' => null, 'partyable_id' => null]);

        $this->assertStringContainsString(__('finances/paymentAllocation.activation.party_backfill', ['count' => 1]), $this->blockers());
    }

    public function test_a_violation_dated_in_the_future_blocks(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $future  = now()->addMonth()->format('Y-m-d H:i:s');
        DB::table('journals')->where('source_id', $invoice->id)->update(['transaction_date' => $future, 'status' => 'voided']);
        DB::table('general_ledgers')->where('referenceable_id', $invoice->id)->update(['transaction_date' => $future]);

        $this->assertFalse(app(SubledgerReconciliationService::class)->run()['failed']);
        $this->assertStringContainsString(__('finances/paymentAllocation.reconciliation.checks.ledger'), $this->blockers());
    }

    public function test_a_missing_base_currency_blocks(): void {
        CoreSetting::current()->forceFill(['default_currency_id' => null])->save();

        $this->assertStringContainsString(__('finances/paymentAllocation.activation.base_currency_missing'), $this->blockers());
    }

    /**
     * @return array<string, array{0: class-string, 1: string}>
     */
    public static function checks(): array {
        return [
            'rekonsiliasi'     => [SubledgerReconciliationService::class, 'reconciliation'],
            'backfill pihak'   => [PartyLineBackfillService::class, 'party_backfill'],
            'pembayaran lama'  => [AllocationBackfillService::class, 'legacy_payments'],
            'riwayat campuran' => [MixedSettlementHistory::class, 'mixed_history'],
            'retur'            => [ReturnCreditAudit::class, 'returns'],
        ];
    }

    #[DataProvider('checks')]
    public function test_a_check_that_cannot_run_blocks(string $service, string $check): void {
        $this->assertSame('', $this->blockers());
        $this->app->bind($service, fn () => throw new RuntimeException('tidak terbaca'));

        $message = __('finances/paymentAllocation.activation.check_failed', ['check' => __("finances/paymentAllocation.activation.check_names.{$check}"), 'error' => 'RuntimeException']);

        $this->assertStringContainsString($message, $this->blockers());
        $this->assertActivationRejected();
    }

    public function test_long_lists_show_the_total_and_a_sample(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $payment = $this->legacyPayment($this->receipt($invoice, 10));
        $row     = (array) DB::table('payment_entries')->where('id', $payment->id)->first();
        foreach (range(1, 24) as $number) {
            DB::table('payment_entries')->insert([...$row, 'id' => $payment->id . $number, 'code' => "PE-COPY-{$number}"]);
        }

        $blockers = $this->blockers();

        $this->assertStringContainsString(__('finances/paymentAllocation.activation.legacy_payments', ['count' => 25]), $blockers);
        $this->assertStringContainsString(__('finances/paymentAllocation.activation.more', ['count' => 5]), $blockers);
    }

    public function test_the_operator_command_lists_the_blockers_and_the_notices(): void {
        $refunded = $this->bookedSalesReturn($this->bookedSalesInvoice(1000, null, null), 300);
        $this->approve($this->salesRefund($refunded, 300));
        $payment = $this->legacyPayment($this->receipt($this->bookedSalesInvoice(500, null, null), 500));

        [, $status] = $this->runConsole('finance:payment-allocation', ['action' => 'status']);

        $this->assertStringContainsString($payment->code, $status);
        $this->assertStringContainsString(__('finances/paymentAllocation.activation.impossible_returns', ['count' => 1]), $status);

        [$exit] = $this->runConsole('finance:payment-allocation', ['action' => 'enable']);
        $this->assertSame(1, $exit);

        $this->backfill();
        [$exit, $enabled] = $this->runConsole('finance:payment-allocation', ['action' => 'enable']);

        $this->assertSame(0, $exit, $enabled);
        $this->assertStringContainsString(__('finances/paymentAllocation.activation.impossible_returns', ['count' => 1]), $enabled);
    }

    private function blockers(): string {
        return implode("\n", app(SettlementReadiness::class)->blockers());
    }

    private function assertActivationRejected(): void {
        try {
            app(PaymentSettlementSwitch::class)->enable();
            $this->fail('Aktivasi seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_allocation_enabled', $e->errors());
        }
        $this->assertFalse(app(PaymentSettlementSwitch::class)->isEnabled());
    }
}
