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
 * Keputusan pemilik produk 18 Desember 2026: mengubah `pending_doc_check_types` (jenis dokumen yang diperiksa penjaga
 * tutup periode) memerlukan izin `close_period` selain izin `write` pada setting keuangan, sama dengan `close_sequential`.
 */
class PendingDocCheckTypesSettingPermissionTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalPeriod::class]);
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
    }

    private function saveAs(User $user, array $payload): TestResponse {
        return $this->withSession([
            'permissions'         => [FinanceSetting::class => [0 => [['model' => FinanceSetting::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['read' => true, 'write' => true]]]]],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ])->actingAs($user)->putJson(route('moduleSettings.finance.update'), $payload);
    }

    private function stored(): mixed {
        return FinanceSetting::current()->refresh()->pending_doc_check_types;
    }

    public function test_changing_the_checked_types_without_close_period_is_refused(): void {
        foreach ([User::factory()->create(), $this->makeUserWith(['reopen_period', 'hard_close_period']), $this->makeUserWith(['close_period'], onlyCreator: true), $this->makeUserWith(['close_period'], disabled: true)] as $user) {
            $this->saveAs($user, ['pending_doc_check_types' => []])->assertForbidden();
            $this->assertNull($this->stored(), 'Setting tidak boleh berubah.');
        }
    }

    public function test_a_holder_of_close_period_can_change_it(): void {
        $user = $this->makeUserWith(['close_period']);

        $this->saveAs($user, ['pending_doc_check_types' => ['sales_invoice']])->assertRedirect();
        $this->assertSame(['sales_invoice'], $this->stored());

        $this->saveAs($user, ['pending_doc_check_types' => []])->assertRedirect();
        $this->assertSame([], $this->stored());
    }

    public function test_resending_the_same_types_in_another_order_needs_no_close_period(): void {
        $holder = $this->makeUserWith(['close_period']);
        $this->saveAs($holder, ['pending_doc_check_types' => ['sales_invoice', 'purchase_invoice']])->assertRedirect();

        $other = User::factory()->create();
        $this->saveAs($other, ['pending_doc_check_types' => ['purchase_invoice', 'sales_invoice'], 'fx_max_age_days' => 12])->assertRedirect();

        $this->assertSame(12, FinanceSetting::current()->refresh()->fx_max_age_days);
        $this->saveAs($other, ['pending_doc_check_types' => ['sales_invoice']])->assertForbidden();
    }

    public function test_saving_other_settings_without_the_key_needs_no_close_period(): void {
        $this->saveAs(User::factory()->create(), ['fx_max_age_days' => 13])->assertRedirect();

        $this->assertSame(13, FinanceSetting::current()->refresh()->fx_max_age_days);
        $this->assertNull($this->stored());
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
