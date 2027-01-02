<?php

namespace Tests\Feature\User;

use App\Enums\FormStatus;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** W9A-4: selalu ada System Manager aktif. */
class SystemManagerGuardTest extends TestCase {
    use RefreshDatabase;

    private Role $role;
    private User $admin;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        if (! Schema::hasColumn('users', 'is_example')) {
            Schema::table('users', fn ($t) => $t->boolean('is_example')->default(false));
        }
        $this->role  = Role::create(['name' => Role::SYSTEM_MANAGER]);
        $this->admin = User::factory()->create(['status' => FormStatus::ACTIVE]);
        $this->admin->roles()->attach($this->role->id);
    }

    public function test_built_in_role_cannot_be_deleted_disabled_or_renamed(): void {
        foreach ([
            fn () => $this->role->fresh()->delete(),
            fn () => $this->role->fresh()->update(['is_disabled' => true]),
            fn () => $this->role->fresh()->update(['name' => 'Lain']),
        ] as $change) {
            try {
                $change();
                $this->fail('Perubahan peran bawaan seharusnya ditolak.');
            } catch (ValidationException) {
                $this->assertDatabaseHas('roles', ['id' => $this->role->id, 'name' => Role::SYSTEM_MANAGER, 'is_disabled' => 0, 'deleted_at' => null]);
            }
        }
    }

    public function test_removing_the_last_active_member_is_rolled_back(): void {
        $inactive = User::factory()->create(['status' => FormStatus::INACTIVE]);
        $inactive->roles()->attach($this->role->id);

        try {
            Role::keepingActiveSystemManager(fn () => $this->admin->roles()->detach(), 'roles');
            $this->fail('System Manager aktif terakhir seharusnya tidak bisa dilepas.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('roles', $e->errors());
        }
        $this->assertTrue($this->admin->roles()->whereKey($this->role->id)->exists());

        $second = User::factory()->create(['status' => FormStatus::ACTIVE]);
        $second->roles()->attach($this->role->id);
        Role::keepingActiveSystemManager(fn () => $this->admin->roles()->detach(), 'roles');

        $this->assertFalse($this->admin->roles()->exists());
    }

    private function actingAsUserManager(): static {
        return $this->actingAs(User::factory()->create())
            ->withSession(['permissions' => [User::class => [0 => [[
                'model'        => User::class,
                'level'        => 0,
                'only_creator' => false,
                'permissions'  => ['select' => true, 'read' => true, 'write' => true, 'delete' => true, 'manage_roles' => true],
            ]]]]]);
    }

    /** Izin hapus saja tidak cukup untuk menghapus System Manager, tunggal maupun massal. */
    public function test_only_a_system_manager_or_role_manager_may_delete_a_system_manager(): void {
        User::factory()->create(['status' => FormStatus::ACTIVE])->roles()->attach($this->role->id);
        $other = User::factory()->create(['status' => FormStatus::ACTIVE]);
        $this->actingAs(User::factory()->create())->withSession([
            'permissions' => [User::class => [0 => [[
                'model'        => User::class,
                'level'        => 0,
                'only_creator' => false,
                'permissions'  => ['select' => true, 'read' => true, 'write' => true, 'delete' => true],
            ]]]],
            'permissions_version' => '0|0|0|0',
        ]);

        $this->deleteJson(route('users.destroy', $this->admin->id), ['password' => 'password'])
            ->assertJsonValidationErrors(['delete']);
        $this->deleteJson(route('users.destroyMany'), ['ids' => [$other->id, $this->admin->id], 'password' => 'password'])
            ->assertJsonValidationErrors(['delete']);

        $this->assertNotSoftDeleted($this->admin);
        $this->assertNotSoftDeleted($other);
    }

    public function test_a_system_manager_can_be_deleted_while_another_is_active(): void {
        User::factory()->create(['status' => FormStatus::ACTIVE])->roles()->attach($this->role->id);

        $this->actingAsUserManager()
            ->deleteJson(route('users.destroy', $this->admin->id), ['password' => 'password'])
            ->assertRedirect();

        $this->assertSoftDeleted($this->admin);
    }

    public function test_removing_the_role_from_the_last_system_manager_is_rejected(): void {
        // Edit diri sendiri: tidak menuntut cabang bawaan.
        $this->actingAsUserManager()->actingAs($this->admin)
            ->putJson(route('users.update', $this->admin->id), [
                'id'       => $this->admin->id,
                'name'     => 'Admin Utama',
                'username' => 'admin_utama',
                'email'    => $this->admin->email,
                'roles'    => [],
            ])
            ->assertJsonValidationErrors(['roles']);

        $this->assertTrue($this->admin->roles()->whereKey($this->role->id)->exists());
    }

    public function test_deleting_the_last_system_manager_is_rejected(): void {
        $this->actingAsUserManager()
            ->deleteJson(route('users.destroy', $this->admin->id), ['password' => 'password'])
            ->assertJsonValidationErrors(['delete']);

        $this->assertNotSoftDeleted($this->admin);
    }

    public function test_a_rejected_role_update_leaves_no_open_transaction(): void {
        $level = DB::transactionLevel();

        $this->actingAs($this->admin)
            ->withSession(['permissions' => [Role::class => [0 => [[
                'model'        => Role::class,
                'level'        => 0,
                'only_creator' => false,
                'permissions'  => ['select' => true, 'read' => true, 'write' => true],
            ]]]]])
            ->putJson(route('roles.update', $this->role->id), ['name' => 'Nama Lain'])
            ->assertJsonValidationErrors(['name']);

        $this->assertSame($level, DB::transactionLevel());
        $this->assertDatabaseHas('roles', ['id' => $this->role->id, 'name' => Role::SYSTEM_MANAGER]);
    }
}
