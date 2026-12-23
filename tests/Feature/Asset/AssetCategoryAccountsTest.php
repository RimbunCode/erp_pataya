<?php

namespace Tests\Feature\Asset;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetCategoryAccount;
use App\Models\Core\Branch;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** V-08: akun per cabang pada Kategori Aset. */
class AssetCategoryAccountsTest extends TestCase {
    use RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private User $user;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);

        $this->branchA = Branch::factory()->create(['is_main_branch' => false]);
        $this->branchB = Branch::factory()->create(['is_main_branch' => false]);
        $this->user    = User::factory()->create();
        $this->user->branches()->attach($this->branchA->id);
    }

    private function send(string $method, string $uri, array $data = []) {
        $all = ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true];

        return $this->actingAs($this->user)
            ->withSession(['permissions' => [AssetCategory::class => [0 => [['model' => AssetCategory::class, 'level' => 0, 'only_creator' => false, 'permissions' => $all]]]]])
            ->json($method, $uri, $data);
    }

    private function account(array $overrides = []): string {
        $id = (string) Str::ulid();
        DB::table('accounts')->insert([
            'id'             => $id,
            'account_name'   => 'Akun ' . $id,
            'account_number' => substr($id, -8),
            'root_type'      => 'asset',
            'account_type'   => 'fixed_asset',
            'report_type'    => 'balance_sheet',
            'created_at'     => now(),
            'updated_at'     => now(),
            ...$overrides,
        ]);

        return $id;
    }

    private function row(Branch $branch, string $account): array {
        return ['branch' => ['id' => $branch->id], 'fixed_asset_account' => ['id' => $account]];
    }

    public function test_store_and_update_sync_accounts_per_branch(): void {
        $first  = $this->account();
        $second = $this->account();

        $this->send('POST', route('assetCategories.store'), [
            'category_name' => 'Mesin',
            'accounts'      => [$this->row($this->branchA, $first)],
        ])->assertRedirect();

        $category = AssetCategory::where('category_name', 'Mesin')->firstOrFail();
        $rowId    = $category->accounts()->firstOrFail()->id;

        $this->send('PUT', route('assetCategories.update', $category), [
            'category_name' => 'Mesin',
            'accounts'      => [[...$this->row($this->branchA, $second), 'gain_loss_disposal_account' => ['id' => $first]]],
        ])->assertRedirect();

        $this->assertDatabaseHas('asset_category_accounts', [
            'id'                            => $rowId,
            'fixed_asset_account_id'        => $second,
            'gain_loss_disposal_account_id' => $first,
        ]);
        $this->assertDatabaseCount('asset_category_accounts', 1);
    }

    public function test_duplicate_branch_group_disabled_and_deleted_accounts_are_rejected(): void {
        $ok = $this->account();

        $this->send('POST', route('assetCategories.store'), [
            'category_name' => 'Mesin',
            'accounts'      => [
                $this->row($this->branchA, $this->account(['is_group' => true])),
                $this->row($this->branchA, $this->account(['is_disabled' => true])),
                $this->row($this->branchA, $this->account(['deleted_at' => now()])),
            ],
        ])->assertJsonValidationErrors([
            'accounts.0.branch.id',
            'accounts.0.fixed_asset_account.id',
            'accounts.1.fixed_asset_account.id',
            'accounts.2.fixed_asset_account.id',
        ]);

        $this->assertDatabaseCount('asset_categories', 0);
        $this->assertNotEmpty($ok);
    }

    public function test_restricted_user_cannot_forge_branch_nor_delete_other_branch_rows(): void {
        $category = AssetCategory::factory()->create();
        $other    = AssetCategoryAccount::factory()->create(['asset_category_id' => $category->id, 'branch_id' => $this->branchB->id]);

        $this->send('PUT', route('assetCategories.update', $category), [
            'category_name' => $category->category_name,
            'accounts'      => [$this->row($this->branchB, $this->account())],
        ])->assertJsonValidationErrors(['accounts.0.branch.id']);

        $this->send('PUT', route('assetCategories.update', $category), [
            'category_name' => $category->category_name,
            'accounts'      => [],
        ])->assertRedirect();

        $this->assertDatabaseHas('asset_category_accounts', ['id' => $other->id]);
    }

    public function test_update_without_accounts_key_keeps_rows(): void {
        $category = AssetCategory::factory()->create();
        $own      = AssetCategoryAccount::factory()->create(['asset_category_id' => $category->id, 'branch_id' => $this->branchA->id]);

        $this->send('PUT', route('assetCategories.update', $category), ['category_name' => 'Baru'])->assertRedirect();

        $this->assertDatabaseHas('asset_category_accounts', ['id' => $own->id]);
    }

    public function test_show_only_returns_rows_of_accessible_branches(): void {
        $category = AssetCategory::factory()->create();
        $own      = AssetCategoryAccount::factory()->create(['asset_category_id' => $category->id, 'branch_id' => $this->branchA->id]);
        AssetCategoryAccount::factory()->create(['asset_category_id' => $category->id, 'branch_id' => $this->branchB->id]);

        $response = $this->actingAs($this->user)
            ->withSession(['permissions' => [AssetCategory::class => [0 => [['model' => AssetCategory::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]]])
            ->get(route('assetCategories.show', $category), ['X-Inertia' => 'true']);

        $response->assertOk();
        $accounts = $response->json('props.assetCategory.accounts');
        $this->assertSame([$own->id], array_column($accounts, 'id'));
        $this->assertSame($this->branchA->id, $accounts[0]['branch']['id']);
    }

    /** Menyimpan ulang persis yang dikirim halaman rincian tidak boleh mengosongkan akun; `accounts: []` menghapus baris sendiri. */
    public function test_resaving_the_shown_payload_keeps_all_accounts(): void {
        $category = AssetCategory::factory()->create();
        $columns  = [
            'fixed_asset_account_id'              => $this->account(),
            'accumulated_depreciation_account_id' => $this->account(),
            'depreciation_expense_account_id'     => $this->account(),
            'capital_work_in_progress_account_id' => $this->account(),
            'gain_loss_disposal_account_id'       => $this->account(),
        ];
        $row = AssetCategoryAccount::factory()->create(['asset_category_id' => $category->id, 'branch_id' => $this->branchA->id, ...$columns]);

        $shown = $this->actingAs($this->user)
            ->withSession(['permissions' => [AssetCategory::class => [0 => [['model' => AssetCategory::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]]]])
            ->get(route('assetCategories.show', $category), ['X-Inertia' => 'true'])
            ->json('props.assetCategory');

        $this->send('PUT', route('assetCategories.update', $category), $shown)->assertRedirect();
        $this->assertDatabaseHas('asset_category_accounts', ['id' => $row->id, ...$columns]);

        $this->send('PUT', route('assetCategories.update', $category), [...$shown, 'accounts' => []])->assertRedirect();
        $this->assertDatabaseMissing('asset_category_accounts', ['id' => $row->id]);
    }
}
