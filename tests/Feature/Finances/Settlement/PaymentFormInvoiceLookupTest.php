<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Core\Branch;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Model as BaseModel;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Kotak "Faktur" (pemilih `paymentable`) pada form Payment Entry memakai aturan "dapat menjangkau" yang sama dengan daftar
 * alokasi (keputusan pemilik produk 11 Desember 2026), lewat opt-in `includeGlobalBranch` pada lookup `model`. Opt-in itu
 * hanya berlaku untuk Sales Invoice dan Purchase Invoice, tidak pernah melampaui cabang yang boleh dijangkau pengguna, dan
 * tidak mengubah lookup tanpa opt-in.
 */
class PaymentFormInvoiceLookupTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const SELECT = ['select' => true, 'read' => true];

    private Branch $branchA;
    private Branch $branchB;
    private Branch $branchC;
    private User $owner;
    private SalesInvoice $salesA;
    private SalesInvoice $salesB;
    private SalesInvoice $salesC;
    private PurchaseInvoice $purchaseB;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        SalesOrder::initPermissions();

        $this->branchA = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->branchC = Branch::create(['name' => 'Cabang C', 'code' => 'CC']);

        $this->owner = User::factory()->create();
        $this->owner->branches()->attach([$this->branchA->id, $this->branchB->id]);
        $this->owner->forceFill(['default_branch_id' => $this->branchA->id])->save();
        BranchScopeCache::forget();

        $this->salesA    = $this->inBranch($this->makeUnpaidSalesInvoice(100), $this->branchA);
        $this->salesB    = $this->inBranch($this->makeUnpaidSalesInvoice(200), $this->branchB);
        $this->salesC    = $this->inBranch($this->makeUnpaidSalesInvoice(300), $this->branchC);
        $this->purchaseB = $this->inBranch($this->makeUnpaidPurchaseInvoice(200), $this->branchB);
    }

    private function inBranch(SalesInvoice|PurchaseInvoice $document, Branch $branch): SalesInvoice|PurchaseInvoice {
        DB::table($document->getTable())->where('id', $document->id)->update(['branch_id' => $branch->id]);

        return $document->fresh();
    }

    /**
     * @param  array<class-string, array<string, bool>>  $grants
     */
    private function http(User $user, ?string $currentBranch, ?array $grants = null): static {
        $rows = [];
        foreach ($grants ?? [SalesInvoice::class => self::SELECT, PurchaseInvoice::class => self::SELECT, SalesOrder::class => self::SELECT, PaymentSchedule::class => self::SELECT] as $model => $actions) {
            $rows[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]];
        }

        $this->flushSession();
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        BranchScopeCache::forget();

        return $this
            ->withCredentials()
            ->withSession(['permissions' => $rows, 'permissions_version' => '0|0|0|0', 'currentBranch' => $currentBranch])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($user);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return list<string>
     */
    private function listed(User $user, ?string $currentBranch, array $extra = [], string $model = SalesInvoice::class): array {
        $response = $this->http($user, $currentBranch)->postJson(route('model'), ['model' => $model, ...$extra])->assertOk();

        return array_column($response->json('data'), 'id');
    }

    public function test_the_opt_in_lists_invoices_of_every_reachable_branch(): void {
        $with = $this->listed($this->owner, $this->branchA->id, ['includeGlobalBranch' => true]);

        $this->assertEqualsCanonicalizing([$this->salesA->id, $this->salesB->id], $with);
        $this->assertNotContains($this->salesC->id, $with);
        // Tanpa opt-in tetap cabang aktif.
        $this->assertSame([$this->salesA->id], $this->listed($this->owner, $this->branchA->id));
        $this->assertSame([$this->salesA->id], $this->listed($this->owner, $this->branchA->id, ['includeGlobalBranch' => false]));
        // Purchase Invoice juga mendukung opt-in.
        $this->assertSame([$this->purchaseB->id], $this->listed($this->owner, $this->branchA->id, ['includeGlobalBranch' => true], PurchaseInvoice::class));
    }

    public function test_the_opt_in_resolves_an_invoice_of_another_reachable_branch_by_id_and_keeps_the_rest_hidden(): void {
        $byId = fn (SalesInvoice $invoice, bool $optIn) => $this->http($this->owner, $this->branchA->id)
            ->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $invoice->id, ...($optIn ? ['includeGlobalBranch' => true] : [])])->assertOk()->json('id');

        $this->assertSame($this->salesB->id, $byId($this->salesB, true));
        $this->assertNull($byId($this->salesB, false));
        $this->assertNull($byId($this->salesC, true));
    }

    public function test_the_opt_in_brings_the_payment_schedules_of_the_reachable_invoice(): void {
        $schedule = PaymentSchedule::create([
            'payment_scheduleable_type' => SalesInvoice::class,
            'payment_scheduleable_id'   => $this->salesB->id,
            'invoice_portion'           => 100,
            'payment_amount'            => 50,
            'paid_amount'               => 0,
            'for_internal'              => false,
            'due_date'                  => now()->addDays(10),
        ]);

        $row = collect($this->http($this->owner, $this->branchA->id)->postJson(route('model'), [
            'model' => SalesInvoice::class, 'includeGlobalBranch' => true, 'with' => ['paymentSchedules'], 'fields' => ['payment_schedules.payment_amount'],
        ])->assertOk()->json('data'))->firstWhere('id', $this->salesB->id);

        $this->assertNotNull($row);
        $this->assertContains($schedule->id, array_column($row['payment_schedules'] ?? [], 'id'));
    }

    public function test_the_main_branch_user_on_a_normal_branch_lists_every_branch_but_not_a_disabled_one(): void {
        $this->assertSame([$this->salesA->id], $this->listed($this->user, $this->branchA->id));
        $this->assertEqualsCanonicalizing([$this->salesA->id, $this->salesB->id, $this->salesC->id], $this->listed($this->user, $this->branchA->id, ['includeGlobalBranch' => true]));

        $this->branchC->forceFill(['is_disabled' => true])->save();
        $this->assertEqualsCanonicalizing([$this->salesA->id, $this->salesB->id], $this->listed($this->user, $this->branchA->id, ['includeGlobalBranch' => true]));
    }

    public function test_the_opt_in_does_not_widen_other_models(): void {
        $orderA = BaseModel::withoutEvents(fn () => SalesOrder::create(['code' => 'SO-A', 'date' => now(), 'branch_id' => $this->branchA->id, 'created_by_id' => $this->user->id]));
        $orderB = BaseModel::withoutEvents(fn () => SalesOrder::create(['code' => 'SO-B', 'date' => now(), 'branch_id' => $this->branchB->id, 'created_by_id' => $this->user->id]));

        $ids = $this->listed($this->owner, $this->branchA->id, ['includeGlobalBranch' => true], SalesOrder::class);

        $this->assertContains($orderA->id, $ids);
        $this->assertNotContains($orderB->id, $ids);
    }

    public function test_a_user_without_branches_gets_nothing_even_with_the_opt_in(): void {
        $this->assertSame([], $this->listed(User::factory()->create(), null, ['includeGlobalBranch' => true]));
    }
}
