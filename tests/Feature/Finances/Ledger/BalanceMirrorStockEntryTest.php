<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Models\Finances\Account;
use App\Models\Finances\PostingProfile;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Services\Finances\Audit\BalanceSnapshotService;
use App\Services\Inventory\StockEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AssertsAccountBalances;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 5, Task 10.1/10.2: Stock Entry tidak lagi memutasi `balance_amount` sendiri; cermin dari proyektor ikut
 * persetujuan dan pembatalan tanpa hitung ganda (dulu F-04: pembatalan tidak mengoreksi saldo cache).
 */
class BalanceMirrorStockEntryTest extends TestCase {
    use AssertsAccountBalances, BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    private Account $stock;
    private Account $difference;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockEntry::class, StockLedgerEntry::class, PostingProfile::class]);
        $this->stock      = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $this->difference = $this->makeAccount('5900', 'Selisih Stok', 'expense', 'debit', 'stock_adjustment');
        $this->enableEnginePosting(['stock' => $this->stock, 'stock_adjustment' => $this->difference]);
    }

    private function receive(): StockEntry {
        ['warehouse' => $warehouse, 'variant' => $variant, 'itemUnit' => $itemUnit] = $this->makeInventoryFixture();

        $entry = StockEntry::create([
            'code'      => 'SE-MIRROR', 'date' => now(), 'type' => 'item_receipt', 'status' => [FormStatus::DRAFT],
            'branch_id' => $this->branch->id, 'difference_account_id' => $this->difference->id,
        ]);
        $entry->items()->create(['item_id' => $variant->id, 'target_warehouse_id' => $warehouse->id, 'item_unit_id' => $itemUnit->id, 'conversion_factor' => 1, 'quantity' => 5, 'basic_rate' => 2000]);

        app(StockEntryService::class)->onApproved($entry->fresh());

        return $entry->fresh();
    }

    private function mirror(Account $account): float {
        return (float) Account::find($account->id)->balance_amount;
    }

    public function test_approval_updates_the_mirror_once_and_cancel_brings_it_back_to_the_ledger(): void {
        $entry = $this->receive();

        $this->assertEqualsWithDelta(10_000, $this->mirror($this->stock), 0.01, 'Sekali, bukan dua kali (service dan proyektor).');
        $this->assertEqualsWithDelta(-10_000, $this->mirror($this->difference), 0.01);
        $this->assertMirrorMatchesLedger();

        app(StockEntryService::class)->cancel($entry);

        $this->assertEqualsWithDelta(0, $this->mirror($this->stock), 0.01);
        $this->assertEqualsWithDelta(0, $this->mirror($this->difference), 0.01);
        $this->assertMirrorMatchesLedger();

        $handle = fopen('php://temp', 'w+');
        (new BalanceSnapshotService)->write($handle);
        rewind($handle);
        $header = fgetcsv($handle, escape: '');
        while (($line = fgetcsv($handle, escape: '')) !== false) {
            $row = array_combine($header, $line);
            $this->assertSame('0.0000', $row['difference'], "Akun {$row['account_number']}: snapshot tidak lagi menampilkan drift pembatalan.");
        }
        fclose($handle);
    }
}
