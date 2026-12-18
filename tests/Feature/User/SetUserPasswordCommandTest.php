<?php

namespace Tests\Feature\User;

use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

        $exit = Artisan::call('users:set-password', ['username' => 'operator-z', '--generate' => true]);
        $out  = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertSame(1, preg_match('/: (\S{24})\s*$/m', $out, $m));
        $this->assertTrue(Hash::check($m[1], $user->fresh()->password));
    }

    public function test_non_interactive_without_generate_fails_and_keeps_the_hash(): void {
        $user = User::factory()->create(['username' => 'operator-n']);
        $old  = $user->password;

        $this->artisan('users:set-password', ['username' => 'operator-n', '--no-interaction' => true])->assertFailed();

        $this->assertSame($old, $user->fresh()->password);
    }

    public function test_revokes_active_database_sessions_of_the_user(): void {
        config(['session.driver' => 'database']);
        $user  = User::factory()->create(['username' => 'operator-s']);
        $other = User::factory()->create();
        foreach ([[$user->id, 's1'], [$other->id, 's2']] as [$uid, $sid]) {
            DB::table('sessions')->insert(['id' => $sid, 'user_id' => $uid, 'payload' => '', 'last_activity' => time()]);
        }

        $this->artisan('users:set-password', ['username' => 'operator-s', '--generate' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_unknown_user_fails(): void {
        $this->artisan('users:set-password', ['username' => 'tidak-ada', '--generate' => true])
            ->assertFailed();
    }
}
