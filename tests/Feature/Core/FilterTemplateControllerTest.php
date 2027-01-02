<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\AssetCategory;
use App\Models\Core\ApprovalScheme;
use App\Models\Core\SavedFilter;
use App\Models\Inventory\Category;
use App\Models\Inventory\Item;
use App\Models\User\Permission;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FilterTemplateControllerTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([
            AppMiddleware::class,
            EnsureUserIsOnboarded::class,
            HandleInertiaRequests::class,
            LanguageMiddleware::class,
        ]);

        // Global scope HasExampleData butuh kolom is_example (ditambah via initPermissions di prod).
        foreach (['users', 'approval_schemes', 'saved_filters', 'preferences', 'asset_categories', 'items', 'categories'] as $tbl) {
            if (Schema::hasTable($tbl) && ! Schema::hasColumn($tbl, 'is_example')) {
                Schema::table($tbl, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
    }

    /**
     * @param  array<string,bool>  $granted
     * @return array<string,mixed>
     */
    private function permissions(array $granted): array {
        return [
            'permissions' => [
                SavedFilter::class => [
                    0 => [
                        [
                            'model'        => SavedFilter::class,
                            'level'        => 0,
                            'only_creator' => false,
                            'permissions'  => $granted,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Izin `SavedFilter` ditambah izin `select` atas model sasaran preview (tugas lanjutan SEC-4, 10 Desember 2026).
     *
     * @param  array<string,bool>  $granted
     * @param  array<string,bool>  $target
     * @return array<string,mixed>
     */
    private function permissionsWithTarget(array $granted, string $model, array $target = ['select' => true, 'read' => true]): array {
        $permissions                        = $this->permissions($granted);
        $permissions['permissions'][$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $target]]];

        return $permissions;
    }

    private function fullPermissions(): array {
        return $this->permissions([
            'select' => true, 'read' => true, 'write' => true,
            'create' => true, 'delete' => true,
        ]);
    }

    private function makeUser(): User {
        return User::factory()->create();
    }

    /**
     * @return array<string,mixed>
     */
    private function sampleTree(string $value = 'foo'): array {
        return ['root' => ['k' => 'and', 'c' => [
            'i1' => ['k' => 'name', 'o' => 'matches', 'v' => $value],
        ]]];
    }

    private function registerPermission(string $model, string $name = 'Approval Schemes'): Permission {
        return Permission::create([
            'module'             => 'Core',
            'name'               => $name,
            'route'              => 'x',
            'model'              => $model,
            'permissions'        => ['select', 'read', 'write', 'create', 'delete'],
            'is_submitable'      => false,
            'allow_only_creator' => false,
            'ignore_permission'  => false,
        ]);
    }

    // ---- Permission gate (P5) ---------------------------------------------

    public function test_index_forbidden_without_select_permission(): void {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->withSession($this->permissions([]))
            ->getJson(route('filterTemplates.index'))
            ->assertStatus(403);
    }

    public function test_store_forbidden_without_create_permission(): void {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->withSession($this->permissions(['select' => true]))
            ->postJson(route('filterTemplates.store'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
                'name'   => 'Test',
            ])
            ->assertStatus(403);
    }

    public function test_store_succeeds_with_create_permission(): void {
        $user = $this->makeUser();
        $this->registerPermission(ApprovalScheme::class);

        $res = $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->postJson(route('filterTemplates.store'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
                'name'   => 'Shared A',
            ]);

        $res->assertRedirect();
        $this->assertDatabaseHas('saved_filters', [
            'model'     => ApprovalScheme::class,
            'name'      => 'Shared A',
            'is_saved'  => true,
            'is_shared' => true,
            'user_id'   => $user->id,
        ]);
    }

    // ---- group (Requirement 13) --------------------------------------------

    public function test_store_persists_group(): void {
        $user = $this->makeUser();
        $this->registerPermission(ApprovalScheme::class);

        $res = $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->postJson(route('filterTemplates.store'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
                'name'   => 'Shared A',
                'group'  => [
                    ['column' => 'name', 'granularity' => null, 'range' => null],
                    ['column' => 'created_at', 'granularity' => 'month', 'range' => null],
                ],
            ]);

        $res->assertRedirect();
        $saved = SavedFilter::where('name', 'Shared A')->first();
        // List bertingkat tersimpan utuh & berurutan (urutan = nesting).
        $this->assertSame([
            ['column' => 'name', 'granularity' => null, 'range' => null],
            ['column' => 'created_at', 'granularity' => 'month', 'range' => null],
        ], $saved->group);
    }

    /**
     * Klien basi (tab belum reload pasca-deploy) mengirim SATU objek -- diterima
     * dan disimpan sbg list 1 level (Requirement 3.4, 18.3).
     */
    public function test_store_accepts_legacy_object_group_as_single_level_list(): void {
        $user = $this->makeUser();
        $this->registerPermission(ApprovalScheme::class);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->postJson(route('filterTemplates.store'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
                'name'   => 'Shared A',
                'group'  => ['column' => 'name', 'granularity' => null, 'range' => null],
            ])
            ->assertRedirect();

        $this->assertSame(
            [['column' => 'name', 'granularity' => null, 'range' => null]],
            SavedFilter::where('name', 'Shared A')->first()->group,
        );
    }

    public function test_store_without_group_stores_null(): void {
        $user = $this->makeUser();
        $this->registerPermission(ApprovalScheme::class);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->postJson(route('filterTemplates.store'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
                'name'   => 'Shared A',
                'group'  => [],
            ])
            ->assertRedirect();

        $this->assertNull(SavedFilter::where('name', 'Shared A')->first()->group);
    }

    public function test_store_rejects_group_without_column(): void {
        $user = $this->makeUser();
        $this->registerPermission(ApprovalScheme::class);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->postJson(route('filterTemplates.store'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
                'name'   => 'Shared A',
                'group'  => [['granularity' => 'month']],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group.0.column']);
    }

    public function test_store_rejects_group_with_more_than_four_levels(): void {
        $user = $this->makeUser();
        $this->registerPermission(ApprovalScheme::class);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->postJson(route('filterTemplates.store'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
                'name'   => 'Shared A',
                'group'  => \array_map(fn (string $c) => ['column' => $c], ['a', 'b', 'c', 'd', 'e']),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group']);
    }

    public function test_update_persists_group(): void {
        $user   = $this->makeUser();
        $shared = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'A', 'is_saved' => true, 'is_shared' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->putJson(route('filterTemplates.update', $shared), [
                'group' => [['column' => 'name'], ['column' => 'created_at', 'granularity' => 'quarter']],
            ])
            ->assertRedirect();

        $group = SavedFilter::find($shared->id)->group;
        $this->assertSame(['name', 'created_at'], \array_column($group, 'column'));
        $this->assertSame('quarter', $group[1]['granularity']);
    }

    public function test_update_with_filter_saves_name_and_tree(): void {
        $user   = $this->makeUser();
        $shared = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'A', 'is_saved' => true, 'is_shared' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->putJson(route('filterTemplates.update', $shared), ['name' => 'B', 'filter' => $this->sampleTree('bar')])
            ->assertRedirect();

        $this->assertSame('B', SavedFilter::find($shared->id)->name);
    }

    public function test_update_with_null_group_clears_it(): void {
        $user   = $this->makeUser();
        $shared = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'A', 'is_saved' => true, 'is_shared' => true,
            'group'   => [['column' => 'name']],
        ]);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->putJson(route('filterTemplates.update', $shared), ['group' => null])
            ->assertRedirect();

        $this->assertNull(SavedFilter::find($shared->id)->group);
    }

    public function test_update_rejects_group_with_non_positive_range(): void {
        $user   = $this->makeUser();
        $shared = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'A', 'is_saved' => true, 'is_shared' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->putJson(route('filterTemplates.update', $shared), [
                'group' => [['column' => 'amount', 'range' => -5]],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['group.0.range']);
    }

    public function test_destroy_forbidden_without_delete_permission(): void {
        $user   = $this->makeUser();
        $shared = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'A', 'is_saved' => true, 'is_shared' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions(['select' => true]))
            ->deleteJson(route('filterTemplates.destroy', $shared))
            ->assertStatus(403);
    }

    public function test_destroy_succeeds_with_delete_permission(): void {
        $user   = $this->makeUser();
        $shared = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'A', 'is_saved' => true, 'is_shared' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->deleteJson(route('filterTemplates.destroy', $shared))
            ->assertRedirect();

        $this->assertDatabaseMissing('saved_filters', ['id' => $shared->id]);
    }

    /**
     * Regression P5: SavedFilterController (filter privat) TIDAK tersentuh
     * dispatcher permission baru — tetap terbuka untuk semua user seperti sebelumnya.
     */
    public function test_private_filter_endpoints_remain_ungated(): void {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->withSession($this->permissions([])) // TANPA permission SavedFilter apa pun
            ->postJson('/saved-filters', [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
            ])
            ->assertOk();
    }

    // ---- setDefault (P1, P2) -----------------------------------------------

    public function test_set_default_rejects_non_shared_filter(): void {
        $user   = $this->makeUser();
        $filter = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'Private', 'is_saved' => true, 'is_shared' => false,
        ]);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->postJson(route('filterTemplates.setDefault', $filter))
            ->assertStatus(422);
    }

    public function test_private_filter_cannot_be_managed_here(): void {
        $user   = $this->makeUser();
        $filter = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'Private', 'is_saved' => true, 'is_shared' => false,
        ]);
        $this->actingAs($user)->withSession($this->fullPermissions());

        $this->getJson(route('filterTemplates.show', $filter))->assertNotFound();
        $this->putJson(route('filterTemplates.update', $filter), ['name' => 'B'])->assertNotFound();
        $this->deleteJson(route('filterTemplates.destroy', $filter))->assertNotFound();
        $this->assertSame('Private', $filter->fresh()->name);
    }

    public function test_set_default_forbidden_without_write_permission(): void {
        $user   = $this->makeUser();
        $shared = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree(), 'name' => 'Shared', 'is_saved' => true, 'is_shared' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->permissions(['select' => true]))
            ->postJson(route('filterTemplates.setDefault', $shared))
            ->assertStatus(403);
    }

    public function test_set_default_maintains_single_default_per_model(): void {
        $user = $this->makeUser();
        $a    = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree('A'), 'name' => 'A', 'is_saved' => true, 'is_shared' => true, 'is_default' => true,
        ]);
        $b = SavedFilter::create([
            'user_id' => $user->id, 'model' => ApprovalScheme::class,
            'filter'  => $this->sampleTree('B'), 'name' => 'B', 'is_saved' => true, 'is_shared' => true,
        ]);

        $this->actingAs($user)
            ->withSession($this->fullPermissions())
            ->postJson(route('filterTemplates.setDefault', $b))
            ->assertOk();

        $this->assertFalse(SavedFilter::find($a->id)->is_default);
        $this->assertTrue(SavedFilter::find($b->id)->is_default);
        $this->assertSame(1, SavedFilter::where('model', ApprovalScheme::class)->where('is_default', true)->count());
    }

    // ---- preview (P4, P6) --------------------------------------------------

    public function test_preview_forbidden_without_read_permission(): void {
        $user = $this->makeUser();
        $this->registerPermission(ApprovalScheme::class);

        $this->actingAs($user)
            ->withSession($this->permissions([]))
            ->postJson(route('filterTemplates.preview'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
            ])
            ->assertStatus(403);
    }

    public function test_preview_rejects_model_not_registered_in_permission_registry(): void {
        $user = $this->makeUser();
        // Sengaja TIDAK registrasi Permission untuk ApprovalScheme.

        $this->actingAs($user)
            ->withSession($this->permissions(['read' => true]))
            ->postJson(route('filterTemplates.preview'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
            ])
            ->assertStatus(422);
    }

    public function test_preview_does_not_persist_any_row(): void {
        $user = $this->makeUser();
        $this->registerPermission(ApprovalScheme::class);
        $before = SavedFilter::count();

        $this->actingAs($user)
            ->withSession($this->permissionsWithTarget(['read' => true], ApprovalScheme::class))
            ->postJson(route('filterTemplates.preview'), [
                'model'  => ApprovalScheme::class,
                'filter' => $this->sampleTree(),
            ])
            ->assertOk()
            ->assertJsonStructure(['columns', 'data']);

        $this->assertSame($before, SavedFilter::count());
    }

    /**
     * Keputusan 10 Desember 2026 (tugas lanjutan SEC-4, mengubah P6 spek saved-filter-management): preview membaca baris
     * model sasaran, jadi pengelola filter yang tidak punya izin `select` atas model itu ditolak (403).
     */
    public function test_preview_is_forbidden_without_select_on_the_target_model(): void {
        $user = $this->makeUser();
        $this->registerPermission(AssetCategory::class, 'Asset Categories');

        $this->actingAs($user)
            // Sesi TIDAK menyertakan permission apa pun untuk AssetCategory::class.
            ->withSession($this->permissions(['read' => true]))
            ->postJson(route('filterTemplates.preview'), [
                'model'  => AssetCategory::class,
                'filter' => ['root' => ['k' => 'and', 'c' => []]],
            ])
            ->assertStatus(403);
    }

    public function test_preview_succeeds_with_select_on_the_target_model(): void {
        $user = $this->makeUser();
        $this->registerPermission(AssetCategory::class, 'Asset Categories');

        $this->actingAs($user)
            ->withSession($this->permissionsWithTarget(['read' => true], AssetCategory::class))
            ->postJson(route('filterTemplates.preview'), [
                'model'  => AssetCategory::class,
                'filter' => ['root' => ['k' => 'and', 'c' => []]],
            ])
            ->assertOk();
    }

    public function test_preview_rejects_an_only_creator_select_on_a_model_without_creator_column(): void {
        $user = $this->makeUser();
        $this->registerPermission(AssetCategory::class, 'Asset Categories');
        $session                                                            = $this->permissionsWithTarget(['read' => true], AssetCategory::class);
        $session['permissions'][AssetCategory::class][0][0]['only_creator'] = true;

        // Hanya izin atas data buatan sendiri tidak bisa dipenuhi model tanpa kolom pembuat: ditolak, bukan dibuka penuh.
        $this->actingAs($user)->withSession($session)
            ->postJson(route('filterTemplates.preview'), ['model' => AssetCategory::class, 'filter' => ['root' => ['k' => 'and', 'c' => []]]])
            ->assertStatus(403);
    }

    /**
     * Filter yang menjangkau model lain lewat relasi mengikuti aturan yang sama dengan sumber widget: model yang dijangkau
     * wajib boleh dibaca penuh pengguna, kalau tidak preview ditolak (bukan dihitung tanpa item itu).
     */
    public function test_preview_rejects_a_filter_through_a_relation_to_a_model_the_user_cannot_read(): void {
        $user = $this->makeUser();
        $this->registerPermission(Item::class, 'Items');
        $this->registerPermission(Category::class, 'Categories');
        $payload = ['model' => Item::class, 'filter' => ['root' => ['k' => 'and', 'c' => ['x' => ['k' => 'category.name', 'o' => 'matches', 'v' => 'a']]]]];

        $this->actingAs($user)->withSession($this->permissionsWithTarget(['read' => true], Item::class))
            ->postJson(route('filterTemplates.preview'), $payload)->assertStatus(403);

        $session                                 = $this->permissionsWithTarget(['read' => true], Item::class);
        $session['permissions'][Category::class] = [0 => [['model' => Category::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]];
        $this->actingAs($user)->withSession($session)->postJson(route('filterTemplates.preview'), $payload)->assertOk();
    }
}
