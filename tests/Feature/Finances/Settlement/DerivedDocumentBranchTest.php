<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Core\Branch;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseReceipt;
use App\Models\Sales\InternalOrder;
use App\Models\Sales\InternalOrderItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Cabang dokumen turunan (keputusan pemilik produk 11 Desember 2026): dokumen yang dibuat dari dokumen referensi
 * (Purchase Receipt dari PO, Delivery Note dari SO/Internal Order, Sales Invoice dari SO, Purchase Invoice dari PO dan
 * Purchase Receipt) mengambil cabang dari referensinya, bukan cabang sesi. Tes ini memakai skema produksi (kolom
 * `branch_id` dibuat `initPermissions()`).
 */
class DerivedDocumentBranchTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private DerivedDocumentBranch $derived;
    private string $variantId;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PurchaseOrder::class, SalesOrder::class, InternalOrder::class, PurchaseReceipt::class, DeliveryNote::class, SalesInvoice::class, PurchaseInvoice::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
        $this->variantId = $this->makeInventoryFixture()['variant']->id;
        $this->useUnaffiliatedUser();

        $this->branchA = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->derived = app(DerivedDocumentBranch::class);
    }

    /** Pengguna cabang utama (tanpa batas) atau pengguna terbatas pada cabang A, dengan cabang sesi yang dipilih. */
    private function actAs(string $kind, ?Branch $selected = null, ?array $owned = null): void {
        $user = User::factory()->create();
        if ($kind === 'limited') {
            foreach ($owned ?? [$this->branchA] as $branch) {
                $user->branches()->attach($branch->id);
            }
            $user->forceFill(['default_branch_id' => ($owned[0] ?? $this->branchA)->id])->save();
        } else {
            $main = Branch::create(['name' => 'Utama', 'code' => 'UT', 'is_main_branch' => true]);
            $user->branches()->attach($main->id);
        }
        auth()->login($user);
        session(['currentBranch' => $selected?->id]);
        BranchScopeCache::forget();
        app()->forgetInstance(FinanceBranchAccess::class);
        $this->derived = app(DerivedDocumentBranch::class);
    }

    private function document(string $table, ?Branch $branch, array $extra = []): string {
        $id = (string) Str::ulid();
        DB::table($table)->insert([
            'id'            => $id,
            'code'          => $id,
            'date'          => now(),
            'branch_id'     => $branch?->id,
            'created_by_id' => $this->user->id,
            'created_at'    => now(),
            'updated_at'    => now(),
            ...$extra,
        ]);

        return $id;
    }

    /** Baris dokumen: hanya kolom kunci yang dipakai penentu cabang. */
    private function line(string $table, string $parentKey, string $parentId, array $extra = []): string {
        $id = (string) Str::ulid();
        DB::table($table)->insert([
            'id'       => $id,
            $parentKey => $parentId,
            'item_id'  => $this->variantId,
            'quantity' => 1,
            ...$extra,
        ]);

        return $id;
    }

    private function purchaseOrder(?Branch $branch): string {
        return $this->document('purchase_orders', $branch);
    }

    private function salesOrder(?Branch $branch): string {
        return $this->document('sales_orders', $branch);
    }

    // ---- Purchase Receipt ---------------------------------------------------------------------------------------------

    public function test_purchase_receipt_takes_the_branch_of_its_purchase_order_not_the_session(): void {
        $po = $this->purchaseOrder($this->branchA);

        // Pengguna cabang utama boleh dari cabang mana pun, apa pun cabang aktifnya (keputusan 11 Desember 2026).
        foreach ([null, $this->branchB] as $selected) {
            $this->actAs('main', $selected);
            $this->assertSame($this->branchA->id, $this->derived->forPurchaseReceipt(['purchase_order' => ['id' => $po]]));
        }
    }

    public function test_the_active_branch_does_not_have_to_equal_the_reference_branch_when_the_user_may_reach_it(): void {
        // Pengguna memiliki A dan B, cabang aktifnya B, dokumen referensi di A: boleh, dokumen ikut A.
        $this->actAs('limited', $this->branchB, [$this->branchA, $this->branchB]);

        $this->assertSame($this->branchA->id, $this->derived->forPurchaseReceipt(['purchase_order' => ['id' => $this->purchaseOrder($this->branchA)]]));
    }

    public function test_a_limited_user_cannot_reach_a_branch_that_is_not_theirs_whatever_the_active_branch(): void {
        $this->actAs('limited', $this->branchA);
        $po = $this->purchaseOrder($this->branchB);

        $this->expectException(ValidationException::class);
        $this->derived->forPurchaseReceipt(['purchase_order' => ['id' => $po]]);
    }

    public function test_a_disabled_branch_cannot_be_reached_by_a_limited_user(): void {
        $this->actAs('limited', $this->branchA);
        $this->branchA->forceFill(['is_disabled' => true])->save();

        $this->expectException(ValidationException::class);
        $this->derived->forPurchaseReceipt(['purchase_order' => ['id' => $this->purchaseOrder($this->branchA)]]);
    }

    public function test_purchase_receipt_line_references_are_judged_through_their_purchase_order(): void {
        $this->actAs('main');
        $po   = $this->purchaseOrder($this->branchB);
        $line = $this->line('purchase_order_items', 'purchase_order_id', $po);

        $this->assertSame($this->branchB->id, $this->derived->forPurchaseReceipt([
            'items' => [['purchase_order_item_id' => $line]],
        ]));
    }

    public function test_purchase_receipt_return_follows_the_receipt_it_returns(): void {
        $this->actAs('main');
        $receipt = $this->document('purchase_receipts', $this->branchB);
        $line    = $this->line('purchase_receipt_items', 'purchase_receipt_id', $receipt);

        $this->assertSame($this->branchB->id, $this->derived->forPurchaseReceipt([
            'return_against' => ['id' => $receipt],
            'items'          => [['return_against_item_id' => $line]],
        ]));
    }

    public function test_references_from_different_branches_are_rejected_with_a_clear_message(): void {
        $this->actAs('main');
        $poA  = $this->purchaseOrder($this->branchA);
        $poB  = $this->purchaseOrder($this->branchB);
        $line = $this->line('purchase_order_items', 'purchase_order_id', $poB);

        try {
            $this->derived->forPurchaseReceipt(['purchase_order' => ['id' => $poA], 'items' => [['purchase_order_item_id' => $line]]]);
            $this->fail('Referensi lintas cabang harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__('core/form.branchConflict')], array_values($e->errors())[0]);
        }
    }

    // ---- Delivery Note ------------------------------------------------------------------------------------------------

    public function test_delivery_note_takes_the_branch_of_its_sales_order(): void {
        $this->actAs('main');
        $so = $this->salesOrder($this->branchA);

        $this->assertSame($this->branchA->id, $this->derived->forDeliveryNote([
            'referenceable_type' => SalesOrder::class,
            'referenceable_id'   => $so,
        ]));
    }

    public function test_delivery_note_takes_the_branch_of_its_internal_order_and_its_lines(): void {
        $this->actAs('main');
        $order = $this->document('internal_orders', $this->branchB);
        $line  = $this->line('internal_order_items', 'internal_order_id', $order);

        $this->assertSame($this->branchB->id, $this->derived->forDeliveryNote([
            'referenceable_type' => InternalOrder::class,
            'referenceable_id'   => $order,
            'items'              => [['referenceable_type' => InternalOrderItem::class, 'referenceable_id' => $line]],
        ]));
    }

    public function test_delivery_note_line_of_another_branch_is_rejected(): void {
        $this->actAs('main');
        $soA  = $this->salesOrder($this->branchA);
        $soB  = $this->salesOrder($this->branchB);
        $line = $this->line('sales_order_items', 'sales_order_id', $soB);

        $this->expectException(ValidationException::class);
        $this->derived->forDeliveryNote([
            'referenceable_type' => SalesOrder::class,
            'referenceable_id'   => $soA,
            'items'              => [['referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $line]],
        ]);
    }

    public function test_delivery_note_return_follows_the_delivery_note_it_returns(): void {
        $this->actAs('main');
        $note = DeliveryNote::factory()->create(['branch_id' => $this->branchB->id])->id;

        $this->assertSame($this->branchB->id, $this->derived->forDeliveryNote(['return_against' => ['id' => $note]]));
    }

    // ---- Sales Invoice dan Purchase Invoice ---------------------------------------------------------------------------

    public function test_sales_invoice_takes_the_branch_of_its_sales_order_and_lines(): void {
        $this->actAs('main');
        $so   = $this->salesOrder($this->branchB);
        $line = $this->line('sales_order_items', 'sales_order_id', $so);

        $this->assertSame($this->branchB->id, $this->derived->forSalesInvoice(['sales_order' => ['id' => $so]]));
        $this->assertSame($this->branchB->id, $this->derived->forSalesInvoice(['items' => [['sales_order_item' => ['id' => $line]]]]));
    }

    public function test_sales_return_follows_the_invoice_it_returns(): void {
        $this->actAs('main');
        $invoice = $this->document('sales_invoices', $this->branchA);
        $line    = $this->line('sales_invoice_items', 'sales_invoice_id', $invoice);

        $this->assertSame($this->branchA->id, $this->derived->forSalesInvoice([
            'return_against' => ['id' => $invoice],
            'items'          => [['return_against_item_id' => $line]],
        ]));
    }

    public function test_purchase_invoice_takes_the_branch_of_purchase_order_and_receipt_lines(): void {
        $this->actAs('main');
        $po      = $this->purchaseOrder($this->branchA);
        $receipt = $this->document('purchase_receipts', $this->branchA);
        $line    = $this->line('purchase_receipt_items', 'purchase_receipt_id', $receipt);

        $this->assertSame($this->branchA->id, $this->derived->forPurchaseInvoice([
            'purchase_order' => ['id' => $po],
            'items'          => [['purchase_receipt_item' => ['id' => $line]]],
        ]));
    }

    public function test_purchase_invoice_from_order_and_receipt_of_different_branches_is_rejected(): void {
        $this->actAs('main');
        $po      = $this->purchaseOrder($this->branchA);
        $receipt = $this->document('purchase_receipts', $this->branchB);
        $line    = $this->line('purchase_receipt_items', 'purchase_receipt_id', $receipt);

        $this->expectException(ValidationException::class);
        $this->derived->forPurchaseInvoice(['purchase_order' => ['id' => $po], 'items' => [['purchase_receipt_item' => ['id' => $line]]]]);
    }

    public function test_purchase_return_follows_the_invoice_it_returns(): void {
        $this->actAs('main');
        $invoice = $this->document('purchase_invoices', $this->branchB);

        $this->assertSame($this->branchB->id, $this->derived->forPurchaseInvoice(['return_against' => ['id' => $invoice]]));
    }

    // ---- Tanpa referensi, referensi tanpa cabang, dan batas akses -----------------------------------------------------

    public function test_without_a_reference_the_result_is_null_so_the_session_branch_applies(): void {
        $this->actAs('main', $this->branchA);

        $this->assertNull($this->derived->forSalesInvoice(['items' => [['item' => ['id' => 'x'], 'price' => 1]]]));
        $this->assertNull($this->derived->forPurchaseReceipt([]));
        $this->assertNull($this->derived->forDeliveryNote(['referenceable_type' => 'App\Lain', 'referenceable_id' => 'x']));
    }

    public function test_an_unrestricted_user_falls_back_when_the_reference_has_no_branch(): void {
        $this->actAs('main');

        $this->assertNull($this->derived->forSalesInvoice(['sales_order' => ['id' => $this->salesOrder(null)]]));
    }

    public function test_the_customer_branch_is_never_used_as_the_document_branch(): void {
        $this->actAs('main');
        $so = $this->document('sales_orders', null, ['customer_branch_id' => $this->branchB->id]);

        $this->assertNull($this->derived->forSalesInvoice(['sales_order' => ['id' => $so]]));
    }

    public function test_a_limited_user_may_create_from_a_reference_in_an_accessible_branch(): void {
        $this->actAs('limited', $this->branchA);

        $this->assertSame($this->branchA->id, $this->derived->forSalesInvoice(['sales_order' => ['id' => $this->salesOrder($this->branchA)]]));
    }

    /**
     * Pengguna berbatas yang merujuk dokumen cabang lain, dokumen tanpa cabang, atau id yang tidak ada mendapat galat yang
     * sama persis (kunci dan teks): keberadaan dokumen tidak bocor.
     *
     * @return array<string, array{0: bool}>
     */
    public static function inaccessibleReferences(): array {
        return ['cabang lain' => [true], 'tanpa cabang' => [false]];
    }

    #[DataProvider('inaccessibleReferences')]
    public function test_a_limited_user_is_rejected_for_an_inaccessible_reference_alike_to_a_missing_one(bool $inOtherBranch): void {
        $this->actAs('limited', $this->branchA);
        $so = $this->salesOrder($inOtherBranch ? $this->branchB : null);

        $errors = [];
        foreach ([$so, (string) Str::ulid()] as $id) {
            try {
                $this->derived->forSalesInvoice(['sales_order' => ['id' => $id]]);
                $this->fail('Rujukan yang tidak boleh dijangkau harus ditolak.');
            } catch (ValidationException $e) {
                $errors[] = $e->errors();
            }
        }

        $this->assertSame($errors[0], $errors[1]);
        $this->assertSame(['sales_order.id'], array_keys($errors[0]));
        $this->assertNotSame(__('core/form.branchConflict'), $errors[0]['sales_order.id'][0]);
    }

    public function test_a_missing_line_reference_is_rejected_for_a_limited_user_with_the_real_row_index(): void {
        $this->actAs('limited', $this->branchA);
        $own = $this->line('sales_order_items', 'sales_order_id', $this->salesOrder($this->branchA));

        try {
            $this->derived->forSalesInvoice(['items' => [['sales_order_item' => ['id' => $own]], ['sales_order_item' => ['id' => (string) Str::ulid()]]]]);
            $this->fail('Baris yang tidak ada harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(['items.1.sales_order_item.id'], array_keys($e->errors()));
        }
    }

    public function test_an_unrestricted_user_is_not_blocked_by_a_missing_reference(): void {
        $this->actAs('main');

        $this->assertNull($this->derived->forSalesInvoice(['sales_order' => ['id' => (string) Str::ulid()]]));
    }

    public function test_a_conflict_between_lines_is_reported_on_the_real_row_index(): void {
        $this->actAs('main');
        $a = $this->line('sales_order_items', 'sales_order_id', $this->salesOrder($this->branchA));
        $b = $this->line('sales_order_items', 'sales_order_id', $this->salesOrder($this->branchB));

        try {
            $this->derived->forSalesInvoice(['items' => [['sales_order_item' => ['id' => $a]], ['sales_order_item' => ['id' => $b]]]]);
            $this->fail('Referensi lintas cabang harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(['items.1.sales_order_item.id'], array_keys($e->errors()));
            $this->assertSame([__('core/form.branchConflict')], array_values($e->errors())[0]);
        }
    }

    public function test_a_limited_user_is_not_told_about_other_branches_when_references_differ(): void {
        $this->actAs('limited', $this->branchA);
        $own   = $this->salesOrder($this->branchA);
        $other = $this->salesOrder($this->branchB);
        $line  = $this->line('sales_order_items', 'sales_order_id', $other);

        try {
            $this->derived->forSalesInvoice(['sales_order' => ['id' => $own], 'items' => [['sales_order_item' => ['id' => $line]]]]);
            $this->fail('Rujukan di luar akses harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(['items.0.sales_order_item.id'], array_keys($e->errors()));
            $this->assertNotSame(__('core/form.branchConflict'), array_values($e->errors())[0][0]);
        }
    }

    // ---- Payment Entry ------------------------------------------------------------------------------------------------

    public function test_payment_entry_takes_the_branch_of_the_invoice_it_pays(): void {
        $this->actAs('main');
        $invoice = $this->document('sales_invoices', $this->branchB);

        $this->assertSame($this->branchB->id, $this->derived->forPaymentEntry(['payment_type' => 'receive', 'party_type' => 'customer', 'paymentable' => ['id' => $invoice]]));
        $this->assertSame($this->branchB->id, $this->derived->forPaymentEntry(['payment_type' => 'receive', 'allocations' => [['id' => $invoice]]]));
    }

    public function test_payment_entry_for_a_purchase_invoice_reads_the_purchase_invoice_table(): void {
        $this->actAs('main');
        $invoice = $this->document('purchase_invoices', $this->branchA);

        $this->assertSame($this->branchA->id, $this->derived->forPaymentEntry(['payment_type' => 'pay', 'party_type' => 'supplier', 'paymentable' => ['id' => $invoice]]));
        $this->assertSame($this->branchA->id, $this->derived->forPaymentEntry(['payment_type' => 'pay', 'allocations' => [['id' => $invoice]]]));
    }

    public function test_payment_entry_with_invoices_of_different_branches_is_rejected_with_the_clear_message(): void {
        $this->actAs('main');
        $a = $this->document('sales_invoices', $this->branchA);
        $b = $this->document('sales_invoices', $this->branchB);

        try {
            $this->derived->forPaymentEntry(['payment_type' => 'receive', 'allocations' => [['id' => $a], ['id' => $b]]]);
            $this->fail('Faktur lintas cabang harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(['allocations.1.id'], array_keys($e->errors()));
            $this->assertSame([__('core/form.branchConflict')], array_values($e->errors())[0]);
        }
    }

    public function test_payment_entry_without_an_invoice_or_as_internal_transfer_keeps_the_active_branch(): void {
        $this->actAs('main', $this->branchA);

        $this->assertNull($this->derived->forPaymentEntry(['payment_type' => 'receive', 'party_type' => 'customer']));
        $this->assertNull($this->derived->forPaymentEntry(['payment_type' => 'internal_transfer', 'paymentable' => ['id' => $this->document('sales_invoices', $this->branchB)]]));
    }

    // ---- Putaran perbaikan kedua: cabang nonaktif untuk semua (M-4) dan satu penilaian per cabang (M-3) ---------------------

    public function test_a_disabled_branch_is_refused_for_the_main_branch_user_too_with_a_clear_message(): void {
        $this->actAs('main');
        $po = $this->purchaseOrder($this->branchA);
        $this->branchA->forceFill(['is_disabled' => true])->save();

        try {
            $this->derived->forPurchaseReceipt(['purchase_order' => ['id' => $po]]);
            $this->fail('Cabang nonaktif harus ditolak bagi pengguna cabang utama.');
        } catch (ValidationException $e) {
            $this->assertSame(['purchase_order.id' => [__('core/form.branchDisabled')]], $e->errors());
        }
    }

    public function test_a_disabled_branch_the_limited_user_owns_gets_the_clear_message_and_one_they_do_not_own_gets_the_uniform_error(): void {
        $this->actAs('limited', $this->branchB, [$this->branchA, $this->branchB]);
        $owned = $this->purchaseOrder($this->branchA);
        $this->branchA->forceFill(['is_disabled' => true])->save();

        try {
            $this->derived->forPurchaseReceipt(['purchase_order' => ['id' => $owned]]);
            $this->fail('Cabang nonaktif harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame([__('core/form.branchDisabled')], $e->errors()['purchase_order.id']);
        }

        $this->actAs('limited', $this->branchB, [$this->branchB]);
        try {
            $this->derived->forPurchaseReceipt(['purchase_order' => ['id' => $owned]]);
            $this->fail('Cabang nonaktif yang bukan miliknya harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertNotSame([__('core/form.branchDisabled')], $e->errors()['purchase_order.id']);
        }
    }

    public function test_the_reachability_of_a_branch_is_judged_once_however_many_rows_refer_to_it(): void {
        $this->actAs('limited', $this->branchB, [$this->branchA, $this->branchB]);
        $po   = $this->purchaseOrder($this->branchA);
        $rows = [];
        foreach (range(1, 12) as $unused) {
            $rows[] = ['purchase_order_item_id' => $this->line('purchase_order_items', 'purchase_order_id', $po)];
        }

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame($this->branchA->id, $this->derived->forPurchaseReceipt(['items' => $rows]));
        $branchQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'from "branches"'))->count();
        DB::disableQueryLog();

        // Ditentukan oleh jumlah cabang berbeda yang dirujuk (satu), bukan jumlah baris (12).
        $this->assertLessThanOrEqual(4, $branchQueries);
    }
}
