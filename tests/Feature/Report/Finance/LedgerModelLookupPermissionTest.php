<?php

namespace Tests\Feature\Report\Finance;

use App\Models\Core\SavedFilter;
use App\Models\Finances\AccountBalance;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Report\LedgerLineRow;
use App\Services\Finances\Ledger\JournalDraft;
use App\Services\Finances\Ledger\JournalLineDraft;
use App\Services\Finances\Ledger\JournalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Finance Fase 5 (temuan keamanan review putaran 1): `LedgerLineRow` (view buku besar) dan `AccountBalance` (proyeksi
 * saldo) tidak punya entri izin sendiri, sehingga endpoint lookup generik `ModelController` harus meminta izin `select`
 * pada `GeneralLedger`.
 */
class LedgerModelLookupPermissionTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class]);
        $cash    = $this->makeAccount('1100', 'Kas', 'asset', 'debit', 'cash');
        $revenue = $this->makeAccount('4100', 'Penjualan', 'income', 'credit');
        app(JournalService::class)->post(new JournalDraft(
            transactionDate: CarbonImmutable::parse('2026-11-04 10:00:00'),
            lines: [new JournalLineDraft($cash->id, debit: 987654), new JournalLineDraft($revenue->id, credit: 987654)],
            description: 'Rahasia buku besar',
        ));
    }

    /**
     * @param  array<class-string, list<string>>  $grants
     */
    private function actingWith(array $grants): static {
        $permissions = [];
        foreach ($grants as $model => $actions) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($actions, true)]]];
        }

        return $this->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    /**
     * @return array<string, array{0: class-string}>
     */
    public static function ledgerModels(): array {
        return [
            'baris buku besar' => [LedgerLineRow::class],
            'proyeksi saldo'   => [AccountBalance::class],
        ];
    }

    /**
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function lookupCalls(string $model): array {
        return [
            ['model', ['model' => $model]],
            ['model', ['model' => $model, 'with' => ['account']]],
            ['model.selectData', ['model' => $model]],
            ['model.datatable', ['model' => $model, 'showedColumns' => []]],
        ];
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('ledgerModels')]
    public function test_lookups_require_select_on_the_general_ledger(string $model): void {
        $insufficient = [
            'tanpa izin'              => [],
            'izin model itu sendiri'  => [$model => ['select', 'read']],
            'buku besar tanpa select' => [GeneralLedger::class => ['read', 'export']],
        ];

        foreach ($insufficient as $label => $grants) {
            foreach ($this->lookupCalls($model) as [$route, $payload]) {
                $response = $this->actingWith($grants)->postJson(route($route), $payload);

                $this->assertSame(403, $response->getStatusCode(), "{$label}: {$route}");
                $this->assertStringNotContainsString('987654', (string) $response->getContent(), "{$label}: {$route}");
            }
        }
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('ledgerModels')]
    public function test_select_on_the_general_ledger_passes_the_guard(string $model): void {
        foreach ($this->lookupCalls($model) as [$route, $payload]) {
            $status = $this->actingWith([GeneralLedger::class => ['select']])->postJson(route($route), $payload)->getStatusCode();

            $this->assertNotSame(403, $status, $route);
        }
    }

    public function test_a_relation_of_the_projection_is_guarded_too(): void {
        $this->actingWith([])->postJson(route('model.selectData'), ['model' => AccountBalance::class, 'select' => 'account'])->assertForbidden();
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('ledgerModels')]
    public function test_the_filter_preview_does_not_accept_these_models(string $model): void {
        // `withCredentials`: tanpa cookie bahasa, rute halaman dialihkan ke pemilihan bahasa.
        $response = $this->actingWith([SavedFilter::class => ['select', 'read', 'write', 'create']])
            ->withCredentials()
            ->postJson(route('filterTemplates.preview'), ['model' => $model]);

        $this->assertSame(422, $response->getStatusCode(), substr((string) $response->getContent(), 0, 600));
    }
}
