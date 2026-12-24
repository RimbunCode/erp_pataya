<?php

namespace Tests\Feature\Finances;

use App\Models\Core\Currency;
use App\Models\Finances\Account;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Database\Seeders\AccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 6.1 (Requirement 6.1; D-20): kategori arus kas diisi pengguna ber-izin ubah Akun, juga pada akun
 * yang sudah punya transaksi (form Akun terkunci), tidak pernah diisi otomatis, dan tidak diubah seeder.
 */
class AccountCashFlowCategoryTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Account $assetRoot;
    private Account $incomeRoot;
    private Account $bank;
    private Account $sales;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures();
        $this->assetRoot  = $this->account('1000', 'Aset', null, 'asset', 'balance_sheet', true);
        $this->incomeRoot = $this->account('4000', 'Pendapatan', null, 'income', 'profit_and_loss', true);
        $this->bank       = $this->account('1200', 'Bank', $this->assetRoot, 'asset', 'balance_sheet', false, 'bank');
        $this->sales      = $this->account('4100', 'Penjualan', $this->incomeRoot, 'income', 'profit_and_loss', false, 'income_account');
    }

    private function account(string $number, string $name, ?Account $parent, string $rootType, string $reportType, bool $group = false, ?string $accountType = null): Account {
        return Account::create([
            'account_name'   => $name,
            'account_number' => $number,
            'is_group'       => $group,
            'account_type'   => $accountType,
            'root_type'      => $rootType,
            'report_type'    => $reportType,
            'balance_type'   => $rootType === 'asset' ? 'debit' : 'credit',
            'parent_id'      => $parent?->id,
        ]);
    }

    /**
     * @param  array<string, bool>  $permissions
     */
    private function http(array $permissions = ['select' => true, 'read' => true, 'create' => true, 'write' => true], bool $onlyCreator = false): static {
        return $this
            ->withSession([
                'permissions' => [
                    Account::class => [0 => [['model' => Account::class, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => $permissions]]],
                ],
                'permissions_version' => '0|0|0|0',
                'currentBranch'       => null,
            ])
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed> isian form Akun
     */
    private function payload(string $number, Account $parent, array $overrides = []): array {
        return [
            'account_name'   => 'Akun Baru',
            'account_number' => $number,
            'parent_account' => ['id' => $parent->id],
            ...$overrides,
        ];
    }

    private function categorize(Account $account, array $data): TestResponse {
        return $this->http()->put(route('accounts.cashFlowCategory', $account), $data);
    }

    private function category(Account $account): ?string {
        return DB::table('accounts')->where('id', $account->id)->value('cash_flow_category');
    }

    private function postJournal(): void {
        app(JournalService::class)->post(new JournalDraft(
            CarbonImmutable::now(),
            [new JournalLineDraft($this->bank->id, debit: 100), new JournalLineDraft($this->sales->id, credit: 100)],
            branchId: $this->branch->id,
        ));
    }

    public function test_a_cash_or_bank_account_is_never_categorized_automatically(): void {
        $this->http()->post(route('accounts.store'), $this->payload('1210', $this->assetRoot, ['account_type' => 'cash']))
            ->assertSessionHasNoErrors();

        $this->assertNull(Account::where('account_number', '1210')->firstOrFail()->cash_flow_category);
        $this->assertNull($this->category($this->bank));
    }

    public function test_the_account_form_saves_the_category_chosen_by_the_user(): void {
        $this->http()->post(route('accounts.store'), $this->payload('1210', $this->assetRoot, ['account_type' => 'cash', 'cash_flow_category' => 'cash']))
            ->assertSessionHasNoErrors();
        $created = Account::where('account_number', '1210')->firstOrFail();
        $this->assertSame('cash', $created->cash_flow_category);

        $this->http()->put(route('accounts.update', $created), ['id' => $created->id, ...$this->payload('1210', $this->assetRoot, ['cash_flow_category' => 'operating'])])
            ->assertSessionHasNoErrors();
        $this->assertSame('operating', $this->category($created));

        // Isian yang tidak dikirim tidak mengubah apa pun.
        $this->http()->put(route('accounts.update', $created), ['id' => $created->id, ...$this->payload('1210', $this->assetRoot)])
            ->assertSessionHasNoErrors();
        $this->assertSame('operating', $this->category($created));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidCategories(): array {
        return [
            'nilai tidak dikenal' => ['kas'],
            'huruf besar'         => ['Cash'],
            'array'               => [['cash']],
            'angka'               => [1],
        ];
    }

    #[DataProvider('invalidCategories')]
    public function test_an_unknown_category_is_rejected_on_every_path(mixed $value): void {
        $this->categorize($this->bank, ['cash_flow_category' => $value])->assertSessionHasErrors('cash_flow_category');
        $this->http()->put(route('accounts.update', $this->bank), ['id' => $this->bank->id, ...$this->payload('1200', $this->assetRoot, ['cash_flow_category' => $value])])
            ->assertSessionHasErrors('cash_flow_category');
        $this->http()->post(route('accounts.store'), $this->payload('1299', $this->assetRoot, ['cash_flow_category' => $value]))
            ->assertSessionHasErrors('cash_flow_category');

        $this->assertNull($this->category($this->bank));
        $this->assertDatabaseMissing('accounts', ['account_number' => '1299']);
    }

    public function test_a_profit_and_loss_account_cannot_be_categorized(): void {
        $message = trans('finances/account.errors.cash_flow_category_balance_sheet_only', [], 'en');

        $this->categorize($this->sales, ['cash_flow_category' => 'non_cash_adjustment'])->assertSessionHasErrors(['cash_flow_category' => $message]);
        $this->http()->post(route('accounts.store'), $this->payload('4200', $this->incomeRoot, ['cash_flow_category' => 'operating']))
            ->assertSessionHasErrors(['cash_flow_category' => $message]);
        // Memindahkan akun neraca ke bawah induk laba rugi sambil membawa kategori juga ditolak.
        $this->http()->put(route('accounts.update', $this->bank), ['id' => $this->bank->id, ...$this->payload('1200', $this->incomeRoot, ['cash_flow_category' => 'cash'])])
            ->assertSessionHasErrors(['cash_flow_category' => $message]);

        $this->assertNull($this->category($this->sales));
        $this->assertSame($this->assetRoot->id, $this->bank->fresh()->parent_id);

        // Nilai lama yang terlanjur ada tetap dapat dikosongkan.
        DB::table('accounts')->where('id', $this->sales->id)->update(['cash_flow_category' => 'operating']);
        $this->categorize($this->sales, ['cash_flow_category' => null])->assertSessionHasNoErrors();
        $this->assertNull($this->category($this->sales));
    }

    public function test_an_account_with_ledger_lines_can_be_categorized_and_nothing_else_changes(): void {
        $this->postJournal();
        $before = (array) DB::table('accounts')->where('id', $this->bank->id)->first();

        $this->categorize($this->bank, [
            'cash_flow_category' => 'cash',
            'account_name'       => 'Nama Diganti',
            'account_type'       => 'receivable',
            'root_type'          => 'income',
            'is_disabled'        => true,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $after = (array) DB::table('accounts')->where('id', $this->bank->id)->first();
        $this->assertSame('cash', $after['cash_flow_category']);
        unset($before['cash_flow_category'], $after['cash_flow_category'], $before['updated_at'], $after['updated_at']);
        $this->assertSame($before, $after);
        // Perubahannya tercatat pada riwayat akun.
        $this->assertDatabaseHas('logs', ['loggable_type' => Account::class, 'loggable_id' => $this->bank->id, 'action' => 'updated']);

        $this->categorize($this->bank, ['cash_flow_category' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->category($this->bank));
    }

    public function test_the_category_field_is_required_on_its_own_path(): void {
        DB::table('accounts')->where('id', $this->bank->id)->update(['cash_flow_category' => 'cash']);

        $this->categorize($this->bank, [])->assertSessionHasErrors('cash_flow_category');

        $this->assertSame('cash', $this->category($this->bank));
    }

    public function test_categorizing_needs_write_permission_on_accounts(): void {
        $this->http(['select' => true, 'read' => true, 'create' => true])
            ->put(route('accounts.cashFlowCategory', $this->bank), ['cash_flow_category' => 'cash'])
            ->assertForbidden();

        $this->assertNull($this->category($this->bank));
    }

    public function test_creator_only_write_permission_does_not_reach_another_users_account(): void {
        $this->http(onlyCreator: true)
            ->put(route('accounts.cashFlowCategory', $this->bank), ['cash_flow_category' => 'cash'])
            ->assertForbidden();

        $this->assertNull($this->category($this->bank));
    }

    public function test_a_user_without_account_permission_is_refused(): void {
        $this->withSession(['permissions' => [], 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')
            ->actingAs($this->user)
            ->put(route('accounts.cashFlowCategory', $this->bank), ['cash_flow_category' => 'cash'])
            ->assertForbidden();

        $this->assertNull($this->category($this->bank));
    }

    public function test_the_account_seeder_only_fills_categories_while_none_is_set(): void {
        Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian rupiah']);
        DB::table('accounts')->delete();
        $this->seed(AccountSeeder::class);
        $this->assertSame('cash', DB::table('accounts')->where('account_number', '1221')->value('cash_flow_category'));
        $this->assertSame(0, DB::table('accounts')->where('report_type', 'balance_sheet')->where('is_group', false)->whereNull('cash_flow_category')->count());

        // Sesudah ada satu kategori, pilihan pengguna (termasuk yang sengaja dikosongkan) tidak diubah.
        DB::table('accounts')->update(['cash_flow_category' => null]);
        DB::table('accounts')->where('account_number', '1221')->update(['cash_flow_category' => 'operating']);
        $this->seed(AccountSeeder::class);

        $this->assertSame(['1221' => 'operating'], DB::table('accounts')->whereNotNull('cash_flow_category')->pluck('cash_flow_category', 'account_number')->all());
    }

    public function test_the_migration_can_be_rolled_back_and_reapplied_while_the_ledger_view_exists(): void {
        $migration = require database_path('migrations/2026_12_05_100001_add_cash_flow_category_to_accounts_table.php');
        $this->postJournal();

        $migration->down();
        $this->assertFalse(Schema::hasColumn('accounts', 'cash_flow_category'));
        $this->assertSame(2, DB::table('report_ledger_line_view')->count());

        $migration->up();
        $this->assertTrue(Schema::hasColumn('accounts', 'cash_flow_category'));
        $this->assertSame(2, DB::table('report_ledger_line_view')->count());
    }
}
