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
use App\Models\Asset\AssetService;
use App\Models\CRM\Quotation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;
use App\Rules\ActiveItemVariant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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
        $this->assertFalse($this->passes($id, row: ['referenceable_id' => null]));
    }

    public function test_a_row_is_sourced_only_when_the_source_row_holds_the_same_variant(): void {
        $id     = $this->variant(true, false);
        $other  = $this->variant(true, false);
        $source = $this->insertRow('purchase_request_items', ['purchase_request_id' => (string) Str::ulid(), 'item_variant_id' => $id]);

        $this->assertTrue($this->passes($id, row: ['referenceable_id' => $source]));
        $this->assertTrue($this->passes($id, row: ['referenceable' => ['id' => $source]]));
        $this->assertFalse($this->passes($other, row: ['referenceable_id' => $source]));
        $this->assertFalse($this->passes($id, row: ['referenceable_id' => 'palsu']));
        $this->assertFalse($this->passes($id, row: ['sales_order_item' => ['id' => 'palsu']]));
    }

    /** Baris Sales Order dari Quotation atau Work Order hanya punya tautan sumber di header. */
    public function test_a_row_from_the_header_source_is_accepted(): void {
        $id        = $this->variant(true, false);
        $other     = $this->variant(true, false);
        $quotation = (string) Str::ulid();
        $this->insertRow('quotation_items', ['quotation_id' => $quotation, 'item_id' => $id]);

        $this->assertTrue($this->passes($id, header: ['referenceable_id' => $quotation]));
        $this->assertFalse($this->passes($other, header: ['referenceable_id' => $quotation]));
        $this->assertFalse($this->passes($id, header: ['referenceable_id' => 'palsu']));
    }

    public function test_every_source_table_has_the_columns_the_rule_reads(): void {
        $rule = new \ReflectionClass(ActiveItemVariant::class);

        foreach ($rule->getConstant('SOURCE_ROWS') as $table => $variantColumn) {
            $this->assertTrue(Schema::hasColumn($table, $variantColumn), "{$table}.{$variantColumn}");
        }
        foreach ($rule->getConstant('SOURCE_DOCUMENTS') as $table => $columns) {
            $this->assertTrue(Schema::hasColumns($table, $columns), $table . '.' . implode(',', $columns));
        }
    }

    /** @return array<string, array{0: class-string, 1: string, 2: string, 3: class-string<Model>}> */
    public static function documents(): array {
        return [
            'Sales Order'      => [SalesOrderRequest::class, 'items.*.item.id', 'salesOrder', SalesOrder::class],
            'Internal Order'   => [InternalOrderRequest::class, 'items.*.item.id', 'internalOrder', InternalOrder::class],
            'Quotation'        => [QuotationRequest::class, 'items.*.item.id', 'quotation', Quotation::class],
            'Delivery Note'    => [DeliveryNoteRequest::class, 'items.*.item.id', 'deliveryNote', DeliveryNote::class],
            'Sales Invoice'    => [SalesInvoiceRequest::class, 'items.*.item.id', 'salesInvoice', SalesInvoice::class],
            'Purchase Request' => [PurchaseRequestRequest::class, 'items.*.item.id', 'purchaseRequest', PurchaseRequest::class],
            'Purchase Order'   => [PurchaseOrderRequest::class, 'items.*.item.id', 'purchaseOrder', PurchaseOrder::class],
            'Purchase Receipt' => [PurchaseReceiptRequest::class, 'items.*.item.id', 'purchaseReceipt', PurchaseReceipt::class],
            'Purchase Invoice' => [PurchaseInvoiceRequest::class, 'items.*.item.id', 'purchaseInvoice', PurchaseInvoice::class],
            'Stock Entry'      => [StockEntryRequest::class, 'items.*.item.id', 'stockEntry', StockEntry::class],
            'Work Order'       => [WorkOrderRequest::class, 'items.*.item.id', 'workOrder', WorkOrder::class],
            'Asset Service'    => [AssetServiceRequest::class, 'consumedItems.*.item.id', 'assetService', AssetService::class],
        ];
    }

    /**
     * Dokumen tersimpan dipasang di rute supaya kolom varian tiap dokumen benar-benar dibaca dari tabelnya.
     *
     * @param  class-string  $request
     * @param  class-string<Model>  $model
     */
    #[DataProvider('documents')]
    public function test_every_document_form_rejects_a_disabled_variant(string $request, string $field, string $parameter, string $model): void {
        $request  = $request::create('/', 'PUT', []);
        $document = (new $model)->forceFill(['id' => (string) Str::ulid()]);
        $request->setRouteResolver(function () use ($request, $parameter, $document): Route {
            $route = (new Route('PUT', '/', []))->bind($request);
            $route->setParameter($parameter, $document);

            return $route;
        });

        $rules = array_filter((array) $request->rules()[$field], fn ($rule) => $rule instanceof ActiveItemVariant);

        $this->assertCount(1, $rules);
    }

    /** @param  array<string, mixed>  $values */
    private function insertRow(string $table, array $values): string {
        // Dokumen induknya tidak dibuat; pemeriksaan kunci asing ditunda sampai commit, dan test ini di-rollback.
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $id = (string) Str::ulid();
        DB::table($table)->insert(['id' => $id, ...$values]);

        return $id;
    }

    private function variant(?bool $variantDisabled, bool $itemDisabled): string {
        $variant = ItemVariant::factory()->create(['is_disabled' => $variantDisabled]);
        $variant->item->forceFill(['is_disabled' => $itemDisabled])->saveQuietly();

        return $variant->id;
    }

    /**
     * @param  list<string>  $stored
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $header
     */
    private function passes(string $id, array $stored = [], array $row = [], array $header = []): bool {
        return Validator::make(
            [...$header, 'items' => [['item' => ['id' => $id], ...$row]]],
            ['items.*.item.id' => [new ActiveItemVariant($stored)]],
        )->passes();
    }
}
