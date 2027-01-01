<?php

namespace Tests\Feature\Core;

use App\Models\Core\Todo;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Core\HaveTransactionsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HaveTransactionsReleaseTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        Role::initPermissions();
        // Pada test pertama sebuah proses, migrasi sudah mengisi cache skema service ini sebelum kolom
        // `have_transactions` ada.
        Cache::flush();
        $this->app->forgetInstance(HaveTransactionsSyncService::class);
    }

    public function test_a_stale_flag_is_released_only_when_nothing_refers_to_the_record(): void {
        $unused = Role::create(['name' => 'Tidak dipakai']);
        $used   = Role::create(['name' => 'Dipakai']);
        User::factory()->create()->roles()->attach($used->id);
        DB::table('roles')->update(['have_transactions' => true]);

        foreach ([$unused, $used] as $role) {
            app(HaveTransactionsSyncService::class)->refreshFlag($role->fresh());
        }

        $this->assertFalse($unused->fresh()->have_transactions);
        $this->assertTrue($used->fresh()->have_transactions);
    }

    /** Peran yang hanya dirujuk pengguna terhapus boleh dihapus; rujukannya ikut dilepas. */
    public function test_a_role_used_only_by_a_deleted_user_can_be_deleted(): void {
        $role = Role::create(['name' => 'Bekas']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);
        $user->delete();
        DB::table('roles')->update(['have_transactions' => true]);

        app(HaveTransactionsSyncService::class)->refreshFlag($role->fresh());
        $this->assertFalse($role->fresh()->have_transactions);

        app(HaveTransactionsSyncService::class)->recalculate('roles');
        $this->assertFalse($role->fresh()->have_transactions);

        $role->fresh()->delete();
        $this->assertDatabaseMissing('user_role', ['role_id' => $role->id]);
        $user->restore();
        $this->assertCount(0, $user->roles()->get());
    }

    public function test_a_role_referred_to_by_its_alias_is_still_marked_as_used(): void {
        $role = Role::create(['name' => 'Penerima tugas']);
        Todo::factory()->create(['allocated_to_type' => 'role', 'allocated_to_id' => $role->id]);
        DB::table('roles')->update(['have_transactions' => false]);

        app(HaveTransactionsSyncService::class)->refreshFlag($role->fresh());

        $this->assertTrue($role->fresh()->have_transactions);
    }
}
