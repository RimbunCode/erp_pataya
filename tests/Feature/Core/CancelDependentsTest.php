<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Core\Branch;
use App\Models\CRM\Quotation;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\ItemVariant;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseRequest;
use App\Models\Purchase\PurchaseRequestItem;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Service\WorkOrder;
use App\Models\Service\WorkOrderItem;
use App\Models\User\User;
use App\Services\Core\SourceDocumentGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InitsDependentTables;
use Tests\TestCase;

/** Spec cancel-workflow-improvements: dokumen turunan yang berlaku dibatalkan lebih dulu (31 Desember 2026). */
class CancelDependentsTest extends TestCase {
    use InitsDependentTables;
    use RefreshDatabase;

    /** Jenis sumber => [tabel, model, tabel baris, kunci ke header]. */
    private const SOURCES = [
        'so'        => ['sales_orders', SalesOrder::class, 'sales_order_items', 'sales_order_id'],
        'po'        => ['purchase_orders', PurchaseOrder::class, 'purchase_order_items', 'purchase_order_id'],
        'io'        => ['internal_orders', InternalOrder::class, 'internal_order_items', 'internal_order_id'],
        'wo'        => ['work_orders', WorkOrder::class, 'work_order_items', 'work_order_id'],
        'service'   => ['asset_services', AssetService::class, null, null],
        'quotation' => ['quotations', Quotation::class, null, null],
        'pr'        => ['purchase_requests', PurchaseRequest::class, 'purchase_request_items', 'purchase_request_id'],
        'si'        => ['sales_invoices', SalesInvoice::class, null, null],
        'pi'        => ['purchase_invoices', PurchaseInvoice::class, null, null],
    ];

