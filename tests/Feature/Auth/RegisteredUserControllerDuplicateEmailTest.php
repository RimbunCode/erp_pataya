<?php

namespace Tests\Feature\Auth;

use App\Enums\FormStatus;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\User\User;
use App\Notifications\UserInvitedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RegisteredUserControllerDuplicateEmailTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([LanguageMiddleware::class]);

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'is_example')) {
            Schema::table('users', fn ($t) => $t->boolean('is_example')->default(false));
        }
    }

    /** @return array<string, string> */
    private function payload(string $email): array {
        return [
            'name'                  => 'Second Try',
            'username'              => 'secondtry',
            'email'                 => $email,
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ];
    }

    public function test_register_without_invitation_creates_nothing(): void {
        $this->get('/register')->assertNotFound();
        $this->post('/register', $this->payload('orang-asing@example.com'))->assertNotFound();

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_register_cannot_take_over_an_invited_account(): void {
        Notification::fake();

        $invited = User::factory()->create([
            'name'     => 'Diundang',
            'username' => null,
            'email'    => 'diundang@example.com',
            'password' => null,
            'status'   => FormStatus::INVITED,
        ]);

        $this->post('/register', $this->payload('diundang@example.com'))->assertNotFound();

        $this->assertGuest();
        $fresh = $invited->fresh();
        $this->assertSame(FormStatus::INVITED, $fresh->status);
        $this->assertSame('Diundang', $fresh->name);
        $this->assertNull($fresh->username);
        $this->assertNull($fresh->password);
    }

    public function test_register_is_rejected_when_email_belongs_to_abandoned_oauth_signup(): void {
        $abandoned = User::factory()->create([
            'email'    => 'oauth-abandoned@example.com',
            'password' => null,
            'status'   => FormStatus::PRE_REGISTERED,
        ]);

        $this->post('/register', $this->payload('oauth-abandoned@example.com'))->assertNotFound();

        $this->assertGuest();
        $this->assertSame(1, User::where('email', 'oauth-abandoned@example.com')->count());
        $this->assertNull($abandoned->fresh()->password);
    }

    public function test_invitation_works_when_abandoned_oauth_row_was_soft_deleted(): void {
        Notification::fake();

        $old = User::factory()->create([
            'email'    => 'soft-deleted@example.com',
            'password' => null,
            'status'   => FormStatus::PRE_REGISTERED,
        ]);
        $old->delete();

        $invited = User::factory()->create([
            'username' => null,
            'email'    => 'soft-deleted@example.com',
            'password' => null,
            'status'   => FormStatus::INVITED,
        ]);

        $response = $this->post(
            (new UserInvitedNotification)->toMail($invited)->actionUrl,
            $this->payload('soft-deleted@example.com'),
        );

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($invited);
        $this->assertNull(User::withTrashed()->find($old->id)->password);
        $this->assertSame(2, User::withTrashed()->where('email', 'soft-deleted@example.com')->count());
    }
}
