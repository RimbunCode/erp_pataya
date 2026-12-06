<?php

namespace Tests\Feature\Finances\Ledger;

use App\Models\Finances\Account;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentMethod;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Ledger\AccountBalanceProjector;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use App\Services\Finances\PaymentEntryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssertsAccountBalances;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 10.1/10.2: cermin `balance_amount` lewat jalur dokumen nyata dengan akun bersaldo normal kredit
 * (Payment Entry atas Purchase Invoice menyentuh Utang Usaha), dan perubahan saldo normal lewat `AccountController`
 * (transaksi + kunci `AccountTypeLock`, lalu penghitungan ulang cermin).
 */
class BalanceMirrorDocumentPathTest extends TestCase {
    use AssertsAccountBalances, BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    private Account $cash;
    private Account $payable;
    private Account $assetGroup;

    protected function setUp(): void {
        parent::setUp();

        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', function (?string $a, ?string $b): int {
            $left  = json_decode($a ?? '[]', true) ?? [];
            $right = json_decode($b ?? '[]', true) ?? [];

            return array_intersect($left, $right) !== [] ? 1 : 0;
        }, 2);

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PaymentMethod::class, PostingProfile::class]);
        $this->assetGroup = Account::create(['account_name' => 'Aset', 'account_number' => '1000', 'is_group' => true, 'root_type' => 'asset', 'report_type' => 'balance_sheet', 'balance_type' => 'debit']);
        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->payable    = $this->makeAccount('2100', 'Utang Usaha', 'liability', 'credit', 'accounts_payable');
        $this->enableEnginePosting(['payable' => $this->payable]);
    }

    private function mirror(Account $account): float {
        return (float) DB::table('accounts')->where('id', $account->id)->value('balance_amount');
    }

    private function payPurchase(): PaymentEntry {
        $invoice = $this->makeUnpaidPurchaseInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 400_000, $this->cash, $this->payable);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        return $payment->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionWithAccountPermission(): array {
        return [
            'permissions' => [Account::class => [0 => [[
                'model'       => Account::class, 'level' => 0, 'only_creator' => false,
                'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true],
            ]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updatePayload(Account $account, array $override = []): array {
        return [
            'id'             => $account->id,
            'account_name'   => $account->account_name,
            'account_number' => $account->account_number,
            'account_type'   => $account->account_type,
            'balance_type'   => $account->balance_type,
            'parent_account' => ['id' => $this->assetGroup->id],
            ...$override,
        ];
    }

    public function test_a_real_document_moves_a_credit_normal_account_in_its_own_direction_and_cancel_restores_it(): void {
        $payment = $this->payPurchase();

        // Utang Usaha (kredit-normal) didebit 400.000: saldo normalnya berkurang; Kas (debit-normal) dikredit.
        $this->assertEqualsWithDelta(-400_000, $this->mirror($this->payable), 0.01);
        $this->assertEqualsWithDelta(-400_000, $this->mirror($this->cash), 0.01);
        $this->assertMirrorMatchesLedger();

        app(PaymentEntryService::class)->cancel($payment);

        $this->assertEqualsWithDelta(0, $this->mirror($this->payable), 0.01);
        $this->assertEqualsWithDelta(0, $this->mirror($this->cash), 0.01);
        $this->assertMirrorMatchesLedger();
    }

    public function test_changing_balance_type_through_the_account_form_flips_the_mirror(): void {
        $this->payPurchase();

        $this->withSession($this->sessionWithAccountPermission())->withCookie('lang', 'en')->actingAs($this->user)
            ->put(route('accounts.update', $this->cash), $this->updatePayload($this->cash, ['balance_type' => 'credit']))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('credit', $this->cash->fresh()->balance_type);
        $this->assertEqualsWithDelta(400_000, $this->mirror($this->cash), 0.01);
        $this->assertMirrorMatchesLedger();
    }

    public function test_changing_balance_type_without_sending_account_type_also_flips_the_mirror(): void {
        $this->payPurchase();
        $payload = $this->updatePayload($this->cash, ['balance_type' => 'credit']);
        unset($payload['account_type']);

        $this->withSession($this->sessionWithAccountPermission())->withCookie('lang', 'en')->actingAs($this->user)
            ->put(route('accounts.update', $this->cash), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('credit', $this->cash->fresh()->balance_type);
        $this->assertEqualsWithDelta(400_000, $this->mirror($this->cash), 0.01);
        $this->assertMirrorMatchesLedger();
    }

    public function test_a_rejected_account_type_change_leaves_balance_type_and_mirror_untouched(): void {
        $this->payPurchase();

        $this->withSession($this->sessionWithAccountPermission())->withCookie('lang', 'en')->actingAs($this->user)
            ->put(route('accounts.update', $this->cash), $this->updatePayload($this->cash, ['account_type' => 'bank', 'balance_type' => 'credit']))
            ->assertSessionHasErrors('account_type');

        $this->assertSame('debit', $this->cash->fresh()->balance_type);
        $this->assertEqualsWithDelta(-400_000, $this->mirror($this->cash), 0.01);
    }

    public function test_balance_type_with_other_case_or_trailing_space_is_treated_as_credit_everywhere(): void {
        DB::table('accounts')->where('id', $this->payable->id)->update(['balance_type' => 'Credit']);
        $spaced = $this->makeAccount('2200', 'Utang Lain', 'liability', 'credit ', 'accounts_payable');
        $this->payPurchase();
        // Posting kedua ke akun bertanda "credit " lewat jurnal manual dua baris.
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::now(),
            lines: [
                new JournalLineDraft($this->cash->id, debit: 50),
                new JournalLineDraft($spaced->id, credit: 50),
            ],
        ));

        $this->assertEqualsWithDelta(-400_000, $this->mirror($this->payable), 0.01, "'Credit' ditandai kredit-normal oleh SQL cermin.");
        $this->assertEqualsWithDelta(50, $this->mirror($spaced), 0.01, "'credit ' ditandai kredit-normal oleh SQL cermin.");
        $this->assertMirrorMatchesLedger('PHP dan SQL sepakat.');

        $report = app(AccountBalanceProjector::class)->rebuild(dryRun: true);
        $this->assertSame(0, $report->mirrorDifferences);
        $this->artisan('finance:reconcile-balances')->assertSuccessful();

        // Mengubah 'Credit' menjadi 'credit' tidak membalik tanda, jadi cermin tidak berubah.
        Account::find($this->payable->id)->update(['balance_type' => 'credit']);
        $this->assertEqualsWithDelta(-400_000, $this->mirror($this->payable), 0.01);
    }

    public function test_refresh_after_a_balance_type_change_uses_the_ledger_not_a_stale_projection(): void {
        $this->payPurchase();
        DB::table('account_balances')->where('account_id', $this->cash->id)->update(['credit_total' => 999_999]);

        Account::find($this->cash->id)->update(['balance_type' => 'credit']);

        $this->assertEqualsWithDelta(400_000, $this->mirror($this->cash), 0.01, 'Dihitung dari ledger (400.000), bukan dari proyeksi yang basi.');
    }
}
