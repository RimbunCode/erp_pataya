<?php

namespace Tests\Feature\Auth;

use App\Enums\FormStatus;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\User\User;
use App\Notifications\UserInvitedNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * SEC-12: akun undangan hanya bisa diaktifkan lewat tautan bertanda tangan di email undangan.
 */
class InvitationActivationTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware([LanguageMiddleware::class]);

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'is_example')) {
            Schema::table('users', fn ($t) => $t->boolean('is_example')->default(false));
        }

        Notification::fake();
    }

    private function invitedUser(array $attributes = []): User {
        return User::factory()->unverified()->create([
            'name'     => 'Diundang',
            'username' => null,
            'password' => null,
            'status'   => FormStatus::INVITED,
            ...$attributes,
        ]);
    }

    /** Tautan diambil dari email yang benar-benar dikirim, bukan dibuat ulang oleh test. */
    private function mailedLink(User $user): string {
        return (new UserInvitedNotification)->toMail($user)->actionUrl;
    }

    /** @return array<string, string> */
    private function payload(array $overrides = []): array {
        return [
            'name'                  => 'Nama Baru',
            'username'              => 'namabaru',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
            ...$overrides,
        ];
    }

    private function assertUntouched(User $user): void {
        $fresh = $user->fresh();
        $this->assertSame(FormStatus::INVITED, $fresh->status);
        $this->assertNull($fresh->password);
        $this->assertNull($fresh->username);
        $this->assertSame($user->name, $fresh->name);
    }

    private function assertLinkRejected(string $url, User ...$untouched): void {
        foreach ([$this->get($url), $this->post($url, $this->payload())] as $response) {
            $response->assertRedirect(route('login'));
            $response->assertSessionHasErrors('status');
        }
        $this->assertGuest();
        foreach ($untouched as $user) {
            $this->assertUntouched($user);
        }
    }

    public function test_opening_the_mailed_link_shows_the_form_without_changing_anything(): void {
        $user = $this->invitedUser();
        $link = $this->mailedLink($user);

        $this->get($link)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auth/Register', false)
            ->where('email', $user->email)
            ->where('name', $user->name)
            ->has('submitUrl'));

        $this->assertGuest();
        $this->assertUntouched($user);
    }

    /** Tautan bertanda tangan tidak boleh ikut terbawa ke situs lain lewat header Referer. */
    public function test_invitation_pages_never_send_a_referrer(): void {
        $link = $this->mailedLink($this->invitedUser());

        $this->get($link)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->post($link, $this->payload(['password_confirmation' => 'beda']))
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    public function test_mailed_link_activates_only_the_invited_user(): void {
        $user  = $this->invitedUser(['email' => 'undangan@example.com']);
        $other = $this->invitedUser(['email' => 'lain@example.com']);

        $response = $this->post($this->mailedLink($user), $this->payload(['email' => 'lain@example.com']));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);

        $fresh = $user->fresh();
        $this->assertSame(FormStatus::ACTIVE, $fresh->status);
        $this->assertSame('undangan@example.com', $fresh->email);
        $this->assertSame('namabaru', $fresh->username);
        $this->assertTrue(Hash::check('password123', $fresh->password));
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertUntouched($other);
        $this->assertSame(2, User::count());
    }

    public function test_submit_url_given_to_the_page_activates_the_account(): void {
        $user      = $this->invitedUser();
        $submitUrl = null;

        $this->get($this->mailedLink($user))->assertInertia(function (AssertableInertia $page) use (&$submitUrl) {
            $submitUrl = $page->toArray()['props']['submitUrl'];
        });

        $this->post($submitUrl, $this->payload())->assertRedirect(route('dashboard', absolute: false));
        $this->assertSame(FormStatus::ACTIVE, $user->fresh()->status);
    }

    public function test_link_cannot_be_used_twice(): void {
        $user = $this->invitedUser();
        $link = $this->mailedLink($user);

        $this->post($link, $this->payload())->assertSessionHasNoErrors();
        auth()->logout();

        $response = $this->post($link, $this->payload(['username' => 'pengambil', 'password' => 'passwordlain', 'password_confirmation' => 'passwordlain']));

        $response->assertRedirect(route('login'));
        $response->assertSessionHasErrors('status');
        $this->assertGuest();
        $this->assertSame('namabaru', $user->fresh()->username);
        $this->assertTrue(Hash::check('password123', $user->fresh()->password));
    }

    public function test_expired_link_is_rejected(): void {
        $user = $this->invitedUser();
        $link = $this->mailedLink($user);

        $this->travel((int) config('auth.invitation.expire_days') + 1)->days();

        $this->assertLinkRejected($link, $user);
    }

    public function test_tampered_links_are_rejected(): void {
        $user  = $this->invitedUser();
        $other = $this->invitedUser();
        $link  = $this->mailedLink($user);

        $this->assertLinkRejected(str_replace($user->id, $other->id, $link), $user, $other);
        $this->assertLinkRejected(str_replace(sha1($user->email), sha1($other->email), $link), $user, $other);
        $this->assertLinkRejected(preg_replace('/([?&])signature=[^&]+/', '$1signature=palsu', $link), $user);
        $this->assertLinkRejected(strtok($link, '?'), $user);
        $this->assertLinkRejected(preg_replace('/expires=\d+/', 'expires=9999999999', $link), $user);
    }

    public function test_link_dies_when_the_invited_email_changes(): void {
        $user = $this->invitedUser();
        $link = $this->mailedLink($user);

        $user->update(['email' => 'dikoreksi@example.com']);

        $this->assertLinkRejected($link, $user->fresh());
    }

    public function test_link_of_a_deleted_user_is_rejected(): void {
        $user = $this->invitedUser();
        $link = $this->mailedLink($user);
        $user->delete();

        $this->post($link, $this->payload())->assertSessionHasErrors('status');

        $this->assertGuest();
        $this->assertNull(User::withTrashed()->find($user->id)->password);
    }

    public function test_link_does_not_overwrite_an_account_that_already_has_a_password(): void {
        $user = $this->invitedUser(['password' => 'password-lama']);

        $this->post($this->mailedLink($user), $this->payload())->assertSessionHasErrors('status');

        $this->assertTrue(Hash::check('password-lama', $user->fresh()->password));
    }

    public function test_activation_rejects_a_taken_username(): void {
        User::factory()->create(['username' => 'dipakai']);
        $user = $this->invitedUser();

        $this->post($this->mailedLink($user), $this->payload(['username' => 'dipakai']))
            ->assertSessionHasErrors('username');

        $this->assertUntouched($user);
    }

    public function test_activation_rejects_a_username_the_profile_form_would_refuse(): void {
        $user = $this->invitedUser();

        $this->post($this->mailedLink($user), $this->payload(['username' => 'nama baru']))
            ->assertSessionHasErrors('username');

        $this->assertUntouched($user);
    }

    public function test_invited_user_cannot_request_a_password_reset(): void {
        $user = $this->invitedUser();

        // Jawaban netral (V-14); SEC-12 hanya melarang tautannya terkirim.
        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();

        Notification::assertNotSentTo($user, ResetPassword::class);
    }

    public function test_invited_user_cannot_set_a_password_with_a_reset_token(): void {
        $user  = $this->invitedUser();
        $token = Password::createToken($user);

        $this->post(route('password.store'), [
            'token'                 => $token,
            'email'                 => $user->email,
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('email');

        $this->assertUntouched($user);
    }

    public function test_active_user_can_still_request_a_password_reset(): void {
        $user = User::factory()->create(['status' => FormStatus::ACTIVE]);

        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_setup_page_cannot_give_an_invited_account_a_password(): void {
        $user = $this->invitedUser();

        $this->actingAs($user)->put(route('setup.update'), $this->payload(['email' => $user->email]))
            ->assertForbidden();

        $this->assertUntouched($user);
    }

    public function test_setup_page_does_not_activate_an_invited_account(): void {
        $user = $this->invitedUser(['username' => 'sudahada', 'password' => 'password-lama']);
        $user->branches()->attach(Branch::create(['name' => 'Cabang'])->id);

        $this->actingAs($user)->put(route('setup.update'), [
            'name'     => 'Diundang',
            'username' => 'sudahada',
            'email'    => $user->email,
        ])->assertSessionHasNoErrors();

        $this->assertSame(FormStatus::INVITED, $user->fresh()->status);
    }
}
