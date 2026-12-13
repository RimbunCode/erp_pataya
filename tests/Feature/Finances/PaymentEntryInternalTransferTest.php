<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Models\Core\Branch;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\SalesInvoice;
use App\Models\Sales\Customer;
use App\Models\User\User;
use App\Services\Finances\Accounting\PaymentEntryPanelSource;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Posting\AccountPanel\PanelPreviewUnavailableException;
use App\Services\Finances\Posting\PostingService;
use App\Services\Finances\Settlement\PaymentRateOverride;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Jurnal Payment Entry `internal_transfer` (pemindahan dana antar rekening; keputusan pemilik produk 13 Desember 2026,
 * T-4): debit akun tujuan, kredit akun asal, tanpa pihak, pendapatan, biaya, atau selisih kurs; berjalan sama pada kedua
 * posisi sakelar pelunasan; pembatalan membatalkan jurnalnya (D-13); periode tertutup dan cabang tetap berlaku.
 */
class PaymentEntryInternalTransferTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $bankA;
    private Account $bankB;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->bankA = $this->makeAccount('1110', 'Bank A', 'asset', 'debit', 'bank');
        $this->bankB = $this->makeAccount('1120', 'Bank B', 'asset', 'debit', 'bank');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function transfer(float $amount = 1_000_000, array $extra = []): PaymentEntry {
        return PaymentEntry::create([
            'date'                 => now()->subDay()->startOfDay(),
            'payment_type'         => 'internal_transfer',
            'paid_amount'          => $amount,
            'base_paid_amount'     => $amount,
            'exchange_rate'        => 1,
            'currency_code'        => 'IDR',
            'account_paid_from_id' => $this->bankA->id,
            'account_paid_to_id'   => $this->bankB->id,
            'status'               => [FormStatus::DRAFT],
            'branch_id'            => $this->branch->id,
            'code'                 => 'PE-TRF-' . strtoupper(substr(md5((string) microtime(true)), 0, 6)),
            ...$extra,
        ]);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function switchPositions(): array {
        return ['sakelar pelunasan mati' => [false], 'sakelar pelunasan nyala' => [true]];
    }

    #[DataProvider('switchPositions')]
    public function test_approval_debits_the_destination_and_credits_the_source_in_the_base_currency(bool $settlement): void {
        if ($settlement) {
            $this->enableSettlement();
        }
        $payment = $this->approve($this->transfer(2_500_000));

        $this->assertContains(FormStatus::PAID, $payment->status);
        $journal = $this->journalOf($payment, 'default');
        $this->assertJournalLines([
            [$this->bankB, 2_500_000, 0],
            [$this->bankA, 0, 2_500_000],
        ], $journal);
        $this->assertSame(1, Journal::query()->count());
        // Tanpa pihak, alokasi, maupun akun pendapatan, biaya, dan kurs.
        $this->assertSame(0, DB::table('general_ledgers')->where('journal_id', $journal->id)->whereNotNull('partyable_id')->count());
        $this->assertSame(0, DB::table('payment_allocations')->count());
        $this->assertSame(2, DB::table('general_ledgers')->where('journal_id', $journal->id)->count());
        $this->assertSame([$this->bankA->id, $this->bankB->id], [$payment->account_paid_from_id, $payment->account_paid_to_id], 'Kolom akun pilihan pengguna tidak diubah engine.');
    }

    public function test_a_transfer_posts_without_any_posting_profile_role_mapping(): void {
        DB::table('posting_profile_accounts')->delete();
        DB::table('posting_profile_rules')->delete();

        $payment = $this->approve($this->transfer(300));

        $this->assertJournalLines([[$this->bankB, 300, 0], [$this->bankA, 0, 300]], $this->journalOf($payment, 'default'));
    }

    #[DataProvider('switchPositions')]
    public function test_a_foreign_currency_transfer_books_both_sides_at_the_entry_rate_without_an_fx_difference(bool $settlement): void {
        Account::whereKey([$this->bankA->id, $this->bankB->id])->update(['currency_code' => 'USD']);
        if ($settlement) {
            $this->enableSettlement();
        }
        $payment = $this->approve($this->transfer(1000, ['currency_code' => 'USD', 'exchange_rate' => 15_800]));

        $journal = $this->journalOf($payment, 'default');
        $this->assertJournalLines([
            [$this->bankB, 15_800_000, 0, 1000],
            [$this->bankA, 0, 15_800_000, 1000],
        ], $journal);
        $rows = DB::table('general_ledgers')->where('journal_id', $journal->id)->get();
        $this->assertCount(2, $rows, 'Tidak ada baris selisih kurs: kedua sisi memakai kurs entri yang sama.');
        $this->assertSame(['USD', 'USD'], $rows->pluck('foreign_currency_code')->all());
        $this->assertSame([15800.0, 15800.0], $rows->map(fn (object $row): float => (float) $row->exchange_rate)->all());
    }

    public function test_the_foreign_transfer_is_rejected_when_the_rate_is_missing(): void {
        Account::whereKey([$this->bankA->id, $this->bankB->id])->update(['currency_code' => 'USD']);
        $payment = $this->transfer(1000, ['currency_code' => 'USD', 'exchange_rate' => 0]);

        try {
            app(PaymentEntryService::class)->onApproved($payment);
            $this->fail('Kurs kosong harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('exchange_rate', $exception->errors());
        }

        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_approving_again_does_not_post_a_second_journal(): void {
        $payment = $this->approve($this->transfer());

        $this->approve($payment);

        $this->assertSame(1, Journal::query()->count());
        $this->assertSame(2, DB::table('general_ledgers')->count());
    }

    public function test_cancel_voids_the_journal_and_leaves_no_active_ledger_lines(): void {
        $payment = $this->approve($this->transfer(750_000));
        $journal = $this->journalOf($payment, 'default');

        app(PaymentEntryService::class)->cancel($payment->fresh());

        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
        $this->assertSame(JournalStatus::Voided->value, (string) $journal->fresh()->status);
        $this->assertSame(0, DB::table('general_ledgers')->where('journal_id', $journal->id)->whereNull('deleted_at')->count());
    }

    public function test_a_waiting_transfer_can_be_canceled_without_a_journal(): void {
        $payment = $this->transfer(100, ['status' => [FormStatus::NEED_APPROVAL]]);

        app(PaymentEntryService::class)->cancel($payment);

        $this->assertContains(FormStatus::CANCELED, $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    /**
     * @return array<string, array{0: callable(self): array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidStoredTransfers(): array {
        return [
            'tanpa akun asal'     => [fn () => ['account_paid_from_id' => null], 'account_paid_from', 'transfer_account_required'],
            'tanpa akun tujuan'   => [fn () => ['account_paid_to_id' => null], 'account_paid_to', 'transfer_account_required'],
            'akun sama'           => [fn (self $t) => ['account_paid_to_id' => $t->bankA->id], 'account_paid_to', 'transfer_same_account'],
            'akun bukan kas/bank' => [fn (self $t) => ['account_paid_to_id' => $t->receivable->id], 'account_paid_to', 'transfer_account_not_cash_bank'],
            'sisa dokumen'        => [fn (self $t) => ['paymentable_type' => SalesInvoice::class, 'paymentable_id' => $t->makeUnpaidSalesInvoice(10)->id], 'payment_type', 'internal_transfer_party'],
            'sisa pihak'          => [fn (self $t) => ['partyable_type' => Customer::class, 'partyable_id' => $t->customerId], 'payment_type', 'internal_transfer_party'],
        ];
    }

    #[DataProvider('invalidStoredTransfers')]
    public function test_approval_re_validates_the_stored_transfer_and_rolls_back(callable $columns, string $field, string $key): void {
        $payment = $this->transfer(1000, $columns($this));

        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Transfer yang tidak sah harus ditolak saat disetujui.');
        } catch (ValidationException $exception) {
            $this->assertSame([trans("finances/paymentEntry.errors.{$key}")], $exception->errors()[$field]);
        }

        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_a_group_or_disabled_account_chosen_earlier_is_rejected_at_approval(): void {
        $payment = $this->transfer(1000);
        Account::whereKey($this->bankB->id)->update(['is_disabled' => true]);

        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Akun yang sudah nonaktif harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('account_paid_to', $exception->errors());
        }

        $this->assertSame(0, Journal::query()->count());
    }

    public function test_an_account_must_have_the_payment_currency_and_an_account_without_currency_counts_as_the_base_currency(): void {
        $usdBank = $this->makeAccount('1130', 'Bank USD', 'asset', 'debit', 'bank');
        Account::whereKey($usdBank->id)->update(['currency_code' => 'USD']);

        // Pembayaran IDR (dasar) ke akun USD tanpa jumlah diterima: ditolak (T-4a, lintas mata uang wajib jumlah diterima).
        $payment = $this->transfer(1000, ['account_paid_to_id' => $usdBank->id]);
        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Akun USD tanpa jumlah diterima harus ditolak.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('transfer_received_amount', $exception->errors());
        }

        // Pembayaran USD dari akun tanpa mata uang (= dasar IDR): ditolak, akun asal harus bermata uang pembayaran.
        $crossCurrency = $this->transfer(1000, ['account_paid_to_id' => $usdBank->id, 'currency_code' => 'USD', 'exchange_rate' => 15_000, 'account_paid_from_id' => $this->bankA->id]);
        try {
            app(PaymentEntryService::class)->onApproved($crossCurrency->fresh());
            $this->fail('Akun tanpa mata uang adalah mata uang dasar, bukan USD.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('account_paid_from', $exception->errors());
        }
        $this->assertSame(0, Journal::query()->count());

        // Dua akun USD: diterima.
        $usdSource = $this->makeAccount('1131', 'Bank USD 2', 'asset', 'debit', 'bank');
        Account::whereKey($usdSource->id)->update(['currency_code' => 'USD']);
        $matching = $this->transfer(1000, ['account_paid_to_id' => $usdBank->id, 'currency_code' => 'USD', 'exchange_rate' => 15_000, 'account_paid_from_id' => $usdSource->id]);
        $this->approve($matching);
        $this->assertSame(1, Journal::query()->count());
    }

    public function test_the_panel_preview_reports_invalid_transfer_accounts_with_a_plain_message(): void {
        $receivable = $this->makeAccount('1210', 'Piutang X', 'asset', 'debit', 'accounts_receivable');
        $source     = app(PaymentEntryPanelSource::class);

        foreach ([['account_paid_from_id' => null], ['account_paid_to_id' => $receivable->id]] as $override) {
            $payment = $this->transfer(1000, $override);
            try {
                $source->previewContext($payment->fresh());
                $this->fail('Pratinjau harus ditolak.');
            } catch (PanelPreviewUnavailableException $exception) {
                $this->assertStringNotContainsString('transfer_source', $exception->getMessage());
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_a_recorded_rate_override_is_not_kept_when_the_transfer_accounts_change(): void {
        $override = app(PaymentRateOverride::class);
        $existing = $this->transfer(1000, ['exchange_rate_override_by_id' => (string) $this->user->id]);
        $same     = ['payment_type' => 'internal_transfer', 'party_type' => null, 'partyable_id' => null, 'paymentable_id' => null, 'account_paid_from_id' => $existing->account_paid_from_id, 'account_paid_to_id' => $existing->account_paid_to_id, 'allocation_lines' => []];
        $resolved = ['exchange_rate' => 15_000, 'exchange_rate_date' => '2026-12-12'];
        $keeps    = new ReflectionMethod($override, 'keepsRecordedOverride');

        $existing->forceFill(['currency_code' => 'USD', 'exchange_rate' => 15_000, 'exchange_rate_source' => 'manual_input', 'exchange_rate_date' => '2026-12-12', 'exchange_rate_override_reason' => 'alasan'])->save();
        $this->assertTrue($keeps->invoke($override, $existing->fresh(), 'USD', $resolved, 'alasan', $same));
        $this->assertFalse($keeps->invoke($override, $existing->fresh(), 'USD', $resolved, 'alasan', [...$same, 'account_paid_to_id' => $this->bankA->id]));
    }

    public function test_a_hard_closed_period_rejects_the_approval_before_any_effect(): void {
        FiscalYear::initPermissions();
        FiscalPeriod::initPermissions();
        $periods = app(FiscalPeriodService::class);
        foreach (array_unique([now()->subDays(40)->year, now()->year]) as $year) {
            $periods->generateYear($year);
        }
        $this->switchPeriodEnforcement();
        $date = now()->subDays(35)->toDateString();
        $periods->resolve($periods->bookingDate($date))->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $payment = $this->transfer(1000, ['date' => $date]);

        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Periode hard close harus menolak persetujuan.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('date', $exception->errors());
        }

        $this->assertContains(FormStatus::DRAFT, $payment->fresh()->status);
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_the_journal_takes_the_branch_of_the_payment_and_a_user_outside_that_branch_cannot_approve(): void {
        $other   = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);
        $payment = $this->transfer(1000);
        $user    = User::factory()->create();
        $user->branches()->attach($other->id);
        $user->forceFill(['default_branch_id' => $other->id])->save();

        Auth::login($user);
        session(['currentBranch' => null]);
        try {
            app(PaymentEntryService::class)->onApproved($payment->fresh());
            $this->fail('Pengguna cabang lain tidak boleh menyetujui.');
        } catch (ValidationException|ModelNotFoundException $exception) {
            // Cakupan cabang model dapat menyembunyikan barisnya sama sekali (404) sebelum pemeriksaan cabang service.
            if ($exception instanceof ValidationException) {
                $this->assertSame(['payment_type' => [__('finances/paymentEntry.errors.branch_forbidden')]], $exception->errors());
            }
        }
        $this->assertSame(0, Journal::query()->count());

        Auth::login($this->user);
        session(['currentBranch' => null]);
        $this->approve($payment);
        $this->assertSame($this->branch->id, Journal::query()->sole()->branch_id);
    }

    public function test_the_account_panel_previews_and_records_both_accounts(): void {
        $payment = $this->transfer(1000);
        $source  = app(PaymentEntryPanelSource::class);

        $notes = app(PostingService::class)->previewAccounts($source->previewContext($payment->fresh()));
        $this->assertEqualsCanonicalizing(
            [['transfer_destination', $this->bankB->id], ['transfer_source', $this->bankA->id]],
            collect($notes->all())->map(fn ($note): array => [$note->role, $note->accountId])->all(),
        );

        $recorded = collect($source->recorded($payment->fresh()))->map(fn ($row): array => [$row->role, $row->accountId])->all();
        $this->assertEqualsCanonicalizing([['transfer_destination', $this->bankB->id], ['transfer_source', $this->bankA->id]], $recorded);
    }
}
