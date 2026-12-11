<?php

namespace Tests\Feature\Finances\TaxInvoice;

use App\Models\Core\Branch;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceTaxInvoice;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\BuildsTaxInvoiceFixtures;
use Tests\TestCase;

/**
 * Spek finance-tax-invoice-issue (hasil review I-2): riwayat Faktur Pajak pada endpoint lookup umum mengikuti izin `select`
 * dan batas cabang Sales Invoice induknya, dan ditolak bagi izin "hanya milik sendiri" (seperti baris faktur).
 */
class SalesTaxInvoiceLookupTest extends TestCase {
    use BuildsFinanceFixtures, BuildsTaxInvoiceFixtures, RefreshDatabase;

    private const SELECT = ['select', 'read'];

    private string $ownEntry;
    private string $foreignEntry;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpTaxInvoices();
    }

    /**
     * @return array{0: User, 1: Branch}
     */
    private function scenario(): array {
        [$limited, $own, $other] = $this->limitedTaxUser();
        $mine                    = $this->taxSalesInvoice(['branch_id' => $own->id]);
        $foreign                 = $this->taxSalesInvoice(['branch_id' => $other->id]);
        $this->seedActiveTaxInvoice($mine, '010.000-26.00000001');
        $this->seedActiveTaxInvoice($foreign, '010.000-26.00000002');
        $this->ownEntry     = (string) SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $mine->id)->value('id');
        $this->foreignEntry = (string) SalesInvoiceTaxInvoice::query()->where('sales_invoice_id', $foreign->id)->value('id');

        return [$limited, $own];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function routes(): array {
        return ['model.datatable' => ['model.datatable', 'data.data'], 'model.selectData' => ['model.selectData', 'data.data'], 'model' => ['model', 'data']];
    }

    #[DataProvider('routes')]
    public function test_history_rows_follow_the_branch_of_their_invoice(string $route, string $path): void {
        [$limited, $own] = $this->scenario();

        $ids = array_column($this->taxHttp(SalesInvoice::class, self::SELECT, user: $limited, currentBranch: $own->id)
            ->postJson(route($route), ['model' => SalesInvoiceTaxInvoice::class])->assertOk()->json($path), 'id');

        $this->assertContains($this->ownEntry, $ids);
        $this->assertNotContains($this->foreignEntry, $ids);
    }

    #[DataProvider('routes')]
    public function test_main_branch_user_reads_history_of_every_branch(string $route, string $path): void {
        $this->scenario();
        // `limitedTaxUser()` menjadikan cabang bawaan bukan cabang utama; kembalikan untuk pengguna cabang utama.
        $this->branch->update(['is_main_branch' => true]);
        BranchScopeCache::forget();

        $ids = array_column($this->taxHttp(SalesInvoice::class, self::SELECT, currentBranch: $this->branch->id)
            ->postJson(route($route), ['model' => SalesInvoiceTaxInvoice::class])->assertOk()->json($path), 'id');

        $this->assertContains($this->ownEntry, $ids);
        $this->assertContains($this->foreignEntry, $ids);
    }

    #[DataProvider('routes')]
    public function test_without_select_on_the_sales_invoice_the_lookup_is_forbidden(string $route): void {
        $this->scenario();

        $this->taxHttp(SalesInvoice::class, ['read'])->postJson(route($route), ['model' => SalesInvoiceTaxInvoice::class])->assertForbidden();
    }

    #[DataProvider('routes')]
    public function test_a_creator_only_select_permission_is_refused_for_child_rows(string $route): void {
        $this->scenario();

        $this->taxHttp(SalesInvoice::class, self::SELECT, onlyCreator: true)
            ->postJson(route($route), ['model' => SalesInvoiceTaxInvoice::class])->assertForbidden();
    }

    public function test_a_history_row_of_another_branch_cannot_be_read_by_id(): void {
        [$limited, $own] = $this->scenario();

        $mine = $this->taxHttp(SalesInvoice::class, self::SELECT, user: $limited, currentBranch: $own->id)
            ->postJson(route('model'), ['model' => SalesInvoiceTaxInvoice::class, 'id' => $this->ownEntry])->assertOk();
        $this->assertSame($this->ownEntry, $mine->json('id'));

        $other = $this->taxHttp(SalesInvoice::class, self::SELECT, user: $limited, currentBranch: $own->id)
            ->postJson(route('model'), ['model' => SalesInvoiceTaxInvoice::class, 'id' => $this->foreignEntry])->assertOk();
        $this->assertNull($other->json('id'));
    }
}
