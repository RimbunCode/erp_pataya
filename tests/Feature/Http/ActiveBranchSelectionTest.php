<?php

namespace Tests\Feature\Http;

use App\Enums\FormStatus;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Sales\Customer;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Laravel\Socialite\Contracts\User as SocialiteUserContract;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 5 Desember 2026 (SEC-9): bila cabang aktif kosong atau bukan milik pengguna (bukan pengguna
 * cabang utama), saat login dan di middleware dipilih cabang dari pivot `user_branch` pengguna itu.
 */
class ActiveBranchSelectionTest extends TestCase {
    use RefreshDatabase;

    private Branch $mainBranch;
    private Branch $alpha;
    private Branch $beta;
    private Branch $foreign;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware([LanguageMiddleware::class, EnsureUserIsOnboarded::class]);

        if (! Schema::hasColumn('users', 'is_example')) {
            Schema::table('users', fn ($t) => $t->boolean('is_example')->default(false));
        }

        Route::middleware(['web', 'auth', 'app'])->get('/_test/active-branch', fn () => 'ok');

        $this->mainBranch = Branch::create(['name' => 'Head Office', 'code' => 'HQ', 'is_main_branch' => true]);
        // Dibuat terbalik supaya urutan nama tidak kebetulan sama dengan urutan id.
        $this->beta    = Branch::create(['name' => 'Beta', 'code' => 'BT']);
        $this->alpha   = Branch::create(['name' => 'Alpha', 'code' => 'AL']);
        $this->foreign = Branch::create(['name' => 'Aaa Bukan Milik', 'code' => 'BM']);
    }

    /** @param list<Branch> $branches */
    private function userWith(array $branches, ?Branch $default = null): User {
        $user = User::factory()->create(['status' => FormStatus::ACTIVE, 'default_branch_id' => $default?->id]);
        $user->branches()->attach(array_map(fn (Branch $branch) => $branch->id, $branches));

        return $user;
    }

    private function customerBranch(): Branch {
        return Branch::create(['name' => 'Aa Alamat Pelanggan', 'code' => 'AP', 'branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
    }

    private function login(User $user): TestResponse {
        BranchScopeCache::forget();

        return $this->post('/login', ['usernameOrEmail' => $user->username, 'password' => 'password'])
            ->assertSessionHasNoErrors();
    }

    private function visit(User $user, ?string $currentBranch): TestResponse {
        BranchScopeCache::forget();

        return $this->withSession(['currentBranch' => $currentBranch])->actingAs($user)
            ->get('/_test/active-branch')->assertOk();
    }

    public function test_login_uses_the_default_branch_when_it_is_owned(): void {
        $this->login($this->userWith([$this->alpha, $this->beta], $this->beta))
            ->assertSessionHas('currentBranch', $this->beta->id);
    }

    public function test_login_picks_an_owned_branch_when_the_default_is_not_owned(): void {
        foreach ([$this->foreign, $this->mainBranch, null] as $default) {
            $this->login($this->userWith([$this->beta, $this->alpha], $default))
                ->assertSessionHas('currentBranch', $this->alpha->id);
            $this->post('/logout');
        }
    }

    public function test_login_never_auto_selects_a_customer_address_or_deleted_branch(): void {
        $user = $this->userWith([$this->customerBranch(), $this->alpha, $this->beta], $this->foreign);
        DB::table('branches')->where('id', $this->alpha->id)->update(['deleted_at' => now()]);

        $this->login($user)->assertSessionHas('currentBranch', $this->beta->id);
    }

    public function test_login_of_a_main_branch_user_uses_an_active_company_default_outside_the_pivot(): void {
        $this->login($this->userWith([$this->mainBranch], $this->foreign))
            ->assertSessionHas('currentBranch', $this->foreign->id);
    }

    public function test_main_branch_default_outside_the_pivot_must_be_an_active_company_branch(): void {
        $disabled = Branch::create(['name' => 'Aa Nonaktif', 'code' => 'NA', 'is_disabled' => true]);
        $deleted  = Branch::create(['name' => 'Aa Terhapus', 'code' => 'TH']);
        $users    = array_map(fn (Branch $default) => $this->userWith([$this->mainBranch], $default), [$disabled, $deleted, $this->customerBranch()]);
        $deleted->delete();

        foreach ($users as $user) {
            $this->login($user)->assertSessionHas('currentBranch', $this->mainBranch->id);
            $this->post('/logout');
        }
    }

    public function test_middleware_gives_a_main_branch_user_the_default_when_the_active_branch_is_empty(): void {
        $this->visit($this->userWith([$this->mainBranch], $this->foreign), null)
            ->assertSessionHas('currentBranch', $this->foreign->id);
        $this->visit($this->userWith([$this->mainBranch, $this->beta]), null)
            ->assertSessionHas('currentBranch', $this->beta->id);
    }

    public function test_automatic_selection_skips_disabled_branches(): void {
        DB::table('branches')->where('id', $this->alpha->id)->update(['is_disabled' => true]);

        // Cabang bawaan nonaktif dan cabang pertama menurut nama sama-sama dilewati.
        foreach ([$this->alpha, $this->foreign] as $default) {
            $user = $this->userWith([$this->alpha, $this->beta], $default);
            $this->login($user)->assertSessionHas('currentBranch', $this->beta->id);
            $this->visit($user, null)->assertSessionHas('currentBranch', $this->beta->id);
            $this->post('/logout');
        }
    }

    public function test_middleware_leaves_a_selected_branch_that_was_disabled_afterwards(): void {
        $user = $this->userWith([$this->alpha, $this->beta], $this->beta);
        DB::table('branches')->where('id', $this->alpha->id)->update(['is_disabled' => true]);

        // Cabang terpilih yang dinonaktifkan tidak dipertahankan: jatuh ke cabang bawaan yang sah, tanpa galat.
        $this->visit($user, $this->alpha->id)
            ->assertSessionHas('currentBranch', $this->beta->id)
            ->assertSessionMissing('fallbackBranch');

        $withoutDefault = $this->userWith([$this->alpha, $this->beta]);
        $this->visit($withoutDefault, $this->alpha->id)->assertSessionHas('currentBranch', $this->beta->id);
    }

    public function test_main_branch_user_does_not_keep_a_disabled_company_branch_switched_to_earlier(): void {
        $user = $this->userWith([$this->mainBranch], $this->mainBranch);
        DB::table('branches')->where('id', $this->foreign->id)->update(['is_disabled' => true]);

        $this->visit($user, $this->foreign->id)->assertSessionHas('currentBranch', $this->mainBranch->id);
    }

    public function test_user_whose_own_branches_are_all_disabled_is_rejected_and_the_session_is_not_emptied(): void {
        // Ditolak penuh (13 Desember 2026, sisa SEC-19); nilai sesi tetap tidak dikosongkan karena kosong membuat HasBranch tidak memfilter (SEC-10).
        $user = $this->userWith([$this->alpha], $this->alpha);
        DB::table('branches')->where('id', $this->alpha->id)->update(['is_disabled' => true]);

        foreach ([$this->alpha->id, null] as $current) {
            BranchScopeCache::forget();
            $this->withSession(['currentBranch' => $current])->actingAs($user)
                ->get('/_test/active-branch')->assertForbidden()
                ->assertSessionHas('currentBranch', $this->alpha->id);
        }
    }

    public function test_branch_switcher_list_does_not_offer_disabled_branches(): void {
        Route::middleware(['web', 'auth', 'app'])->get('/_test/branch-list', fn () => response()->json((Inertia::getShared('branchSettings'))()));
        $user = $this->userWith([$this->alpha, $this->beta], $this->alpha);
        DB::table('branches')->where('id', $this->alpha->id)->update(['is_disabled' => true]);
        BranchScopeCache::forget();

        $payload = $this->withSession(['currentBranch' => $this->alpha->id])->actingAs($user)->get('/_test/branch-list')->assertOk()->json();

        $this->assertSame([$this->beta->id], array_column($payload['branches'], 'id'));
        $this->assertSame($this->beta->id, $payload['currentBranch']['id']);
    }

    public function test_customer_address_flagged_as_main_is_not_sent_as_main_to_the_browser(): void {
        Route::middleware(['web', 'auth', 'app'])->get('/_test/branch-settings', fn () => response()->json((Inertia::getShared('branchSettings'))()));
        $customer = $this->customerBranch();
        $customer->update(['is_main_branch' => true]);
        $user = $this->userWith([$customer, $this->alpha], $this->alpha);
        BranchScopeCache::forget();

        $branches = collect($this->actingAs($user)->get('/_test/branch-settings')->assertOk()->json('branches'))->keyBy('id');

        $this->assertFalse($branches[$customer->id]['is_main_branch']);
        $this->assertTrue($customer->fresh()->is_main_branch);
    }

    public function test_login_of_a_main_branch_user_without_default_picks_an_own_branch(): void {
        $this->login($this->userWith([$this->mainBranch]))->assertSessionHas('currentBranch', $this->mainBranch->id);
    }

    public function test_user_without_any_branch_keeps_the_previous_fallback(): void {
        // Nilai kosong membuat HasBranch tidak memfilter sama sekali (tugas lanjutan SEC-10), jadi tidak dikosongkan.
        $user = $this->userWith([], $this->foreign);

        $this->login($user)->assertSessionHas('currentBranch', $this->foreign->id);
        $this->visit($user, $this->beta->id)->assertSessionHas('currentBranch', $this->beta->id);
        $this->visit($user, null)->assertSessionHas('currentBranch', $this->foreign->id);
    }

    public function test_middleware_fills_an_empty_active_branch_from_the_pivot(): void {
        $this->visit($this->userWith([$this->beta, $this->alpha], $this->foreign), null)
            ->assertSessionHas('currentBranch', $this->alpha->id);
    }

    public function test_middleware_replaces_a_branch_that_is_not_owned(): void {
        $withDefault    = $this->userWith([$this->alpha, $this->beta], $this->beta);
        $withoutDefault = $this->userWith([$this->beta, $this->alpha]);

        foreach ([$this->foreign->id, $this->mainBranch->id, (string) Str::ulid()] as $stale) {
            $this->visit($withDefault, $stale)->assertSessionHas('currentBranch', $this->beta->id);
            $this->visit($withoutDefault, $stale)->assertSessionHas('currentBranch', $this->alpha->id);
        }
    }

    public function test_middleware_keeps_an_owned_branch_that_is_not_the_default(): void {
        $this->visit($this->userWith([$this->alpha, $this->beta], $this->alpha), $this->beta->id)
            ->assertSessionHas('currentBranch', $this->beta->id);
    }

    public function test_main_branch_user_keeps_a_company_branch_switched_to_outside_the_pivot(): void {
        $user = $this->userWith([$this->mainBranch], $this->mainBranch);

        $this->visit($user, $this->foreign->id)->assertSessionHas('currentBranch', $this->foreign->id);
    }

    public function test_main_branch_user_does_not_keep_a_customer_address(): void {
        $user = $this->userWith([$this->mainBranch], $this->mainBranch);

        $this->visit($user, $this->customerBranch()->id)->assertSessionHas('currentBranch', $this->mainBranch->id);
    }

    public function test_legacy_sso_login_picks_an_owned_branch(): void {
        config(['services.legacy_sso.secret' => 'test-secret', 'services.legacy_sso.ttl_seconds' => 60]);
        $user    = $this->userWith([$this->alpha], $this->foreign);
        $payload = $user->email . '|' . (time() + 60) . '|' . Str::uuid();
        $token   = base64_encode($payload) . '.' . hash_hmac('sha256', $payload, 'test-secret');

        $this->post('/auth/legacy-sso', ['token' => $token])->assertSessionHas('currentBranch', $this->alpha->id);
    }

    public function test_google_login_picks_an_owned_branch(): void {
        $user          = $this->userWith([$this->alpha], $this->foreign);
        $socialiteUser = Mockery::mock(SocialiteUserContract::class);
        $socialiteUser->shouldReceive('getId')->andReturn('google-branch');
        $socialiteUser->shouldReceive('getEmail')->andReturn($user->email);
        $socialiteUser->shouldReceive('getName')->andReturn($user->name);
        $socialiteUser->shouldReceive('getAvatar')->andReturn('https://example.com/avatar.png');
        $socialiteUser->token        = 'access-token';
        $socialiteUser->refreshToken = 'refresh-token';
        $socialiteUser->expiresIn    = 3600;
        Socialite::shouldReceive('driver->user')->andReturn($socialiteUser);

        $this->get('/auth/google/callback')->assertSessionHas('currentBranch', $this->alpha->id);
    }
}
