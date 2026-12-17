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
 * Sandi tetap `admin` hanya untuk lingkungan `local` dan `testing`, bukan karena APP_DEBUG menyala.
 */
class AdminInitialPasswordTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class, JournalVoucher::class]);
        $this->branch->forceFill(['is_main_branch' => true])->save();
        User::withoutGlobalScope('exclude_example_data')->where('username', 'admin')->forceDelete();
    }

    private function asProduction(bool $debug = false, ?string $initialPassword = null): void {
        $this->app['env'] = 'production';
        config(['app.debug' => $debug, 'app.admin_initial_password' => $initialPassword]);
    }

    /**
     * Seed lalu kembalikan SEMUA keluaran: stdout PHP (mis. `print_r`/`echo`, tempat kebocoran lama) dan keluaran Artisan.
     */
    private function seedAdmin(): string {
        ob_start();
        Artisan::call('db:seed', ['--class' => AdministratorSeeder::class, '--force' => true]);
        $stdout = (string) ob_get_clean();

        return $stdout . Artisan::output();
    }

    private function admin(): User {
        return User::withoutGlobalScope('exclude_example_data')->where('username', 'admin')->firstOrFail();
    }

    public function test_testing_environment_keeps_the_fixed_test_password(): void {
        $this->assertTrue($this->app->environment('testing'));

        $this->seedAdmin();

        $this->assertTrue(Hash::check('admin', $this->admin()->password));
    }

    public function test_production_with_debug_on_never_gets_the_fixed_password(): void {
        $this->asProduction(debug: true);

        $output = $this->seedAdmin();

        $this->assertFalse(Hash::check('admin', $this->admin()->password));
        $this->assertStringContainsString('users:set-password', $output);
    }

    public function test_configured_initial_password_is_used_and_never_printed(): void {
        $this->asProduction(initialPassword: 'Sandi-Awal-Server-42');

        $output = $this->seedAdmin();

        $this->assertTrue(Hash::check('Sandi-Awal-Server-42', $this->admin()->password));
        $this->assertStringNotContainsString('Sandi-Awal-Server-42', $output);
        $this->assertStringContainsString('ADMIN_INITIAL_PASSWORD', $output);
    }

    public function test_configured_password_is_not_printed_even_with_debug_on(): void {
        $this->asProduction(debug: true, initialPassword: 'Sandi-Awal-Server-42');

        $output = $this->seedAdmin();

        $this->assertTrue(Hash::check('Sandi-Awal-Server-42', $this->admin()->password));
        $this->assertStringNotContainsString('Sandi-Awal-Server-42', $output);
    }

    public function test_without_configured_password_a_random_one_is_set_and_nothing_secret_is_printed(): void {
        $this->asProduction();

        $output = $this->seedAdmin();

        $this->assertFalse(Hash::check('admin', $this->admin()->password));
        $this->assertStringNotContainsString('Admin Password', $output);
        $this->assertStringContainsString('users:set-password', $output);

        // Tidak ada token panjang (calon sandi acak 32 karakter) di keluaran yang cocok dengan hash admin.
        preg_match_all('/\S{20,}/', $output, $matches);
        foreach ($matches[0] as $token) {
            $this->assertFalse(Hash::check($token, $this->admin()->password), 'Sandi acak tercetak ke keluaran.');
        }
    }

    public function test_too_short_configured_password_is_ignored_with_a_specific_warning(): void {
        $this->asProduction(initialPassword: 'pendek');

        $output = $this->seedAdmin();

        $this->assertFalse(Hash::check('pendek', $this->admin()->password));
        $this->assertStringNotContainsString('pendek', str_replace('ADMIN_INITIAL_PASSWORD diabaikan karena kurang dari', '', $output));
        $this->assertStringContainsString('ADMIN_INITIAL_PASSWORD diabaikan', $output);
    }

    public function test_rerun_does_not_change_the_password_of_an_existing_admin(): void {
        $this->asProduction(initialPassword: 'Sandi-Awal-Server-42');
        $this->seedAdmin();
        config(['app.admin_initial_password' => 'Sandi-Lain-Yang-Baru-1']);

        $this->seedAdmin();

        $this->assertTrue(Hash::check('Sandi-Awal-Server-42', $this->admin()->password));
    }
}
