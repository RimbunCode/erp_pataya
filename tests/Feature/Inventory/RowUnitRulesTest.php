<?php

namespace Tests\Feature\Inventory;

use App\Http\Requests\Rules\RowUnitRules;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RowUnitRulesTest extends TestCase {
    use RefreshDatabase;

    #[Test]
    public function only_a_unit_of_the_row_item_is_accepted(): void {
        $variant = ItemVariant::factory()->create();
        $unit    = Unit::create(['code' => 'PCS-RU', 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $own     = ItemUnit::create(['item_id' => $variant->item_id, 'unit_id' => $unit->id, 'conversion_factor' => 1]);
        $foreign = ItemUnit::create(['item_id' => Item::factory()->create()->id, 'unit_id' => $unit->id, 'conversion_factor' => 12]);

        $validator = Validator::make([], []);
        RowUnitRules::validate($validator, RowUnitRules::rows([
            ['item' => ['id' => $variant->id], 'unit' => ['id' => $own->id]],
            ['item' => ['id' => $variant->id], 'unit' => ['id' => $foreign->id]],
        ]));

        $this->assertSame(['items.1.unit.id'], array_keys($validator->errors()->toArray()));
    }
}
