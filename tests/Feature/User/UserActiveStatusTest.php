<?php

namespace Tests\Feature\User;

use App\Enums\FormStatus;
use App\Models\User\Role;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Nonaktifkan/aktifkan pengguna dari rincian (spec `invite-user`, 1 Januari 2027). */
class UserActiveStatusTest extends TestCase {
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        $this->actor = User::factory()->create(['status' => FormStatus::ACTIVE]);
    }

    private function setActive(User $user, mixed $active, bool $write = true, bool $manageRoles = false) {
        return $this
            ->withSession([
                'permissions' => [User::class => [0 => [[
                    'model'        => User::class,
                    'level'        => 0,
                    'only_creator' => false,
                    'permissions'  => ['select' => true, 'read' => true, 'write' => $write, 'manage_roles' => $manageRoles],
                ]]]],
                'permissions_version' => '0|0|0|0',
                'currentBranch'       => null,
            ])
            ->withCookie('lang', 'en')
            ->actingAs($this->actor)
            ->put(route('users.setActive', $user->id), ['active' => $active]);
    }

    public function test_deactivating_ends_every_session_and_activating_restores_access(): void {
        $user = User::factory()->create(['status' => FormStatus::ACTIVE, 'remember_token' => 'lama']);
        foreach ([$user, $this->actor] as $owner) {
            DB::table('sessions')->insert(['id' => "sesi-{$owner->id}", 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }

        $this->setActive($user, false)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(FormStatus::INACTIVE, $user->fresh()->status);
        $this->assertNotSame('lama', $user->fresh()->remember_token);
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['user_id' => $this->actor->id]);

        $this->setActive($user, true)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(FormStatus::ACTIVE, $user->fresh()->status);
    }

    public function test_write_permission_is_required_even_for_the_own_account(): void {
        $user = User::factory()->create(['status' => FormStatus::ACTIVE]);

        $this->setActive($user, false, write: false)->assertForbidden();
        $this->setActive($this->actor, false, write: false)->assertForbidden();

        $this->assertSame(FormStatus::ACTIVE, $user->fresh()->status);
    }

    public function test_own_account_pending_invitation_and_malformed_input_are_rejected(): void {
        $invited = User::factory()->create(['status' => FormStatus::INVITED, 'password' => null]);
        $user    = User::factory()->create(['status' => FormStatus::ACTIVE]);

        $this->setActive($this->actor, false)->assertSessionHasErrors('status');
        $this->setActive($invited, true)->assertSessionHasErrors('status');
        $this->setActive($user, ['x'])->assertSessionHasErrors('active');

        $this->assertSame(FormStatus::ACTIVE, $this->actor->fresh()->status);
        $this->assertSame(FormStatus::INVITED, $invited->fresh()->status);
        $this->assertSame(FormStatus::ACTIVE, $user->fresh()->status);
    }

    /** Nonaktif lalu aktif tidak boleh melewati aktivasi undangan atau `/setup`. */
    public function test_accounts_that_have_not_finished_registration_keep_their_status(): void {
        foreach ([FormStatus::PRE_REGISTERED, FormStatus::INVITED] as $status) {
            $user = User::factory()->create(['status' => $status]);

            foreach ([false, true] as $active) {
                $this->setActive($user, $active)->assertSessionHasErrors('status');
                $this->assertSame($status, $user->fresh()->status);
            }
        }
    }

    /** Sesi yang tertulis tepat saat penonaktifan tidak memberi akses. */
    public function test_a_leftover_session_of_an_inactive_user_is_signed_out(): void {
        $user = User::factory()->create(['status' => FormStatus::INACTIVE]);

        $this->actingAs($user)->getJson(route('desks.index'))->assertUnauthorized();
        $this->assertGuest('web');

        $this->actingAs($user)->get(route('desks.index'))->assertRedirect(route('login'))->assertSessionHasErrors('status');
        $this->assertGuest('web');
    }

    public function test_only_a_system_manager_or_role_manager_may_change_a_system_manager(): void {
        $role    = Role::create(['name' => Role::SYSTEM_MANAGER]);
        $manager = User::factory()->create(['status' => FormStatus::ACTIVE]);
        $manager->roles()->attach($role->id);
        User::factory()->create(['status' => FormStatus::ACTIVE])->roles()->attach($role->id);

        $this->setActive($manager, false)->assertSessionHasErrors('status');
        $this->assertSame(FormStatus::ACTIVE, $manager->fresh()->status);

        $this->setActive($manager, false, manageRoles: true)->assertSessionHasNoErrors();
        $this->assertSame(FormStatus::INACTIVE, $manager->fresh()->status);

        $this->setActive($manager, true)->assertSessionHasErrors('status');
        $this->actor->roles()->attach($role->id);
        $this->setActive($manager, true)->assertSessionHasNoErrors();
        $this->assertSame(FormStatus::ACTIVE, $manager->fresh()->status);
    }

    public function test_an_inactive_user_cannot_reset_the_password(): void {
        Notification::fake();
        $user  = User::factory()->create(['status' => FormStatus::INACTIVE]);
        $old   = $user->password;
        $token = Password::createToken($user);

        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();
        Notification::assertNothingSentTo($user);

        $this->post(route('password.store'), [
            'token' => $token, 'email' => $user->email, 'password' => 'Baru-2027-xyz', 'password_confirmation' => 'Baru-2027-xyz',
        ])->assertSessionHasErrors('email');
        $this->assertSame($old, $user->fresh()->password);
    }

    public function test_the_last_active_system_manager_cannot_be_deactivated(): void {
        $role    = Role::create(['name' => Role::SYSTEM_MANAGER]);
        $manager = User::factory()->create(['status' => FormStatus::ACTIVE]);
        $manager->roles()->attach($role->id);

        $this->setActive($manager, false, manageRoles: true)->assertSessionHasErrors('status');
        $this->assertSame(FormStatus::ACTIVE, $manager->fresh()->status);

        User::factory()->create(['status' => FormStatus::ACTIVE])->roles()->attach($role->id);
        $this->setActive($manager, false, manageRoles: true)->assertSessionHasNoErrors();
        $this->assertSame(FormStatus::INACTIVE, $manager->fresh()->status);
    }
}
