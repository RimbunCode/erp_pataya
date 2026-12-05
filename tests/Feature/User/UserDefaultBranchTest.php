<?php

namespace Tests\Feature\User;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Sales\Customer;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 5 Desember 2026 (SEC-8): `default_branch_id` hanya boleh cabang milik pengguna yang
 * diedit (pengguna cabang utama: cabang perusahaan mana pun), tanpa menggagalkan data lama yang tidak diubah.
 */
class UserDefaultBranchTest extends TestCase {
    use RefreshDatabase;

    private User $actor;
    private Branch $mainBranch;
    private Branch $own;
    private Branch $foreign;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }

        Notification::fake();

        $this->mainBranch = Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true]);
        $this->own        = Branch::create(['name' => 'Cabang Sendiri', 'code' => 'CS']);
        $this->foreign    = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);
        $this->actor      = $this->userWith([$this->own], $this->own);
    }

    /** @param list<Branch> $branches */
    private function userWith(array $branches, ?Branch $default = null): User {
        $user = User::factory()->create(['status' => FormStatus::ACTIVE, 'default_branch_id' => $default?->id]);
        $user->branches()->attach(array_map(fn (Branch $branch) => $branch->id, $branches));

        return $user;
    }

    private function customerBranch(): Branch {
        return Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
    }

    private function asActor(bool $manageBranches): static {
        BranchScopeCache::forget();

        return $this->withSession([
            'permissions' => [User::class => [0 => [['model' => User::class, 'level' => 0, 'only_creator' => false, 'permissions' => [
                'select' => true, 'read' => true, 'write' => true, 'create' => true, 'manage_roles' => false, 'manage_branches' => $manageBranches,
            ]]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $this->own->id,
        ])->withCookie('lang', 'en')->actingAs($this->actor);
    }

    /** @param array<string, mixed> $data */
    private function save(User $target, array $data, bool $manageBranches = false): TestResponse {
        return $this->asActor($manageBranches)->put(route('users.update', $target), [
            'id'       => $target->id,
            'name'     => 'Nama Baru',
            'email'    => $target->email,
            'username' => $target->username,
            ...$data,
        ]);
    }

    private function assertAccepted(TestResponse $response, User $target, ?string $default): void {
        $response->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($default, $target->fresh()->default_branch_id);
        $this->assertSame('Nama Baru', $target->fresh()->name);
    }

    private function assertRejected(TestResponse $response, User $target): void {
        $before = $target->default_branch_id;
        $response->assertSessionHasErrors('default_branch_id');
        $this->assertSame($before, $target->fresh()->default_branch_id);
    }

    public function test_self_may_choose_an_owned_branch(): void {
        $second = Branch::create(['name' => 'Cabang Kedua', 'code' => 'C2']);
        $this->actor->branches()->attach($second->id);

        $this->assertAccepted($this->save($this->actor, ['default_branch_id' => $second->id]), $this->actor, $second->id);
    }

    public function test_self_cannot_choose_a_branch_that_is_not_owned(): void {
        foreach ([$this->foreign, $this->mainBranch, $this->customerBranch()] as $branch) {
            $this->assertRejected($this->save($this->actor, ['default_branch_id' => $branch->id]), $this->actor);
        }
    }

    public function test_submitted_branches_are_ignored_without_manage_branches(): void {
        $response = $this->save($this->actor, ['branches' => [$this->mainBranch->id], 'default_branch_id' => $this->mainBranch->id]);

        $this->assertRejected($response, $this->actor);
        $this->assertSame([$this->own->id], $this->actor->branches()->pluck('branches.id')->all());
    }

    public function test_edited_user_comes_from_the_route_not_the_body_id(): void {
        $mainUser = $this->userWith([$this->mainBranch], $this->mainBranch);

        $this->assertRejected($this->save($this->actor, ['id' => $mainUser->id, 'default_branch_id' => $this->foreign->id]), $this->actor);
    }

    public function test_main_branch_user_may_choose_any_company_branch_but_not_a_customer_address(): void {
        $this->actor->branches()->attach($this->mainBranch->id);

        $this->assertAccepted($this->save($this->actor, ['default_branch_id' => $this->foreign->id]), $this->actor, $this->foreign->id);
        $this->actor->refresh();
        $this->assertRejected($this->save($this->actor, ['default_branch_id' => $this->customerBranch()->id]), $this->actor);
    }

    public function test_unchanged_legacy_default_does_not_block_saving_the_profile(): void {
        $this->actor->branches()->detach();
        $this->actor->forceFill(['default_branch_id' => $this->mainBranch->id])->save();

        $this->assertAccepted($this->save($this->actor, ['default_branch_id' => $this->mainBranch->id]), $this->actor, $this->mainBranch->id);
        $this->assertAccepted($this->save($this->actor, ['default_branch_id' => $this->mainBranch->id], manageBranches: true), $this->actor, $this->mainBranch->id);
    }

    public function test_unchanged_invalid_default_is_accepted_when_the_same_branches_are_resubmitted(): void {
        $target = $this->userWith([$this->own], $this->foreign);

        $this->assertAccepted($this->save($target, ['branches' => [$this->own->id], 'default_branch_id' => $this->foreign->id], manageBranches: true), $target, $this->foreign->id);
    }

    public function test_admin_follows_the_branches_submitted_in_the_same_request(): void {
        $target = $this->userWith([$this->own], $this->own);

        $this->assertAccepted($this->save($target, ['branches' => [$this->foreign->id], 'default_branch_id' => $this->foreign->id], manageBranches: true), $target, $this->foreign->id);
        $target->refresh();
        // `own` baru saja dicabut, jadi tidak lagi boleh dipilih.
        $this->assertRejected($this->save($target, ['branches' => [$this->foreign->id], 'default_branch_id' => $this->own->id], manageBranches: true), $target);
    }

    public function test_admin_cannot_remove_the_branch_that_stays_as_default(): void {
        $target = $this->userWith([$this->own, $this->foreign], $this->own);

        $this->assertRejected($this->save($target, ['branches' => [$this->foreign->id], 'default_branch_id' => $this->own->id], manageBranches: true), $target);
    }

    public function test_admin_granting_the_main_branch_may_set_any_company_default(): void {
        $target = $this->userWith([$this->own], $this->own);

        $this->assertAccepted($this->save($target, ['branches' => [$this->mainBranch->id], 'default_branch_id' => $this->foreign->id], manageBranches: true), $target, $this->foreign->id);
    }

    public function test_actor_without_manage_branches_follows_the_targets_stored_branches(): void {
        $target = $this->userWith([$this->foreign], $this->foreign);

        $this->assertRejected($this->save($target, ['default_branch_id' => $this->own->id]), $target);
        $this->assertAccepted($this->save($target, ['default_branch_id' => $this->foreign->id]), $target, $this->foreign->id);
    }

    public function test_new_user_default_must_come_from_the_submitted_branches(): void {
        $invite = fn (array $data) => $this->asActor(true)->post(route('users.store'), ['name' => 'Pengguna Baru', 'email' => 'baru@example.com', ...$data]);

        $invite(['branches' => [$this->own->id], 'default_branch_id' => $this->foreign->id])->assertSessionHasErrors('default_branch_id');
        $invite(['default_branch_id' => $this->own->id])->assertSessionHasErrors('default_branch_id');
        $this->assertDatabaseMissing('users', ['email' => 'baru@example.com']);

        $invite(['branches' => [$this->mainBranch->id], 'default_branch_id' => $this->foreign->id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users', ['email' => 'baru@example.com', 'default_branch_id' => $this->foreign->id]);
    }

    public function test_new_user_branches_are_saved_only_with_manage_branches(): void {
        $invite = fn (bool $manage, string $email, array $data) => $this->asActor($manage)->post(route('users.store'), ['name' => 'Pengguna Baru', 'email' => $email, ...$data]);

        $invite(false, 'tanpa@example.com', ['branches' => [$this->mainBranch->id]])->assertSessionHasNoErrors();
        $this->assertSame(0, User::where('email', 'tanpa@example.com')->firstOrFail()->branches()->count());

        $invite(false, 'bawaan@example.com', ['branches' => [$this->mainBranch->id], 'default_branch_id' => $this->mainBranch->id])->assertSessionHasErrors('default_branch_id');
        $this->assertDatabaseMissing('users', ['email' => 'bawaan@example.com']);

        $invite(true, 'dengan@example.com', ['branches' => [$this->own->id]])->assertSessionHasNoErrors();
        $this->assertSame([$this->own->id], User::where('email', 'dengan@example.com')->firstOrFail()->branches()->pluck('branches.id')->all());
    }

    public function test_new_affiliations_must_be_company_branches(): void {
        $customer = $this->customerBranch();
        $target   = $this->userWith([$this->own], $this->own);

        $this->save($target, ['branches' => [$this->own->id, $customer->id], 'default_branch_id' => $this->own->id], manageBranches: true)
            ->assertSessionHasErrors('branches.1');
        $this->asActor(true)->post(route('users.store'), ['name' => 'Pengguna Baru', 'email' => 'baru@example.com', 'branches' => [$customer->id]])
            ->assertSessionHasErrors('branches.0');
        $this->assertSame([$this->own->id], $target->branches()->pluck('branches.id')->all());
        $this->assertDatabaseMissing('users', ['email' => 'baru@example.com']);
    }

    public function test_stored_customer_affiliation_can_be_resubmitted(): void {
        $customer = $this->customerBranch();
        $target   = $this->userWith([$this->own, $customer], $this->own);

        $this->assertAccepted($this->save($target, ['branches' => [$this->own->id, $customer->id], 'default_branch_id' => $this->own->id], manageBranches: true), $target, $this->own->id);
        $this->assertEqualsCanonicalizing([$this->own->id, $customer->id], $target->branches()->pluck('branches.id')->all());
    }

    public function test_customer_address_flagged_as_main_does_not_open_other_defaults(): void {
        $customer = $this->customerBranch();
        $customer->update(['is_main_branch' => true]);
        $this->actor->branches()->attach($customer->id);

        $this->assertRejected($this->save($this->actor, ['default_branch_id' => $this->foreign->id]), $this->actor);
    }

    public function test_unchanged_deleted_default_does_not_block_saving(): void {
        $second = Branch::create(['name' => 'Cabang Kedua', 'code' => 'C2']);
        $gone   = Branch::create(['name' => 'Cabang Hapus', 'code' => 'CH']);
        $other  = Branch::create(['name' => 'Cabang Hapus Lain', 'code' => 'HL']);
        $this->actor->branches()->attach($second->id);
        $this->actor->forceFill(['default_branch_id' => $gone->id])->save();
        $target = $this->userWith([$this->own], $gone);
        $gone->delete();
        $other->delete();

        $this->assertAccepted($this->save($this->actor, ['default_branch_id' => $gone->id]), $this->actor, $gone->id);
        $this->assertAccepted($this->save($target, ['branches' => [$this->own->id, $second->id], 'default_branch_id' => $gone->id], manageBranches: true), $target, $gone->id);
        $this->actor->refresh();
        $this->assertRejected($this->save($this->actor, ['default_branch_id' => $other->id]), $this->actor);
    }
}
