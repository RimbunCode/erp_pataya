<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\PaymentEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Pembatalan Payment Entry menghapus jurnalnya (D-13). Keputusan pemilik produk 13 Desember 2026: pembatalan semua jenis
 * Payment Entry (`receive`, `pay`, `internal_transfer`) ditolak bila jurnalnya berada di periode fiskal yang ditutup
 * keras; periode terbuka dan `soft_closed` tidak dihalangi.
 */
class PaymentEntryCancelPeriodTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        FiscalYear::initPermissions();
        FiscalPeriod::initPermissions();
        $periods = app(FiscalPeriodService::class);
        foreach (array_unique([now()->subYear()->year, now()->year, now()->addYear()->year]) as $year) {
            $periods->generateYear($year);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function paymentTypes(): array {
        return ['receive' => ['receive'], 'pay' => ['pay'], 'internal_transfer' => ['internal_transfer']];
    }

    private function approvedPayment(string $type): PaymentEntry {
        if ($type === 'internal_transfer') {
            $bankA = $this->makeAccount('1110', 'Bank A', 'asset', 'debit', 'bank');
            $bankB = $this->makeAccount('1120', 'Bank B', 'asset', 'debit', 'bank');

            return $this->approve(PaymentEntry::create([
                'date'                 => now()->subDay()->startOfDay(),
                'payment_type'         => 'internal_transfer',
                'paid_amount'          => 1_000_000,
                'base_paid_amount'     => 1_000_000,
                'exchange_rate'        => 1,
                'currency_code'        => 'IDR',
                'account_paid_from_id' => $bankA->id,
                'account_paid_to_id'   => $bankB->id,
                'status'               => [FormStatus::DRAFT],
                'branch_id'            => $this->branch->id,
                'code'                 => 'PE-CXL-TRF',
            ]));
        }

        if ($type === 'receive') {
            return $this->approve($this->receipt($this->bookedSalesInvoice(1_000_000, null, null), 400_000));
        }

        return $this->approve($this->disbursement($this->bookedPurchaseInvoice(1_000_000, null, null), 400_000));
    }

    private function setPeriodStatusOf(PaymentEntry $payment, string $status): FiscalPeriod {
        $date    = Journal::query()->withoutGlobalScopes()->where('source_id', $payment->id)->value('transaction_date');
        $periods = app(FiscalPeriodService::class);
        $period  = $periods->resolve(Carbon::parse($date));
        $period->forceFill(['status' => $status])->save();

        return $period;
    }

    #[DataProvider('paymentTypes')]
    public function test_cancel_in_an_open_period_voids_the_journal(string $type): void {
        $payment = $this->approvedPayment($type);
        $journal = Journal::query()->withoutGlobalScopes()->where('source_id', $payment->id)->firstOrFail();

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
        $this->assertSame(JournalStatus::Voided->value, (string) $journal->fresh()->status);
    }

    #[DataProvider('paymentTypes')]
    public function test_cancel_in_a_soft_closed_period_is_not_blocked(string $type): void {
        $payment = $this->approvedPayment($type);
        $this->setPeriodStatusOf($payment, FiscalPeriod::STATUS_SOFT_CLOSED);

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
    }

    #[DataProvider('paymentTypes')]
    public function test_cancel_in_a_hard_closed_period_is_rejected_before_any_effect(string $type): void {
        $payment = $this->approvedPayment($type);
        $journal = Journal::query()->withoutGlobalScopes()->where('source_id', $payment->id)->firstOrFail();
        $period  = $this->setPeriodStatusOf($payment, FiscalPeriod::STATUS_HARD_CLOSED);
        $paid    = DB::table('payment_entries')->where('id', $payment->id)->value('paid_amount');
        $before  = DB::table('general_ledgers')->where('journal_id', $journal->id)->whereNull('deleted_at')->count();

        try {
            app(PaymentEntryService::class)->cancel($payment->fresh());
            $this->fail('Pembatalan di periode hard close harus ditolak.');
        } catch (ValidationException $exception) {
            $message = $exception->errors()['status'][0];
            $this->assertStringContainsString($period->name, $message);
            $this->assertSame(trans('finances/paymentEntry.errors.cancel_period_hard_closed', ['period' => $period->name, 'date' => app(FiscalPeriodService::class)->businessDay(Carbon::parse($journal->transaction_date))]), $message);
        }

        $this->assertNotContains(FormStatus::CANCELED, $payment->fresh()->status);
        $this->assertSame(JournalStatus::Posted->value, (string) $journal->fresh()->status);
        $this->assertSame($before, DB::table('general_ledgers')->where('journal_id', $journal->id)->whereNull('deleted_at')->count());
        $this->assertEquals($paid, DB::table('payment_entries')->where('id', $payment->id)->value('paid_amount'));
    }

    public function test_cancel_is_allowed_again_after_the_period_is_reopened(): void {
        $payment = $this->approvedPayment('receive');
        $period  = $this->setPeriodStatusOf($payment, FiscalPeriod::STATUS_HARD_CLOSED);

        $period->forceFill(['status' => FiscalPeriod::STATUS_OPEN])->save();
        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
    }

    public function test_a_draft_payment_without_a_journal_can_be_canceled_whatever_the_period_status(): void {
        $draft = $this->receipt($this->bookedSalesInvoice(1_000_000, null, null), 100_000, null, ['status' => [FormStatus::NEED_APPROVAL]]);
        FiscalPeriod::query()->update(['status' => FiscalPeriod::STATUS_HARD_CLOSED]);

        app(PaymentEntryService::class)->cancel($draft);

        $this->assertContains(FormStatus::CANCELED, $draft->fresh()->status);
    }

    public function test_the_hard_closed_message_exists_in_both_languages(): void {
        foreach (['id', 'en'] as $locale) {
            $message = trans('finances/paymentEntry.errors.cancel_period_hard_closed', ['period' => 'P1', 'date' => '2026-12-01'], $locale);
            $this->assertStringNotContainsString('finances/paymentEntry.errors', $message);
            $this->assertStringContainsString('P1', $message);
        }
        $this->assertNotSame(
            trans('finances/paymentEntry.errors.cancel_period_hard_closed', [], 'id'),
            trans('finances/paymentEntry.errors.cancel_period_hard_closed', [], 'en'),
        );
    }

    /** CLS-5: periode tertutup menjadi galat `date`, saat diajukan maupun disetujui. */
    public function test_submitting_or_approving_in_a_hard_closed_period_is_a_date_error(): void {
        app(SettingsService::class)->update(FinanceSetting::class, ['enforce_fiscal_period' => true]);
        $payment = $this->receipt($this->bookedSalesInvoice(1_000_000, null, null), 400_000);
        app(FiscalPeriodService::class)->resolve(Carbon::parse($payment->date))->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $service = app(PaymentEntryService::class);

        foreach (['submit', 'onApproved'] as $method) {
            try {
                $service->{$method}($payment->fresh());
                $this->fail("{$method} harus ditolak.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('date', $e->errors());
            }
        }
        $this->assertSame(0, Journal::query()->withoutGlobalScopes()->where('source_id', $payment->id)->count());
    }
}
