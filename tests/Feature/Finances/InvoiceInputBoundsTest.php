<?php

namespace Tests\Feature\Finances;

use App\Http\Requests\Finances\PurchaseInvoiceRequest;
use App\Http\Requests\Finances\Rules\PaymentSchedulesRules;
use App\Http\Requests\Finances\SalesInvoiceRequest;
use App\Models\Purchase\PurchaseOrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Batas nilai input faktur (pengetatan dari audit, 17 Desember 2026): harga baris Sales Invoice tidak negatif
 * (sama dengan tarif Purchase Invoice), porsi dan diskon termin tidak negatif, dan jenis sumber baris Purchase Invoice
 * dibatasi daftar putih.
 */
class InvoiceInputBoundsTest extends TestCase {
    /** @return array<string, mixed> */
    private function scheduleRules(): array {
        return array_intersect_key(PaymentSchedulesRules::make(new Request), array_flip([
            'payment_schedules.*.invoice_portion',
            'payment_schedules.*.discount',
            'payment_schedules.*.discount_type',
            'payment_schedules.*.discount_date',
        ]));
    }

    /** @param  array<string, mixed>  $schedule */
    private function scheduleFails(array $schedule): bool {
        return Validator::make(['payment_schedules' => [$schedule]], $this->scheduleRules())->fails();
    }

    public function test_payment_schedule_portion_and_discount_cannot_be_negative(): void {
        $this->assertTrue($this->scheduleFails(['invoice_portion' => -50]));
        $this->assertTrue($this->scheduleFails(['invoice_portion' => 150]));
        $this->assertTrue($this->scheduleFails(['invoice_portion' => 50, 'discount' => -5, 'discount_type' => 'amount', 'discount_date' => '2026-12-31']));
        $this->assertFalse($this->scheduleFails(['invoice_portion' => 50, 'discount' => 5, 'discount_type' => 'amount', 'discount_date' => '2026-12-31']));
        $this->assertFalse($this->scheduleFails(['invoice_portion' => 100]));
    }

    public function test_sales_invoice_line_price_cannot_be_negative(): void {
        $rules = (new SalesInvoiceRequest)->rules();

        $this->assertContains('min:0', $rules['items.*.price']);
        $this->assertTrue(Validator::make(['items' => [['price' => -1000000]]], ['items.*.price' => $rules['items.*.price']])->fails());
        $this->assertFalse(Validator::make(['items' => [['price' => 0]]], ['items.*.price' => $rules['items.*.price']])->fails());
    }

    public function test_purchase_invoice_referenceable_type_is_limited_to_the_allowed_list(): void {
        $rules = (new PurchaseInvoiceRequest)->rules();
        $rule  = ['items.*.referenceable_type' => $rules['items.*.referenceable_type']];

        $this->assertTrue(Validator::make(['items' => [['referenceable_type' => 'App\\Models\\User\\User']]], $rule)->fails());
        $this->assertTrue(Validator::make(['items' => [['referenceable_type' => 'Kelas\\Tidak\\Ada']]], $rule)->fails());
        $this->assertFalse(Validator::make(['items' => [['referenceable_type' => PurchaseOrderItem::class]]], $rule)->fails());
        $this->assertFalse(Validator::make(['items' => [['referenceable_type' => null]]], $rule)->fails());
    }
}