    private User $user;
    private string $variantId;
    private int $sequence = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->initDependentTables();
        $this->user      = User::factory()->create();
        $this->variantId = ItemVariant::factory()->create()->id;
    }

    /**
     * Sumber, tabel turunan, dan cara turunan menunjuk sumbernya.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function links(): array {
        $cases = [
            ['so', 'delivery_notes', 'referenceable'], ['so', 'delivery_notes', 'line'],
            ['so', 'sales_invoices', 'sales_order_id'], ['so', 'sales_invoices', 'line:sales_order_item_id'],
            ['so', 'purchase_requests', 'line'], ['so', 'purchase_orders', 'line'],
            ['po', 'purchase_receipts', 'purchase_order_id'], ['po', 'purchase_receipts', 'line:purchase_order_item_id'],
            ['po', 'purchase_receipts', 'line:replaces_purchase_order_item_id'],
            ['po', 'purchase_invoices', 'purchase_order_id'], ['po', 'purchase_invoices', 'line:purchase_order_item_id'],
            ['io', 'delivery_notes', 'referenceable'], ['io', 'delivery_notes', 'line'],
            ['io', 'purchase_requests', 'line'], ['io', 'purchase_orders', 'line'],
            ['wo', 'sales_orders', 'referenceable'], ['wo', 'sales_orders', 'line'],
            ['wo', 'internal_orders', 'referenceable'], ['wo', 'purchase_orders', 'line'],
            ['wo', 'stock_entries', 'referenceable'],
            ['service', 'sales_orders', 'referenceable'], ['service', 'sales_orders', 'line'],
            ['service', 'purchase_orders', 'line'],
            ['quotation', 'sales_orders', 'referenceable'], ['quotation', 'internal_orders', 'referenceable'],
            ['pr', 'purchase_invoices', 'line'],
            ['si', 'payment_entries', 'paymentable'], ['si', 'payment_entries', 'allocation'],
            ['pi', 'payment_entries', 'paymentable'],
        ];

        return array_combine(array_map(fn (array $case): string => implode(' ', $case), $cases), $cases);
    }

    #[Test]
    #[DataProvider('links')]
    public function a_pending_or_approved_dependent_blocks_the_cancel(string $kind, string $table, string $link): void {
        [$source, $lineId] = $this->source($kind);
        $dependentId       = $this->dependent($source, $kind, $lineId, $table, $link);
        $count             = fn (): int => SourceDocumentGuard::activeDependents($source)->count();
        $set               = fn (array $values) => DB::table($table)->where('id', $dependentId)->update($values);
        $status            = fn (FormStatus $status) => $set(['status' => json_encode([$status->value])]);

        $status(FormStatus::NEED_APPROVAL);
        $this->assertSame(1, $count(), 'menunggu persetujuan');

        // Pembayaran yang sudah disetujui diatur alokasi aktif, bukan peta ini.
        // Stock Entry langsung berstatus selesai saat diajukan.
        $status($table === 'stock_entries' ? FormStatus::COMPLETED : FormStatus::SUBMITTED);
        $this->assertSame($table === 'payment_entries' ? 0 : 1, $count(), 'disetujui');

        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $inactive) {
            $status($inactive);
            $this->assertSame(0, $count(), $inactive->value);
        }

        $status(FormStatus::NEED_APPROVAL);
        $set(['deleted_at' => now()]);
        $this->assertSame(0, $count(), 'terhapus');
    }

    #[Test]
    public function the_message_names_five_documents_including_other_branches(): void {
        $mine  = Branch::create(['name' => 'Cabang A', 'code' => 'A', 'is_main_branch' => false]);
        $other = Branch::create(['name' => 'Cabang B', 'code' => 'B', 'is_main_branch' => false]);
        $this->user->branches()->attach($mine->id);
        $this->actingAs($this->user);
        [$source, $lineId] = $this->source('so');

        $this->dependent($source, 'so', $lineId, 'sales_invoices', 'sales_order_id');
        foreach (range(1, 6) as $number) {
            $id = $this->dependent($source, 'so', $lineId, 'delivery_notes', 'referenceable');
            DB::table('delivery_notes')->where('id', $id)->update(['code' => "DN-{$number}", 'branch_id' => $number === 1 ? $other->id : $mine->id]);
        }

        $message = SourceDocumentGuard::dependentsMessage($source);

        $this->assertStringContainsString('Delivery Note DN-1', $message);
        $this->assertStringNotContainsString('DN-6', $message);
        $this->assertStringContainsString(__('core/errors.and_more_documents', ['count' => 2]), $message);
        // Belum ada retur: Tandai Selesai tidak disarankan.
        $this->assertStringNotContainsString(__('core/errors.cancel_downstream_complete_hint'), $message);
    }

    /** Status pesanan kembali "to deliver" sesudah retur penuh, padahal pengiriman dan returnya masih berlaku. */
    #[Test]
    public function a_fully_returned_sales_order_still_cannot_be_canceled(): void {
        $branch = Branch::create(['name' => 'Pusat', 'code' => 'PST', 'is_main_branch' => true]);
        $this->user->branches()->attach($branch->id);
        [$source, $lineId] = $this->source('so');
        DB::table('sales_orders')->where('id', $source->id)->update(['branch_id' => $branch->id]);
        $note   = $this->dependent($source, 'so', $lineId, 'delivery_notes', 'referenceable');
        $return = $this->dependent($source, 'so', $lineId, 'delivery_notes', 'referenceable');
        DB::table('delivery_notes')->where('id', $note)->update(['code' => 'DN-ASAL', 'status' => json_encode([FormStatus::DELIVERED->value])]);
        DB::table('delivery_notes')->where('id', $return)->update(['code' => 'DN-RETUR', 'return_against_id' => $note, 'status' => json_encode([FormStatus::RETURNED->value])]);
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $permissions = [SalesOrder::class => [0 => [['model' => SalesOrder::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'cancel' => true]]]]];

        $response = $this->actingAs($this->user)
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $branch->id])
            ->putJson(route('salesOrders.cancel', $source->id))
            ->assertStatus(422);

        $this->assertStringContainsString('DN-ASAL', $response->json('message'));
        $this->assertStringContainsString('DN-RETUR', $response->json('message'));
        $this->assertStringContainsString(__('core/errors.cancel_downstream_complete_hint'), $response->json('message'));
        $this->assertNotContains(FormStatus::CANCELED, (array) SalesOrder::query()->findOrFail($source->id)->status);
    }

    /** @return array<string, array{0: string, 1: FormStatus, 2: string, 3: string, 4: bool}> */
    public static function finalStatuses(): array {
        return [
            'work order selesai'      => ['wo', FormStatus::COMPLETED, 'sales_orders', 'referenceable', false],
            'servis aset selesai'     => ['service', FormStatus::COMPLETED, 'sales_orders', 'referenceable', false],
            'item request selesai'    => ['pr', FormStatus::COMPLETED, 'purchase_invoices', 'line', false],
            'faktur dibayar'          => ['si', FormStatus::PAID, 'payment_entries', 'paymentable', false],
            'faktur dibayar sebagian' => ['pi', FormStatus::PARTIALLY_PAID, 'payment_entries', 'paymentable', false],
            // `canCancel` keduanya tidak menolak status ini, jadi turunannya tetap disebut.
            'internal order selesai' => ['io', FormStatus::COMPLETED, 'delivery_notes', 'referenceable', true],
        ];
    }

    #[Test]
    #[DataProvider('finalStatuses')]
    public function dependents_are_only_named_when_the_source_could_then_be_canceled(string $kind, FormStatus $status, string $table, string $link, bool $named): void {
        [$source, $lineId] = $this->source($kind);
        $this->dependent($source, $kind, $lineId, $table, $link);
        $source->forceFill(['status' => [$status]]);

        $this->assertSame($named, SourceDocumentGuard::dependentsMessage($source) !== null);
    }

    #[Test]
    public function an_invoice_line_with_a_purchase_order_no_longer_checks_what_it_refers_to(): void {
        [$order, $orderLine]      = $this->source('po');
        [$salesOrder, $salesLine] = $this->source('so');
        $reference                = ['referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $salesLine];
        DB::table('sales_orders')->where('id', $salesOrder->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);
        $withOrder = $this->insert('purchase_invoices', ['purchase_order_id' => $order->id]);
        $this->insertLine('purchase_invoice_items', ['purchase_invoice_id' => $withOrder, 'purchase_order_item_id' => $orderLine, ...$reference]);
        $without = $this->insert('purchase_invoices', []);
        $this->insertLine('purchase_invoice_items', ['purchase_invoice_id' => $without, ...$reference]);

        $this->assertFalse($this->isRejected(PurchaseInvoice::class, $withOrder));
        $this->assertTrue($this->isRejected(PurchaseInvoice::class, $without));
    }

    #[Test]
    public function a_purchase_order_line_may_refer_a_rejected_or_deleted_order_but_not_a_canceled_one(): void {
        [$salesOrder, $salesLine] = $this->source('so');
        $order                    = $this->insert('purchase_orders', []);
        $this->insertLine('purchase_order_items', ['purchase_order_id' => $order, 'referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $salesLine]);
        $set = fn (array $values) => DB::table('sales_orders')->where('id', $salesOrder->id)->update($values);

        $set(['status' => json_encode([FormStatus::REJECTED->value])]);
        $this->assertFalse($this->isRejected(PurchaseOrder::class, $order), 'ditolak');
        $set(['status' => json_encode([FormStatus::DRAFT->value]), 'deleted_at' => now()]);
        $this->assertFalse($this->isRejected(PurchaseOrder::class, $order), 'terhapus');
        $set(['status' => json_encode([FormStatus::CANCELED->value]), 'deleted_at' => null]);
        $this->assertTrue($this->isRejected(PurchaseOrder::class, $order), 'batal');

        // Sumber lain tetap: Work Order yang ditolak menghalangi.
        [$workOrder, $workLine] = $this->source('wo');
        $other                  = $this->insert('purchase_orders', []);
        $this->insertLine('purchase_order_items', ['purchase_order_id' => $other, 'referenceable_type' => WorkOrderItem::class, 'referenceable_id' => $workLine]);
        DB::table('work_orders')->where('id', $workOrder->id)->update(['status' => json_encode([FormStatus::REJECTED->value])]);
        $this->assertTrue($this->isRejected(PurchaseOrder::class, $other));
    }

    /** @param  class-string  $class */
    private function isRejected(string $class, string $id): bool {
        try {
            SourceDocumentGuard::assertLineSourcesNotVoided($class, $id);
        } catch (ValidationException) {
            return true;
        }

        return false;
    }

    /** @return array{0: Model, 1: ?string} dokumen sumber dan id baris yang dirujuk turunan */
    private function source(string $kind): array {
        [$table, $class, $lineTable, $key] = self::SOURCES[$kind];
        if ($kind === 'service') {
            $service = AssetService::factory()->create(['status' => [FormStatus::APPROVED]]);
            $line    = AssetServiceConsumedItem::factory()->create(['asset_service_id' => $service->id]);

            return [$service, $line->id];
        }

        $id = $this->insert($table, match ($kind) {
            'si', 'pi' => [],
            default    => ['status' => json_encode([FormStatus::SUBMITTED->value])],
        });
        $lineId = null;
        if ($lineTable !== null) {
            $lineId = $this->insertLine($lineTable, [$key => $id]);
        }

        return [$class::query()->withoutGlobalScopes()->findOrFail($id), $lineId];
    }

    /** Dokumen turunan berstatus menunggu persetujuan yang menunjuk sumber hanya lewat `$link`. */
    private function dependent(Model $source, string $kind, ?string $lineId, string $table, string $link): string {
        $header     = ['status' => json_encode([FormStatus::NEED_APPROVAL->value])];
        $referenced = ['referenceable_type' => $source::class, 'referenceable_id' => $source->getKey()];
        // Tautan header Delivery Note wajib diisi; pada kasus baris dibuat menunjuk dokumen lain.
        if ($table === 'delivery_notes') {
            $header += ['referenceable_type' => SalesOrder::class, 'referenceable_id' => (string) Str::ulid()];
        }

        if ($link === 'referenceable') {
            return $this->insert($table, [...$header, ...$referenced]);
        }
        if ($link === 'paymentable') {
            return $this->insert($table, [...$header, 'paymentable_type' => $source::class, 'paymentable_id' => $source->getKey()]);
        }
        if ($link === 'allocation') {
            return $this->insert($table, [...$header, 'allocation_lines' => json_encode([['document_type' => $source::class, 'document_id' => $source->getKey(), 'amount' => '1']])]);
        }
        if (! str_starts_with($link, 'line')) {
            return $this->insert($table, [...$header, $link => $source->getKey()]);
        }

        $id                       = $this->insert($table, $header);
        [$lineTable, $foreignKey] = [Str::singular($table) . '_items', Str::singular($table) . '_id'];
        $reference                = $link === 'line'
            ? [
                'referenceable_type' => ['so' => SalesOrderItem::class, 'io' => InternalOrderItem::class, 'wo' => WorkOrderItem::class, 'service' => AssetServiceConsumedItem::class, 'pr' => PurchaseRequestItem::class][$kind],
                'referenceable_id'   => $lineId,
            ]
            : [Str::after($link, 'line:') => $lineId];
        $this->insertLine($lineTable, [$foreignKey => $id, ...$reference]);

        return $id;
    }

    /** @param  array<string, mixed>  $values */
    private function insert(string $table, array $values): string {
        $id     = (string) Str::ulid();
        $code   = 'DOC-' . ++$this->sequence;
        $common = ['id' => $id, 'code' => $code, 'created_by_id' => $this->user->id, 'created_at' => now(), 'updated_at' => now()];
        $extra  = match ($table) {
            'work_orders'     => [],
            'delivery_notes'  => ['delivery_date' => now(), 'reference_to_id' => $this->permissionId()],
            'payment_entries' => ['date' => now(), 'payment_type' => 'receive'],
            'stock_entries'   => ['date' => now(), 'type' => 'item_issue'],
            default           => ['date' => now()],
        };
        DB::table($table)->insert([...$common, ...$extra, ...$values]);

        return $id;
    }

    /** @param  array<string, mixed>  $values */
    private function insertLine(string $table, array $values): string {
        $id    = (string) Str::ulid();
        $extra = match ($table) {
            'work_order_items', 'sales_order_items', 'sales_invoice_items' => [],
            'purchase_request_items'                                       => ['item_variant_id' => $this->variantId],
            'delivery_note_items'                                          => ['valuation_rates' => '[]'],
            default                                                        => ['item_id' => $this->variantId],
        };
        DB::table($table)->insert(['id' => $id, 'created_at' => now(), 'updated_at' => now(), ...$extra, ...$values]);

        return $id;
    }

    /** `delivery_notes.reference_to_id` wajib diisi. */
    private function permissionId(): string {
        $id = DB::table('permissions')->where('model', SalesOrder::class)->value('id');
        if ($id === null) {
            $id = (string) Str::ulid();
            DB::table('permissions')->insert(['id' => $id, 'module' => 'Sales', 'name' => 'Sales Order', 'model' => SalesOrder::class]);
        }

        return $id;
    }
}
