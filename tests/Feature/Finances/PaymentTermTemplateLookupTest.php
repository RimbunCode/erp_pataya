<?php

namespace Tests\Feature\Finances;

use App\Models\Finances\PaymentTermTemplate;
use App\Models\Finances\PaymentTermTemplateItem;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * V-29/P-2: lookup template termin harus membawa kolom item yang dipakai `paymentTemplateToSchedule()`; tanpa
 * `due_date_based_on` jatuh tempo jatuh ke tanggal dokumen.
 */
class PaymentTermTemplateLookupTest extends TestCase {
    use RefreshDatabase;

    public function test_lookup_membawa_kolom_item_yang_dipakai_jadwal(): void {
        $template = PaymentTermTemplate::forceCreate(['name' => 'Net 30']);
        PaymentTermTemplateItem::forceCreate([
            'payment_term_template_id' => $template->id,
            'due_date_based_on'        => 'days_after_invoice_date',
            'credit_period'            => 30,
            'invoice_portion'          => 100,
            'discount_type'            => 'percentage',
            'discount'                 => 2,
        ]);

        // `fields` harus sama dengan yang dikirim PaymentTermTemplateLinkModel.jsx.
        preg_match('/const FIELDS = \[(.*?)\];/s', file_get_contents(resource_path('js/Pages/Finances/PaymentTermTemplate/PaymentTermTemplateLinkModel.jsx')), $match);
        preg_match_all('/"([^"]+)"/', $match[1] ?? '', $fields);

        $response = $this->actingAs(User::factory()->create())->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson('/model', [
            'model'  => PaymentTermTemplate::class,
            'with'   => ['items', 'items.paymentMethod'],
            'fields' => $fields[1],
        ])->assertOk();

        $item = $response->json('data.0.items.0') ?? $response->json('0.items.0');

        $this->assertSame('days_after_invoice_date', $item['due_date_based_on'] ?? null);
        $this->assertEquals(30, $item['credit_period'] ?? null);
        $this->assertSame('percentage', $item['discount_type'] ?? null);
        $this->assertEquals(2, $item['discount'] ?? null);
    }
}
