<?php

namespace Tests\Feature\Http;

use App\Enums\DeskType;
use App\Models\Core\Branch;
use App\Models\Core\Desk;
use App\Models\Core\Log;
use App\Models\Finances\Account;
use App\Models\Finances\GeneralLedger;
use App\Models\Inventory\StockEntry;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Perbaikan keamanan 5 Desember 2026: endpoint lookup umum (`model`, `model.selectData`, `model.datatable`) wajib
 * memeriksa izin `select` General Ledger dan membatasi barisnya per cabang aktif.
 */
class LookupLedgerAccessTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Account $account;
    private Branch $mainBranch;
    private Branch $otherBranch;
    private GeneralLedger $ownRow;
    private GeneralLedger $otherRow;
    private GeneralLedger $unassignedRow;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([StockEntry::class]);
        $this->useUnaffiliatedUser();
        // Yang diuji aturan lookup: baris GL tanpa jurnal (dan tanpa cabang) sudah cukup.
        $this->allowLegacyLedgerRows();
        $this->withoutVite();

        // `$this->branch` (MB) adalah cabang biasa; HQ cabang utama; CL cabang lain.
        $this->mainBranch  = Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true]);
        $this->otherBranch = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);

        $this->account = $this->makeAccount('1101', 'Kas');
        $against       = $this->makeAccount('4101', 'Penjualan', 'income', 'credit');

        $this->ownRow        = $this->makeRow($against, $this->branch->id, 111);
        $this->otherRow      = $this->makeRow($against, $this->otherBranch->id, 222);
        $this->unassignedRow = $this->makeRow($against, null, 333);
        $this->joinBranch($this->branch);
    }

    /** SEC-5: cabang aktif hanya sah bila terdaftar di `user_branch`. */
    private function joinBranch(Branch $branch): void {
        $this->user->branches()->attach($branch->id);
        BranchScopeCache::forget();
    }

    private function makeRow(Account $against, ?string $branchId, float $debit): GeneralLedger {
        return GeneralLedger::create([
            'referenceable_type' => StockEntry::class,
            'referenceable_id'   => (string) Str::ulid(),
            'account_id'         => $this->account->id,
            'against_account_id' => $against->id,
            'branch_id'          => $branchId,
            'debit'              => $debit,
            'credit'             => 0,
            'transaction_date'   => now(),
        ]);
    }

    /**
     * @param  array<class-string, list<string>>  $grants  model => daftar aksi
     */
    private function actingWith(array $grants, ?string $currentBranch = null): static {
        $permissions = [];
        foreach ($grants as $model => $actions) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($actions, true)]]];
        }

        // Objek rute memegang controller yang sama selama satu tes; pada produksi tiap request membuat controller baru, jadi
        // pemeriksaan di konstruktornya harus dijalankan ulang untuk tiap request tes.
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }

        return $this->withSession([
            'permissions'         => $permissions,
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $currentBranch ?? $this->branch->id,
        ])->withCredentials()->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    private function withLedgerSelect(?string $currentBranch = null): static {
        return $this->actingWith([GeneralLedger::class => ['select', 'read']], $currentBranch);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function directCalls(): array {
        return [
            'datatable'                  => ['model.datatable', ['model' => GeneralLedger::class]],
            'select data'                => ['model.selectData', ['model' => GeneralLedger::class]],
            'dropdown'                   => ['model', ['model' => GeneralLedger::class]],
            'dropdown cache mode'        => ['model', ['model' => GeneralLedger::class, 'cacheMode' => true]],
            'select data with slashes'   => ['model.selectData', ['model' => 'App/Models/Finances/GeneralLedger']],
            'datatable leading slash'    => ['model.datatable', ['model' => '\\' . GeneralLedger::class]],
            'dropdown leading backslash' => ['model', ['model' => '\\' . GeneralLedger::class]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('directCalls')]
    public function test_user_without_permission_cannot_request_the_ledger(string $route, array $payload): void {
        $this->actingWith([])->postJson(route($route), $payload)->assertForbidden();
        $this->actingWith([GeneralLedger::class => ['read', 'export', 'print']])->postJson(route($route), $payload)->assertForbidden();
        $this->actingWith([Account::class => ['select', 'read']])->postJson(route($route), $payload)->assertForbidden();
    }

    public function test_user_without_permission_cannot_read_a_ledger_row_by_id(): void {
        $this->actingWith([])->postJson(route('model'), ['model' => GeneralLedger::class, 'id' => $this->ownRow->id])->assertForbidden();
        $this->actingWith([])->postJson(route('model.datatable'), ['model' => GeneralLedger::class, 'id' => $this->ownRow->id])->assertForbidden();
    }

    /**
     * `Account::generalLedgerEntries` tidak dideklarasikan di `configColumns`, jadi tidak bisa diminta dari request
     * sama sekali, dengan atau tanpa izin buku besar.
     */
    public function test_ledger_relation_of_an_account_cannot_be_requested(): void {
        foreach ([[], [GeneralLedger::class => ['select']]] as $grants) {
            $this->actingWith($grants)->postJson(route('model.selectData'), ['model' => Account::class, 'select' => 'generalLedgerEntries'])
                ->assertStatus(422);

            foreach ([['id' => $this->account->id], []] as $extra) {
                $response = $this->actingWith($grants)->postJson(route('model'), ['model' => Account::class, 'with' => ['generalLedgerEntries'], ...$extra])
                    ->assertOk();
                $this->assertStringNotContainsString('general_ledger_entries', (string) $response->getContent());
            }
        }
    }

    /**
     * Lapis kedua: relasi ke buku besar yang dimuat di dalam request lookup tetap melewati scope penjaga.
     */
    public function test_ledger_scope_also_covers_relation_loading(): void {
        session(['currentBranch' => $this->branch->id]);
        LookupGuard::activate(request());
        $load = fn () => Account::query()->with('generalLedgerEntries')->findOrFail($this->account->id)->generalLedgerEntries->pluck('id')->all();

        $this->app->instance(PermissionChecker::class, new PermissionChecker([]));
        $this->assertSame([], $load());

        $this->app->instance(PermissionChecker::class, new PermissionChecker([
            GeneralLedger::class => [0 => [['model' => GeneralLedger::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true]]]],
        ]));
        $this->assertEqualsCanonicalizing([$this->ownRow->id, $this->unassignedRow->id], $load());
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function listCalls(): array {
        return [
            'datatable'           => ['model.datatable', ['model' => GeneralLedger::class], 'data.data'],
            'select data'         => ['model.selectData', ['model' => GeneralLedger::class], 'data.data'],
            'dropdown'            => ['model', ['model' => GeneralLedger::class], 'data'],
            'dropdown cache mode' => ['model', ['model' => GeneralLedger::class, 'cacheMode' => true], 'data'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('listCalls')]
    public function test_non_main_branch_sees_own_and_unassigned_rows_only(string $route, array $payload, string $path): void {
        $response = $this->withLedgerSelect()->postJson(route($route), $payload)->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->ownRow->id, $this->unassignedRow->id],
            array_column($response->json($path), 'id'),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('listCalls')]
    public function test_main_branch_sees_every_row(string $route, array $payload, string $path): void {
        $this->joinBranch($this->mainBranch);

        $response = $this->withLedgerSelect($this->mainBranch->id)->postJson(route($route), $payload)->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->ownRow->id, $this->otherRow->id, $this->unassignedRow->id],
            array_column($response->json($path), 'id'),
        );
    }

    public function test_row_of_another_branch_cannot_be_read_by_id(): void {
        $this->assertNull($this->withLedgerSelect()
            ->postJson(route('model'), ['model' => GeneralLedger::class, 'id' => $this->otherRow->id])
            ->assertOk()->json('id'));
        $this->assertNull($this->withLedgerSelect()
            ->postJson(route('model.datatable'), ['model' => GeneralLedger::class, 'id' => $this->otherRow->id])
            ->assertOk()->json('data'));

        $this->withLedgerSelect()
            ->postJson(route('model'), ['model' => GeneralLedger::class, 'id' => $this->ownRow->id])
            ->assertOk()->assertJsonPath('id', $this->ownRow->id);
    }

    public function test_ledger_page_applies_the_same_branch_rule(): void {
        $this->actingWith([GeneralLedger::class => ['select', 'read']])
            ->withHeaders(['X-Requested-With' => ''])
            ->get(route('generalLedgers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('data.total', 2));
    }

    public function test_ledger_show_page_hides_rows_of_another_branch(): void {
        $this->withLedgerSelect()->get(route('generalLedgers.show', $this->otherRow))->assertNotFound();
        $this->withLedgerSelect()->get(route('generalLedgers.show', $this->ownRow))->assertOk();
        $this->withLedgerSelect()->get(route('generalLedgers.show', $this->unassignedRow))->assertOk();
        // Memilih cabang utama lewat sesi saja tidak cukup: pengguna harus terafiliasi.
        $this->withLedgerSelect($this->mainBranch->id)->get(route('generalLedgers.show', $this->otherRow))->assertNotFound();
        $this->joinBranch($this->mainBranch);
        $this->withLedgerSelect($this->mainBranch->id)->get(route('generalLedgers.show', $this->otherRow))->assertOk();
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}> metode HTTP, nama route per-record selain `show`, dan
     *                                                             apakah route memuat parameter `{id}` tambahan
     */
    public static function recordRoutes(): array {
        return [
            'update'          => ['put', 'generalLedgers.update', false],
            'destroy'         => ['delete', 'generalLedgers.destroy', false],
            'add comment'     => ['post', 'generalLedgers.addComment', false],
            'edit comment'    => ['put', 'generalLedgers.editComment', true],
            'remove comment'  => ['delete', 'generalLedgers.removeComment', true],
            'add tag'         => ['post', 'generalLedgers.addTag', false],
            'remove tag'      => ['delete', 'generalLedgers.removeTag', true],
            'add file'        => ['post', 'generalLedgers.addFile', false],
            'remove file'     => ['delete', 'generalLedgers.removeFile', true],
            'add assignee'    => ['post', 'generalLedgers.addAssignee', false],
            'remove assignee' => ['delete', 'generalLedgers.removeAssignee', true],
        ];
    }

    /**
     * Route per-record selain `show` memakai batas cabang yang sama: baris cabang lain dijawab 404 seperti baris yang
     * tidak ada, sebelum validasi isian dan sebelum apa pun berubah.
     */
    #[DataProvider('recordRoutes')]
    public function test_record_routes_answer_not_found_for_rows_of_another_branch(string $method, string $route, bool $hasChildId): void {
        $grants = [GeneralLedger::class => ['select', 'read', 'write', 'delete']];
        $target = $hasChildId ? ['generalLedger' => $this->otherRow, 'id' => (string) Str::ulid()] : $this->otherRow;

        $logs = Log::query()->count();

        // Cabang terpilih cabang utama yang bukan milik pengguna: pengikatan route sendiri tidak menyaring, jadi 404 ini
        // berasal dari penjaga cabang pada controller.
        $this->actingWith($grants, $this->mainBranch->id)->{$method}(route($route, $target))->assertNotFound();
        $this->actingWith($grants)->{$method}(route($route, $target))->assertNotFound();
        $this->assertNotNull(GeneralLedger::query()->find($this->otherRow->id));
        $this->assertSame($logs, Log::query()->count());
    }

    public function test_record_routes_still_work_for_own_unassigned_and_main_branch_rows(): void {
        $payload = ['comment' => 'catatan uji'];
        $grants  = [GeneralLedger::class => ['select', 'read']];
        $logs    = Log::query()->count();

        $this->actingWith($grants)->post(route('generalLedgers.addComment', $this->ownRow), $payload)->assertRedirect();
        $this->actingWith($grants)->post(route('generalLedgers.addComment', $this->unassignedRow), $payload)->assertRedirect();
        $this->actingWith($grants)->post(route('generalLedgers.addComment', $this->otherRow), $payload)->assertNotFound();

        $this->joinBranch($this->mainBranch);
        $this->actingWith($grants, $this->mainBranch->id)->post(route('generalLedgers.addComment', $this->otherRow), $payload)->assertRedirect();
        $this->assertSame($logs + 3, Log::query()->count());
    }

    public function test_bulk_delete_with_too_many_ids_is_rejected_before_any_lookup(): void {
        $ids = array_map(fn (): string => (string) Str::ulid(), range(1, 501));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingWith([GeneralLedger::class => ['select', 'read', 'delete']])
            ->deleteJson(route('generalLedgers.destroyMany'), ['ids' => $ids])
            ->assertStatus(422);
        $ledgerQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], '"general_ledgers"') && str_contains($query['query'], ' in ('));
        DB::disableQueryLog();

        $this->assertSame([], array_values($ledgerQueries));
        $this->assertSame(3, GeneralLedger::query()->count());
    }

    public function test_bulk_delete_with_a_row_of_another_branch_answers_not_found(): void {
        $this->actingWith([GeneralLedger::class => ['select', 'read', 'delete']])
            ->deleteJson(route('generalLedgers.destroyMany'), ['ids' => [$this->ownRow->id, $this->otherRow->id]])
            ->assertNotFound();

        $this->assertSame(3, GeneralLedger::query()->count());
    }

    public function test_single_and_bulk_delete_are_refused(): void {
        $grants = [GeneralLedger::class => ['select', 'read', 'delete']];

        $this->actingWith($grants)->deleteJson(route('generalLedgers.destroy', $this->ownRow))->assertStatus(405);
        $this->actingWith($grants)->deleteJson(route('generalLedgers.destroyMany'), ['ids' => [$this->ownRow->id]])->assertStatus(405);

        $this->assertSame(3, GeneralLedger::query()->count());
    }

    public function test_dashboard_quick_list_applies_the_same_branch_rule(): void {
        $desk = Desk::factory()->create(['type' => DeskType::Custom, 'owner_id' => $this->user->id]);

        // `post` (bukan `postJson`) supaya cookie `lang` ikut terkirim ke middleware halaman.
        $response = $this->withLedgerSelect()->withCookie('active_desk', $desk->id)->withHeader('Accept', 'application/json')
            ->post(route('dashboard.quickList'), ['model' => GeneralLedger::class, 'columns' => ['debit'], 'limit' => 20])
            ->assertOk();

        $this->assertSame(2, $response->json('total'));
    }

    /**
     * Pembatasan hanya berlaku di endpoint lookup dan halaman buku besar; proses tulis (mis. pembatalan dokumen yang
     * memperbarui baris buku besar) tidak boleh ikut tersaring cabang.
     */
    public function test_writes_outside_lookup_endpoints_are_not_scoped(): void {
        $this->withSession(['currentBranch' => $this->branch->id]);
        session(['currentBranch' => $this->branch->id]);

        $this->assertSame(3, GeneralLedger::query()->count());
        $this->assertSame(3, GeneralLedger::query()->where('account_id', $this->account->id)->update(['description' => 'x']));
    }
}
