<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Daftar id peran yang dibagikan ke halaman (`auth.user.id_roles`) hanya memuat peran aktif: peran nonaktif atau
 * terhapus lunak tidak ikut, dan daftarnya segar kembali begitu status peran berubah.
 */
class SharedUserRoleIdsTest extends TestCase {
    use RefreshDatabase;

    private function sharedRoleIds(User $user, ?Store $session = null): array {
        $session ??= new Store('test', new ArraySessionHandler(120));
        $request = Request::create('/');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        $method = new ReflectionMethod(HandleInertiaRequests::class, 'resolveSharedUserRoleIds');

        return $method->invoke(new HandleInertiaRequests, $request, $user);
    }

    public function test_only_active_roles_are_shared(): void {
        $user     = User::factory()->create();
        $active   = Role::create(['name' => 'aktif', 'is_disabled' => false]);
        $disabled = Role::create(['name' => 'nonaktif', 'is_disabled' => true]);
        $deleted  = Role::create(['name' => 'terhapus', 'is_disabled' => false]);
        $user->roles()->attach([$active->id, $disabled->id, $deleted->id]);
        $deleted->delete();

        $this->assertSame([(string) $active->id], array_map('strval', $this->sharedRoleIds($user)));
    }

    public function test_a_user_without_roles_gets_an_empty_list(): void {
        $this->assertSame([], $this->sharedRoleIds(User::factory()->create()));
    }

    public function test_toggling_a_role_refreshes_the_cached_list(): void {
        $user    = User::factory()->create();
        $role    = Role::create(['name' => 'ganti', 'is_disabled' => false]);
        $session = new Store('test', new ArraySessionHandler(120));
        $user->roles()->attach($role->id);

        $this->assertCount(1, $this->sharedRoleIds($user, $session));

        $this->travel(5)->seconds();
        $role->update(['is_disabled' => true]);
        $this->assertSame([], $this->sharedRoleIds($user, $session));

        $this->travel(5)->seconds();
        $role->update(['is_disabled' => false]);
        $this->assertCount(1, $this->sharedRoleIds($user, $session));
    }
}
