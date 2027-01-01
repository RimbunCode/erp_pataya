<?php

namespace Tests\Feature\Core;

use App\Http\Requests\Core\ApprovalSchemeRequest;
use App\Http\Requests\Core\ChartRequest;
use App\Http\Requests\Core\EmailTemplateRequest;
use App\Http\Requests\Core\NumberCardRequest;
use App\Http\Requests\Core\PrintTemplateRequest;
use App\Http\Requests\Finances\PaymentEntryRequest;
use App\Http\Requests\Finances\PurchaseInvoiceRequest;
use App\Http\Requests\Inventory\DeliveryNoteRequest;
use App\Http\Requests\Inventory\ItemRequest;
use App\Http\Requests\Sales\SalesOrderRequest;
use App\Http\Requests\Service\WorkOrderRequest;
use App\Rules\FormatVariantValidation;
use App\Services\Core\FilterTreeCleaner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use ReflectionMethod;
use Tests\TestCase;

/**
 * W5A-12: masukan dengan kunci hilang atau tipe salah harus ditolak sebagai galat validasi (422),
 * bukan melempar TypeError/InvalidArgumentException/Undefined array key (500).
 */
class W5a12ValidationGuardTest extends TestCase {
    use RefreshDatabase;

    /**
     * @param  class-string  $requestClass
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function validateRequest(string $requestClass, array $payload, array $headers = []): \Illuminate\Contracts\Validation\Validator {
        $request = $requestClass::create('/', 'POST', $payload, server: $headers);
        $request->setContainer(app());
        (new ReflectionMethod($request, 'prepareForValidation'))->invoke($request);
        $validator = Validator::make($request->all(), $request->rules());
        if (method_exists($request, 'withValidator')) {
            $request->withValidator($validator);
        }

        return $validator;
    }

    public function test_sales_order_rejects_array_is_rent_and_scalar_rent_date_without_crashing(): void {
        $validator = $this->validateRequest(SalesOrderRequest::class, [
            'is_rent'   => ['yes'],
            'rent_date' => 'bukan-array',
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('is_rent', $validator->errors()->toArray());
        $this->assertArrayHasKey('rent_date', $validator->errors()->toArray());
    }

    /** Service membaca `customer.id` tanpa cadangan dan form selalu mewajibkannya, juga untuk sewa. */
    public function test_sales_order_rental_requires_customer(): void {
        $validator = $this->validateRequest(SalesOrderRequest::class, ['is_rent' => true]);

        $this->assertArrayHasKey('customer.id', $validator->errors()->toArray());
    }

    public function test_purchase_invoice_rejects_non_array_purchase_order_and_allows_missing_one(): void {
        $invalid = $this->validateRequest(PurchaseInvoiceRequest::class, [
            'purchase_order' => 'bukan-array',
        ]);
        $this->assertTrue($invalid->fails());
        $this->assertArrayHasKey('purchase_order', $invalid->errors()->toArray());

        $rules   = ['purchase_order' => (new PurchaseInvoiceRequest)->rules()['purchase_order']];
        $missing = Validator::make([], $rules);
        $null    = Validator::make(['purchase_order' => null], $rules);
        $this->assertFalse($missing->fails());
        $this->assertFalse($null->fails());
    }

    public function test_delivery_note_rejects_missing_empty_or_non_array_items(): void {
        foreach ([[], ['items' => []], ['items' => 'bukan-array']] as $payload) {
            $validator = $this->validateRequest(DeliveryNoteRequest::class, $payload);
            $this->assertTrue($validator->fails());
            $this->assertArrayHasKey('items', $validator->errors()->toArray());
        }
    }

    public function test_work_order_rejects_array_for_internal_and_invalid_item_code(): void {
        $request = WorkOrderRequest::create('/', 'POST', [
            'for_internal' => ['x'],
            'items'        => [['item' => ['code' => ['arr']]]],
        ]);
        $request->setRouteResolver(fn () => new class
        {
            public function parameters(): array {
                return [];
            }

            public function parameter(string $name, mixed $default = null): mixed {
                return $default;
            }
        });
        $validator = Validator::make($request->all(), $request->rules());

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('for_internal', $validator->errors()->toArray());
        $this->assertArrayHasKey('items.0.item.code', $validator->errors()->toArray());
    }

