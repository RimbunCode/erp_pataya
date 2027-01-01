<?php

namespace Tests\Feature\Inventory;

use App\Http\Requests\Asset\AssetServiceRequest;
use App\Http\Requests\CRM\QuotationRequest;
use App\Http\Requests\Finances\PurchaseInvoiceRequest;
use App\Http\Requests\Finances\SalesInvoiceRequest;
use App\Http\Requests\Inventory\DeliveryNoteRequest;
use App\Http\Requests\Inventory\StockEntryRequest;
use App\Http\Requests\Purchase\PurchaseOrderRequest;
use App\Http\Requests\Purchase\PurchaseReceiptRequest;
use App\Http\Requests\Purchase\PurchaseRequestRequest;
use App\Http\Requests\Sales\InternalOrderRequest;
use App\Http\Requests\Sales\SalesOrderRequest;
use App\Http\Requests\Service\WorkOrderRequest;
use App\Models\Inventory\ItemVariant;
use App\Rules\ActiveItemVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Keputusan 1 Januari 2027: varian nonaktif ditolak di baris dokumen baru, yang tersimpan atau bersumber tetap boleh. */
class ActiveItemVariantTest extends TestCase {
    use RefreshDatabase;

    /** @return array<string, array{0: bool|null, 1: bool, 2: bool}> varian nonaktif, barang nonaktif, diterima */
    public static function states(): array {
        return [
            'varian aktif'                         => [false, false, true],
            'varian nonaktif'                      => [true, false, false],
            'varian kosong mengikuti barang aktif' => [null, false, true],
            'varian kosong mengikuti barang mati'  => [null, true, false],
            'varian aktif menang atas barang mati' => [false, true, true],
        ];
    }

    #[DataProvider('states')]
    public function test_disabled_variant_is_rejected_on_a_new_row(?bool $variantDisabled, bool $itemDisabled, bool $accepted): void {
        $this->assertSame($accepted, $this->passes($this->variant($variantDisabled, $itemDisabled)));
    }

    public function test_stored_and_sourced_rows_keep_a_disabled_variant(): void {
        $id = $this->variant(true, false);

        $this->assertTrue($this->passes($id, stored: [$id]));
        $this->assertTrue($this->passes($id, row: ['sales_order_item' => ['id' => 'so-1']]));
        $this->assertTrue($this->passes($id, row: ['referenceable_id' => 'pr-1']));
        $this->assertFalse($this->passes($id, row: ['referenceable_id' => null]));
    }

    /** @return array<string, array{0: class-string, 1: string}> */
    public static function documents(): array {
        return [
            'Sales Order'      => [SalesOrderRequest::class, 'items.*.item.id'],
            'Internal Order'   => [InternalOrderRequest::class, 'items.*.item.id'],
            'Quotation'        => [QuotationRequest::class, 'items.*.item.id'],
            'Delivery Note'    => [DeliveryNoteRequest::class, 'items.*.item.id'],
            'Sales Invoice'    => [SalesInvoiceRequest::class, 'items.*.item.id'],
            'Purchase Request' => [PurchaseRequestRequest::class, 'items.*.item.id'],
            'Purchase Order'   => [PurchaseOrderRequest::class, 'items.*.item.id'],
            'Purchase Receipt' => [PurchaseReceiptRequest::class, 'items.*.item.id'],
            'Purchase Invoice' => [PurchaseInvoiceRequest::class, 'items.*.item.id'],
            'Stock Entry'      => [StockEntryRequest::class, 'items.*.item.id'],
            'Work Order'       => [WorkOrderRequest::class, 'items.*.item.id'],
            'Asset Service'    => [AssetServiceRequest::class, 'consumedItems.*.item.id'],
        ];
    }

    /** @param  class-string  $request */
    #[DataProvider('documents')]
    public function test_every_document_form_rejects_a_disabled_variant(string $request, string $field): void {
        $request = $request::create('/', 'POST', []);
        // Di luar alur HTTP tidak ada rute; `route()` perlu objek rute kosong.
        $request->setRouteResolver(fn () => (new Route('POST', '/', []))->bind($request));

        $rules = array_filter((array) $request->rules()[$field], fn ($rule) => $rule instanceof ActiveItemVariant);

        $this->assertCount(1, $rules);
    }

    private function variant(?bool $variantDisabled, bool $itemDisabled): string {
        $variant = ItemVariant::factory()->create(['is_disabled' => $variantDisabled]);
        $variant->item->forceFill(['is_disabled' => $itemDisabled])->saveQuietly();

        return $variant->id;
    }

    /**
     * @param  list<string>  $stored
     * @param  array<string, mixed>  $row
     */
    private function passes(string $id, array $stored = [], array $row = []): bool {
        return Validator::make(
            ['items' => [['item' => ['id' => $id], ...$row]]],
            ['items.*.item.id' => [new ActiveItemVariant($stored)]],
        )->passes();
    }
}
