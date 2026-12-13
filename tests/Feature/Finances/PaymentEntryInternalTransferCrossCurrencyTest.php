<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Http\Requests\Finances\PaymentEntryRequest;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Services\Finances\Accounting\InternalTransferAccounts;
use App\Services\Finances\Accounting\PaymentEntryPanelSource;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Posting\AccountPanel\PanelPreviewUnavailableException;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Payment Entry `internal_transfer` lintas mata uang (T-4a; keputusan pemilik produk 13 Desember 2026): rekening tujuan
 * boleh bermata uang lain dari rekening asal. Satu jurnal: kredit akun asal (nilai dasar kurs entri), debit akun tujuan
 * (jumlah diterima x kurs master tujuan), selisih nilai dasar ke `fx_gain`/`fx_loss`.
 */
class PaymentEntryInternalTransferCrossCurrencyTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $bankIdr;
    private Account $bankUsd;
    private Account $bankUsdTwo;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->bankIdr    = $this->makeAccount('1110', 'Bank IDR', 'asset', 'debit', 'bank');
        $this->bankUsd    = $this->makeAccount('1120', 'Bank USD', 'asset', 'debit', 'bank');
        $this->bankUsdTwo = $this->makeAccount('1130', 'Bank USD 2', 'asset', 'debit', 'bank');
        Account::whereKey([$this->bankUsd->id, $this->bankUsdTwo->id])->update(['currency_code' => 'USD']);
        $this->bankUsd    = $this->bankUsd->fresh();
        $this->bankUsdTwo = $this->bankUsdTwo->fresh();
        $this->makeRate('USD', 'IDR', '15800', now()->subDays(2)->toDateString());
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function transfer(Account $from, Account $to, float $amount, ?float $received, array $extra = []): PaymentEntry {
        $currency = $from->currency_code ?? 'IDR';

        return PaymentEntry::create([
            'date'                     => now()->subDay()->startOfDay(),
            'payment_type'             => 'internal_transfer',
            'paid_amount'              => $amount,
            'base_paid_amount'         => $amount,
            'exchange_rate'            => $currency === 'IDR' ? 1 : 15_800,
            'currency_code'            => $currency,
            'account_paid_from_id'     => $from->id,
            'account_paid_to_id'       => $to->id,
            'transfer_received_amount' => $received,
            'status'                   => [FormStatus::DRAFT],
            'branch_id'                => $this->branch->id,
            'code'                     => 'PE-XCUR-' . strtoupper(substr(md5((string) microtime(true)), 0, 6)),
            ...$extra,
        ]);
    }

    public function test_idr_to_usd_at_the_master_rate_books_no_difference(): void {
        $payment = $this->approve($this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 1000));

        $journal = $this->journalOf($payment, 'default');
        $this->assertJournalLines([
            [$this->bankUsd, 15_800_000, 0, 1000],
            [$this->bankIdr, 0, 15_800_000],
        ], $journal);
        $this->assertContains(FormStatus::PAID, $payment->status);
    }

    public function test_idr_to_usd_with_less_received_books_an_fx_loss(): void {
        $payment = $this->approve($this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 990));

        $this->assertJournalLines([
            [$this->bankUsd, 15_642_000, 0, 990],
            [$this->fxLoss, 158_000, 0],
            [$this->bankIdr, 0, 15_800_000],
        ], $this->journalOf($payment, 'default'));
    }

    public function test_idr_to_usd_with_more_received_books_an_fx_gain(): void {
        $payment = $this->approve($this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 1010));

        $this->assertJournalLines([
            [$this->bankUsd, 15_958_000, 0, 1010],
            [$this->bankIdr, 0, 15_800_000],
            [$this->fxGain, 0, 158_000],
        ], $this->journalOf($payment, 'default'));
    }

    public function test_usd_to_idr_books_a_gain_when_the_received_rupiah_exceeds_the_base_value(): void {
        $payment = $this->approve($this->transfer($this->bankUsd, $this->bankIdr, 1000, 16_000_000));

        $this->assertJournalLines([
            [$this->bankIdr, 16_000_000, 0],
            [$this->bankUsd, 0, 15_800_000, 1000],
            [$this->fxGain, 0, 200_000],
        ], $this->journalOf($payment, 'default'));
    }

    public function test_usd_to_idr_books_a_loss_when_the_received_rupiah_is_below_the_base_value(): void {
        $payment = $this->approve($this->transfer($this->bankUsd, $this->bankIdr, 1000, 15_000_000));

        $this->assertJournalLines([
            [$this->bankIdr, 15_000_000, 0],
            [$this->fxLoss, 800_000, 0],
            [$this->bankUsd, 0, 15_800_000, 1000],
        ], $this->journalOf($payment, 'default'));
    }

    public function test_the_journal_is_a_single_balanced_journal_without_other_income_or_expense(): void {
        $payment = $this->approve($this->transfer($this->bankUsd, $this->bankIdr, 1000, 16_000_000));

        $journal = $this->journalOf($payment, 'default');
        $this->assertSame(1, Journal::query()->count());
        $this->assertSame(3, DB::table('general_ledgers')->where('journal_id', $journal->id)->count());
        $this->assertEqualsWithDelta(
            (float) DB::table('general_ledgers')->where('journal_id', $journal->id)->sum('debit'),
            (float) DB::table('general_ledgers')->where('journal_id', $journal->id)->sum('credit'),
            0.001,
        );
    }

    public function test_the_same_currency_transfer_between_two_usd_accounts_is_unchanged_and_ignores_a_received_amount(): void {
        $payment = $this->approve($this->transfer($this->bankUsd, $this->bankUsdTwo, 1000, null));

        $this->assertJournalLines([
            [$this->bankUsdTwo, 15_800_000, 0, 1000],
            [$this->bankUsd, 0, 15_800_000, 1000],
        ], $this->journalOf($payment, 'default'));
    }

    /**
     * @return array<string, array{0: float|null, 1: string, 2: string}>
     */
    public static function invalidReceivedAmounts(): array {
        return [
            'kosong'           => [null, 'transfer_received_amount', 'transfer_received_required'],
            'nol'              => [0.0, 'transfer_received_amount', 'transfer_received_required'],
            'negatif'          => [-5.0, 'transfer_received_amount', 'transfer_received_required'],
            'presisi berlebih' => [10.123, 'transfer_received_amount', 'transfer_received_precision'],
        ];
    }

    #[DataProvider('invalidReceivedAmounts')]
    public function test_a_cross_currency_transfer_requires_a_valid_received_amount(?float $received, string $field, string $key): void {
        $payment = $this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, $received);

        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Jumlah diterima yang tidak sah harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame([trans("finances/paymentEntry.errors.{$key}")], $exception->errors()[$field]);
        }

        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_a_cross_currency_transfer_without_a_destination_master_rate_is_rejected(): void {
        DB::table('exchange_rates')->delete();
        $payment = $this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 1000);

        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Kurs tujuan yang tidak ada harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertSame([trans('finances/paymentEntry.errors.transfer_destination_rate_missing')], $exception->errors()['account_paid_to']);
        }

        $this->assertSame(0, Journal::query()->count());
    }

    public function test_the_service_stores_the_received_amount_only_for_a_cross_currency_transfer(): void {
        $service = app(PaymentEntryService::class);
        $base    = [
            'date'         => now()->subDay()->toDateString(),
            'payment_type' => 'internal_transfer',
            'paid_amount'  => 1000,
            'branch_id'    => $this->branch->id,
        ];

        $cross = $service->create([...$base, 'paid_amount' => 15_800_000, 'account_paid_from' => ['id' => $this->bankIdr->id], 'account_paid_to' => ['id' => $this->bankUsd->id], 'transfer_received_amount' => 1000]);
        $this->assertEqualsWithDelta(1000.0, $cross->fresh()->transfer_received_amount, 0.0001);

        $same = $service->create([...$base, 'currency' => ['code' => 'USD'], 'exchange_rate' => 15_800, 'account_paid_from' => ['id' => $this->bankUsd->id], 'account_paid_to' => ['id' => $this->bankUsdTwo->id], 'transfer_received_amount' => 999]);
        $this->assertNull($same->fresh()->transfer_received_amount);

        $this->expectException(ValidationException::class);
        $service->create([...$base, 'paid_amount' => 15_800_000, 'account_paid_from' => ['id' => $this->bankIdr->id], 'account_paid_to' => ['id' => $this->bankUsd->id]]);
    }

    public function test_cancel_voids_the_cross_currency_journal_including_the_fx_line(): void {
        $payment = $this->approve($this->transfer($this->bankUsd, $this->bankIdr, 1000, 16_000_000));
        $journal = $this->journalOf($payment, 'default');

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
        $this->assertSame(JournalStatus::Voided->value, (string) $journal->fresh()->status);
        $this->assertSame(0, DB::table('general_ledgers')->where('journal_id', $journal->id)->whereNull('deleted_at')->count());
    }

    public function test_a_hard_closed_period_rejects_the_cross_currency_approval(): void {
        FiscalYear::initPermissions();
        FiscalPeriod::initPermissions();
        $periods = app(FiscalPeriodService::class);
        foreach (array_unique([now()->subDays(40)->year, now()->year]) as $year) {
            $periods->generateYear($year);
        }
        $this->switchPeriodEnforcement();
        $date = now()->subDays(35)->toDateString();
        $this->makeRate('USD', 'IDR', '15800', now()->subDays(40)->toDateString());
        $periods->resolve($periods->bookingDate($date))->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $payment = $this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 1000, ['date' => $date]);

        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Periode hard close harus menolak persetujuan.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('date', $exception->errors());
        }

        $this->assertSame(0, Journal::query()->count());
    }

    public function test_the_panel_preview_explains_a_missing_received_amount_and_previews_the_fx_account(): void {
        $source = app(PaymentEntryPanelSource::class);

        $incomplete = $this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, null);
        try {
            $source->previewContext($incomplete->fresh());
            $this->fail('Pratinjau tanpa jumlah diterima harus ditolak.');
        } catch (PanelPreviewUnavailableException $exception) {
            $this->assertSame(trans('finances/paymentEntry.errors.transfer_received_required'), $exception->getMessage());
        }

        $complete = $this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 990);
        $context  = $source->previewContext($complete->fresh());
        $this->assertSame('15642000.00', number_format((float) $context->amounts['transfer_destination_base'], 2, '.', ''));
    }

    public function test_foreign_to_foreign_transfer_converts_the_destination_at_its_own_master_rate(): void {
        $bankEur = $this->makeAccount('1140', 'Bank EUR', 'asset', 'debit', 'bank');
        Account::whereKey($bankEur->id)->update(['currency_code' => 'EUR']);
        $this->makeRate('EUR', 'IDR', '17000', now()->subDays(2)->toDateString());

        $payment = $this->approve($this->transfer($this->bankUsd, $bankEur->fresh(), 1000, 900));

        $this->assertJournalLines([
            [$bankEur, 15_300_000, 0, 900],
            [$this->fxLoss, 500_000, 0],
            [$this->bankUsd, 0, 15_800_000, 1000],
        ], $this->journalOf($payment, 'default'));
    }

    public function test_a_destination_rate_stored_in_the_inverse_direction_is_divided(): void {
        DB::table('exchange_rates')->delete();
        $this->makeRate('IDR', 'USD', '0.0000625', now()->subDays(2)->toDateString());

        $payment = $this->approve($this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 1000));

        $this->assertJournalLines([
            [$this->bankUsd, 16_000_000, 0, 1000],
            [$this->bankIdr, 0, 15_800_000],
            [$this->fxGain, 0, 200_000],
        ], $this->journalOf($payment, 'default'));
    }

    public function test_a_missing_fx_role_fails_closed_with_a_validation_error_when_the_settlement_switch_is_off(): void {
        $this->assertFalse(app(PaymentSettlementSwitch::class)->isEnabled());
        DB::table('posting_profile_accounts')->whereIn('role', ['fx_gain', 'fx_loss'])->delete();

        // Tanpa selisih, peran itu tidak dibaca.
        $this->approve($this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 1000));

        $payment = $this->transfer($this->bankIdr, $this->bankUsd, 15_800_000, 990);
        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Selisih kurs tanpa peran fx_loss harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(1, Journal::query()->count());
    }

    public function test_scientific_notation_is_rejected_with_a_format_message(): void {
        $problem = app(InternalTransferAccounts::class)->problem($this->bankIdr->id, $this->bankUsd->id, 'IDR', '1e3', now()->subDay());
        $this->assertSame(['transfer_received_amount', 'transfer_received_format'], $problem);

        $rules = (new PaymentEntryRequest)->rules()['transfer_received_amount'];
        $check = fn (mixed $value): bool => Validator::make(['transfer_received_amount' => $value], ['transfer_received_amount' => $rules])->passes();
        $this->assertFalse($check('1e3'));
        $this->assertTrue($check('1000.50'));
        $this->assertTrue($check(1000.5));
    }
}
