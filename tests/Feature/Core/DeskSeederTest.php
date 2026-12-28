<?php

namespace Tests\Feature\Core;

use App\Enums\DeskType;
use App\Models\Core\Desk;
use App\Models\Core\DeskMenuItem;
use App\Models\Core\MenuItem;
use App\Models\Finances\JournalVoucher;
use Database\Seeders\DeskSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DeskSeederTest extends TestCase {
    use RefreshDatabase;

    /** Feedback user: desk Migration dihapus (fitur migrasi data murni Artisan/backend, tanpa halaman web). */
    public function test_seeder_creates_nine_system_desks(): void {
        (new DeskSeeder)->run();

        $this->assertSame(9, Desk::where('type', DeskType::System->value)->count());
    }

    public function test_seeder_menu_items_have_resolvable_route_names(): void {
        (new DeskSeeder)->run();

        $registeredRouteNames = collect(Route::getRoutes())
            ->map(fn ($route) => $route->getName())
            ->filter()
            ->unique()
            ->all();

        $unresolvable = [];
        foreach (MenuItem::all() as $menuItem) {
            $routeName = $menuItem->route_name;

            // Folder murni pengelompokan "per Modul" (route_name sintetis
            // "_group.*", lihat DeskSeeder::menuGroup()) TIDAK PERNAH jadi
            // tujuan navigasi — tidak terdaftar di router BY DESIGN, bukan
            // bug. ResolveActiveDesk::resolveUrl() sudah toleran (catch +
            // log warning + url null) terhadap kasus ini.
            if (\str_starts_with($routeName, '_group.')) {
                continue;
            }

            // Wildcard (mis. "users.*") — Requirement 4 AC 4: valid selama ADA
            // minimal satu route terdaftar yang cocok pola-nya (fnmatch),
            // bukan literal route name yang bisa langsung di-resolve route().
            if (\str_contains($routeName, '*')) {
                $matches = \array_filter($registeredRouteNames, fn ($name) => \fnmatch($routeName, $name));
                if (empty($matches)) {
                    $unresolvable[] = $routeName;
                }

                continue;
            }

            try {
                route($routeName);
            } catch (\Throwable $e) {
                $unresolvable[] = $routeName;
            }
        }

        $this->assertEmpty($unresolvable, 'route_name tidak resolvable: ' . implode(', ', $unresolvable));
    }

    /**
     * Regresi: `JournalVoucher::class` tanpa `use` menjadi `Database\Seeders\JournalVoucher` dan menu tersimpan
     * dengan model yang tidak ada (menu tersembunyi). Setiap `menu_items.model` harus nama kelas yang ada.
     */
    public function test_seeder_menu_items_reference_existing_model_classes(): void {
        (new DeskSeeder)->run();

        $missing = MenuItem::query()
            ->whereNotNull('model')
            ->pluck('model')
            ->filter(fn (string $model) => ! class_exists($model))
            ->unique()
            ->all();

        $this->assertSame([], $missing, 'Model menu tidak ada: ' . implode(', ', $missing));
        $this->assertTrue(
            MenuItem::where('route_name', 'journalVouchers.*')->where('model', JournalVoucher::class)->exists(),
        );
    }

    public function test_seeder_is_idempotent_when_run_twice(): void {
        (new DeskSeeder)->run();
        $firstDeskCount     = Desk::count();
        $firstMenuItemCount = MenuItem::count();

        (new DeskSeeder)->run();

        $this->assertSame($firstDeskCount, Desk::count());
        $this->assertSame($firstMenuItemCount, MenuItem::count());
    }

    public function test_quotation_menu_is_on_sales_desk_for_new_and_seeded_databases(): void {
        (new DeskSeeder)->run();
        $migration = require database_path('migrations/2026_12_27_100010_add_quotation_menu_to_sales_desk.php');
        $assert    = function (): void {
            $menu = MenuItem::where('route_name', 'quotations.*')->sole();
            $this->assertSame(['sales'], $menu->desks()->pluck('domain')->map(fn ($d) => $d->value)->all());
        };
        $assert();

        MenuItem::where('route_name', 'quotations.*')->forceDelete();
        $migration->up();
        $migration->up();
        $assert();

        MenuItem::where('route_name', 'quotations.*')->sole()->delete();
        $migration->up();
        $this->assertSame(0, MenuItem::where('route_name', 'quotations.*')->count());
    }

    public function test_item_menu_is_assigned_to_both_sales_and_inventory_desk(): void {
        (new DeskSeeder)->run();

        $itemMenu    = MenuItem::where('route_name', 'items.*')->firstOrFail();
        $deskDomains = $itemMenu->desks()->pluck('domain')->map(fn ($d) => $d->value)->all();

        $this->assertContains('sales', $deskDomains);
        $this->assertContains('inventory', $deskDomains);
    }

    /**
     * Feedback user: grup HANYA dibuat kalau ada kedekatan konsep nyata,
     * bukan "1 domain = 1 folder besar" — "Inventories" lama (10 item jadi
     * 1 folder) dipecah jadi "Item Master" (definisi produk) + "Stock &
     * Movements" (transaksi), Warehouses berdiri sendiri.
     */
    public function test_seeder_groups_menu_items_under_module_folders(): void {
        (new DeskSeeder)->run();

        $itemMasterGroup = MenuItem::where('route_name', '_group.item-master')->firstOrFail();

        $this->assertNull($itemMasterGroup->model);
        $this->assertNull($itemMasterGroup->parent_id);

        $itemMenu = MenuItem::where('route_name', 'items.*')->firstOrFail();
        $this->assertSame($itemMasterGroup->id, $itemMenu->parent_id);

        // Warehouses SENGAJA flat (beda konsep dari Item Master maupun
        // Stock & Movements) — tidak boleh punya parent_id.
        $warehousesMenu = MenuItem::where('route_name', 'warehouses.*')->firstOrFail();
        $this->assertNull($warehousesMenu->parent_id);

        // Section tunggal (hanya 1 item, mis. Tickets/Logs) SENGAJA tidak
        // diberi folder — memaksa grup utk anak tunggal cuma menambah 1
        // level klik tanpa manfaat pengelompokan nyata.
        $ticketsMenu = MenuItem::where('route_name', 'tickets.*')->firstOrFail();
        $this->assertNull($ticketsMenu->parent_id);

        // Feedback user: Suppliers/Customers keluar dari grup "Purchases"/
        // "Sales" — relasi vendor/pelanggan beda konsep dari dokumen
        // transaksi, sekaligus dipakai lintas desk (Finances).
        $suppliersMenu = MenuItem::where('route_name', 'suppliers.*')->firstOrFail();
        $this->assertNull($suppliersMenu->parent_id);

        $customersMenu = MenuItem::where('route_name', 'customers.*')->firstOrFail();
        $this->assertNull($customersMenu->parent_id);
    }

    /**
     * Feedback user: Suppliers juga relevan di desk Finances (konteks
     * pembayaran vendor); Assets/Maintenance Teams/Asset Maintenance juga
     * relevan di desk Service (aset yang sedang diservis).
     */
    public function test_seeder_assigns_cross_desk_menu_items_per_feedback(): void {
        (new DeskSeeder)->run();

        $supplierDomains = MenuItem::where('route_name', 'suppliers.*')->firstOrFail()
            ->desks()->pluck('domain')->map(fn ($d) => $d->value)->all();
        $this->assertContains('finances', $supplierDomains);
        $this->assertContains('purchase', $supplierDomains);

        foreach (['assets.*', 'assetMaintenanceTeams.*', 'assetMaintenances.*'] as $routeName) {
            $domains = MenuItem::where('route_name', $routeName)->firstOrFail()
                ->desks()->pluck('domain')->map(fn ($d) => $d->value)->all();
            $this->assertContains('service', $domains, "{$routeName} harus attach ke desk Service");
        }
    }

    /** spec item-request-auto-detect, Requirement 5.2 — muncul di 5 desk sekaligus, FLAT (bukan grup 'Purchases'). */
    public function test_item_request_menu_is_assigned_to_five_desks_and_is_flat(): void {
        (new DeskSeeder)->run();

        $menu = MenuItem::where('route_name', 'itemRequests.*')->firstOrFail();

        $domains = $menu->desks()->pluck('domain')->map(fn ($d) => $d->value)->all();
        foreach (['purchase', 'inventory', 'sales', 'service', 'asset'] as $expected) {
            $this->assertContains($expected, $domains, "itemRequests.* harus attach ke desk {$expected}");
        }

        $this->assertNull($menu->parent_id);
    }

    /** @return array<string, list<string>> route laporan => domain desk, yang pertama desk default */
    private function reportDesks(): array {
        $finances = \array_fill_keys(['trialBalance', 'generalLedger', 'incomeStatement', 'balanceSheet', 'cashFlow', 'taxSummary'], ['finances', 'core']);

        return $finances + [
            'stockBalance'      => ['inventory', 'core'],
            'stockMutation'     => ['inventory', 'core'],
            'sales'             => ['sales', 'core'],
            'purchase'          => ['purchase', 'core'],
            'salesInvoice'      => ['finances', 'sales', 'core'],
            'receivableAging'   => ['finances', 'sales', 'core'],
            'customerStatement' => ['finances', 'sales', 'core'],
            'purchaseInvoice'   => ['finances', 'purchase', 'core'],
            'payableAging'      => ['finances', 'purchase', 'core'],
            'supplierStatement' => ['finances', 'purchase', 'core'],
            'workOrder'         => ['service', 'asset', 'core'],
            'sparepartUsage'    => ['service', 'asset', 'core'],
            'teamActivity'      => ['service', 'asset', 'core'],
        ];
    }

    private function assertReportsOnTheirDesks(): void {
        $this->assertSame(\count($this->reportDesks()), MenuItem::where('route_name', 'like', 'reports.%')->count());
        foreach ($this->reportDesks() as $report => $domains) {
            $menu = MenuItem::where('route_name', "reports.{$report}")->firstOrFail();
            $this->assertEqualsCanonicalizing($domains, $menu->desks()->pluck('domain')->map(fn ($domain) => $domain->value)->all(), $report);
            $this->assertSame($domains[0], $menu->primaryDesk->domain->value, $report);
        }
    }

    /** Permintaan pemilik produk 25 Desember 2026: laporan tampil di desk ranahnya, dan desk itu menjadi desk default. */
    public function test_reports_are_on_their_domain_desk_which_is_also_the_default(): void {
        (new DeskSeeder)->run();

        $this->assertReportsOnTheirDesks();
    }

    public function test_migration_adds_reports_to_domain_desks_without_overwriting_admin_changes(): void {
        (new DeskSeeder)->run();
        $core    = Desk::where('domain', 'core')->firstOrFail();
        $reports = MenuItem::where('route_name', 'like', 'reports.%')->get();
        foreach ($reports as $menu) {
            $menu->desks()->sync([$core->id => ['order' => 1]]);
        }
        MenuItem::whereKey($reports->modelKeys())->update(['primary_desk_id' => $core->id]);
        $migration = require database_path('migrations/2026_12_25_100000_add_reports_to_domain_desks.php');

        $migration->up();
        $this->assertReportsOnTheirDesks();

        $sales = Desk::where('domain', 'sales')->firstOrFail();
        $menu  = MenuItem::where('route_name', 'reports.taxSummary')->firstOrFail();
        $menu->update(['primary_desk_id' => $sales->id]);
        $pivots = DeskMenuItem::count();
        $migration->up();

        $this->assertSame($sales->id, $menu->fresh()->primary_desk_id);
        $this->assertSame($pivots, DeskMenuItem::count());
    }

    public function test_migration_leaves_deleted_or_detached_reports_and_deleted_desks_alone(): void {
        (new DeskSeeder)->run();
        $core     = Desk::where('domain', 'core')->firstOrFail();
        $detached = MenuItem::where('route_name', 'reports.taxSummary')->firstOrFail();
        $deleted  = MenuItem::where('route_name', 'reports.cashFlow')->firstOrFail();
        $stock    = MenuItem::where('route_name', 'reports.stockBalance')->firstOrFail();
        $detached->desks()->detach();
        $deleted->desks()->sync([$core->id => ['order' => 1]]);
        $stock->desks()->sync([$core->id => ['order' => 1]]);
        MenuItem::whereKey([$detached->id, $deleted->id, $stock->id])->update(['primary_desk_id' => $core->id]);
        $deleted->delete();
        Desk::where('domain', 'inventory')->firstOrFail()->delete();

        (require database_path('migrations/2026_12_25_100000_add_reports_to_domain_desks.php'))->up();

        $this->assertSame(0, DeskMenuItem::where('menu_item_id', $detached->id)->count());
        foreach ([$deleted, $stock] as $menu) {
            $this->assertSame([$core->id], DeskMenuItem::where('menu_item_id', $menu->id)->pluck('desk_id')->all());
        }
        $this->assertSame(3, MenuItem::withTrashed()->whereKey([$detached->id, $deleted->id, $stock->id])->where('primary_desk_id', $core->id)->count());
    }
}
