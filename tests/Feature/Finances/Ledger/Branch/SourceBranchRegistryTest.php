<?php

namespace Tests\Feature\Finances\Ledger\Branch;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\Branch;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\JournalVoucher;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Sales\Customer;
use App\Services\Core\BranchAccess;
use App\Services\Finances\Ledger\Branch\BranchResolution;
use App\Services\Finances\Ledger\Branch\BranchSubject;
use App\Services\Finances\Ledger\Branch\CompanyBranchCheck;
use App\Services\Finances\Ledger\Branch\DocumentBranchReader;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Posting\Rules\AssetDisposalRule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Penentu cabang jurnal otomatis (Finance G1b, Requirement 1 dan 2): satu aturan per jenis sumber, dibaca dari database,
 * tidak melempar karena data tidak lengkap, dan hanya menghasilkan cabang perusahaan.
 */
class SourceBranchRegistryTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, RefreshDatabase;

    private SourceBranchRegistry $registry;
    private Branch $other;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockEntry::class, StockLedgerEntry::class, DeliveryNote::class, PurchaseReceipt::class]);
        $this->other    = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL', 'is_main_branch' => false]);
        $this->registry = app(SourceBranchRegistry::class);
    }

    private function subject(string $type, string $id, ?string $key = null, bool $historical = false, ?string $date = null): BranchSubject {
        return new BranchSubject($type, $id, $key, CarbonImmutable::parse($date ?? '2026-11-10 09:00:00'), $historical);
    }

    private function salesInvoice(?string $branchId): SalesInvoice {
        return SalesInvoice::create(['date' => now(), 'amount' => 100, 'status' => [FormStatus::UNPAID], 'branch_id' => $branchId, 'code' => 'SI-' . Str::upper(Str::random(8))]);
    }

    public function test_a_sales_invoice_gives_its_own_company_branch(): void {
        $invoice = $this->salesInvoice($this->other->id);

        $result = $this->registry->resolve(BranchSubject::forDocument($invoice, now()));

        $this->assertSame($this->other->id, $result->branchId);
        $this->assertNull($result->reason);
    }

    public function test_each_document_type_reads_its_own_table(): void {
        $purchase = PurchaseInvoice::create(['date' => now(), 'amount' => 100, 'status' => [FormStatus::UNPAID], 'branch_id' => $this->other->id, 'code' => 'PI-1']);
        $payment  = PaymentEntry::create(['date' => now(), 'payment_type' => 'receive', 'paid_amount' => 1, 'status' => [FormStatus::DRAFT], 'branch_id' => $this->branch->id, 'code' => 'PE-1']);

        $this->assertSame($this->other->id, $this->registry->resolve(BranchSubject::forDocument($purchase, now()))->branchId);
        $this->assertSame($this->branch->id, $this->registry->resolve(BranchSubject::forDocument($payment, now()))->branchId);
    }

    public function test_a_voucher_gives_its_branch(): void {
        $id = (string) Str::ulid();
        DB::table('journal_vouchers')->insert(['id' => $id, 'code' => 'JV-1', 'created_by_id' => $this->user->id, 'branch_id' => $this->other->id, 'created_at' => now(), 'updated_at' => now(), ...$this->voucherColumns()]);

        $this->assertSame($this->other->id, $this->registry->resolve($this->subject((new JournalVoucher)->getMorphClass(), $id))->branchId);
    }

    /**
     * @return array<string, mixed>
     */
    private function voucherColumns(): array {
        return Schema::hasColumn('journal_vouchers', 'date') ? ['date' => now()] : [];
    }

    public function test_a_document_without_a_branch_is_undetermined_not_an_error(): void {
        $invoice = $this->salesInvoice(null);

        $result = $this->registry->resolve(BranchSubject::forDocument($invoice, now()));

        $this->assertNull($result->branchId);
        $this->assertSame(BranchResolution::DOCUMENT_WITHOUT_BRANCH, $result->reason);
    }

    public function test_a_missing_document_is_undetermined(): void {
        $result = $this->registry->resolve($this->subject(SalesInvoice::class, (string) Str::ulid()));

        $this->assertSame(BranchResolution::DOCUMENT_MISSING, $result->reason);
    }

    public function test_a_soft_deleted_document_still_gives_its_branch(): void {
        $invoice = $this->salesInvoice($this->other->id);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['deleted_at' => now()]);

        $this->assertSame($this->other->id, $this->registry->resolve(BranchSubject::forDocument($invoice, now()))->branchId);
    }

    public function test_a_table_without_the_runtime_branch_column_reads_as_existing_without_branch_not_an_error(): void {
        $reader = new DocumentBranchReader;

        $this->assertFalse($reader->hasBranchColumn('users'));
        $this->assertSame(['exists' => true, 'branch' => null], $reader->read('users', $this->user->id));
        $reader->preload('users', [$this->user->id, (string) Str::ulid()]);
        $this->assertSame(['exists' => true, 'branch' => null], $reader->read('users', $this->user->id));
        $this->assertTrue($reader->hasBranchColumn('sales_invoices'));
    }

    public function test_the_reader_remembers_what_it_read_including_tables_without_the_branch_column(): void {
        $invoice = $this->salesInvoice($this->other->id);
        $reader  = new DocumentBranchReader;
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $first      = $reader->read('sales_invoices', $invoice->id);
        $afterFirst = $queries;
        $this->assertSame($first, $reader->read('sales_invoices', $invoice->id));
        $this->assertSame($afterFirst, $queries, 'Bacaan kedua dokumen yang sama tidak boleh menjalankan query.');

        $reader->read('users', $this->user->id);
        $beforeAgain = $queries;
        $reader->hasBranchColumn('users');
        $reader->hasBranchColumn('users');
        $this->assertSame($beforeAgain, $queries, 'Hasil "kolom tidak ada" juga di-cache.');

        $reader->flush();
        $reader->read('sales_invoices', $invoice->id);
        $this->assertGreaterThan($beforeAgain, $queries, 'flush() mengosongkan cache dokumen.');
    }

    public function test_a_table_without_the_branch_column_is_read_as_no_branch_and_warns_once(): void {
        Log::shouldReceive('warning')->once()->with(\Mockery::type('string'), ['table' => 'users']);
        $reader = new DocumentBranchReader;

        $first = $reader->read('users', (string) $this->user->id);
        $reader->read('users', (string) $this->user->id);
        $reader->hasBranchColumn('users');

        $this->assertSame(['exists' => true, 'branch' => null], $first);
    }

    public function test_a_customer_address_branch_is_not_a_company_branch(): void {
        DB::table('branches')->where('id', $this->other->id)->update(['branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
        $invoice = $this->salesInvoice($this->other->id);

        $result = $this->registry->resolve(BranchSubject::forDocument($invoice, now()));

        $this->assertNull($result->branchId);
        $this->assertSame(BranchResolution::NOT_COMPANY_BRANCH, $result->reason);
    }

    public function test_a_branch_that_does_not_exist_is_not_a_company_branch(): void {
        $invoice = $this->salesInvoice(null);
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['branch_id' => (string) Str::ulid()]);

        $this->assertSame(BranchResolution::NOT_COMPANY_BRANCH, $this->registry->resolve(BranchSubject::forDocument($invoice, now()))->reason);
    }

    public function test_a_soft_deleted_company_branch_stays_valid_for_historical_journals(): void {
        $invoice = $this->salesInvoice($this->other->id);
        $this->other->delete();

        $this->assertSame($this->other->id, $this->registry->resolve(BranchSubject::forDocument($invoice, now()))->branchId);
    }

    public function test_company_branch_check_agrees_with_branch_access_for_live_branches(): void {
        $customerBranch = Branch::create(['name' => 'Alamat Pelanggan', 'code' => 'AP', 'is_main_branch' => false]);
        DB::table('branches')->where('id', $customerBranch->id)->update(['branchable_type' => Customer::class, 'branchable_id' => (string) Str::ulid()]);
        $check = app(CompanyBranchCheck::class);

        foreach ([$this->branch->id, $this->other->id, $customerBranch->id] as $id) {
            $this->assertSame(BranchAccess::isCompanyBranch($id), $check->isCompanyBranch($id), "cabang {$id}");
        }
    }

    public function test_sources_without_a_document_or_with_an_unknown_type_do_not_throw(): void {
        $manual  = $this->registry->resolve(new BranchSubject(null, null, null, now()));
        $unknown = $this->registry->resolve($this->subject('App\\Models\\Tidak\\Ada', (string) Str::ulid()));

        $this->assertSame(BranchResolution::MANUAL_WITHOUT_SOURCE, $manual->reason);
        $this->assertSame(BranchResolution::UNKNOWN_SOURCE, $unknown->reason);
    }

    public function test_closing_and_revaluation_sources_are_deliberately_without_branch(): void {
        $closing     = $this->registry->resolve($this->subject((new FiscalYear)->getMorphClass(), (string) Str::ulid()));
        $revaluation = $this->registry->resolve($this->subject((new FxRevaluation)->getMorphClass(), (string) Str::ulid()));

        $this->assertSame(BranchResolution::CLOSING, $closing->reason);
        $this->assertSame(BranchResolution::REVALUATION, $revaluation->reason);
    }

    public function test_preload_gives_the_same_answers_as_single_lookups(): void {
        $withBranch    = $this->salesInvoice($this->other->id);
        $withoutBranch = $this->salesInvoice(null);
        $missing       = (string) Str::ulid();
        $subjects      = [BranchSubject::forDocument($withBranch, now()), BranchSubject::forDocument($withoutBranch, now()), $this->subject(SalesInvoice::class, $missing)];
        $single        = array_map(fn (BranchSubject $subject): BranchResolution => $this->registry->resolve($subject), $subjects);

        $this->registry->preload($subjects);
        $preloaded = array_map(fn (BranchSubject $subject): BranchResolution => $this->registry->resolve($subject), $subjects);
        $this->registry->flush();

        $this->assertEquals($single, $preloaded);
    }

    // ---- Dokumen stok ----

    private function deliveryNote(?string $branchId): string {
        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert(['id' => $permissionId, 'module' => 'inventory', 'name' => 'dn_' . Str::random(4), 'model' => DeliveryNote::class, 'created_at' => now(), 'updated_at' => now()]);
        $id = (string) Str::ulid();
        DB::table('delivery_notes')->insert(['id' => $id, 'code' => 'DN-' . Str::random(4), 'created_by_id' => $this->user->id, 'delivery_date' => now(), 'reference_to_id' => $permissionId, 'referenceable_type' => 'App\\Models\\Sales\\SalesOrder', 'referenceable_id' => (string) Str::ulid(), 'created_at' => now(), 'updated_at' => now()]);
        if (Schema::hasColumn('delivery_notes', 'branch_id')) {
            DB::table('delivery_notes')->where('id', $id)->update(['branch_id' => $branchId]);
        }

        return $id;
    }

    private function deliveryNoteLine(string $noteId, ?string $warehouseId, float $quantity = 1): void {
        ['variant' => $variant] = $this->inventory ??= $this->makeInventoryFixture('STK');
        DB::table('delivery_note_items')->insert([
            'id'                  => (string) Str::ulid(), 'referenceable_type' => 'App\\Models\\Sales\\SalesOrderItem', 'referenceable_id' => (string) Str::ulid(),
            'source_warehouse_id' => $warehouseId, 'delivery_note_id' => $noteId, 'item_id' => $variant->id, 'valuation_rates' => '[]', 'quantity' => $quantity,
            'created_at'          => now(), 'updated_at' => now(),
        ]);
    }

    /** @var array<string, mixed>|null */
    private ?array $inventory = null;

    private function warehouse(Branch $branch, string $code): string {
        return (string) Warehouse::create(['branch_id' => $branch->id, 'name' => "Gudang {$code}", 'code' => $code])->id;
    }

    public function test_a_stock_document_prefers_its_own_branch_over_the_warehouse_branch(): void {
        Warehouse::initPermissions();
        $note = $this->deliveryNote($this->branch->id);
        $this->deliveryNoteLine($note, $this->warehouse($this->other, 'WH-X'));

        $result = $this->registry->resolve($this->subject(DeliveryNote::class, $note));

        $this->assertSame($this->branch->id, $result->branchId);
        $this->assertSame([], $result->notes);
    }

    public function test_a_stock_document_without_a_branch_uses_the_single_warehouse_branch(): void {
        Warehouse::initPermissions();
        $note = $this->deliveryNote(null);
        $this->deliveryNoteLine($note, $this->warehouse($this->other, 'WH-A'));
        $this->deliveryNoteLine($note, $this->warehouse($this->other, 'WH-B'));

        $result = $this->registry->resolve($this->subject(DeliveryNote::class, $note));

        $this->assertSame($this->other->id, $result->branchId);
        $this->assertSame([BranchResolution::NOTE_WAREHOUSE_FALLBACK], $result->notes);
    }

    public function test_warehouses_in_different_branches_are_undetermined(): void {
        $note = $this->deliveryNote(null);
        $this->deliveryNoteLine($note, $this->warehouse($this->other, 'WH-A'));
        $this->deliveryNoteLine($note, $this->warehouse($this->branch, 'WH-B'));

        $this->assertSame(BranchResolution::MIXED_WAREHOUSES, $this->registry->resolve($this->subject(DeliveryNote::class, $note))->reason);
    }

    public function test_a_valued_line_without_a_warehouse_is_undetermined_but_a_zero_quantity_line_is_ignored(): void {
        $withGap = $this->deliveryNote(null);
        $this->deliveryNoteLine($withGap, $this->warehouse($this->other, 'WH-A'));
        $this->deliveryNoteLine($withGap, null);
        $ignored = $this->deliveryNote(null);
        $this->deliveryNoteLine($ignored, $this->warehouse($this->other, 'WH-C'));
        $this->deliveryNoteLine($ignored, null, 0);

        $this->assertSame(BranchResolution::MIXED_WAREHOUSES, $this->registry->resolve($this->subject(DeliveryNote::class, $withGap))->reason);
        $this->assertSame($this->other->id, $this->registry->resolve($this->subject(DeliveryNote::class, $ignored))->branchId);
    }

    public function test_a_stock_document_without_branch_or_lines_is_undetermined(): void {
        $this->assertSame(BranchResolution::DOCUMENT_WITHOUT_BRANCH, $this->registry->resolve($this->subject(DeliveryNote::class, $this->deliveryNote(null)))->reason);
    }

    public function test_a_stock_entry_transfer_across_branches_is_undetermined_and_a_receipt_uses_its_target(): void {
        $source                                          = $this->warehouse($this->branch, 'WH-S');
        $target                                          = $this->warehouse($this->other, 'WH-T');
        $entry                                           = StockEntry::create(['code' => 'SE-T', 'date' => now(), 'type' => 'item_transfer', 'status' => [FormStatus::DRAFT], 'branch_id' => null]);
        ['variant' => $variant, 'itemUnit' => $itemUnit] = $this->makeInventoryFixture('SE1');
        $entry->items()->create(['item_id' => $variant->id, 'item_unit_id' => $itemUnit->id, 'conversion_factor' => 1, 'quantity' => 2, 'basic_rate' => 10, 'source_warehouse_id' => $source, 'target_warehouse_id' => $target]);
        $receipt = StockEntry::create(['code' => 'SE-R', 'date' => now(), 'type' => 'item_receipt', 'status' => [FormStatus::DRAFT], 'branch_id' => null]);
        $receipt->items()->create(['item_id' => $variant->id, 'item_unit_id' => $itemUnit->id, 'conversion_factor' => 1, 'quantity' => 2, 'basic_rate' => 10, 'target_warehouse_id' => $target]);

        $this->assertSame(BranchResolution::MIXED_WAREHOUSES, $this->registry->resolve(BranchSubject::forDocument($entry, now()))->reason);
        $this->assertSame($this->other->id, $this->registry->resolve(BranchSubject::forDocument($receipt, now()))->branchId);
    }

    // ---- Aset ----

    private function assetOf(): Asset {
        return $this->makeAssetWithAccounts()['asset'];
    }

    private function locationIn(Branch $branch, string $name = 'Lokasi'): AssetLocation {
        return AssetLocation::factory()->create(['branch_id' => $branch->id, 'location_name' => $name . ' ' . Str::random(4)]);
    }

    public function test_depreciation_scrap_and_value_adjustment_use_the_asset_location_branch(): void {
        $asset    = $this->assetOf();
        $schedule = AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id]);
        $adjust   = AssetValueAdjustment::factory()->create(['asset_id' => $asset->id]);

        foreach ([[AssetDepreciationSchedule::class, $schedule->id], [Asset::class, $asset->id], [AssetValueAdjustment::class, $adjust->id]] as [$type, $id]) {
            $this->assertSame($this->branch->id, $this->registry->resolve($this->subject((new $type)->getMorphClass(), (string) $id))->branchId, $type);
        }
    }

    public function test_the_asset_source_gives_the_same_branch_the_listeners_use_for_the_category_account(): void {
        $asset = $this->assetOf();

        // Listener Aset memilih `AssetCategoryAccount` dengan `$asset->branch()`; jurnalnya harus bercabang sama.
        $this->assertSame($asset->branch()?->id, $this->registry->resolve($this->subject(Asset::class, $asset->id))->branchId);
    }

    public function test_an_asset_without_a_location_is_undetermined_and_the_runtime_asset_branch_is_ignored(): void {
        $asset = $this->assetOf();
        DB::table('assets')->where('id', $asset->id)->update(['asset_location_id' => null]);

        $this->assertSame(BranchResolution::ASSET_WITHOUT_LOCATION, $this->registry->resolve($this->subject(Asset::class, $asset->id))->reason);
    }

    public function test_a_disposal_uses_the_sales_invoice_branch_and_notes_a_different_asset_branch(): void {
        $asset   = $this->assetOf();
        $invoice = $this->salesInvoice($this->other->id);
        $line    = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id, 'item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 100]);
        $key     = Asset::class . ":{$asset->id}:" . AssetDisposalRule::purpose($line->id);

        $result = $this->registry->resolve($this->subject(Asset::class, $asset->id, $key));

        $this->assertSame($this->other->id, $result->branchId);
        $this->assertSame([BranchResolution::NOTE_DISPOSAL_BRANCH_DIFFERS], $result->notes);

        $same = $this->registry->resolve($this->subject(Asset::class, $asset->id, Asset::class . ":{$asset->id}:" . AssetDisposalRule::purpose($line->id) . ':reversal'));
        $this->assertSame($this->other->id, $same->branchId);
    }

    public function test_a_disposal_whose_invoice_has_no_branch_is_undetermined_even_if_the_asset_has_one(): void {
        $asset   = $this->assetOf();
        $invoice = $this->salesInvoice(null);
        $line    = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id, 'item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 100]);

        $result = $this->registry->resolve($this->subject(Asset::class, $asset->id, Asset::class . ":{$asset->id}:" . AssetDisposalRule::purpose($line->id)));

        $this->assertSame(BranchResolution::DOCUMENT_WITHOUT_BRANCH, $result->reason);
    }

    public function test_the_disposal_posting_key_parser_only_accepts_its_own_asset(): void {
        $key = 'A:1:disposal:L9';

        $this->assertSame('L9', AssetDisposalRule::lineIdFromPostingKey($key, 'A', '1'));
        $this->assertSame('L9', AssetDisposalRule::lineIdFromPostingKey($key . ':reversal', 'A', '1'));
        $this->assertNull(AssetDisposalRule::lineIdFromPostingKey($key, 'A', '2'));
        $this->assertNull(AssetDisposalRule::lineIdFromPostingKey('A:1:scrap', 'A', '1'));
        $this->assertNull(AssetDisposalRule::lineIdFromPostingKey(null, 'A', '1'));
    }

    /**
     * @param  list<string>  $status
     */
    private function movement(Asset $asset, ?AssetLocation $from, ?AssetLocation $to, string $date, array $status = ['submitted'], ?string $createdAt = null): void {
        $id = (string) Str::ulid();
        DB::table('asset_movements')->insert(['id' => $id, 'code' => 'AM-' . Str::random(6), 'purpose' => 'transfer', 'transaction_date' => $date, 'status' => json_encode($status), 'created_at' => $createdAt ?? $date, 'updated_at' => now()]);
        DB::table('asset_movement_items')->insert(['id' => (string) Str::ulid(), 'asset_movement_id' => $id, 'asset_id' => $asset->id, 'source_location_id' => $from?->id, 'target_location_id' => $to?->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function historicalBranch(Asset $asset, string $date): BranchResolution {
        return $this->registry->resolve($this->subject(Asset::class, $asset->id, null, true, $date));
    }

    public function test_historical_mode_rebuilds_the_location_on_the_journal_date_from_applied_movements(): void {
        $asset   = $this->assetOf();
        $home    = $asset->assetLocation;
        $distant = $this->locationIn($this->other);
        $farther = $this->locationIn($this->branch);
        $this->movement($asset, $home, $distant, '2026-11-10');
        $this->movement($asset, $distant, $farther, '2026-11-20');
        DB::table('assets')->where('id', $asset->id)->update(['asset_location_id' => $farther->id]);

        $this->assertSame($this->branch->id, $this->historicalBranch($asset, '2026-11-05')->branchId);   // sebelum pindah pertama: lokasi asal
        $this->assertSame($this->other->id, $this->historicalBranch($asset, '2026-11-15')->branchId);    // di antara dua perpindahan
        $this->assertSame($this->branch->id, $this->historicalBranch($asset, '2026-11-25')->branchId);   // sesudah semuanya: lokasi sekarang
        $this->assertSame($this->branch->id, $this->registry->resolve($this->subject(Asset::class, $asset->id))->branchId); // posting baru: lokasi sekarang
    }

    public function test_movements_that_never_moved_the_asset_do_not_count(): void {
        $asset   = $this->assetOf();
        $home    = $asset->assetLocation;
        $distant = $this->locationIn($this->other);
        $this->movement($asset, $home, $distant, '2026-11-10', ['draft']);
        $this->movement($asset, $home, null, '2026-11-12', ['approved']); // rental/jual otomatis: tanpa lokasi tujuan
        $this->movement($asset, $home, $distant, '2026-11-14', ['canceled']); // dibatalkan sebelum tanggal jurnal: tidak menentukan lokasi pada tanggal itu

        $this->assertSame($this->branch->id, $this->historicalBranch($asset, '2026-11-20')->branchId);
    }

    public function test_historical_mode_is_undetermined_when_the_history_is_not_enough_or_not_consistent(): void {
        $home    = fn (Asset $asset) => $asset->assetLocation;
        $distant = $this->locationIn($this->other);
        $third   = $this->locationIn($this->branch);

        // Lokasi asal pergeseran pertama kosong (ISSUE tanpa asal).
        $noSource = $this->assetOf();
        $this->movement($noSource, null, $distant, '2026-11-10');
        DB::table('assets')->where('id', $noSource->id)->update(['asset_location_id' => $distant->id]);
        $this->assertSame(BranchResolution::ASSET_HISTORY_UNCLEAR, $this->historicalBranch($noSource, '2026-11-05')->reason);
        $this->assertSame($this->other->id, $this->historicalBranch($noSource, '2026-11-12')->branchId);

        // Rantai putus: tujuan pertama bukan asal berikutnya.
        $broken = $this->assetOf();
        $this->movement($broken, $home($broken), $distant, '2026-11-10');
        $this->movement($broken, $third, $this->locationIn($this->other, 'Akhir'), '2026-11-20');
        $this->assertSame(BranchResolution::ASSET_HISTORY_UNCLEAR, $this->historicalBranch($broken, '2026-11-15')->reason);

        // Lokasi diubah di luar perpindahan: tujuan terakhir bukan lokasi sekarang.
        $edited = $this->assetOf();
        $this->movement($edited, $home($edited), $distant, '2026-11-10');
        $this->assertSame(BranchResolution::ASSET_HISTORY_UNCLEAR, $this->historicalBranch($edited, '2026-11-15')->reason);

        // Perpindahan dibatalkan sesudah tanggal jurnal: tidak pasti pernah berlaku.
        $canceled = $this->assetOf();
        $this->movement($canceled, $home($canceled), $distant, '2026-11-20', ['canceled']);
        $this->assertSame(BranchResolution::ASSET_HISTORY_UNCLEAR, $this->historicalBranch($canceled, '2026-11-15')->reason);
    }
}
