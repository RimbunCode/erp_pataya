<?php

namespace Tests\Feature\Inventory;

use App\Enums\FormStatus;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\PostingProfile;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Inventory\StockEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Membatalkan Stock Entry yang sudah selesai membalik stok dan antrean FIFO (keputusan pemilik produk 26 Desember 2026).
 */
class StockEntryCancelTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, RefreshDatabase;

    private array $fixture;

    private Warehouse $target;

    private $difference;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, StockEntry::class, GlPostingStatus::class, StockLedgerEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, FiscalYear::class, FiscalPeriod::class]);
        $stock            = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $cogs             = $this->makeAccount('5100', 'HPP', 'income', 'debit', 'cost_of_goods_sold');
        $this->difference = $this->makeAccount('5900', 'Selisih Stok', 'expense', 'debit', 'stock_adjustment');
        $this->enableEnginePosting(['cost_of_goods_sold' => $cogs, 'stock' => $stock, 'stock_adjustment' => $this->difference]);
        app(FiscalPeriodService::class)->generateYear(now()->year);

        $this->fixture = $this->makeInventoryFixture('CX-' . Str::random(4));
        $this->target  = Warehouse::query()->create(['name' => 'Gudang Tujuan', 'code' => 'GT-' . Str::random(4), 'branch_id' => $this->branch->id]);
        Stock::create([
            'item_variant_id'   => $this->fixture['variant']->id,
            'warehouse_id'      => $this->fixture['warehouse']->id,
            'conversion_factor' => 1,
            'item_unit_id'      => $this->fixture['itemUnit']->id,
            'quantity'          => 10,
            'stock_queue'       => [['rate' => 100, 'quantity' => 5, 'sle_id' => 'a'], ['rate' => 200, 'quantity' => 5, 'sle_id' => 'b']],
        ]);
    }

    private function approved(string $type, float $quantity = 7): StockEntry {
        $source = $type === 'item_receipt' ? null : $this->fixture['warehouse']->id;
        $target = \in_array($type, ['item_receipt', 'item_transfer'], true) ? $this->target->id : null;
        $entry  = StockEntry::create(['code' => 'SE-' . Str::random(6), 'date' => now()->toDateString(), 'type' => $type, 'status' => [FormStatus::SUBMITTED], 'branch_id' => $this->branch->id, 'difference_account_id' => $this->difference->id]);
        $entry->items()->create([
            'item_id'             => $this->fixture['variant']->id,
            'item_unit_id'        => $this->fixture['itemUnit']->id,
            'conversion_factor'   => 1,
            'quantity'            => $quantity,
            'basic_rate'          => 100,
            'source_warehouse_id' => $source,
            'target_warehouse_id' => $target,
        ]);
        app(StockEntryService::class)->onApproved($entry->fresh());

        return $entry->fresh();
    }

    private function stock(string $warehouseId): Stock {
        return Stock::query()->where('item_variant_id', $this->fixture['variant']->id)->where('warehouse_id', $warehouseId)->firstOrFail();
    }

    private function layers(string $warehouseId): array {
        return array_map(fn (array $layer): array => [(float) $layer['rate'], (float) $layer['quantity']], $this->stock($warehouseId)->stock_queue);
    }

    public function test_approval_takes_stock_across_fifo_layers(): void {
        $this->approved('item_transfer');

        $this->assertSame([[200.0, 3.0]], $this->layers($this->fixture['warehouse']->id));
        $this->assertEqualsWithDelta(900 / 7, $this->layers($this->target->id)[0][0], 0.0001);
    }

    public function test_cancelling_a_completed_entry_restores_quantities_and_fifo_layers(): void {
        foreach (['item_transfer', 'item_issue', 'item_consumption', 'item_receipt'] as $type) {
            $entry = $this->approved($type);
            // Cadangan milik dokumen lain tidak boleh ikut dilepas.
            $this->stock($this->fixture['warehouse']->id)->update(['reserved_quantity' => 2]);

            app(StockEntryService::class)->cancel($entry);
            app(StockEntryService::class)->cancel($entry->fresh());

            $source = $this->stock($this->fixture['warehouse']->id);
            $this->assertSame(10.0, $source->quantity, $type);
            $this->assertSame(2.0, $source->reserved_quantity, $type);
            $this->assertSame([[100.0, 5.0], [200.0, 5.0]], $this->layers($source->warehouse_id), $type);
            $this->assertSame(['a', 'b'], array_column($source->stock_queue, 'sle_id'), $type);
            if (\in_array($type, ['item_transfer', 'item_receipt'], true)) {
                $this->assertSame(0.0, $this->stock($this->target->id)->quantity, $type);
                $this->assertSame([], $this->layers($this->target->id), $type);
            }
            $this->assertSame(0, StockLedgerEntry::query()->where('referenceable_id', $entry->id)->count(), $type);
            $this->assertContains(FormStatus::CANCELED, $entry->fresh()->status);
        }
    }

    public function test_cancelling_is_rejected_when_the_target_stock_was_used_or_promised(): void {
        foreach (['used', 'reserved'] as $case) {
            Stock::query()->where('warehouse_id', $this->target->id)->update(['quantity' => 0, 'stock_queue' => '[]', 'reserved_quantity' => 0]);
            $entry = $this->approved('item_transfer', 2);
            $case === 'used'
                ? $this->stock($this->target->id)->update(['quantity' => 1, 'stock_queue' => [['rate' => 100, 'quantity' => 1]]])
                : $this->stock($this->target->id)->update(['reserved_quantity' => 1]);
            $before = [$this->stock($this->fixture['warehouse']->id)->quantity, $this->stock($this->target->id)->quantity];

            try {
                app(StockEntryService::class)->cancel($entry);
                $this->fail("Harus ditolak: {$case}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('status', $e->errors());
            }

            $this->assertSame($before, [$this->stock($this->fixture['warehouse']->id)->quantity, $this->stock($this->target->id)->quantity], $case);
            $this->assertNotContains(FormStatus::CANCELED, $entry->fresh()->status, $case);
        }
    }

    public function test_cancelling_releases_the_reservation_only_while_approval_is_pending(): void {
        foreach (['pending' => [FormStatus::SUBMITTED, 2.0], 'rejected' => [FormStatus::REJECTED, 5.0]] as $case => [$status, $reserved]) {
            $entry = StockEntry::create(['code' => "SE-{$case}", 'date' => now()->toDateString(), 'type' => 'item_issue', 'status' => [$status], 'branch_id' => $this->branch->id]);
            $entry->items()->create(['item_id' => $this->fixture['variant']->id, 'item_unit_id' => $this->fixture['itemUnit']->id, 'conversion_factor' => 1, 'quantity' => 3, 'basic_rate' => 100, 'source_warehouse_id' => $this->fixture['warehouse']->id]);
            $this->stock($this->fixture['warehouse']->id)->update(['reserved_quantity' => 5]);

            app(StockEntryService::class)->cancel($entry->fresh());

            $this->assertSame($reserved, $this->stock($this->fixture['warehouse']->id)->reserved_quantity, $case);
            $this->assertSame(10.0, $this->stock($this->fixture['warehouse']->id)->quantity, $case);
        }
    }

    /** Dokumen yang disetujui sebelum jejak layer disimpan: dibalik dari Stock Ledger Entry. */
    public function test_cancelling_an_entry_approved_without_a_layer_trace_uses_the_ledger(): void {
        $entry = $this->approved('item_transfer', 3);
        DB::table('stock_return_applications')->delete();

        app(StockEntryService::class)->cancel($entry);

        $this->assertSame(10.0, $this->stock($this->fixture['warehouse']->id)->quantity);
        $this->assertSame(1500.0, (float) array_sum(array_map(fn ($l) => $l[0] * $l[1], $this->layers($this->fixture['warehouse']->id))));
    }
}
