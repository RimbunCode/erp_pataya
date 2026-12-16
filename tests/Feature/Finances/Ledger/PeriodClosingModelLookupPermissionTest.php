<?php

namespace Tests\Feature\Finances\Ledger;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalPeriodTransition;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\FxRevaluationLine;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Finances\PeriodCloseRunItem;
use App\Models\Finances\TaxLockChange;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 2.3: endpoint lookup generik (`model`, `model.selectData`, `model.datatable`) harus memeriksa izin
 * `select` untuk model baru penutupan periode. Model anak tanpa `DataTable` mengikuti izin induknya lewat
 * `lookupPermissionModel()` (pola `PostingProfileAccount`, `PostingModelLookupPermissionTest`).
 */
class PeriodClosingModelLookupPermissionTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalPeriod::class, FxRevaluation::class]);
    }

    /**
     * @param  class-string  $model
     * @param  list<string>  $permissions
     */
    private function actingWith(string $model, array $permissions): static {
        return $this->withSession([
            'permissions' => [
                $model => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($permissions, true)]]],
            ],
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => null,
        ])->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    /**
     * @return array<string, array{0: class-string, 1: class-string}>
     */
    public static function childModels(): array {
        return [
            'transisi periode'    => [FiscalPeriodTransition::class, FiscalPeriod::class],
            'putaran periksa'     => [PeriodCloseRun::class, FiscalPeriod::class],
            'item putaran'        => [PeriodCloseRunItem::class, FiscalPeriod::class],
            'riwayat kunci pajak' => [TaxLockChange::class, FiscalPeriod::class],
            'baris revaluasi'     => [FxRevaluationLine::class, FxRevaluation::class],
        ];
    }

    /**
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function lookupCalls(string $model): array {
        return [
            ['model.selectData', ['model' => $model]],
            ['model', ['model' => $model]],
            ['model.datatable', ['model' => $model, 'showedColumns' => []]],
        ];
    }

    /**
     * @param  class-string  $model
     * @param  class-string  $parent
     */
    #[DataProvider('childModels')]
    public function test_child_models_declare_the_guard_and_follow_the_parent_permission_model(string $model, string $parent): void {
        $this->assertTrue($model::lookupRequiresSelectPermission());
        $this->assertSame($parent, $model::lookupPermissionModel());
    }

    /**
     * @param  class-string  $model
     * @param  class-string  $parent
     */
    #[DataProvider('childModels')]
    public function test_child_models_are_refused_without_select_on_the_parent(string $model, string $parent): void {
        $other = $parent === FiscalPeriod::class ? FxRevaluation::class : FiscalPeriod::class;

        foreach ($this->lookupCalls($model) as [$route, $payload]) {
            // Izin selain `select` pada induk, izin model anak sendiri, dan izin `select` model lain tidak cukup.
            $this->actingWith($parent, ['read', 'write'])->postJson(route($route), $payload)->assertForbidden();
            $this->actingWith($model, ['select', 'read'])->postJson(route($route), $payload)->assertForbidden();
            $this->actingWith($other, ['select'])->postJson(route($route), $payload)->assertForbidden();
        }
    }

    /**
     * @param  class-string  $model
     * @param  class-string  $parent
     */
    #[DataProvider('childModels')]
    public function test_child_models_pass_the_guard_with_select_on_the_parent(string $model, string $parent): void {
        foreach ($this->lookupCalls($model) as [$route, $payload]) {
            // Guard lolos (bukan 403); model anak bukan model DataTable sehingga hasil akhirnya bukan 200.
            $this->assertNotSame(403, $this->actingWith($parent, ['select'])->postJson(route($route), $payload)->getStatusCode(), $route);
        }
    }

    public function test_fx_revaluation_requires_select_and_passes_with_it(): void {
        $this->actingWith(FxRevaluation::class, ['read'])->postJson(route('model.selectData'), ['model' => FxRevaluation::class])->assertForbidden();
        $this->actingWith(FiscalPeriod::class, ['select'])->postJson(route('model.selectData'), ['model' => FxRevaluation::class])->assertForbidden();
        $this->actingWith(FxRevaluation::class, ['select'])->postJson(route('model.selectData'), ['model' => FxRevaluation::class])->assertOk();
    }
}
