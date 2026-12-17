<?php

namespace Tests\Feature\Finances;

use App\Models\Finances\Account;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentMethod;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 10 (temuan verifikasi browser 17 Desember 2026): halaman detail Payment Entry tidak boleh
 * memuat relasi secara lazy, dan akun tujuan/asal tidak boleh dimuat lewat dua query akun yang sama (pola yang
 * ditandai detektor N+1 sebagai `PaymentEntry->Account`).
 */
class PaymentEntryShowQueriesTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    private Account $cash;
    private Account $receivable;

    protected function setUp(): void {
        parent::setUp();

        // SQLite uji tidak punya json_overlaps (fungsi MySQL) yang dipakai controller; pola PaymentEntryHttpTest.
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', function (?string $a, ?string $b): int {
            $left  = json_decode($a ?? '[]', true) ?? [];
            $right = json_decode($b ?? '[]', true) ?? [];

            return array_intersect($left, $right) !== [] ? 1 : 0;
        }, 2);

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentSchedule::class, PaymentEntry::class, PaymentMethod::class, PostingProfile::class]);
        $this->cash       = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $this->receivable = $this->makeAccount('1200', 'Piutang Usaha', 'asset', 'debit', 'accounts_receivable');
        $this->enableEnginePosting(['receivable' => $this->receivable]);
    }

    protected function tearDown(): void {
        Model::preventLazyLoading(false);
        Model::handleLazyLoadingViolationUsing(null);

        parent::tearDown();
    }

    private function http(): static {
        $permissions = [PaymentEntry::class => [0 => [[
            'model'       => PaymentEntry::class, 'level' => 0, 'only_creator' => false,
            'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'delete' => true, 'cancel' => true, 'submit' => true],
        ]]]];

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    private function approvedPayment(): PaymentEntry {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 500_000, $this->receivable, $this->cash);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        return $payment->fresh();
    }

    public function test_show_loads_no_relation_lazily(): void {
        $payment = $this->approvedPayment();

        $violations = [];
        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(function (Model $model, string $relation) use (&$violations): void {
            $violations[] = $model::class . '::' . $relation;
        });

        $this->http()->get(route('paymentEntries.show', $payment))->assertOk();

        $this->assertSame([], $violations);
    }

    public function test_show_reads_the_accounts_in_a_single_query(): void {
        $payment = $this->approvedPayment();

        $accountQueries = [];
        DB::listen(function ($query) use (&$accountQueries): void {
            if (preg_match('/from "accounts"/i', $query->sql) === 1 && str_contains($query->sql, 'in (')) {
                $accountQueries[] = $query->sql;
            }
        });

        $this->http()->get(route('paymentEntries.show', $payment))->assertOk();

        $this->assertLessThanOrEqual(1, \count($accountQueries), implode("\n", $accountQueries));
    }
}
