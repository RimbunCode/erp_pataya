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
use Illuminate\Support\Facades\Artisan;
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
        $rule->update(['permissions' => ['select' => true, 'read' => true, 'submit' => false]]);

        $other = RolePermission::where('role_id', $role->id)->where('permission_id', '!=', $permission->id)->firstOrFail();
        $other->delete();

        $this->seed(AdministratorSeeder::class);

        $kept = $rule->fresh()->permissions;
        $this->assertTrue($kept['select'] && $kept['read']);
        $this->assertFalse($kept['submit']);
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

    public function test_reseeding_does_not_print_a_password_when_admin_already_exists(): void {
        config(['app.debug' => false]);
        $before = $this->admin()->getRawOriginal('password');

        ob_start();
        $this->seed(AdministratorSeeder::class);
        $output = ob_get_clean();

        $this->assertStringNotContainsString('Admin Password', $output);

        $this->assertSame($before, $this->admin()->getRawOriginal('password'));
    }

    public function test_reseeding_does_not_recreate_a_deleted_admin_account(): void {
        config(['app.debug' => false]);
        $this->admin()->delete();

        ob_start();
        $this->seed(AdministratorSeeder::class);
        $output = ob_get_clean();

        $this->assertStringNotContainsString('Admin Password', $output);

        $this->assertSame(0, User::withoutGlobalScope('exclude_example_data')->where('username', 'admin')->count());
    }

    public function test_reseeding_adds_only_new_action_keys_to_existing_rules(): void {
        $role       = Role::where('name', 'System Manager')->firstOrFail();
        $permission = Permission::where('model', JournalVoucher::class)->firstOrFail();
        $rule       = RolePermission::where('role_id', $role->id)->where('permission_id', $permission->id)->where('only_creator', false)->firstOrFail();
        $full       = $rule->permissions;
        $this->assertTrue($full['submit']);

        // Rilis lama: aksi `print` belum ada di baris; admin mencabut `submit` dan menambah kunci sendiri.
        $old = $full;
        unset($old['print']);
        $old['submit'] = false;
        $rule->update(['permissions' => $old]);

        $this->seed(AdministratorSeeder::class);
        $first = $rule->fresh()->permissions;
        $this->seed(AdministratorSeeder::class);

        $this->assertSame($full['print'], $first['print']);
        $this->assertFalse($first['submit']);
        $this->assertSame($first, $rule->fresh()->permissions);
    }

    public function test_reseeding_does_not_revive_a_revoked_rule_when_adding_action_keys(): void {
        $role       = Role::where('name', 'System Manager')->firstOrFail();
        $permission = Permission::where('model', JournalVoucher::class)->firstOrFail();
        $rule       = RolePermission::where('role_id', $role->id)->where('permission_id', $permission->id)->where('only_creator', false)->firstOrFail();
        $rule->update(['permissions' => ['select' => true]]);
        $rule->delete();

        $this->seed(AdministratorSeeder::class);

        $this->assertTrue(RolePermission::withTrashed()->find($rule->id)->trashed());
        $this->assertSame(['select' => true], RolePermission::withTrashed()->find($rule->id)->permissions);
    }

    public function test_live_rule_wins_over_a_deleted_rule_with_the_same_key_when_adding_action_keys(): void {
        $role       = Role::where('name', 'System Manager')->firstOrFail();
        $permission = Permission::where('model', JournalVoucher::class)->firstOrFail();
        $rule       = RolePermission::where('role_id', $role->id)->where('permission_id', $permission->id)->where('only_creator', false)->firstOrFail();
        $old        = $rule->replicate();
        $old->forceFill(['permissions' => ['select' => true]])->save();
        $old->delete();
        $rule->update(['permissions' => ['select' => true]]);

        $this->seed(AdministratorSeeder::class);

        $keys = array_keys($rule->fresh()->permissions);
        $this->assertContains('select', $keys);
        $this->assertGreaterThan(1, count($keys), 'Kunci aksi baru ditambahkan ke baris hidup.');
        $this->assertSame(['select' => true], RolePermission::withTrashed()->find($old->id)->permissions);
    }

    public function test_gl_posting_status_seeder_does_not_restore_a_revoked_rule(): void {
        $this->seed(GlPostingStatusPermissionSeeder::class);
        $role = Role::where('name', 'System Manager')->firstOrFail();
        $rule = RolePermission::where('role_id', $role->id)->where('model', GlPostingStatus::class)->firstOrFail();
        $rule->update(['permissions' => ['select' => true]]);

        $this->seed(GlPostingStatusPermissionSeeder::class);

        $this->assertSame(['select' => true], $rule->fresh()->permissions);
    }

    public function test_staging_role_seeder_never_prints_the_random_passwords(): void {
        $this->app['env'] = 'staging';
        config(['app.staging_seed_password' => null]);

        ob_start();
        Artisan::call('db:seed', ['--class' => StagingRoleSeeder::class, '--force' => true]);
        $output = ob_get_clean() . Artisan::output();

        $this->assertStringNotContainsString('password:', $output);
        $this->assertStringContainsString('users:set-password', $output);
    }

    public function test_staging_role_seeder_refuses_to_run_in_production(): void {
        $this->app['env'] = 'production';

        $this->expectException(\RuntimeException::class);

        (new StagingRoleSeeder)->run();
    }
}
