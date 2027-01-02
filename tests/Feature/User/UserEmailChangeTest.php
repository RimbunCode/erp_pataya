<?php

namespace Tests\Feature\User;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\User\Role;
use App\Models\User\User;
use App\Notifications\AnonymousEmailNotifiable;
use App\Notifications\EmailChangedNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class UserEmailChangeTest extends TestCase {
    use RefreshDatabase;

    private User $admin;
    private User $target;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            if (! Schema::hasColumn($tableInfo['name'], 'is_example')) {
                Schema::table($tableInfo['name'], fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        User::initPermissions();

        $this->admin  = User::factory()->create();
        $this->target = User::factory()->create(['email' => 'lama@example.com']);
        // Mengubah pengguna lain mewajibkan cabang bawaan.
        $branch = Branch::factory()->create();
        $this->target->branches()->attach($branch->id);
        $this->target->forceFill(['default_branch_id' => $branch->id])->save();
        Notification::fake();
    }

    private function updateEmail(User $actor, User $user, string $email): TestResponse {
        return $this->actingAs($actor)
            ->withSession([
                'permissions'         => [User::class => [0 => [['model' => User::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'write' => true]]]]],
                'permissions_version' => '0|0|0|0',
                'currentBranch'       => null,
            ])
            ->put(route('users.update', $user), [
                'id'                => $user->id,
                'name'              => $user->name,
                'email'             => $email,
                'username'          => 'pengguna_uji',
                'default_branch_id' => $user->default_branch_id,
            ]);
    }

    private function sessionRow(User $user, string $id): void {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
    }

    public function test_changing_another_users_email_requires_reverification(): void {
        $this->sessionRow($this->target, 'sesi-lain');
        Password::createToken($this->target);
        $token = $this->target->remember_token;

        $this->updateEmail($this->admin, $this->target, 'baru@example.com')->assertSessionHasNoErrors();

        $fresh = $this->target->fresh();
        $this->assertNull($fresh->email_verified_at);
        $this->assertTrue($fresh->hasUnverifiedEmailChange());
        $this->assertNotSame($token, $fresh->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'sesi-lain']);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'lama@example.com']);
        Notification::assertSentTo($fresh, VerifyEmail::class);
        Notification::assertSentTo(new AnonymousEmailNotifiable('lama@example.com'), EmailChangedNotification::class);
    }

    public function test_protected_account_email_needs_role_management(): void {
        $manager = Role::create(['name' => Role::SYSTEM_MANAGER]);
        $this->target->roles()->attach($manager->id);

        $this->updateEmail($this->admin, $this->target, 'baru@example.com')->assertSessionHasErrors('email');
        $this->assertSame('lama@example.com', $this->target->fresh()->email);

        $this->admin->roles()->attach($manager->id);
        $this->updateEmail($this->admin, $this->target, 'baru@example.com')->assertSessionHasNoErrors();
    }

    public function test_invited_account_with_access_is_protected_too(): void {
        $this->target->forceFill(['status' => FormStatus::INVITED, 'password' => null])->save();

        $this->updateEmail($this->admin, $this->target, 'baru@example.com')->assertSessionHasErrors('email');
        $this->assertSame('lama@example.com', $this->target->fresh()->email);
    }

    public function test_case_only_change_does_nothing(): void {
        $this->updateEmail($this->admin, $this->target, 'Lama@example.com')->assertSessionHasNoErrors();

        $this->assertNotNull($this->target->fresh()->email_verified_at);
        Notification::assertNothingSent();
    }

    public function test_email_of_another_user_is_rejected(): void {
        User::factory()->create(['email' => 'dipakai@example.com']);

        $this->updateEmail($this->admin, $this->target, 'dipakai@example.com')->assertSessionHasErrors('email');
    }

    public function test_no_reset_link_until_the_new_address_is_verified(): void {
        $this->target->forceFill(['email_verified_at' => null, 'email_changed_at' => now()])->save();
        auth()->logout();

        $this->post(route('password.email'), ['email' => 'lama@example.com'])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'lama@example.com']);
    }

    public function test_unverified_account_without_an_email_change_can_still_reset(): void {
        $this->target->forceFill(['email_verified_at' => null])->save();

        $this->post(route('password.email'), ['email' => 'lama@example.com'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('password_reset_tokens', ['email' => 'lama@example.com']);
    }
}
