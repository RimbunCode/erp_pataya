<?php

namespace Tests\Feature\Finances;

use App\Events\Core\AuditableModelSaved;
use App\Models\Core\Dashboard;
use App\Models\Core\NumberCard;
use App\Models\DashboardWidget;
use App\Models\Finances\Account;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentMethod;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentEntryService;
use Database\Seeders\DeskSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 10.1, keputusan U-5-48 (6 Desember 2026): `accounts.balance_amount` adalah cermin internal saldo
 * buku besar dan tidak boleh terkirim ke klien: tidak lewat relasi akun pada halaman dokumen lain, tidak lewat daftar
 * atau tampilan Akun, tidak lewat kartu dasbor, dan tidak masuk log audit baru.
 */
class AccountBalanceMirrorHiddenTest extends TestCase {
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

    /**
     * @param  list<class-string>  $models
     * @return array<string, mixed>
     */
    private function sessionFor(array $models): array {
        $permissions = [];
        foreach ($models as $model) {
            $permissions[$model] = [0 => [[
                'model'       => $model, 'level' => 0, 'only_creator' => false,
                'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'delete' => true, 'cancel' => true, 'submit' => true],
            ]]];
        }

        return ['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null];
    }

    private function http(string ...$models): static {
        return $this->withSession($this->sessionFor($models))->withCookie('lang', 'en')->actingAs($this->user);
    }

    private function postSomething(): PaymentEntry {
        $invoice = $this->makeUnpaidSalesInvoice(1_000_000);
        $payment = $this->makePaymentEntry($invoice, 500_000, $this->receivable, $this->cash);
        app(PaymentEntryService::class)->onApproved($payment->fresh());

        // Kontrol: cermin benar-benar terisi, jadi ketiadaan di payload bermakna.
        $this->assertGreaterThan(0, (float) DB::table('accounts')->where('id', $this->cash->id)->value('balance_amount'));

        return $payment->fresh();
    }

    public function test_the_mirror_stays_readable_internally_but_is_left_out_of_serialization(): void {
        $this->postSomething();

        $account = Account::find($this->cash->id);

        $this->assertGreaterThan(0, $account->balance_amount);
        $this->assertArrayNotHasKey('balance_amount', $account->toArray());
        $this->assertStringNotContainsString('balance_amount', $account->toJson());
        $this->assertArrayHasKey('balance_amount', $account->makeVisible('balance_amount')->toArray());
    }

    public function test_payment_entry_show_does_not_carry_the_ledger_balance_of_its_accounts(): void {
        $payment = $this->postSomething();

        $this->http(PaymentEntry::class)->get(route('paymentEntries.show', $payment))
            ->assertOk()
            ->assertInertia(fn ($page) => $this->assertStringNotContainsString('balance_amount', json_encode($page->toArray()['props'])));
    }

    public function test_account_list_and_show_do_not_carry_the_ledger_balance(): void {
        $this->postSomething();

        $this->http(Account::class)->get(route('accounts.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $this->assertStringNotContainsString('balance_amount', json_encode($page->toArray()['props'])));

        $this->http(Account::class)->get(route('accounts.show', $this->cash))
            ->assertOk()
            ->assertInertia(fn ($page) => $this->assertStringNotContainsString('balance_amount', json_encode($page->toArray()['props'])));

        $names = array_map(fn ($column) => \is_array($column) ? ($column['name'] ?? null) : $column, Account::getColumns(1, true));
        $this->assertNotEmpty($names);
        $this->assertNotContains('balance_amount', $names, 'Kolom daftar/filter "Jumlah Saldo" tidak lagi tersedia.');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function quickList(array $body): TestResponse {
        return $this->http(Account::class)->withHeader('Accept', 'application/json')
            ->post(route('dashboard.quickList'), ['model' => Account::class, 'limit' => 20, ...$body]);
    }

    public function test_quick_list_does_not_return_the_mirror_column_but_still_returns_normal_columns(): void {
        $this->postSomething();

        $rows = $this->quickList(['columns' => ['account_name', 'balance_amount']])->assertOk()->json('data');

        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertEqualsCanonicalizing(['id', 'account_name'], array_keys($row));
        }
        $this->assertStringNotContainsString('balance_amount', json_encode($rows));
    }

    public function test_quick_list_ignores_sort_and_filter_on_the_mirror_column(): void {
        $this->postSomething();
        $total = Account::query()->count();

        DB::enableQueryLog();
        $response = $this->quickList([
            'columns' => ['account_name'],
            'sort_by' => 'balance_amount',
            'filters' => [['balance_amount', '>', 999_999_999_999]],
        ])->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
        DB::disableQueryLog();

        $this->assertSame($total, $response->json('total'), 'Filter atas kolom tersembunyi diabaikan.');
        $this->assertStringNotContainsString('balance_amount', $queries, 'Kolom tersembunyi tidak ikut urut atau saring di SQL.');
    }

    public function test_quick_list_still_filters_and_sorts_on_normal_columns(): void {
        $this->postSomething();

        $response = $this->quickList([
            'columns' => ['account_number'],
            'sort_by' => 'account_number',
            'filters' => [['account_number', '=', '1100']],
        ])->assertOk();

        $this->assertSame(1, $response->json('total'));
        $this->assertSame('1100', $response->json('data.0.account_number'));
    }

    public function test_the_dashboard_seeder_no_longer_creates_the_total_balance_card(): void {
        (new DeskSeeder)->run();

        $this->assertSame(0, NumberCard::query()->where('label', 'Total Saldo Account')->count());
        $this->assertSame(0, NumberCard::query()->where('aggregate_function_based_on', 'balance_amount')->count());
    }

    public function test_a_number_card_over_accounts_cannot_filter_on_the_mirror(): void {
        $this->postSomething();
        $card = NumberCard::create([
            'label'       => 'Jumlah Akun', 'source_type' => 'document_type', 'function' => 'count',
            'model_class' => Account::class, 'is_shared_all' => true, 'show_percentage_stats' => false,
        ]);
        $unfiltered = Account::query()->count();

        $filtered = $this->http(Account::class, NumberCard::class)->withHeader('Accept', 'application/json')->withHeader('X-Inertia', 'true')->post(route('numberCards.getValue', $card), [
            'filters' => ['root' => ['k' => 'and', 'c' => ['f0' => ['k' => 'balance_amount', 'o' => '>', 'v' => 999_999_999_999]]]],
        ]);

        $filtered->assertOk();
        $this->assertSame((float) $unfiltered, (float) $filtered->json('value'), 'Filter atas balance_amount diabaikan, bukan dipakai untuk menebak saldo.');
    }

    public function test_a_stored_number_card_summing_the_mirror_returns_zero_instead_of_the_balance(): void {
        $this->postSomething();
        $card = NumberCard::create([
            'label'       => 'Kartu Lama', 'source_type' => 'document_type', 'function' => 'sum', 'aggregate_function_based_on' => 'balance_amount',
            'model_class' => Account::class, 'is_shared_all' => true, 'show_percentage_stats' => false,
        ]);

        $response = $this->http(Account::class, NumberCard::class)->withHeader('Accept', 'application/json')->post(route('numberCards.getValue', $card), []);

        $response->assertOk();
        $this->assertSame(0.0, (float) $response->json('value'));
    }

    public function test_new_audit_log_entries_do_not_carry_the_mirror(): void {
        $this->postSomething();
        Event::fake([AuditableModelSaved::class]);

        Account::find($this->cash->id)->fillForUpdate(['account_name' => 'Kas Besar']);

        Event::assertDispatched(AuditableModelSaved::class, function (AuditableModelSaved $event): bool {
            $this->assertArrayNotHasKey('balance_amount', $event->dataBefore);
            $this->assertArrayNotHasKey('balance_amount', $event->dataAfter);
            $this->assertSame('Kas Besar', $event->dataAfter['account_name']);

            return true;
        });
    }

    public function test_the_cleanup_migration_removes_only_the_exact_card_with_its_widgets_and_assignments_and_is_idempotent(): void {
        $exact = NumberCard::create(['label' => 'Total Saldo Account', 'function' => 'sum', 'aggregate_function_based_on' => 'balance_amount', 'model_class' => Account::class, 'is_shared_all' => true]);
        $other = NumberCard::create(['label' => 'Total Saldo Account', 'function' => 'sum', 'aggregate_function_based_on' => 'tax_rate', 'model_class' => Account::class, 'is_shared_all' => true]);
        $same  = NumberCard::create(['label' => 'Jumlah Akun', 'function' => 'count', 'model_class' => Account::class, 'is_shared_all' => true]);

        $dashboard = Dashboard::create(['title' => 'Uji Dasbor', 'created_by_id' => $this->user->id]);
        $widgetOf  = fn (NumberCard $card, int $order) => DashboardWidget::create([
            'dashboard_id' => $dashboard->id, 'type' => 'card', 'number_card_id' => $card->id, 'order' => $order, 'width' => 3, 'is_visible' => true,
        ]);
        $exactWidget = $widgetOf($exact, 1);
        $otherWidget = $widgetOf($other, 2);
        $sameWidget  = $widgetOf($same, 3);
        foreach ([$exact, $other] as $card) {
            DB::table('number_card_assignables')->insert([
                'id'            => strtolower((string) Str::ulid()), 'number_card_id' => $card->id, 'assignable_type' => 'user',
                'assignable_id' => strtolower((string) Str::ulid()), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $migration = require base_path('database/migrations/2026_12_06_100002_remove_total_saldo_account_number_card.php');
        $migration->up();
        $migration->up();

        $this->assertNull(DB::table('number_cards')->where('id', $exact->id)->first());
        $this->assertNull(DB::table('dashboard_widgets')->where('id', $exactWidget->id)->first(), 'Widget yang menunjuk kartu itu ikut dihapus.');
        $this->assertSame(0, DB::table('number_card_assignables')->where('number_card_id', $exact->id)->count());

        $this->assertNotNull(DB::table('number_cards')->where('id', $other->id)->first(), 'Kartu lain dengan nama sama tetapi kolom berbeda tidak dihapus.');
        $this->assertNotNull(DB::table('dashboard_widgets')->where('id', $otherWidget->id)->first());
        $this->assertSame(1, DB::table('number_card_assignables')->where('number_card_id', $other->id)->count());
        $this->assertNotNull(DB::table('number_cards')->where('id', $same->id)->first());
        $this->assertNotNull(DB::table('dashboard_widgets')->where('id', $sameWidget->id)->first());
    }
}
