<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\JournalVoucher;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\RolePermission;
use App\Models\User\User;
use Database\Seeders\AdministratorSeeder;
use Database\Seeders\GlPostingStatusPermissionSeeder;
use Database\Seeders\StagingRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Seeder administrator bersifat "buat bila belum ada": menjalankannya ulang (mis. pada deploy) tidak membatalkan
 * pengetatan akses yang dibuat admin (pengetatan akses, diputuskan 17 Desember 2026).
 */
class AdministratorSeederNonDestructiveTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class, JournalVoucher::class]);
        $this->branch->forceFill(['is_main_branch' => true])->save();

        $this->seed(AdministratorSeeder::class);
    }

    private function admin(): User {
        return User::withoutGlobalScope('exclude_example_data')->where('username', 'admin')->firstOrFail();
    }

    public function test_first_run_creates_admin_with_default_roles(): void {
        $this->assertSame(FormStatus::ACTIVE, $this->admin()->status);
        $this->assertTrue($this->admin()->roles()->where('name', 'System Manager')->exists());
        $this->assertTrue(Role::where('name', 'Finance Officer')->exists());
    }

    public function test_reseeding_does_not_reactivate_a_deactivated_admin_or_restore_its_roles(): void {
        $admin = $this->admin();
        $admin->update(['status' => FormStatus::INACTIVE]);
        $admin->roles()->detach();

        $this->seed(AdministratorSeeder::class);

        $admin->refresh();
        $this->assertNotSame(FormStatus::ACTIVE, $admin->status);
        $this->assertSame(0, $admin->roles()->count());
    }

    public function test_reseeding_does_not_reenable_a_disabled_role_or_restore_a_deleted_one(): void {
        Role::where('name', 'Finance Officer')->firstOrFail()->update(['is_disabled' => true]);
        Role::where('name', 'Auditor')->first()?->delete();

        $this->seed(AdministratorSeeder::class);

        $this->assertTrue(Role::where('name', 'Finance Officer')->firstOrFail()->is_disabled);
        $this->assertSame(0, Role::where('name', 'Auditor')->count());
    }

    public function test_reseeding_keeps_custom_permission_rules(): void {
        $role       = Role::where('name', 'Finance Officer')->firstOrFail();
        $permission = Permission::where('model', JournalVoucher::class)->firstOrFail();
        $rule       = RolePermission::where('role_id', $role->id)->where('permission_id', $permission->id)->firstOrFail();
        $rule->update(['permissions' => ['select' => true, 'read' => true]]);

        $other = RolePermission::where('role_id', $role->id)->where('permission_id', '!=', $permission->id)->firstOrFail();
        $other->delete();

        $this->seed(AdministratorSeeder::class);

        $this->assertSame(['select' => true, 'read' => true], $rule->fresh()->permissions);
        $this->assertSoftDeleted('role_permissions', ['id' => $other->id]);
        $this->assertSame(0, RolePermission::where('role_id', $role->id)->where('permission_id', $other->permission_id)->count());
    }

    public function test_reseeding_adds_rules_for_new_permissions_to_existing_roles(): void {
        $role       = Role::where('name', 'System Manager')->firstOrFail();
        $permission = Permission::where('model', JournalVoucher::class)->firstOrFail();
        $before     = RolePermission::where('role_id', $role->id)->where('permission_id', $permission->id)->count();
        $this->assertGreaterThan(0, $before);
        RolePermission::withTrashed()->where('role_id', $role->id)->where('permission_id', $permission->id)->forceDelete();

        $this->seed(AdministratorSeeder::class);

        $this->assertSame($before, RolePermission::where('role_id', $role->id)->where('permission_id', $permission->id)->count());
    }

    public function test_reseeding_does_not_change_admin_password(): void {
        $before = $this->admin()->getRawOriginal('password');

        $this->seed(AdministratorSeeder::class);

        $this->assertSame($before, $this->admin()->getRawOriginal('password'));
    }

    public function test_gl_posting_status_seeder_does_not_restore_a_revoked_rule(): void {
        $this->seed(GlPostingStatusPermissionSeeder::class);
        $role = Role::where('name', 'System Manager')->firstOrFail();
        $rule = RolePermission::where('role_id', $role->id)->where('model', GlPostingStatus::class)->firstOrFail();
        $rule->update(['permissions' => ['select' => true]]);

        $this->seed(GlPostingStatusPermissionSeeder::class);

        $this->assertSame(['select' => true], $rule->fresh()->permissions);
    }

    public function test_staging_role_seeder_refuses_to_run_in_production(): void {
        $this->app['env'] = 'production';

        $this->expectException(\RuntimeException::class);

        (new StagingRoleSeeder)->run();
    }
}
