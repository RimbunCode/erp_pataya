<?php

namespace Tests\Feature\Core;

use App\Models\Core\Todo;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Core\HaveTransactionsSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HaveTransactionsReleaseTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        Role::initPermissions();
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

    public function test_a_role_referred_to_by_its_alias_is_still_marked_as_used(): void {
        $role = Role::create(['name' => 'Penerima tugas']);
        Todo::factory()->create(['allocated_to_type' => 'role', 'allocated_to_id' => $role->id]);
        DB::table('roles')->update(['have_transactions' => false]);

        app(HaveTransactionsSyncService::class)->refreshFlag($role->fresh());

        $this->assertTrue($role->fresh()->have_transactions);
    }
}
