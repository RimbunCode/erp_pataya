<?php

namespace Tests\Feature\User;

use App\Enums\FormStatus;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** T-RBAC-3: pengguna tanpa kata sandi (Google) boleh membuatnya; yang sudah punya tetap wajib kata sandi lama. */
class SetPasswordTest extends TestCase {
    use RefreshDatabase;

    private const NEW = 'Sandi-Baru-9!x';

    private function change(User $user, array $extra = []): TestResponse {
        return $this->withCookie('lang', 'en')->actingAs($user)->put(route('password.update'), ['password' => self::NEW, 'password_confirmation' => self::NEW, ...$extra]);
    }

    public function test_user_without_password_can_create_one(): void {
        $user = User::factory()->create(['password' => null, 'status' => FormStatus::ACTIVE]);

        $this->change($user)->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
    }

    public function test_invited_user_awaiting_activation_cannot_create_a_password(): void {
        $user = User::factory()->create(['password' => null, 'status' => FormStatus::INVITED]);

        $this->change($user)->assertForbidden();
        $this->assertNull($user->fresh()->password);
    }

    public function test_user_with_password_still_needs_the_current_one(): void {
        $user = User::factory()->create(['password' => 'lama-rahasia', 'status' => FormStatus::ACTIVE]);

        $this->change($user)->assertSessionHasErrors('current_password');
        $this->change($user, ['current_password' => 'salah'])->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check('lama-rahasia', $user->fresh()->password));

        $this->change($user, ['current_password' => 'lama-rahasia'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
    }
}
