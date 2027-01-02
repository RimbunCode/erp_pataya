<?php

namespace Tests\Feature\Purchase;

use App\Http\Requests\Purchase\PurchaseOrderRequest;
use App\Http\Requests\Purchase\Rules\SourceLineRules;
use App\Models\Core\Branch;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\User\User;
use Database\Factories\Inventory\ItemFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Baris PO hanya boleh menunjuk jenis dan baris sumber yang sah. */
class SourceLineValidationTest extends TestCase {
    use RefreshDatabase;

    public function test_an_unknown_source_type_or_a_missing_source_line_is_rejected(): void {
        foreach (['App\\Models\\User\\User', PurchaseRequestItem::class] as $type) {
            $data    = ['items' => [['referenceable_type' => $type, 'referenceable_id' => '01hzzzzzzzzzzzzzzzzzzzzzzz']]];
            $request = PurchaseOrderRequest::create('/', 'POST', $data);
            $request->setContainer(app());
            $validator = Validator::make($data, []);
            $request->withValidator($validator);

            $this->assertArrayHasKey('items.0.referenceable_id', $validator->errors()->toArray());
        }
    }

    /** Sumber di cabang yang tidak boleh dipakai pengguna dijawab sama dengan baris yang tidak ada, di PR maupun PO. */
    public function test_a_source_line_of_a_branch_the_user_cannot_use_is_rejected(): void {
        InternalOrder::initPermissions();
        $user = User::factory()->create();
        $user->branches()->attach(Branch::create(['name' => 'Cabang B', 'code' => 'CB'])->id);
        $order = BaseModel::withoutEvents(fn () => InternalOrder::create([
            'code' => 'IO-A', 'date' => now(), 'created_by_id' => $user->id, 'branch_id' => Branch::create(['name' => 'Cabang A', 'code' => 'CA'])->id,
        ]));
        $variant = ItemVariantFactory::new()->create(['item_id' => ItemFactory::new()->create()->id]);
        $line    = InternalOrderItem::create(['internal_order_id' => $order->id, 'item_id' => $variant->id, 'quantity' => 1]);
        $rows    = [['referenceable_type' => InternalOrderItem::class, 'referenceable_id' => $line->id, 'item' => ['id' => $variant->id]]];

        foreach ([SourceLineRules::REQUEST_SOURCES, SourceLineRules::ORDER_SOURCES] as $types) {
            $validator = Validator::make([], []);
            SourceLineRules::validate($validator, $rows, $types, $user);

            $this->assertSame(['items.0.referenceable_id'], array_keys($validator->errors()->toArray()));
        }
    }

    public function test_a_purchase_request_line_cannot_use_a_purchase_request_line_as_its_source(): void {
        $validator = Validator::make([], []);
        SourceLineRules::validate($validator, [['referenceable_type' => PurchaseRequestItem::class, 'referenceable_id' => '01hzzzzzzzzzzzzzzzzzzzzzzz']], SourceLineRules::REQUEST_SOURCES, null);

        $this->assertTrue($validator->errors()->has('items.0.referenceable_id'));
    }
}
