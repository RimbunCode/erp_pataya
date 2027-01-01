<?php

namespace Tests\Unit\Finances;

use App\Services\Finances\ReturnPrefill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Tests\TestCase;

/** PUR-12: form retur hanya menawarkan sisa yang belum diretur. */
class ReturnPrefillTest extends TestCase {
    private function line(string $id, float $quantity, float $unreturned, float $basic): Model {
        return (new class extends Model
        {
            protected $guarded   = [];
            public $incrementing = false;
            protected $keyType   = 'string';
        })->forceFill(['id' => $id, 'quantity' => $quantity, 'unreturned_quantity' => $unreturned, 'basic_amount' => $basic]);
    }

    private function lines(): Collection {
        return collect([$this->line('A', 10, 5, 1000), $this->line('B', 5, 5, 500), $this->line('C', 2, 0, 0)]);
    }

    public function test_only_the_remaining_quantity_is_offered(): void {
        $rows = ReturnPrefill::items($this->lines());

        $this->assertSame(['A', 'B'], $rows->pluck('return_against_item_id')->all());
        $this->assertEquals([5, 5], $rows->pluck('quantity')->all());
        $this->assertEquals([500, 500], $rows->pluck('basic_amount')->all());
    }

    public function test_a_nominal_discount_follows_the_remaining_value(): void {
        // Sisa nilai 1.000 dari 1.500, jadi diskon 150 tinggal 100.
        $this->assertEquals(100.0, ReturnPrefill::discountAmount(150, $this->lines()));
        $this->assertSame(150, ReturnPrefill::discountAmount(150, collect([$this->line('B', 5, 5, 500)])));
    }
}
