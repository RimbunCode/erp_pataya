<?php

namespace Tests\Feature\User;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Core\Branch;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** V-05 (izin role tidak terhapus tanpa `rules`), T-RBAC-1 (pilihan peran di dialog tambah), T-RBAC-2. */
class RoleAndUserSyncTest extends TestCase {
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->create();

        $grant = static fn (string $model, array $actions): array => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($actions, true)]]];
        $this->withSession([
            'permissions' => [
                User::class => $grant(User::class, ['select', 'read', 'write', 'create', 'manage_roles', 'manage_branches']),
                Role::class => $grant(Role::class, ['select', 'read', 'write', 'create']),
            ],
            'permissions_version' => '0|0|0|0',
        ])->withCookie('lang', 'en')->actingAs($this->admin);
    }

    private function roleWithRule(): Role {
        $role       = Role::create(['name' => 'Kasir', 'description' => '']);
        $permission = Permission::create(['name' => 'Peran', 'module' => 'Users', 'model' => Role::class, 'is_submitable' => false, 'permissions' => ['select']]);
        $role->rules()->create([
            'id'          => (string) Str::ulid(), 'permission_id' => $permission->id, 'level' => 0, 'only_creator' => false,
            'name'        => $permission->name, 'module' => $permission->module, 'model' => $permission->model, 'is_submitable' => false,
            'permissions' => ['select' => true],
        ]);

        return $role;
    }

    public function test_role_update_without_rules_keeps_permissions_and_empty_array_clears_them(): void {
        $role = $this->roleWithRule();

        foreach ([[], ['rules' => null]] as $payload) {
            $this->put(route('roles.update', $role), ['name' => 'Kasir', ...$payload])->assertSessionHasNoErrors();
            $this->assertSame(1, $role->rules()->count());
        }

        $this->put(route('roles.update', $role), ['name' => 'Kasir', 'rules' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $role->rules()->count());
    }

    public function test_user_update_without_roles_keeps_them_and_empty_array_is_accepted(): void {
        $role = $this->roleWithRule();
        $user = User::factory()->create();
        $user->roles()->sync([$role->id]);
        $branch  = Branch::create(['name' => 'Pusat', 'code' => 'P']);
        $payload = ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'branches' => [$branch->id], 'default_branch_id' => $branch->id];

        $this->put(route('users.update', $user), $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, $user->roles()->count());

        $this->put(route('users.update', $user), [...$payload, 'roles' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $user->roles()->count());
    }

    public function test_user_without_branches_can_be_saved_and_old_invalid_phone_does_not_block(): void {
        $this->admin->update(['phone' => 'asdas']);
        $payload = ['id' => $this->admin->id, 'name' => 'Admin Baru', 'email' => $this->admin->email, 'username' => 'admin_baru', 'roles' => [], 'branches' => [], 'phone' => 'asdas'];

        $this->put(route('users.update', $this->admin), $payload)->assertSessionHasNoErrors();
        $this->put(route('users.update', $this->admin), [...$payload, 'phone' => 'huruf lain'])->assertSessionHasErrors('phone');
        $this->post(route('users.store'), ['name' => 'Baru', 'email' => 'baru@example.com', 'roles' => []])->assertSessionHasNoErrors();
    }

    public function test_users_index_supplies_role_and_branch_options_to_the_add_dialog(): void {
        $this->roleWithRule();

        $response = $this->get(route('users.index'), [
            'X-Inertia'                   => 'true',
            'X-Inertia-Version'           => app(HandleInertiaRequests::class)->version(request()) ?? '',
            'X-Inertia-Partial-Component' => 'Users/ManageUsers/Index',
            'X-Inertia-Partial-Data'      => 'roles,branches',
            'X-Requested-With'            => 'XMLHttpRequest',
        ])->assertOk();

        $this->assertSame('Kasir', $response->json('props.roles.0.name'));
        $this->assertIsArray($response->json('props.branches'));
    }
}
