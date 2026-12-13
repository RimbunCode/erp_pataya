<?php

namespace Tests\Unit\Inventory;

use App\Services\Inventory\Fifo\StockQueue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StockQueueTest extends TestCase {
    /** @return list<array<string, mixed>> */
    private function queue(): array {
        return [['rate' => 10, 'quantity' => 5, 'sle_id' => 'a'], ['rate' => 12, 'quantity' => 5, 'sle_id' => 'b']];
    }

    #[Test]
    public function pick_crosses_layer_boundaries_in_fifo_order(): void {
        [$remaining, $picked, $short] = StockQueue::pick($this->queue(), 8);

        $this->assertSame([5.0, 3.0], array_map(fn (array $l): float => (float) $l['quantity'], $picked));
        $this->assertSame([10, 12], array_column($picked, 'rate'));
        $this->assertEqualsWithDelta(86.0, StockQueue::value($picked), 0.0001);
        $this->assertSame([[12, 2.0]], array_map(fn (array $l): array => [$l['rate'], (float) $l['quantity']], $remaining));
        $this->assertSame(0.0, $short);
    }

    #[Test]
    public function pick_reports_the_quantity_the_queue_cannot_cover(): void {
        [$remaining, $picked, $short] = StockQueue::pick($this->queue(), 12);

        $this->assertSame([], $remaining);
        $this->assertEqualsWithDelta(10.0, array_sum(array_column($picked, 'quantity')), 0.0001);
        $this->assertEqualsWithDelta(2.0, $short, 0.0001);
    }

    #[Test]
    public function pick_skips_the_rented_offset_first(): void {
        [$remaining, $picked] = StockQueue::pick($this->queue(), 4, 3);

        $this->assertEqualsWithDelta(4.0, array_sum(array_column($picked, 'quantity')), 0.0001);
        $this->assertSame([2.0, 2.0], array_map(fn (array $l): float => (float) $l['quantity'], $picked));
        $this->assertEqualsWithDelta(6.0, array_sum(array_column($remaining, 'quantity')), 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) $remaining[0]['quantity'], 0.0001);
    }

    #[Test]
    public function restore_puts_picked_layers_back_and_merges_the_split_remainder(): void {
        [$remaining, $picked] = StockQueue::pick($this->queue(), 8);

        $restored = StockQueue::restore($remaining, $picked);

        $this->assertSame([[10, 5.0, 'a'], [12, 5.0, 'b']], array_map(fn (array $l): array => [$l['rate'], (float) $l['quantity'], $l['sle_id']], $restored));
    }

    #[Test]
    public function restore_after_the_rented_offset_keeps_the_rented_units_first(): void {
        [$remaining, $picked] = StockQueue::pick($this->queue(), 4, 3);

        $restored = StockQueue::restore($remaining, $picked, 3);

        $this->assertEqualsWithDelta(10.0, array_sum(array_column($restored, 'quantity')), 0.0001);
        $this->assertSame([10, 12], array_column($restored, 'rate'));
    }

    #[Test]
    public function remove_takes_layers_from_the_back_and_reports_what_is_missing(): void {
        $queue = [...$this->queue(), ['rate' => 12, 'quantity' => 2, 'sle_id' => 'b']];

        [$left, $short] = StockQueue::remove($queue, [['rate' => 12, 'quantity' => 6, 'sle_id' => 'b']]);
        $this->assertSame(0.0, $short);
        $this->assertSame([[10, 5.0], [12, 1.0]], array_map(fn (array $l): array => [$l['rate'], (float) $l['quantity']], $left));

        [, $short] = StockQueue::remove($queue, [['rate' => 12, 'quantity' => 9, 'sle_id' => 'b']]);
        $this->assertEqualsWithDelta(2.0, $short, 0.0001);
    }

    #[Test]
    public function return_to_adds_back_to_the_same_layer_or_reinserts_a_dropped_one(): void {
        $queue = [['rate' => 10, 'quantity' => 0, 'sle_id' => 'a'], ['rate' => 12, 'quantity' => 5, 'sle_id' => 'b']];

        $back = StockQueue::returnTo($queue, [['rate' => 10, 'quantity' => 3, 'sle_id' => 'a']]);
        $this->assertEqualsWithDelta(3.0, (float) $back[0]['quantity'], 0.0001);

        $reinserted = StockQueue::returnTo([['rate' => 12, 'quantity' => 5, 'sle_id' => 'b']], [['rate' => 10, 'quantity' => 3, 'sle_id' => 'a']]);
        $this->assertSame(['a', 'b'], array_column($reinserted, 'sle_id'));
    }
}
