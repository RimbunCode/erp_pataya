<?php

namespace Tests\Feature\Inventory;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\Account;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\User\User;
use App\Services\Inventory\StockEntryService;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Database\Eloquent\RelationNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AffiliatesWithMainBranch;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

class StockEntrySubmitTest extends TestCase {
    use AffiliatesWithMainBranch, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        // initPermissions() menambah kolom runtime (is_example, status, code, dst)
        // yang di produksi dibuat oleh PermissionSeeder, bukan migration.
        // Juga otomatis membuat row formating_series untuk StockEntry.
        foreach ([User::class, FormatingSeries::class, Branch::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockEntry::class, StockLedgerEntry::class, GeneralLedger::class, Journal::class, Account::class, PostingProfile::class] as $model) {
            $model::initPermissions();
        }

        // FormatingSeries::generate() butuh preference timezone (row harus ada,
        // kalau tidak (string) null jadi '' dan DateTimeZone melempar error).
        DB::table('preferences')->insert([
            'key'        => 'timezone',
            'value'      => json_encode('UTC'),
            'is_example' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeUser(): User {
        $id = (string) str()->ulid();
        DB::table('users')->insert([
            'id'         => $id,
            'name'       => 'Tester',
            'email'      => $id . '@test.com',
            'password'   => null,
            'status'     => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = User::find($id);
        // Gudang dokumen harus di cabang yang boleh dipakai pengguna; pengguna cabang utama tidak dibatasi.
        $this->affiliateWithMainBranch($user);

        return $user;
    }

    /**
     * Regresi untuk bug: StockEntryService::submit() (baris 261) meng-eager-load
     * 'item.sourceWarehouse' padahal relasi sourceWarehouse() ada di StockEntryItem,
     * bukan di ItemVariant (relasi 'item'-nya). Ini melempar
     * RelationNotFoundException [sourceWarehouse] pada model ItemVariant.
     *
     * Stok sengaja dibuat KURANG dari quantity yang diminta, supaya submit()
     * melempar ValidationException (jalur validasi stok) sebelum sampai ke
     * checkApproval() — sehingga test tidak perlu setup Account/ApprovalScheme.
     * Pesan error validasi juga memakai $item->sourceWarehouse->name, jadi
     * assert isinya sekaligus membuktikan relasi benar-benar ter-load.
     */
    public function test_submit_item_issue_does_not_throw_relation_not_found_exception(): void {
        $branch = Branch::create(['name' => 'Main Branch', 'code' => 'MB']);

        $warehouse = Warehouse::create([
            'branch_id' => $branch->id,
            'name'      => 'Warehouse 1',
            'code'      => 'WH-1',
        ]);

        $unit = Unit::create([
            'code' => 'PCS',
            'name' => 'Piece',
        ]);

        $item = Item::create([
            'code'            => 'ITEM-1',
            'name'            => 'Item 1',
            'default_unit_id' => $unit->id,
            'type'            => 'inventory',
        ]);

        $itemVariant = ItemVariant::create([
            'item_id'   => $item->id,
            'code'      => 'ITEM-1-VAR',
            'item_code' => 'ITEM-1',
            'item_name' => 'Item 1',
            'type'      => 'inventory',
        ]);

        $itemUnit = ItemUnit::create([
            'item_id'    => $item->id,
            'unit_id'    => $unit->id,
            'is_default' => true,
        ]);

        Stock::create([
            'item_variant_id'   => $itemVariant->id,
            'warehouse_id'      => $warehouse->id,
            'item_unit_id'      => $itemUnit->id,
            'quantity'          => 1,
            'conversion_factor' => 1,
            'stock_queue'       => [],
        ]);

        Auth::login($this->makeUser());

        $stockEntry = StockEntry::create([
            'code'      => 'SE-DRAFT-1',
            'date'      => now(),
            'type'      => 'item_issue',
            'status'    => [FormStatus::DRAFT],
            'branch_id' => $branch->id,
        ]);

        $stockEntry->items()->create([
            'item_id'             => $itemVariant->id,
            'source_warehouse_id' => $warehouse->id,
            'quantity'            => 10,
            'item_unit_id'        => $itemUnit->id,
            'conversion_factor'   => 1,
            'basic_rate'          => 1000,
        ]);

        $service = app(StockEntryService::class);

        try {
            $service->submit($stockEntry->fresh());
            $this->fail('Expected ValidationException was not thrown (stock sengaja kurang).');
        } catch (RelationNotFoundException $e) {
            $this->fail('Bug regresi: eager-load sourceWarehouse masih salah nesting — ' . $e->getMessage());
        } catch (ValidationException $e) {
            // Bukti relasi sourceWarehouse ter-load dengan benar: nama warehouse
            // muncul di pesan error (diakses via $item->sourceWarehouse->name).
            $messages = collect($e->errors()['items'] ?? [])->implode(' ');
            $this->assertStringContainsString('Warehouse 1', $messages);
        }
    }

    private function makeAccountId(string $rootType, string $accountType): string {
        $id = (string) Str::ulid();
        DB::table('accounts')->insert([
            'id'             => $id,
            'account_name'   => ucfirst($accountType),
            'account_number' => (string) random_int(1000, 9999),
            'root_type'      => $rootType,
            'account_type'   => $accountType,
            'report_type'    => 'balance_sheet',
            'balance_amount' => 0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return $id;
    }

    /**
     * Regresi untuk bug: StockEntryService::onApproved() memanggil
     * GeneralLedger::create() tanpa 'transaction_date' padahal kolom itu
     * NOT NULL tanpa default -> QueryException 1364 saat submit item_receipt.
     */
    public function test_on_approved_item_receipt_creates_general_ledger_with_transaction_date(): void {
        $branch = Branch::create(['name' => 'Main Branch', 'code' => 'MB']);

        $warehouse = Warehouse::create([
            'branch_id' => $branch->id,
            'name'      => 'Gudang Terima',
            'code'      => 'WH-IN',
        ]);

        $unit = Unit::create(['code' => 'PCS', 'name' => 'Piece']);

        $item = Item::create([
            'code'            => 'ITEM-RCV',
            'name'            => 'Item Receipt',
            'default_unit_id' => $unit->id,
            'type'            => 'inventory',
        ]);

        $itemVariant = ItemVariant::create([
            'item_id'         => $item->id,
            'code'            => 'ITEM-RCV-VAR',
            'item_code'       => 'ITEM-RCV',
            'item_name'       => 'Item Receipt',
            'type'            => 'inventory',
            'default_unit_id' => $unit->id,
        ]);

        $itemUnit = ItemUnit::create([
            'item_id'    => $item->id,
            'unit_id'    => $unit->id,
            'is_default' => true,
        ]);

        $stockAccountId      = $this->makeAccountId('asset', 'stock');
        $differenceAccountId = $this->makeAccountId('expense', 'stock_adjustment');

        Auth::login($this->makeUser());

        // Task 14.1: closure legacy dihapus; jurnal ditulis engine dengan akun stok dan selisih dari profil.
        $this->enableEnginePosting(['stock' => $stockAccountId, 'stock_adjustment' => $differenceAccountId]);

        $stockEntry = StockEntry::create([
            'code'                  => 'SE-RCV-1',
            'date'                  => now(),
            'type'                  => 'item_receipt',
            'status'                => [FormStatus::DRAFT],
            'branch_id'             => $branch->id,
            'difference_account_id' => $differenceAccountId,
        ]);

        $stockEntry->items()->create([
            'item_id'             => $itemVariant->id,
            'target_warehouse_id' => $warehouse->id,
            'quantity'            => 5,
            'item_unit_id'        => $itemUnit->id,
            'conversion_factor'   => 1,
            'basic_rate'          => 2000,
        ]);

        (new StockEntryService)->onApproved($stockEntry->fresh());
        $this->assertGreaterThan(0, $stockEntry->fresh()->total_incoming_value);
        $this->assertEquals(0.0, (float) $stockEntry->fresh()->total_outgoing_value);

        $entries = GeneralLedger::where('referenceable_type', StockEntry::class)
            ->where('referenceable_id', $stockEntry->id)
            ->get();

        $this->assertCount(2, $entries);
        $entries->each(fn (GeneralLedger $gl) => $this->assertNotNull(
            $gl->transaction_date,
            'GeneralLedger.transaction_date wajib terisi saat onApproved.',
        ));
    }

    /**
     * Temuan 47 (19 Desember 2026): submit() memasang cadangan di `reserved_quantity` untuk issue/consumption,
     * tetapi approval tidak melepasnya sehingga sisa stok tidak bisa dipakai (ready_quantity ikut turun).
     */
    public function test_approved_item_issue_releases_the_reservation_made_at_submit(): void {
        $branch    = Branch::create(['name' => 'Main Branch', 'code' => 'MB']);
        $warehouse = Warehouse::create(['branch_id' => $branch->id, 'name' => 'Gudang Keluar', 'code' => 'WH-OUT']);
        $unit      = Unit::create(['code' => 'PCS', 'name' => 'Piece']);
        $item      = Item::create(['code' => 'ITEM-ISS', 'name' => 'Item Issue', 'default_unit_id' => $unit->id, 'type' => 'inventory']);

        $itemVariant = ItemVariant::create([
            'item_id'         => $item->id,
            'code'            => 'ITEM-ISS-VAR',
            'item_code'       => 'ITEM-ISS',
            'item_name'       => 'Item Issue',
            'type'            => 'inventory',
            'default_unit_id' => $unit->id,
        ]);
        $itemUnit = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'is_default' => true]);

        $stock = Stock::create([
            'item_variant_id'   => $itemVariant->id,
            'warehouse_id'      => $warehouse->id,
            'item_unit_id'      => $itemUnit->id,
            'quantity'          => 5,
            'conversion_factor' => 1,
            'stock_queue'       => [['rate' => 1000, 'quantity' => 5, 'is_valuated' => true]],
        ]);

        $stockAccountId      = $this->makeAccountId('asset', 'stock');
        $differenceAccountId = $this->makeAccountId('expense', 'stock_adjustment');

        Auth::login($this->makeUser());
        $this->enableEnginePosting(['stock' => $stockAccountId, 'stock_adjustment' => $differenceAccountId]);

        $stockEntry = StockEntry::create([
            'code'                  => 'SE-ISS-1',
            'date'                  => now(),
            'type'                  => 'item_issue',
            'status'                => [FormStatus::DRAFT],
            'branch_id'             => $branch->id,
            'difference_account_id' => $differenceAccountId,
        ]);
        $stockEntry->items()->create([
            'item_id'             => $itemVariant->id,
            'source_warehouse_id' => $warehouse->id,
            'quantity'            => 2,
            'item_unit_id'        => $itemUnit->id,
            'conversion_factor'   => 1,
            'basic_rate'          => 1000,
        ]);

        $service = app(StockEntryService::class);
        $service->submit($stockEntry->fresh());

        // Tanpa skema approval, submit() langsung menyelesaikan dokumen (auto-approve); bila tidak, approve manual.
        $fresh = $stockEntry->fresh();
        if (! \in_array(FormStatus::COMPLETED, (array) $fresh->status, true)) {
            $service->onApproved($fresh);
        }

        $stock = $stock->fresh();
        $this->assertEquals(3.0, $stock->quantity);
        $this->assertEquals(0.0, $stock->reserved_quantity, 'Approval wajib melepas cadangan yang dipasang submit.');
        $this->assertEquals(3.0, $stock->ready_quantity, 'Sisa stok harus bisa dipakai lagi.');
    }

    /**
     * Temuan 48 (19 Desember 2026): dua baris item dan gudang yang sama dalam satu dokumen diperiksa terhadap stok siap
     * masing-masing sehingga totalnya bisa melebihi stok; kini permintaan diakumulasi per stok.
     */
    public function test_submit_rejects_two_lines_of_same_item_that_together_exceed_ready_stock(): void {
        $branch    = Branch::create(['name' => 'Main Branch', 'code' => 'MB']);
        $warehouse = Warehouse::create(['branch_id' => $branch->id, 'name' => 'Gudang Dua Baris', 'code' => 'WH-2L']);
        $unit      = Unit::create(['code' => 'PCS', 'name' => 'Piece']);
        $item      = Item::create(['code' => 'ITEM-2L', 'name' => 'Item 2L', 'default_unit_id' => $unit->id, 'type' => 'inventory']);

        $itemVariant = ItemVariant::create([
            'item_id'         => $item->id,
            'code'            => 'ITEM-2L-VAR',
            'item_code'       => 'ITEM-2L',
            'item_name'       => 'Item 2L',
            'type'            => 'inventory',
            'default_unit_id' => $unit->id,
        ]);
        $itemUnit = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'is_default' => true]);

        $stock = Stock::create([
            'item_variant_id'   => $itemVariant->id,
            'warehouse_id'      => $warehouse->id,
            'item_unit_id'      => $itemUnit->id,
            'quantity'          => 5,
            'conversion_factor' => 1,
            'stock_queue'       => [['rate' => 1000, 'quantity' => 5, 'is_valuated' => true]],
        ]);

        Auth::login($this->makeUser());

        $stockEntry = StockEntry::create([
            'code'      => 'SE-2L-1',
            'date'      => now(),
            'type'      => 'item_issue',
            'status'    => [FormStatus::DRAFT],
            'branch_id' => $branch->id,
        ]);
        foreach ([3, 3] as $qty) {
            $stockEntry->items()->create([
                'item_id'             => $itemVariant->id,
                'source_warehouse_id' => $warehouse->id,
                'quantity'            => $qty,
                'item_unit_id'        => $itemUnit->id,
                'conversion_factor'   => 1,
                'basic_rate'          => 1000,
            ]);
        }

        try {
            app(StockEntryService::class)->submit($stockEntry->fresh());
            $this->fail('Dua baris (3 + 3) melebihi stok siap 5; submit wajib ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Gudang Dua Baris', collect($e->errors()['items'] ?? [])->implode(' '));
        }

        $this->assertEquals(0.0, $stock->fresh()->reserved_quantity, 'Penolakan wajib membatalkan seluruh cadangan.');
        $this->assertEquals(5.0, $stock->fresh()->quantity);
    }

    /** Keputusan 27 Desember 2026: kekurangan antrean FIFO tidak boleh lolos tanpa jejak saat approve. */
    public function test_approval_is_rejected_when_the_fifo_queue_cannot_cover_the_issue(): void {
        $branch    = Branch::create(['name' => 'Main Branch', 'code' => 'MB']);
        $warehouse = Warehouse::create(['branch_id' => $branch->id, 'name' => 'Gudang Keluar', 'code' => 'WH-OUT']);
        $unit      = Unit::create(['code' => 'PCS', 'name' => 'Piece']);
        $item      = Item::create(['code' => 'ITEM-ISS', 'name' => 'Item Issue', 'default_unit_id' => $unit->id, 'type' => 'inventory']);

        $itemVariant = ItemVariant::create([
            'item_id'         => $item->id,
            'code'            => 'ITEM-ISS-VAR',
            'item_code'       => 'ITEM-ISS',
            'item_name'       => 'Item Issue',
            'type'            => 'inventory',
            'default_unit_id' => $unit->id,
        ]);
        $itemUnit = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'is_default' => true]);

        $stock = Stock::create([
            'item_variant_id'   => $itemVariant->id,
            'warehouse_id'      => $warehouse->id,
            'item_unit_id'      => $itemUnit->id,
            'quantity'          => 5,
            'conversion_factor' => 1,
            'stock_queue'       => [['rate' => 1000, 'quantity' => 1, 'is_valuated' => true]],
        ]);

        $stockAccountId      = $this->makeAccountId('asset', 'stock');
        $differenceAccountId = $this->makeAccountId('expense', 'stock_adjustment');

        Auth::login($this->makeUser());
        $this->enableEnginePosting(['stock' => $stockAccountId, 'stock_adjustment' => $differenceAccountId]);

        $stockEntry = StockEntry::create([
            'code'                  => 'SE-ISS-1',
            'date'                  => now(),
            'type'                  => 'item_issue',
            'status'                => [FormStatus::DRAFT],
            'branch_id'             => $branch->id,
            'difference_account_id' => $differenceAccountId,
        ]);
        $stockEntry->items()->create([
            'item_id'             => $itemVariant->id,
            'source_warehouse_id' => $warehouse->id,
            'quantity'            => 2,
            'item_unit_id'        => $itemUnit->id,
            'conversion_factor'   => 1,
            'basic_rate'          => 1000,
        ]);

        try {
            app(StockEntryService::class)->onApproved($stockEntry->fresh());
            $this->fail('Antrean FIFO hanya 1, permintaan 2; approve wajib ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('1', collect($e->errors()['items'] ?? [])->implode(' '));
        }

        $this->assertEquals(5.0, $stock->fresh()->quantity);
    }

    public function test_submit_rejects_a_non_stock_item(): void {
        $variant = ItemVariantFactory::new()->create(['is_stock_item' => false]);
        Auth::login($this->makeUser());
        $stockEntry = StockEntry::create(['code' => 'SE-JASA', 'date' => now(), 'type' => 'item_receipt', 'status' => [FormStatus::DRAFT]]);
        $stockEntry->items()->create(['item_id' => $variant->id, 'quantity' => 1, 'basic_rate' => 100, 'conversion_factor' => 1]);

        try {
            app(StockEntryService::class)->submit($stockEntry->fresh());
            $this->fail('Diharapkan ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }
    }
}
