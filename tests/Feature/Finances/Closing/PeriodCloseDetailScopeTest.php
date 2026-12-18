<?php

namespace Tests\Feature\Finances\Closing;

use App\Models\Core\Branch;
use App\Models\Finances\SalesInvoice;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Closing\PeriodCloseDetailScope;
use Database\Factories\Finances\SalesInvoiceFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Rincian pemeriksaan tutup periode: id dokumen cabang lain tidak ditampilkan kepada pengguna yang dibatasi cabang,
 * sedangkan hitungan tetap utuh (tidak disaring).
 */
class PeriodCloseDetailScopeTest extends TestCase {
    use RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private Branch $mainBranch;
    private User $limited;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        foreach ([User::class, SalesInvoice::class] as $model) {
            $model::initPermissions();
        }

        $this->branchA    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->mainBranch = Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true]);

        $this->limited = User::factory()->create();
        $this->limited->branches()->attach([$this->branchA->id]);
        $this->limited->forceFill(['default_branch_id' => $this->branchA->id])->save();
    }

    private function actAs(User $user, string $branchId): void {
        BranchScopeCache::forget();
        $this->actingAs($user);
        session(['currentBranch' => $branchId]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function twoInvoices(): array {
        return [
            (string) SalesInvoiceFactory::new()->create(['branch_id' => $this->branchA->id])->id,
            (string) SalesInvoiceFactory::new()->create(['branch_id' => $this->branchB->id])->id,
        ];
    }

    public function test_sample_ids_of_other_branches_are_hidden_but_counts_are_kept(): void {
        [$own, $other] = $this->twoInvoices();
        $details       = ['counts' => ['sales_invoice' => 2], 'sample_ids' => ['sales_invoice' => [$own, $other], 'unknown_type' => ['x']]];

        $this->actAs($this->limited, $this->branchA->id);
        $filtered = app(PeriodCloseDetailScope::class)->filter('pending_documents', $details);

        $this->assertSame([$own], $filtered['sample_ids']['sales_invoice']);
        $this->assertSame(['x'], $filtered['sample_ids']['unknown_type']);
        $this->assertSame(['sales_invoice' => 2], $filtered['counts']);
    }

    public function test_the_same_rule_applies_to_unclassified_tax(): void {
        [$own, $other] = $this->twoInvoices();

        $this->actAs($this->limited, $this->branchA->id);
        $filtered = app(PeriodCloseDetailScope::class)->filter('unclassified_tax', ['counts' => ['sales_invoice' => 2], 'sample_ids' => ['sales_invoice' => [$other, $own]]]);

        $this->assertSame([$own], $filtered['sample_ids']['sales_invoice']);
    }

    public function test_main_branch_users_and_other_checks_are_not_filtered(): void {
        [$own, $other] = $this->twoInvoices();
        $details       = ['counts' => ['sales_invoice' => 2], 'sample_ids' => ['sales_invoice' => [$own, $other]]];

        $admin = User::factory()->create();
        $admin->branches()->attach([$this->mainBranch->id]);
        $this->actAs($admin, $this->mainBranch->id);
        $this->assertSame($details, app(PeriodCloseDetailScope::class)->filter('pending_documents', $details));

        $this->actAs($this->limited, $this->branchA->id);
        $this->assertSame($details, app(PeriodCloseDetailScope::class)->filter('subledger', $details));
        $this->assertSame(['count' => 3], app(PeriodCloseDetailScope::class)->filter('pending_documents', ['count' => 3]));
    }
}
