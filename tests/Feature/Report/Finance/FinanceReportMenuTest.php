<?php

namespace Tests\Feature\Report\Finance;

use App\Enums\Permission;
use App\Models\Core\MenuItem;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Core\Desk\MenuItemUrlResolver;
use App\Services\Core\PermissionChecker;
use Database\Seeders\DeskSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Finance Fase 5 (Requirement 11.4): entri menu Neraca Saldo, Buku Besar, Laba Rugi, Neraca, Arus Kas, umur
 * piutang/utang, dan buku besar pihak pada grup Laporan, tampil hanya dengan izin yang sama dengan laporannya; seeder
 * idempoten.
 */
class FinanceReportMenuTest extends TestCase {
    use RefreshDatabase;

    /**
     * Desk per laporan mengikuti spec modul-laporan Requirement 17.5.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>, 3?: class-string}>
     */
    public static function items(): array {
        return [
            'neraca saldo' => ['reports.trialBalance', 'Trial Balance', ['core', 'finances']],
            'buku besar'   => ['reports.generalLedger', 'General Ledger Report', ['core', 'finances']],
            'laba rugi'    => ['reports.incomeStatement', 'Income Statement', ['core', 'finances']],
            'neraca'       => ['reports.balanceSheet', 'Balance Sheet', ['core', 'finances']],
            'arus kas'     => ['reports.cashFlow', 'Cash Flow', ['core', 'finances']],
            'umur piutang' => ['reports.receivableAging', 'Receivable Aging', ['core', 'finances', 'sales'], SalesInvoice::class],
            'umur utang'   => ['reports.payableAging', 'Payable Aging', ['core', 'finances', 'purchase'], PurchaseInvoice::class],
            'pelanggan'    => ['reports.customerStatement', 'Customer Statement', ['core', 'finances', 'sales'], SalesInvoice::class],
            'pemasok'      => ['reports.supplierStatement', 'Supplier Statement', ['core', 'finances', 'purchase'], PurchaseInvoice::class],
            'rekap pajak'  => ['reports.taxSummary', 'Tax Summary', ['core', 'finances']],
        ];
    }

    #[DataProvider('items')]
    public function test_seeder_registers_the_report_in_the_reports_group(string $routeName, string $label, array $desks, string $permission = GeneralLedger::class): void {
        (new DeskSeeder)->run();
        (new DeskSeeder)->run();

        $items = MenuItem::where('route_name', $routeName)->get();
        $this->assertCount(1, $items);

        $item = $items->first();
        $this->assertSame($label, $item->label);
        $this->assertSame('_group.laporan', $item->parent?->route_name);
        $this->assertEqualsCanonicalizing($desks, $item->desks()->pluck('domain')->map(fn ($domain): string => $domain->value)->all());
        $this->assertSame(route($routeName), app(MenuItemUrlResolver::class)->resolve($item));

        $this->assertTrue($this->checker($permission)->satisfies($item->visibility_permission));
        $this->assertFalse($this->checker(Journal::class)->satisfies($item->visibility_permission));
    }

    private function checker(string $model): PermissionChecker {
        return new PermissionChecker([
            $model => [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => [Permission::Select->value => true]]]],
        ]);
    }
}
