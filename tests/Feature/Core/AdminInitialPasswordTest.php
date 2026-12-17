<?php

namespace Tests\Feature\Core;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\JournalVoucher;
use App\Models\User\User;
use Database\Seeders\AdministratorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Sandi awal akun admin di lingkungan non-lokal tidak boleh tercetak ke keluaran seeder (log CI/Actions): diambil dari
 * `ADMIN_INITIAL_PASSWORD` atau dibuat acak lalu diatur operator lewat `users:set-password` (17 Desember 2026).
 */
class AdminInitialPasswordTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class, JournalVoucher::class]);
        $this->branch->forceFill(['is_main_branch' => true])->save();
        User::withoutGlobalScope('exclude_example_data')->where('username', 'admin')->forceDelete();
    }

    private function seedAdmin(): string {
        Artisan::call('db:seed', ['--class' => AdministratorSeeder::class, '--force' => true]);

        return Artisan::output();
    }

    private function admin(): User {
        return User::withoutGlobalScope('exclude_example_data')->where('username', 'admin')->firstOrFail();
    }

    public function test_local_debug_keeps_the_fixed_test_password(): void {
        config(['app.debug' => true]);

        $this->seedAdmin();

        $this->assertTrue(Hash::check('admin', $this->admin()->password));
    }

    public function test_configured_initial_password_is_used_and_never_printed(): void {
        config(['app.debug' => false, 'app.admin_initial_password' => 'Sandi-Awal-Server-42']);

        $output = $this->seedAdmin();

        $this->assertTrue(Hash::check('Sandi-Awal-Server-42', $this->admin()->password));
        $this->assertStringNotContainsString('Sandi-Awal-Server-42', $output);
        $this->assertStringContainsString('ADMIN_INITIAL_PASSWORD', $output);
    }

    public function test_without_configured_password_a_random_one_is_set_and_nothing_secret_is_printed(): void {
        config(['app.debug' => false, 'app.admin_initial_password' => null]);

        $output = $this->seedAdmin();

        $this->assertFalse(Hash::check('admin', $this->admin()->password));
        $this->assertStringNotContainsString('Admin Password', $output);
        $this->assertStringContainsString('users:set-password', $output);
    }

    public function test_too_short_configured_password_is_ignored(): void {
        config(['app.debug' => false, 'app.admin_initial_password' => 'pendek']);

        $output = $this->seedAdmin();

        $this->assertFalse(Hash::check('pendek', $this->admin()->password));
        $this->assertStringNotContainsString('pendek', $output);
    }

    public function test_rerun_does_not_change_the_password_of_an_existing_admin(): void {
        config(['app.debug' => false, 'app.admin_initial_password' => 'Sandi-Awal-Server-42']);
        $this->seedAdmin();
        config(['app.admin_initial_password' => 'Sandi-Lain-Yang-Baru-1']);

        $this->seedAdmin();

        $this->assertTrue(Hash::check('Sandi-Awal-Server-42', $this->admin()->password));
    }
}
