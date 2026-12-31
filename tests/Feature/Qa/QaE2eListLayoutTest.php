<?php

namespace Tests\Feature\Qa;

use App\Console\Commands\HaveTransactionsSyncCommand;
use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\CRM\Lead;
use App\Models\Finances\Tax;
use App\Models\Inventory\Category;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Sales\Customer;
use App\Services\Core\HaveTransactionsSyncService;
use App\Services\Sales\CustomerService;
use App\Traits\DataTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\DeferProp;
use Inertia\Inertia;
use Tests\TestCase;

/**
 * Temuan uji e2e 21 Desember 2026: V-19 (permintaan berulang di rincian) dan T-CRUD-1/V-24 (master tanpa hapus).
 */
class QaE2eListLayoutTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        // Kolom ini ditambahkan `DataTable::migrate` di luar migration, jadi belum ada di SQLite uji.
        foreach (['customers', 'branches', 'units', 'warehouses', 'taxes', 'categories'] as $table) {
            if (! Schema::hasColumn($table, 'have_transactions')) {
                Schema::table($table, fn ($t) => $t->boolean('have_transactions')->default(false));
            }
        }
        Cache::flush();
        // Bila test ini yang pertama di prosesnya, migrasi sudah mengisi daftar tabel service ini sebelum kolom di atas ada.
        $this->app->forgetInstance(HaveTransactionsSyncService::class);
    }

    public function test_light_sidebar_props_share_one_defer_group(): void {
        (new Warehouse)->showDetail();

        $groups = [];
        foreach (['logs', 'tags', 'attachments', 'assignees', 'relationPanels', 'connections'] as $key) {
            $prop = Inertia::getShared($key);
            $this->assertInstanceOf(DeferProp::class, $prop, $key);
            $groups[$key] = $prop->group();
        }

        foreach (['logs', 'tags', 'attachments', 'assignees'] as $key) {
            $this->assertSame(Warehouse::DOCUMENT_META_DEFER_GROUP, $groups[$key], $key);
        }
        $this->assertCount(3, array_unique($groups), 'documentMeta, relationPanels, default');
    }

    public function test_new_customer_with_its_address_branch_stays_deletable(): void {
        $country = Country::forceCreate(['code' => 'ID', 'name' => 'Indonesia']);
        $data    = [
            'name'       => 'Pelanggan Baru', 'phone' => '0811111', 'email' => 'a@example.com', 'vat' => '123456',
            'street'     => 'Jl. A', 'city' => 'Surabaya', 'province' => 'Jawa Timur', 'zip_code' => '60111',
            'country_id' => $country->code,
        ];
        $customer = Customer::create($data);
        app(CustomerService::class)->storeBranches($customer, []);

        $customer = $customer->fresh();
        $this->assertSame(1, $customer->branches()->count());
        $this->assertSame(0, (int) $customer->have_transactions);
        $this->assertTrue($customer->canDelete);
    }

    public function test_resync_clears_flag_set_by_own_address_branch(): void {
        $customer = Customer::create(['name' => 'Data Lama', 'phone' => '0811111', 'email' => 'b@example.com']);
        app(CustomerService::class)->storeBranches($customer, []);
        DB::table('customers')->where('id', $customer->id)->update(['have_transactions' => true]);

        // Command sudah dibuat saat migrasi dan masih memegang service yang lama.
        Artisan::registerCommand($this->app->make(HaveTransactionsSyncCommand::class));
        $this->artisan('have-transactions:sync', ['--only' => 'customers'])->assertSuccessful();

        $this->assertSame(0, (int) $customer->fresh()->have_transactions);
    }

    public function test_new_unit_stays_deletable(): void {
        $unit = Unit::create(['group' => 'Quantity', 'code' => 'QAU', 'name' => 'Qa Unit', 'conversion_factor' => 1]);

        $this->assertSame(0, (int) $unit->fresh()->have_transactions);
    }

    public function test_lead_status_column_translates_with_lead_labels(): void {
        $columns = (new \ReflectionProperty(Lead::class, 'configColumns'))->getValue(new Lead);

        $prefix = $columns['status']['valueTrans'];
        foreach (['en', 'id'] as $locale) {
            foreach (['new', 'contacted', 'qualified', 'unqualified', 'converted'] as $status) {
                $options = __('crm/lead.columns', [], $locale)['status.options'];
                $this->assertArrayHasKey($status, $options);
            }
        }
        $this->assertSame('crm.lead.columns.status.options', $prefix);
    }

    public function test_branch_title_column_is_labelled_as_name(): void {
        foreach (['en', 'id'] as $locale) {
            $this->assertSame(__('core/branch.columns.name', [], $locale), __('core/branch.columns.title', [], $locale));
        }
    }

    public function test_new_warehouse_tax_and_category_stay_deletable(): void {
        $branch  = Branch::forceCreate(['code' => 'QA', 'name' => 'Qa Cabang', 'is_disabled' => false]);
        $records = [
            Warehouse::create(['code' => 'QA-WH', 'name' => 'Qa Gudang', 'branch_id' => $branch->id]),
            Tax::create(['name' => 'Qa Pajak', 'rate' => 1]),
            Category::create(['name' => 'Qa Kategori', 'type' => 'inventory']),
        ];

        foreach ($records as $record) {
            $this->assertSame(0, (int) $record->fresh()->have_transactions, $record::class);
        }
        // Rujukan sungguhan (gudang memakai cabang) tetap ditandai.
        $this->assertSame(1, (int) $branch->fresh()->have_transactions);
    }
}
