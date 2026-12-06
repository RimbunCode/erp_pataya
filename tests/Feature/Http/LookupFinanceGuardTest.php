<?php

namespace Tests\Feature\Http;

use App\Models\Core\Branch;
use App\Models\Finances\AccountBalance;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\JournalVoucher;
use App\Models\Finances\JournalVoucherItem;
use App\Models\Report\LedgerLineRow;
use App\Services\Core\BranchAccess;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Report\Finance\FinanceBranchScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Penyelarasan perbaikan keamanan (SEC-1, SEC-5, SEC-11) dengan kode Finance Engine: jurnal, saldo akun, dan baris
 * laporan pada endpoint lookup umum, serta aturan cabang laporan keuangan dan pelunasan.
 */
class LookupFinanceGuardTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Branch $ownBranch;
    private Branch $otherBranch;
    private string $ownJournal;
    private string $otherJournal;
    private string $unassignedJournal;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures();
        $this->withoutVite();

        $this->ownBranch   = Branch::create(['name' => 'Cabang Sendiri', 'code' => 'CS']);
        $this->otherBranch = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);

        // Pengguna biasa: hanya terdaftar di cabangnya sendiri.
        $this->user->branches()->sync([$this->ownBranch->id]);
        BranchScopeCache::forget();

        $this->ownJournal        = $this->insertJournal($this->ownBranch->id);
        $this->otherJournal      = $this->insertJournal($this->otherBranch->id);
        $this->unassignedJournal = $this->insertJournal(null);
    }

    private function insertJournal(?string $branchId): string {
        $id = (string) Str::ulid();
        DB::table('journals')->insert([
            'id'               => $id,
            'code'             => "JV-{$id}",
            'transaction_date' => now(),
            'branch_id'        => $branchId,
            'status'           => 'posted',
            'total_debit'      => 10,
            'total_credit'     => 10,
            'posted_at'        => now(),
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return $id;
    }

    /**
     * @param  array<class-string, list<string>>  $grants  model => daftar aksi
     */
    private function actingWith(array $grants, bool $onlyCreator = false, ?string $currentBranch = null): static {
        $permissions = [];
        foreach ($grants as $model => $actions) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => $onlyCreator, 'permissions' => array_fill_keys($actions, true)]]];
        }

        return $this->withSession([
            'permissions'         => $permissions,
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $currentBranch ?? $this->ownBranch->id,
        ])->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function journalLists(): array {
        return [
            'datatable'   => ['model.datatable', 'data.data'],
            'select data' => ['model.selectData', 'data.data'],
            'dropdown'    => ['model', 'data'],
        ];
    }

    #[DataProvider('journalLists')]
    public function test_journal_lookup_requires_select_and_follows_the_active_branch(string $route, string $path): void {
        $payload = ['model' => Journal::class];

        $this->actingWith([])->postJson(route($route), $payload)->assertForbidden();
        $this->actingWith([GeneralLedger::class => ['select', 'read']])->postJson(route($route), $payload)->assertForbidden();

        $response = $this->actingWith([Journal::class => ['select', 'read']])->postJson(route($route), $payload)->assertOk();

        $this->assertEqualsCanonicalizing([$this->ownJournal, $this->unassignedJournal], array_column($response->json($path), 'id'));
    }

    public function test_journal_loaded_through_a_ledger_relation_needs_journal_select(): void {
        session(['currentBranch' => $this->ownBranch->id]);
        LookupGuard::activate(request());
        $load = fn () => Journal::query()->pluck('id')->all();

        $this->app->instance(PermissionChecker::class, new PermissionChecker([]));
        $this->assertSame([], $load());
        $this->assertSame([], (new GeneralLedger(['journal_id' => $this->ownJournal]))->journal()->pluck('id')->all());
    }

    public function test_journal_of_another_branch_cannot_be_opened_or_reversed(): void {
        $grants = [Journal::class => ['select', 'read', 'reverse']];

        $this->actingWith($grants)->get(route('journals.show', $this->otherJournal))->assertNotFound();
        $this->actingWith($grants)->post(route('journals.reverse', $this->otherJournal))->assertNotFound();
        // Juga dengan isian yang gagal batas tanggal: pesan galatnya memuat tanggal jurnal asal.
        $this->actingWith($grants)->post(route('journals.reverse', $this->otherJournal), ['reason' => 'x', 'date' => '2000-01-01'])->assertNotFound();
        $this->assertSame(3, DB::table('journals')->count());
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function journalVoucherModels(): array {
        return [
            'voucher'      => [JournalVoucher::class],
            'voucher item' => [JournalVoucherItem::class],
        ];
    }

    /**
     * Baris jurnal manual tidak boleh terbaca lewat dropdown, `id`, atau SelectModel tanpa izin Journal Voucher.
     *
     * @param  class-string  $model
     */
    #[DataProvider('journalVoucherModels')]
    public function test_journal_voucher_lookup_requires_voucher_select(string $model): void {
        foreach ([[], ['id' => (string) Str::ulid(), 'with' => ['items', 'items.account']], ['cacheMode' => true]] as $extra) {
            $this->actingWith([GeneralLedger::class => ['select', 'read']])->postJson(route('model'), ['model' => $model, ...$extra])->assertForbidden();
        }
        $this->actingWith([])->postJson(route('model.selectData'), ['model' => $model])->assertForbidden();
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function aggregateModels(): array {
        return [
            'account balance' => [AccountBalance::class],
            'ledger line row' => [LedgerLineRow::class],
        ];
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('aggregateModels')]
    public function test_ledger_aggregates_reject_missing_and_only_creator_permission(string $model): void {
        $payload = ['model' => $model, 'cacheMode' => true];

        $this->actingWith([])->postJson(route('model'), $payload)->assertForbidden();
        $this->actingWith([GeneralLedger::class => ['select', 'read']], onlyCreator: true)->postJson(route('model'), $payload)->assertForbidden();
    }

    public function test_account_balances_are_limited_to_the_active_branch(): void {
        $account = $this->makeAccount('1101', 'Kas');
        $ids     = [];
        foreach (['own' => $this->ownBranch->id, 'other' => $this->otherBranch->id] as $key => $branchId) {
            $ids[$key] = (string) Str::ulid();
            DB::table('account_balances')->insert([
                'id'          => $ids[$key],
                'account_id'  => $account->id,
                'branch_id'   => $branchId,
                'balance_key' => $key,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        }

        // `AccountBalance` tidak punya `templateLink`, jadi yang diuji scope penjaganya (juga berlaku bila termuat
        // lewat relasi di dalam request lookup).
        $this->actingAs($this->user);
        session(['currentBranch' => $this->ownBranch->id]);
        LookupGuard::activate(request());
        $load = fn () => AccountBalance::query()->pluck('id')->all();

        $this->app->instance(PermissionChecker::class, new PermissionChecker([]));
        $this->assertSame([], $load());

        $this->app->instance(PermissionChecker::class, new PermissionChecker([
            GeneralLedger::class => [0 => [['model' => GeneralLedger::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true]]]],
        ]));
        $this->assertSame([$ids['own']], $load());
    }

    /** SEC-11: alamat utama pelanggan/pemasok bukan cabang utama, juga bagi laporan keuangan dan pelunasan. */
    public function test_customer_main_address_never_grants_all_branches_in_finance(): void {
        $address = Branch::create([
            'name'            => 'Alamat Pelanggan',
            'code'            => 'AP',
            'is_main_branch'  => true,
            'branchable_type' => 'App\\Models\\Sales\\Customer',
            'branchable_id'   => (string) Str::ulid(),
        ]);
        $this->user->branches()->sync([$address->id]);
        BranchScopeCache::forget();
        $this->actingAs($this->user);
        session(['currentBranch' => $address->id]);

        $this->assertSame($address->id, app(FinanceBranchScope::class)->resolve(null));
        // Cache status "pengguna cabang utama" yang dipakai bersama listing tidak boleh tercemar.
        $this->assertFalse(BranchAccess::isMainBranchUser($this->user));
        $this->assertSame([$address->id], app(FinanceBranchAccess::class)->allowedBranchIds());
    }

    /** Cadangan otomatis SEC-9 dipakai listing, tetapi bukan pilihan pengguna bagi aturan finance (U-10-7, U-5-2). */
    public function test_an_automatic_branch_is_not_a_finance_choice_until_the_user_switches(): void {
        $this->actingAs($this->user);
        BranchAccess::activate(session()->driver(), $this->user);

        $this->assertSame($this->ownBranch->id, session('currentBranch'));
        $this->assertSame([], app(FinanceBranchAccess::class)->allowedBranchIds());
        $this->assertNull(BranchAccess::chosenBranch($this->user));

        $this->withSession(['permissions' => [], 'permissions_version' => '0|0|0|0'])
            ->withCookie('lang', 'en')->put(route('branch.switch', $this->ownBranch->id))->assertRedirect();

        $this->assertSame([$this->ownBranch->id], app(FinanceBranchAccess::class)->allowedBranchIds());
        $this->assertSame($this->ownBranch->id, app(FinanceBranchScope::class)->resolve(null));
    }

    public function test_an_owned_default_branch_counts_as_a_finance_choice(): void {
        $this->user->forceFill(['default_branch_id' => $this->ownBranch->id])->save();
        $this->actingAs($this->user);
        BranchAccess::activate(session()->driver(), $this->user, $this->otherBranch->id);

        $this->assertSame([$this->ownBranch->id], app(FinanceBranchAccess::class)->allowedBranchIds());
    }

    /** SEC-5: cabang aktif utama yang bukan milik pengguna tidak membuka apa pun. */
    public function test_company_main_branch_not_owned_is_rejected_by_finance_rules(): void {
        $this->actingAs($this->user);
        session(['currentBranch' => $this->branch->id]);

        $this->assertSame([], app(FinanceBranchAccess::class)->allowedBranchIds());

        $this->expectException(HttpException::class);
        app(FinanceBranchScope::class)->resolve(null);
    }
}
