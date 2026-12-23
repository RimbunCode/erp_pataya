<?php

namespace Tests\Feature\Service;

use App\Http\Requests\Service\WorkOrderRequest;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** T-SERVICE-2 dan T-SERVICE-4: tidak ada kunci mentah pada Work Order. */
class WorkOrderTranslationTest extends TestCase {
    public function test_model_column_labels_exist_in_both_languages(): void {
        foreach (['id', 'en'] as $locale) {
            foreach (['code', 'date', 'branch', 'for_internal', 'items', 'customer', 'customerBranch', 'itemService', 'status'] as $column) {
                $this->assertTrue(Lang::has("service/workOrder.columns.{$column}", $locale, false), "{$locale}: {$column}");
            }
        }
    }

    public function test_item_quantity_message_uses_a_readable_attribute_name(): void {
        foreach (['id', 'en'] as $locale) {
            app()->setLocale($locale);
            // Aturan asli kuantitas dari WorkOrderRequest (termasuk `min:1`).
            $request = WorkOrderRequest::create('/workOrders', 'POST');
            $request->setRouteResolver(fn () => (new Route('POST', 'workOrders', []))->bind($request));
            $rules = ['items.*.quantity' => $request->rules()['items.*.quantity']];

            foreach ([null, 0] as $quantity) {
                $message = Validator::make(['items' => [['quantity' => $quantity]]], $rules, $request->messages(), $request->attributes())
                    ->errors()->first('items.0.quantity');

                $this->assertNotSame('', $message);
                $this->assertStringNotContainsString('items.0.quantity', $message, $locale);
            }
        }
    }
}
