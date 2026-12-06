<?php

namespace Tests\Feature\Settings;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 6 Desember 2026: mengubah `close_sequential` memerlukan izin `close_period` selain izin
 * `write` pada setting keuangan.
 */
class CloseSequentialSettingPermissionTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalPeriod::class]);
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
    }

    private function saveAs(User $user, array $payload, bool $onlyCreatorSession = false): TestResponse {
        return $this->withSession([
            'permissions'         => [FinanceSetting::class => [0 => [['model' => FinanceSetting::class, 'level' => 0, 'only_creator' => $onlyCreatorSession, 'permissions' => ['read' => true, 'write' => true]]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ])->actingAs($user)->putJson(route('moduleSettings.finance.update'), $payload);
    }

    private function sequential(): bool {
        return (bool) FinanceSetting::current()->refresh()->close_sequential;
    }

    public function test_changing_close_sequential_without_close_period_is_refused(): void {
        foreach ([User::factory()->create(), $this->makeUserWith(['reopen_period', 'hard_close_period']), $this->makeUserWith(['close_period'], onlyCreator: true), $this->makeUserWith(['close_period'], disabled: true)] as $user) {
            $this->saveAs($user, ['close_sequential' => false])->assertForbidden();
            $this->assertTrue($this->sequential(), 'Setting tidak boleh berubah.');
        }
    }

    public function test_a_holder_of_close_period_can_change_it_both_ways(): void {
        $user = $this->makeUserWith(['close_period']);

        $this->saveAs($user, ['close_sequential' => false])->assertRedirect();
        $this->assertFalse($this->sequential());

        $this->saveAs($user, ['close_sequential' => true])->assertRedirect();
        $this->assertTrue($this->sequential());
    }

    public function test_saving_other_settings_with_an_unchanged_value_needs_no_close_period(): void {
        $user = User::factory()->create();

        $this->saveAs($user, ['close_sequential' => true, 'fx_max_age_days' => 9])->assertRedirect();

        $this->assertSame(9, FinanceSetting::current()->refresh()->fx_max_age_days);
        $this->assertTrue($this->sequential());
        $this->saveAs($user, ['fx_max_age_days' => 10])->assertRedirect();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeUserWith(array $permissions, bool $onlyCreator = false, bool $disabled = false): User {
        $user = User::factory()->create();
        $this->grantFiscalPeriodPermissions($user, $permissions, $onlyCreator, $disabled);

        return $user;
    }
}
