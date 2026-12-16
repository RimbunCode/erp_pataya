<?php

namespace Tests\Feature\Finances\Ledger;

use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\TaxLockChange;
use App\Models\User\User;
use App\Services\Finances\Tax\TaxPeriodLockService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 12 (Requirement 11.4): endpoint dan data halaman kunci masa pajak PPN pada halaman Periode Fiskal.
 */
class TaxLockControllerTest extends TestCase {
    use BuildsFinanceFixtures, GrantsFiscalPeriodPermissions, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Journal::class, FiscalYear::class, FiscalPeriod::class]);
    }

    /**
     * @param  list<string>  $permissions  izin FiscalPeriod pengguna uji
     */
    private function actingWith(array $permissions): static {
        $this->revokeAllRoles($this->user);
        $this->grantFiscalPeriodPermissions($this->user, $permissions);
        $this->flushSession();

        return $this->withCookie('lang', 'en')->actingAs($this->user);
    }

    public function test_changing_the_lock_requires_the_lock_permission(): void {
        $this->actingWith(['select', 'close_period', 'write'])
            ->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => '2026-10-31'])
            ->assertForbidden();

        $this->assertNull(app(TaxPeriodLockService::class)->lockDate());
    }

    public function test_a_holder_sets_the_lock_and_the_page_shows_it_with_the_history(): void {
        $this->actingWith(['select', 'lock_tax_period'])
            ->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => '2026-10-31'])
            ->assertRedirect();

        $this->assertSame('2026-10-31', app(TaxPeriodLockService::class)->lockDate());
        $this->assertSame($this->user->id, TaxLockChange::query()->sole()->changed_by_id);

        $this->actingWith(['select', 'lock_tax_period'])->get(route('fiscalPeriods.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('taxLockDate', '2026-10-31')
                ->where('canLockTax', true)
                ->has('taxLockHistory', 1)
                ->where('taxLockHistory.0.new_date', '2026-10-31')
                ->where('taxLockHistory.0.old_date', null));
    }

    public function test_the_page_is_read_only_without_the_lock_permission(): void {
        $this->actingWith(['select', 'lock_tax_period'])->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => '2026-10-31']);

        $this->actingWith(['select'])->get(route('fiscalPeriods.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('taxLockDate', '2026-10-31')->where('canLockTax', false));
    }

    public function test_moving_back_without_a_reason_is_refused_and_with_a_reason_is_saved(): void {
        $acting = fn () => $this->actingWith(['select', 'lock_tax_period']);
        $acting()->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => '2026-10-31']);

        $acting()->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => '2026-09-30'])->assertSessionHasErrors('reason');
        $this->assertSame('2026-10-31', app(TaxPeriodLockService::class)->lockDate());

        $acting()->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => '2026-09-30', 'reason' => 'SPT dibetulkan'])->assertSessionHasNoErrors();
        $this->assertSame('2026-09-30', app(TaxPeriodLockService::class)->lockDate());

        $acting()->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => null, 'reason' => 'Kunci dilepas'])->assertSessionHasNoErrors();
        $this->assertNull(app(TaxPeriodLockService::class)->lockDate());
    }

    public function test_invalid_input_is_refused_and_the_generic_settings_stay_untouched(): void {
        $this->actingWith(['select', 'lock_tax_period'])
            ->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => '31-10-2026'])
            ->assertSessionHasErrors('tax_lock_date');
        $this->actingWith(['select', 'lock_tax_period'])
            ->put(route('fiscalPeriods.taxLock'), [])
            ->assertSessionHasErrors('tax_lock_date');
        $this->actingWith(['select', 'lock_tax_period'])
            ->put(route('fiscalPeriods.taxLock'), ['tax_lock_date' => '2999-01-01'])
            ->assertSessionHasErrors('tax_lock_date');

        $this->assertNull(FinanceSetting::query()->value('tax_lock_date'));
    }

    public function test_the_service_itself_refuses_a_user_without_the_lock_permission_and_a_missing_actor(): void {
        $nobody  = User::factory()->create();
        $service = app(TaxPeriodLockService::class);

        try {
            $service->change('2026-10-31', null, $nobody);
            $this->fail('Pengguna tanpa izin harus ditolak oleh service.');
        } catch (AuthorizationException) {
            $this->assertNull($service->lockDate());
        }

        $this->expectException(AuthorizationException::class);
        $service->change('2026-10-31', null, null);
    }
}
