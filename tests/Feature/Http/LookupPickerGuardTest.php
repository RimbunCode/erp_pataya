<?php

namespace Tests\Feature\Http;

use App\Models\Core\Branch;
use App\Models\CRM\Lead;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 21 Desember 2026: lookup generik Pengguna, Pemasok, dan Cabang dijaga izin
 * (`select` atas modelnya, atau `create`/`write` atas dokumen yang formnya memakai pilihan itu).
 */
class LookupPickerGuardTest extends TestCase {
    use RefreshDatabase;

    private User $user;
    private Branch $branch;

    protected function setUp(): void {
        parent::setUp();
        $this->withoutVite();

        $this->user   = User::factory()->create();
        $this->branch = Branch::create(['name' => 'Cabang Sendiri', 'code' => 'CS']);
        $this->user->branches()->sync([$this->branch->id]);
        BranchScopeCache::forget();
    }

    /** @param array<class-string, list<string>> $grants */
    private function actingWith(array $grants): static {
        $permissions = [];
        foreach ($grants as $model => $actions) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($actions, true)]]];
        }

        return $this->withSession([
            'permissions'         => $permissions,
            'permissions_version' => '0|0|0|0',
            'currentBranch'       => $this->branch->id,
        ])->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->actingAs($this->user);
    }

    /** @return array<string, array{0: class-string, 1: class-string}> model => dokumen pemakai pilihan */
    public static function pickers(): array {
        return [
            'pengguna' => [User::class, Lead::class],
            'pemasok'  => [Supplier::class, PaymentEntry::class],
            'cabang'   => [Branch::class, SalesInvoice::class],
        ];
    }

    #[DataProvider('pickers')]
    public function test_picker_lookup_is_rejected_without_permission(string $model, string $document): void {
        // Izin atas dokumen lain, atau hanya melihat dokumen pemakai, tidak membuka pilihan.
        $grants = [Customer::class => ['select', 'read', 'create', 'write'], $document => ['select', 'read']];

        foreach (['model', 'model.selectData', 'model.datatable'] as $route) {
            $this->actingWith($grants)->postJson(route($route), ['model' => $model])->assertForbidden();
            $this->actingWith([])->postJson(route($route), ['model' => $model])->assertForbidden();
        }
    }

    #[DataProvider('pickers')]
    public function test_picker_lookup_is_open_to_select_or_document_writers(string $model, string $document): void {
        foreach ([[$model => ['select']], [$document => ['create']], [$document => ['write']]] as $grants) {
            $this->actingWith($grants)->postJson(route('model'), ['model' => $model])->assertOk();
            $this->actingWith($grants)->postJson(route('model.selectData'), ['model' => $model])->assertOk();
        }
    }
}