    public function test_item_request_rejects_malformed_attributes_and_array_format_variant(): void {
        foreach ([true, 'teks', ['elemen-bukan-array'], [['attribute' => 'bukan-array']]] as $badAttributes) {
            $validator = $this->validateRequest(ItemRequest::class, [
                'attributes'     => $badAttributes,
                'format_variant' => '{Item Code}',
            ]);

            $this->assertTrue($validator->fails());
        }

        $arrayFormat = $this->validateRequest(ItemRequest::class, [
            'attributes'     => [['attribute' => ['id' => '01j00000000000000000000000', 'name' => 'Warna'], 'values' => ['Merah']]],
            'format_variant' => ['bukan-string'],
        ]);
        $this->assertTrue($arrayFormat->fails());
        $this->assertArrayHasKey('format_variant', $arrayFormat->errors()->toArray());

        // FormatVariantValidation langsung juga aman terhadap bentuk varian yang tidak sah.
        $rule = new FormatVariantValidation(['bukan-array', ['attribute' => 'bukan-array']]);
        $rule->validate('format_variant', ['bukan-string'], fn () => null);
        $this->addToAssertionCount(1);
    }

    public function test_template_and_approval_requests_reject_malformed_permission_and_array_id(): void {
        $approval = $this->validateRequest(ApprovalSchemeRequest::class, [
            'id'         => ['arr'],
            'permission' => 'bukan-array',
            'steps'      => ['bukan-array'],
        ]);
        $this->assertTrue($approval->fails());
        $this->assertArrayHasKey('permission', $approval->errors()->toArray());
        $this->assertArrayHasKey('steps.0', $approval->errors()->toArray());

        $email = $this->validateRequest(EmailTemplateRequest::class, [
            'id'         => ['arr'],
            'permission' => ['id' => ['arr'], 'model' => ['arr'], 'name' => ['arr']],
        ]);
        $this->assertTrue($email->fails());
        $this->assertArrayHasKey('permission.id', $email->errors()->toArray());
        $this->assertArrayHasKey('permission.model', $email->errors()->toArray());
        $this->assertArrayHasKey('permission.name', $email->errors()->toArray());

        $print = $this->validateRequest(PrintTemplateRequest::class, [
            'id'             => ['arr'],
            'is_letter_head' => ['arr'],
            'permission'     => ['model' => ['arr']],
            'letter_head'    => 'bukan-array',
        ], ['HTTP_X_INERTIA' => 'true']);
        $this->assertTrue($print->fails());
        $this->assertArrayHasKey('permission.model', $print->errors()->toArray());
        $this->assertArrayHasKey('letter_head', $print->errors()->toArray());
    }

    public function test_number_card_and_chart_reject_array_description_html(): void {
        foreach ([NumberCardRequest::class, ChartRequest::class] as $requestClass) {
            $validator = $this->validateRequest($requestClass, [
                'description' => ['html' => ['bukan-string'], 'json' => 'bukan-array'],
            ]);

            $this->assertTrue($validator->fails(), $requestClass);
            $this->assertArrayHasKey('description.html', $validator->errors()->toArray(), $requestClass);
            $this->assertArrayHasKey('description.json', $validator->errors()->toArray(), $requestClass);
        }
    }

    public function test_payment_entry_rejects_array_payment_type_without_crashing(): void {
        $validator = $this->validateRequest(PaymentEntryRequest::class, [
            'payment_type' => ['receive'],
            'party_type'   => 'customer',
            'paid_amount'  => ['100'],
        ]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('payment_type', $validator->errors()->toArray());
        $this->assertArrayHasKey('paid_amount', $validator->errors()->toArray());
    }

    public function test_filter_tree_cleaner_handles_boolean_children(): void {
        $cleaner = new FilterTreeCleaner(['name' => ['type' => 'string', 'searchable' => true]]);
        $cleaned = $cleaner->clean(['root' => ['k' => 'and', 'c' => true]]);

        $this->assertSame(['root' => ['k' => 'and', 'c' => []]], $cleaned);
        $this->assertFalse($cleaner->hasValidItems($cleaned));
        $this->assertFalse($cleaner->hasValidItems(['root' => ['k' => 'and', 'c' => true]]));
    }
}
