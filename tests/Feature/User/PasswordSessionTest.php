<?php

namespace Tests\Feature\User;

use App\Enums\FormStatus;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Kata sandi berubah: sesi lain pengguna itu diakhiri. */
class PasswordSessionTest extends TestCase {
    use RefreshDatabase;

    private const NEW = 'Sandi-Baru-9!x';

    private User $user;
    private string $current;

    protected function setUp(): void {
        parent::setUp();
        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        $this->user    = User::factory()->create(['password' => 'lama-rahasia', 'status' => FormStatus::ACTIVE, 'remember_token' => 'token-lama']);
        $this->current = Str::random(40);
        foreach ([$this->current, 'sesi-lain'] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
        }
    }

    private function assertResetToken(bool $exists): void {
        $this->assertSame($exists, DB::table('password_reset_tokens')->where('email', $this->user->email)->exists());
    }

    private function signedIn(): static {
        return $this->withCookie('lang', 'en')->withCookie((string) config('session.cookie'), $this->current)->actingAs($this->user);
    }

    private function assertEnded(bool $currentKept): void {
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-lain']);
        $this->assertSame($currentKept, DB::table('sessions')->where('id', $this->current)->exists());
        $this->assertNotSame('token-lama', $this->user->fresh()->remember_token);
        $this->assertResetToken(false);
    }

    public function test_changing_own_password_keeps_only_the_current_session(): void {
        Password::createToken($this->user);

        $this->signedIn()->put(route('password.update'), ['current_password' => 'lama-rahasia', 'password' => self::NEW, 'password_confirmation' => self::NEW])
            ->assertSessionHasNoErrors();

        $this->assertEnded(true);
    }

    public function test_reset_by_link_ends_every_session(): void {
        $this->withCookie('lang', 'en')->post(route('password.store'), [
            'token'    => Password::createToken($this->user),
            'email'    => $this->user->email,
            'password' => self::NEW, 'password_confirmation' => self::NEW,
        ])->assertSessionHasNoErrors();

        $this->assertEnded(false);
    }

    public function test_setup_ends_sessions_only_when_the_password_changes(): void {
        $profile = ['name' => 'Nama Baru', 'email' => $this->user->email, 'username' => $this->user->username];

        Password::createToken($this->user);
        $this->signedIn()->put(route('setup.update'), $profile)->assertSessionHasNoErrors();
        $this->assertResetToken(true);
        $this->assertDatabaseHas('sessions', ['id' => 'sesi-lain']);
        $this->assertSame('token-lama', $this->user->fresh()->remember_token);

        $this->signedIn()->put(route('setup.update'), [...$profile, 'current_password' => 'lama-rahasia', 'password' => self::NEW, 'password_confirmation' => self::NEW])
            ->assertSessionHasNoErrors();
        $this->assertEnded(true);
    }

    public function test_setup_is_throttled(): void {
        foreach (range(1, 6) as $attempt) {
            $this->signedIn()->put(route('setup.update'), [])->assertStatus(302);
        }

        $this->signedIn()->put(route('setup.update'), [])->assertStatus(429);
    }
}
