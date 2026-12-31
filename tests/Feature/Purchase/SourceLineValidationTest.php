<?php

namespace Tests\Feature\Purchase;

use App\Http\Requests\Purchase\PurchaseOrderRequest;
use App\Models\Purchase\PurchaseRequestItem;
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
}
