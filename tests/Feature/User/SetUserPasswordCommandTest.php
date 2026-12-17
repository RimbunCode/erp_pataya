<?php

namespace Tests\Feature\User;

use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SetUserPasswordCommandTest extends TestCase {
    use RefreshDatabase;

    public function test_sets_password_from_hidden_prompt(): void {
        $user = User::factory()->create(['username' => 'operator-x']);

        $this->artisan('users:set-password', ['username' => 'operator-x'])
            ->expectsQuestion('Sandi baru (minimal 12 karakter)', 'Sandi-Panjang-Aman-9')
            ->expectsQuestion('Ulangi sandi baru', 'Sandi-Panjang-Aman-9')
            ->expectsOutputToContain('Sandi pengguna diperbarui.')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('Sandi-Panjang-Aman-9', $user->fresh()->password));
    }

    public function test_rejects_short_or_mismatching_passwords(): void {
        $user = User::factory()->create(['username' => 'operator-y']);
        $old  = $user->password;

        $this->artisan('users:set-password', ['username' => 'operator-y'])
            ->expectsQuestion('Sandi baru (minimal 12 karakter)', 'pendek')
            ->assertFailed();

        $this->artisan('users:set-password', ['username' => 'operator-y'])
            ->expectsQuestion('Sandi baru (minimal 12 karakter)', 'Sandi-Panjang-Aman-9')
            ->expectsQuestion('Ulangi sandi baru', 'Sandi-Panjang-Aman-8')
            ->assertFailed();

        $this->assertSame($old, $user->fresh()->password);
    }

    public function test_generate_prints_a_random_password_once_and_stores_its_hash(): void {
        $user = User::factory()->create(['username' => 'operator-z']);

        $this->artisan('users:set-password', ['username' => 'operator-z', '--generate' => true])
            ->expectsOutputToContain('Sandi baru (tampil sekali')
            ->assertSuccessful();

        $this->assertFalse(Hash::check('password', $user->fresh()->password));
    }

    public function test_unknown_user_fails(): void {
        $this->artisan('users:set-password', ['username' => 'tidak-ada', '--generate' => true])
            ->assertFailed();
    }
}
