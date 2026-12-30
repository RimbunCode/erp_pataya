<?php

namespace Tests\Feature\Finances;

use App\Enums\FormStatus;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Events\Sales\Invoice\SalesOrderItemBillingChanged;
use App\Events\Sales\Order\DocumentDeliveryStatusRecalculationRequested;
use App\Http\Requests\Finances\SalesInvoiceRequest;
use App\Models\Core\Branch;
use App\Models\Core\Country;
use App\Models\Core\Currency;
use App\Models\Core\DefaultRules\DefaultTaxRule;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\Account;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\Item;
use App\Models\Inventory\Unit;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\Sales\SalesSetting;
use App\Models\User\User;
use App\Services\Finances\InvoiceBilledValueResolver;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Sales\RentalDurationService;
use App\Services\Sales\SalesOrderService;
use Carbon\Carbon;
use Database\Factories\Core\CountryFactory;
use Database\Factories\Finances\TaxFactory;
use Database\Factories\Inventory\ItemVariantFactory;
use Database\Factories\Sales\CustomerFactory;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Spec module-defaults-and-controls, Requirement 7.2/7.5: toleransi nilai penagihan berlebih
 * Sales Invoice memakai nilai neto yang benar-benar sudah ditagih (invoice approved pada baris
 * SO yang sama), dengan basis yang sama saat simpan dan saat approve.
 */
class SalesInvoiceBilledValueToleranceTest extends TestCase {
    use RefreshDatabase;

    private string $salesOrderId;
    private string $salesOrderItemId;
    private string $customerId;
    private string $customerBranchId;
    private string $taxId;
    private string $unitId;

    protected function setUp(): void {
        parent::setUp();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        // Kolom `status` dibuat saat izin model diinisialisasi, bukan oleh migrasi.
        if (! Schema::hasColumn('delivery_notes', 'status')) {
            Schema::table('delivery_notes', fn ($t) => $t->json('status')->nullable());
        }
        foreach ([User::class, FormatingSeries::class, SalesOrder::class, SalesInvoice::class] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert([
            'key'        => 'timezone',
            'value'      => json_encode('UTC'),
            'is_example' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if (! Schema::hasColumn('accounts', 'lft')) {
            Schema::table('accounts', function ($t) {
                $t->unsignedInteger('lft')->default(0);
                $t->unsignedInteger('rgt')->default(0);
                $t->unsignedInteger('depth')->default(0);
            });
        }

        // Pengguna cabang utama: aksi service faktur berbatas cabang (P3) menolak pengguna tanpa cabang.
        $user = User::factory()->create();
        $user->branches()->attach(Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true])->id);
        Auth::login($user);

        $country        = Country::query()->find('IDN') ?? CountryFactory::new()->create(['code' => 'IDN']);
        $customer       = CustomerFactory::new()->create(['country_id' => $country->code]);
        $customerBranch = Branch::where('branchable_type', Customer::class)
            ->where('branchable_id', $customer->id)
            ->where('is_main_branch', true)
            ->firstOrFail();

        $this->customerId       = $customer->id;
        $this->customerBranchId = $customerBranch->id;
        $this->taxId            = TaxFactory::new()->create(['rate' => 0])->id;

        $item         = Item::factory()->create(['is_fixed_asset' => false]);
        $variant      = ItemVariantFactory::new()->create(['item_id' => $item->id, 'is_stock_item' => true]);
        $unit         = Unit::create(['code' => 'UNIT-' . Str::random(6), 'name' => 'Unit ' . Str::random(6)]);
        $this->unitId = (string) Str::ulid();
        DB::table('item_units')->insert([
            'id'         => $this->unitId,
            'item_id'    => $item->id,
            'unit_id'    => $unit->id,
            'is_default' => true,
            'order'      => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->salesOrderId = (string) Str::ulid();
        DB::table('sales_orders')->insert([
            'id'            => $this->salesOrderId,
            'code'          => 'SO-TEST-' . Str::random(8),
            'date'          => now(),
            'customer_id'   => $this->customerId,
            'created_by_id' => Auth::id(),
            'amount'        => 0,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        // SO 10 x 100 = 1000.
        $this->salesOrderItemId = (string) Str::ulid();
        DB::table('sales_order_items')->insert([
            'id'             => $this->salesOrderItemId,
            'sales_order_id' => $this->salesOrderId,
            'item_id'        => $variant->id,
            'quantity'       => 10,
            'price'          => 100,
            'tax_id'         => $this->taxId,
            'tax_rate'       => 0,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        Event::fake([
            SalesOrderItemBillingChanged::class,
            SalesInvoiceGeneralLedgerPostingRequested::class,
            AssetSoldViaInvoice::class,
            DocumentDeliveryStatusRecalculationRequested::class,
        ]);
    }

    /** @return array<string,mixed> */
    private function row(float $quantity, float $price, array $extra = []): array {
        return [
            'id'               => (string) Str::ulid(),
            'sales_order_item' => ['id' => $this->salesOrderItemId],
            'unit'             => ['id' => $this->unitId],
            'tax'              => ['id' => $this->taxId],
            'quantity'         => $quantity,
            'price'            => $price,
            ...$extra,
        ];
    }

    /**
     * @param  array<string,mixed>  $lists
     * @return array<string,mixed>
     */
    private function payload(array $lists): array {
        $debit  = Account::firstOrCreate(['account_number' => '1200'], ['account_name' => 'AR', 'root_type' => 'asset', 'account_type' => 'accounts_receivable', 'report_type' => 'balance_sheet']);
        $income = Account::firstOrCreate(['account_number' => '4000'], ['account_name' => 'Sales', 'root_type' => 'income', 'account_type' => 'sales', 'report_type' => 'profit_and_loss']);

        return [
            'sales_order'     => ['id' => $this->salesOrderId],
            'customer'        => ['id' => $this->customerId],
            'customer_branch' => ['id' => $this->customerBranchId],
            'income_account'  => ['id' => $income->id],
            'debit_account'   => ['id' => $debit->id],
            'branch'          => ['code' => 'HQ', 'name' => 'Head Office'],
            'date'            => now()->toDateString(),
            ...$lists,
        ];
    }

    /** @param  array<int, FormStatus>  $status */
    private function seedInvoice(float $quantity, float $price, array $status = [FormStatus::UNPAID], array $payloadOver = []): SalesInvoice {
        $invoice = app(SalesInvoiceService::class)->create($this->payload(array_merge([
            'items' => [$this->row($quantity, $price)],
        ], $payloadOver)));
        $invoice->forceFill(['status' => $status])->save();

        return $invoice->fresh();
    }

    private function markBilled(float $quantity): void {
        DB::table('sales_order_items')->where('id', $this->salesOrderItemId)->update(['billed_quantity' => $quantity]);
    }

    private function validate(array $items, array $extra = []): Validator {
        $data    = array_merge(['items' => $items], $extra);
        $request = SalesInvoiceRequest::create('/', 'POST', $data);
        $request->setContainer(app());

        $rules     = collect($request->rules())->filter(fn ($rule, $key) => str_starts_with($key, 'items'))->all();
        $validator = ValidatorFacade::make($data, $rules);
        $request->withValidator($validator);

        return $validator;
    }

    // --- simpan ---------------------------------------------------------------

    #[Test]
    public function request_counts_value_already_billed_by_approved_invoices_not_billed_quantity_times_source_price(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $this->seedInvoice(5, 200);
        $this->markBilled(5);

        $validator = $this->validate([$this->row(5, 100)]);

        $errors = $validator->errors()->toArray();
        $this->assertArrayHasKey('items.0.price', $errors);
        $this->assertArrayNotHasKey('items.0.quantity', $errors);
    }

    #[Test]
    public function request_allows_the_value_still_left_and_ignores_draft_and_canceled_invoices(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $this->seedInvoice(5, 200, [FormStatus::DRAFT]);
        $this->seedInvoice(5, 200, [FormStatus::CANCELED]);
        $this->assertFalse($this->validate([$this->row(10, 100)])->fails());

        $this->seedInvoice(5, 100);
        $this->markBilled(5);
        $this->assertFalse($this->validate([$this->row(5, 100)])->fails());
        $this->assertTrue($this->validate([$this->row(5, 101)])->fails());
    }

    #[Test]
    public function request_nets_return_invoices_against_billed_value(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $original = $this->seedInvoice(10, 100);
        $this->seedInvoice(4, 100, [FormStatus::RETURNED], ['return_against' => ['id' => $original->id]]);
        $this->markBilled(6);

        $this->assertFalse($this->validate([$this->row(4, 100)])->fails());
        $this->assertTrue($this->validate([$this->row(4, 101)])->fails());
    }

    #[Test]
    public function request_value_error_message_states_the_remaining_value(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $this->seedInvoice(4, 100);
        $this->markBilled(4);

        $message = $this->validate([$this->row(6, 150)])->errors()->first('items.0.price');

        $this->assertStringContainsString('600', $message);
        $this->assertStringNotContainsString(':remaining', $message);
    }

    #[Test]
    public function request_uses_net_value_after_header_discount(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);

        $withinNet = $this->validate([$this->row(10, 110)], ['discount_on' => 'net_total', 'discount_rate' => 0, 'discount_amount' => 100]);
        $this->assertFalse($withinNet->fails(), json_encode($withinNet->errors()->toArray()));

        $overNet = $this->validate([$this->row(10, 111)], ['discount_on' => 'net_total', 'discount_rate' => 0, 'discount_amount' => 100]);
        $this->assertArrayHasKey('items.0.price', $overNet->errors()->toArray());

        DB::table('sales_order_items')->where('id', $this->salesOrderItemId)->update(['discount_amount' => 100]);
        $this->assertTrue($this->validate([$this->row(10, 100)])->fails(), 'Sumber ber-diskon: nilai neto SO 900.');
        $discounted = $this->validate([$this->row(10, 90)]);
        $this->assertFalse($discounted->fails(), json_encode($discounted->errors()->toArray()));
    }

    #[Test]
    public function request_with_null_tolerance_stays_neutral(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => null]);
        $this->seedInvoice(5, 200);
        $this->markBilled(5);

        $this->assertFalse($this->validate([$this->row(5, 500)])->fails());
    }

    // --- batal ----------------------------------------------------------------

    #[Test]
    public function cancel_lowers_order_billed_quantity_only_for_approved_invoices(): void {
        $approved = $this->seedInvoice(4, 100);
        $draft    = $this->seedInvoice(3, 100, [FormStatus::DRAFT]);
        $this->markBilled(4);
        $billed = fn (): float => (float) SalesOrderItem::findOrFail($this->salesOrderItemId)->billed_quantity;

        app(SalesInvoiceService::class)->cancel($draft);
        $this->assertSame(4.0, $billed());

        app(SalesInvoiceService::class)->cancel($approved);
        $this->assertSame(0.0, $billed());
        Event::assertDispatched(DocumentDeliveryStatusRecalculationRequested::class);

        // Event dipalsukan di setUp: jalankan hitung ulang status yang sama dengan listener-nya.
        $order = SalesOrder::findOrFail($this->salesOrderId);
        $order->forceFill(['status' => [FormStatus::TO_DELIVER, FormStatus::PARTIALLY_BILLED]])->saveQuietly();
        app(SalesOrderService::class)->updateSalesOrderStatus($order);
        $this->assertContains(FormStatus::TO_BILL, $order->fresh()->status);
    }

    // --- pesanan Selesai ------------------------------------------------------

    #[Test]
    public function completed_order_rejects_saving_and_approving_a_new_invoice(): void {
        $service = app(SalesInvoiceService::class);
        $draft   = $service->create($this->payload(['items' => [$this->row(4, 100)]]));
        DB::table('sales_orders')->where('id', $this->salesOrderId)->update(['status' => json_encode([FormStatus::COMPLETED->value])]);

        $data    = ['sales_order' => ['id' => $this->salesOrderId], 'items' => [$this->row(4, 100)]];
        $request = SalesInvoiceRequest::create('/', 'POST', $data);
        $request->setContainer(app());
        $validator = ValidatorFacade::make($data, []);
        $request->withValidator($validator);
        $this->assertSame(__('core/errors.source_completed'), $validator->errors()->first('sales_order.id'));

        foreach (['submit', 'onApproved'] as $action) {
            try {
                $service->{$action}($draft->fresh());
                $this->fail("Ekspektasi {$action} ditolak.");
            } catch (ValidationException $exception) {
                $this->assertSame(__('core/errors.source_completed'), $exception->errors()['status'][0] ?? null);
            }
        }
    }

    // --- approve --------------------------------------------------------------

    #[Test]
    public function approval_rejects_second_invoice_that_pushes_cumulative_value_over_the_limit(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $service = app(SalesInvoiceService::class);

        $first = $service->create($this->payload(['items' => [$this->row(5, 200)]]));
        $service->onApproved($first->fresh());
        $this->markBilled(5);

        $second = $service->create($this->payload(['items' => [$this->row(5, 100)]]));

        try {
            $service->onApproved($second->fresh());
            $this->fail('Ekspektasi approval menolak nilai kumulatif 1500 > 1000.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(': 0)', (string) ($exception->errors()['items'][0] ?? ''));
        }
    }

    #[Test]
    public function approval_states_the_remaining_value_and_allows_what_is_left(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $service = app(SalesInvoiceService::class);

        $first = $service->create($this->payload(['items' => [$this->row(4, 100)]]));
        $service->onApproved($first->fresh());
        $this->markBilled(4);

        $over = $service->create($this->payload(['items' => [$this->row(6, 150)]]));
        try {
            $service->onApproved($over->fresh());
            $this->fail('Ekspektasi ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('600', (string) ($exception->errors()['items'][0] ?? ''));
        }

        $fit = $service->create($this->payload(['items' => [$this->row(6, 100)]]));
        $this->assertNotNull($service->onApproved($fit->fresh()));
    }

    // --- mata uang dokumen (B2) ---------------------------------------------------

    private function useSalesOrderInUsd(float $exchangeRate = 15000): void {
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar']);
        Currency::firstOrCreate(['code' => 'EUR'], ['name' => 'Euro']);
        DB::table('sales_orders')->where('id', $this->salesOrderId)->update(['currency_code' => 'USD', 'exchange_rate' => $exchangeRate]);
        DB::table('sales_order_items')->where('id', $this->salesOrderItemId)->update(['exchange_rate' => $exchangeRate]);
    }

    /** @return array<string, mixed> */
    private function usd(float $exchangeRate): array {
        return ['currency' => ['code' => 'USD'], 'exchange_rate' => $exchangeRate];
    }

    #[Test]
    public function same_currency_with_a_different_exchange_rate_is_not_a_rate_change_or_over_billing(): void {
        $this->useSalesOrderInUsd(15000);
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0, 'rate_change_action' => 'stop']);

        $validator = $this->validate([$this->row(10, 100)], $this->usd(15500));

        $this->assertFalse($validator->fails(), json_encode($validator->errors()->toArray()));
    }

    #[Test]
    public function same_currency_real_price_increase_is_still_detected_and_over_billed(): void {
        $this->useSalesOrderInUsd(15000);
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0, 'rate_change_action' => 'stop']);

        $errors = $this->validate([$this->row(10, 101)], $this->usd(15500))->errors()->toArray();

        $this->assertCount(2, $errors['items.0.price']);
    }

    #[Test]
    public function different_currency_keeps_the_base_currency_conversion(): void {
        $this->useSalesOrderInUsd(15000);
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0, 'rate_change_action' => 'stop']);

        $validator = $this->validate([$this->row(10, 100)], ['currency' => ['code' => 'EUR'], 'exchange_rate' => 17000]);
        $this->assertArrayHasKey('items.0.price', $validator->errors()->toArray());

        $equivalent = $this->validate([$this->row(10, 1500000 / 17000)], ['currency' => ['code' => 'EUR'], 'exchange_rate' => 17000]);
        $this->assertFalse($equivalent->fails(), json_encode($equivalent->errors()->toArray()));
    }

    #[Test]
    public function same_currency_accumulates_billed_value_in_the_source_currency(): void {
        $this->useSalesOrderInUsd(15000);
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $this->seedInvoice(5, 100, [FormStatus::UNPAID], ['currency' => ['code' => 'USD'], 'exchange_rate' => 15200]);
        $this->markBilled(5);

        $this->assertFalse($this->validate([$this->row(5, 100)], $this->usd(15500))->fails());
        $this->assertTrue($this->validate([$this->row(5, 101)], $this->usd(15500))->fails());
    }

    #[Test]
    public function approval_same_currency_with_a_different_exchange_rate_passes_and_a_real_increase_is_rejected(): void {
        $this->useSalesOrderInUsd(15000);
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0, 'rate_change_action' => 'stop']);
        $service = app(SalesInvoiceService::class);

        $ok = $service->create($this->payload(['items' => [$this->row(10, 100)], ...$this->usd(15500)]));
        $this->assertNotNull($service->onApproved($ok->fresh()));

        $over = $service->create($this->payload(['items' => [$this->row(10, 101)], ...$this->usd(15500)]));
        $this->expectException(ValidationException::class);
        $service->onApproved($over->fresh());
    }

    #[Test]
    public function approval_different_currency_still_uses_base_currency(): void {
        $this->useSalesOrderInUsd(15000);
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $service = app(SalesInvoiceService::class);

        $invoice = $service->create($this->payload(['items' => [$this->row(10, 100)], 'currency' => ['code' => 'EUR'], 'exchange_rate' => 17000]));
        $this->expectException(ValidationException::class);
        $service->onApproved($invoice->fresh());
    }

    // --- pajak wajib (B1) -----------------------------------------------------------

    #[Test]
    public function row_without_tax_is_rejected_unless_an_explicit_no_tax_rule_matches(): void {
        $row = $this->row(1, 100);
        unset($row['tax']);

        $this->assertArrayHasKey('items.0.taxes', $this->validate([$row])->errors()->toArray());

        $item = Item::query()->whereHas('variants', fn ($query) => $query->whereKey(DB::table('sales_order_items')->where('id', $this->salesOrderItemId)->value('item_id')))->firstOrFail();
        DefaultTaxRule::query()->create(['module' => 'sales', 'document_type' => 'sales_invoice', 'item_type' => $item->type, 'tax_id' => null, 'priority' => 0]);
        $this->assertFalse($this->validate([$row])->fails());
    }

    #[Test]
    public function no_tax_rule_of_another_document_type_or_a_deleted_tax_rule_keeps_tax_required(): void {
        $item = Item::query()->whereHas('variants', fn ($query) => $query->whereKey(DB::table('sales_order_items')->where('id', $this->salesOrderItemId)->value('item_id')))->firstOrFail();
        $row  = $this->row(1, 100);
        unset($row['tax']);

        DefaultTaxRule::query()->create(['module' => 'sales', 'document_type' => 'sales_order', 'item_type' => $item->type, 'tax_id' => null, 'priority' => 0]);
        $this->assertArrayHasKey('items.0.taxes', $this->validate([$row])->errors()->toArray());

        $deleted = TaxFactory::new()->create();
        DefaultTaxRule::query()->create(['module' => 'sales', 'document_type' => 'sales_invoice', 'item_type' => $item->type, 'tax_id' => $deleted->id, 'priority' => 0]);
        $deleted->delete();
        $this->assertArrayHasKey('items.0.taxes', $this->validate([$row])->errors()->toArray());
    }

    #[Test]
    public function approval_reads_billed_value_with_a_lock_but_save_does_not(): void {
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);
        $service   = app(SalesInvoiceService::class);
        $invoice   = $service->create($this->payload(['items' => [$this->row(1, 100)]]));
        $lockFlags = [];
        $this->partialMock(InvoiceBilledValueResolver::class, function ($mock) use (&$lockFlags): void {
            $mock->shouldReceive('billedValues')->andReturnUsing(function (...$args) use (&$lockFlags): array {
                $lockFlags[] = $args[5] ?? false;

                return [];
            });
        });

        // Hook validasi baru berjalan saat fails() dipanggil.
        $this->validate([$this->row(1, 100)])->fails();
        app(SalesInvoiceService::class)->onApproved($invoice->fresh());

        $this->assertSame([false, true], $lockFlags);
    }

    // --- sewa: tagihan per periode (keputusan pemilik produk 26 Desember 2026) -----------------------------------

    private function makeRentalOrder(): void {
        DB::table('sales_orders')->where('id', $this->salesOrderId)->update(['is_rent' => true]);
        // Barang dikirim 1 Januari dan belum kembali.
        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert(['id' => $permissionId, 'module' => 'inventory', 'name' => 'dn_test', 'model' => 'App\\Models\\Inventory\\DeliveryNote', 'created_at' => now(), 'updated_at' => now()]);
        $deliveryId = (string) Str::ulid();
        DB::table('delivery_notes')->insert(['id' => $deliveryId, 'delivery_date' => '2026-01-01', 'reference_to_id' => $permissionId, 'referenceable_type' => SalesOrder::class, 'referenceable_id' => $this->salesOrderId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('delivery_note_items')->insert(['id' => (string) Str::ulid(), 'delivery_note_id' => $deliveryId, 'referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $this->salesOrderItemId, 'item_id' => DB::table('sales_order_items')->where('id', $this->salesOrderItemId)->value('item_id'), 'valuation_rates' => '[]', 'quantity' => 10, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function period(string $from, string $until, ?int $days = null): SalesInvoice {
        $days ??= max(0, (int) Carbon::parse($from)->diffInDays($until) + 1);

        return app(SalesInvoiceService::class)->create($this->payload(['items' => [$this->row(10, 100, ['rental_billed_from' => $from, 'rental_billed_until' => $until, 'rental_duration_days' => $days])]]));
    }

    private function approve(SalesInvoice $invoice): void {
        app(SalesInvoiceService::class)->onApproved($invoice->fresh());
        // Event penagihan dipalsukan: naikkan billed_quantity seperti listener aslinya.
        DB::table('sales_order_items')->where('id', $this->salesOrderItemId)->increment('billed_quantity', 10);
    }

    private function assertRejected(callable $action, string $key): void {
        try {
            $action();
            $this->fail('Ekspektasi ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertStringStartsWith(explode(':', __("finances/salesInvoice.validation.{$key}"))[0], (string) ($exception->errors()['items'][0] ?? ''));
        }
    }

    #[Test]
    public function a_second_rental_period_passes_the_over_billing_check(): void {
        $this->makeRentalOrder();
        SalesSetting::current()->update(['over_billing_tolerance_percent' => 0]);

        $this->approve($this->period('2026-01-01', '2026-01-31'));
        $second = $this->period('2026-02-01', '2026-02-28');
        $this->approve($second);

        $this->assertContains(FormStatus::UNPAID, (array) $second->fresh()->status);
    }

    /** Tarif bulanan 100: 10 hari = 33,33. Keputusan pemilik produk 27 Desember 2026. */
    #[Test]
    public function rent_rate_change_compares_the_monthly_rate_not_the_billed_amount(): void {
        $this->makeRentalOrder();
        SalesSetting::current()->update(['rate_change_action' => 'stop']);

        $period = ['rental_billed_from' => '2026-01-01', 'rental_billed_until' => '2026-01-10', 'rental_duration_days' => 10];
        $same   = $this->validate([$this->row(10, 33.33, $period)]);
        $this->assertFalse($same->fails(), json_encode($same->errors()->toArray()));
        $this->assertTrue($this->validate([$this->row(10, 40, $period)])->errors()->has('items.0.price'));

        $this->approve(app(SalesInvoiceService::class)->create($this->payload(['items' => [$this->row(10, 33.33, ['rental_billed_from' => '2026-01-01', 'rental_billed_until' => '2026-01-10', 'rental_duration_days' => 10])]])));
    }

    /**
     * Isian awal per segmen (pengiriman dan retur parsial) lolos semua pemeriksaan server, dan periode faktur yang
     * dibatalkan ditawarkan lagi sampai tidak ada sisa (keputusan 27 Desember 2026).
     */
    #[Test]
    public function a_prefilled_rental_row_passes_the_server_checks_and_fills_the_gap(): void {
        $this->makeRentalOrder();
        SalesSetting::current()->update(['rate_change_action' => 'stop', 'over_billing_tolerance_percent' => 0]);
        $first = DB::table('delivery_note_items')->where('referenceable_id', $this->salesOrderItemId)->first();
        DB::table('delivery_note_items')->where('id', $first->id)->update(['quantity' => 6]);
        foreach ([['2026-01-11', 4, null], ['2026-01-20', 2, $first->id]] as [$date, $quantity, $returnOf]) {
            $note = (string) Str::ulid();
            DB::table('delivery_notes')->insert(['id' => $note, 'delivery_date' => $date, 'reference_to_id' => DB::table('delivery_notes')->value('reference_to_id'), 'referenceable_type' => SalesOrder::class, 'referenceable_id' => $this->salesOrderId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('delivery_note_items')->insert(['id' => (string) Str::ulid(), 'delivery_note_id' => $note, 'referenceable_type' => SalesOrderItem::class, 'referenceable_id' => $this->salesOrderItemId, 'item_id' => $first->item_id, 'valuation_rates' => '[]', 'quantity' => $quantity, 'return_against_item_id' => $returnOf, 'created_at' => now(), 'updated_at' => now()]);
        }
        $service = app(RentalDurationService::class);
        $source  = SalesOrderItem::findOrFail($this->salesOrderItemId);
        $bill    = function (string $cutoff) use ($service, $source): SalesInvoice {
            $period  = $service->nextUnbilledPeriod($source, Carbon::parse($cutoff));
            $price   = 100 * $service->billingFactor($source, $period['duration']['segments']);
            $invoice = app(SalesInvoiceService::class)->create($this->payload(['items' => [$this->row(10, $price, [
                'rental_billed_from'   => ($period['from'] ?? Carbon::parse('2026-01-01'))->toDateString(),
                'rental_billed_until'  => $period['until']->toDateString(),
                'rental_duration_days' => $period['days'],
            ])]]));
            $this->approve($invoice);

            return $invoice->fresh(['items']);
        };

        $january = $bill('2026-01-31');
        // 2 unit x 20 hari + 4 unit x 31 hari + 4 unit x 21 hari, tarif bulanan 100 per unit.
        $expected = 2 * $service->calculateAmount(100, 20) + 4 * $service->calculateAmount(100, 31) + 4 * $service->calculateAmount(100, 21);
        $this->assertEqualsWithDelta($expected, (float) $january->items->sum('basic_amount'), 0.01);

        $february = $bill('2026-02-28');
        $bill('2026-03-31');
        DB::table('sales_invoices')->where('id', $february->id)->update(['status' => json_encode([FormStatus::CANCELED->value])]);
        $again = $bill('2026-03-31');
        $this->assertSame(['2026-02-01', '2026-02-28'], [$again->items[0]->rental_billed_from->toDateString(), $again->items[0]->rental_billed_until->toDateString()]);

        $this->travelTo('2026-03-31 12:00:00');
        $this->assertFalse($service->hasUnbilledPeriod(SalesOrder::findOrFail($this->salesOrderId)->load('items')));
    }

    #[Test]
    public function an_overlapping_or_already_billed_rental_period_is_rejected(): void {
        $this->makeRentalOrder();
        // Dua draft disiapkan bersamaan: yang kedua juga menagih Januari.
        $first  = $this->period('2026-01-01', '2026-01-31');
        $second = $this->period('2026-01-01', '2026-02-28');
        $this->approve($first);

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->onApproved($second->fresh()), 'rental_period_billed');
        $this->assertRejected(fn () => app(SalesInvoiceService::class)->submit($second->fresh()), 'rental_period_billed');
        // Cut-off sebelum awal periode: tidak ada yang ditagih.
        $empty = $this->period('2026-03-01', '2026-02-28');
        $this->assertRejected(fn () => app(SalesInvoiceService::class)->onApproved($empty->fresh()), 'rental_period_empty');
    }

    #[Test]
    public function a_day_count_that_does_not_match_the_period_is_rejected(): void {
        $this->makeRentalOrder();
        foreach ([5, 0] as $days) {
            $invoice = $this->period('2026-01-01', '2026-01-31', $days);
            $this->assertRejected(fn () => app(SalesInvoiceService::class)->onApproved($invoice->fresh()), 'rental_days_mismatch');
            $this->assertRejected(fn () => app(SalesInvoiceService::class)->submit($invoice->fresh()), 'rental_days_mismatch');
        }
    }

    #[Test]
    public function a_priced_rental_row_without_an_approved_delivery_is_rejected(): void {
        $this->makeRentalOrder();
        DB::table('delivery_notes')->update(['status' => json_encode([FormStatus::DRAFT->value])]);
        $invoice = $this->period('2026-01-01', '2026-01-31', 0);

        $this->assertRejected(fn () => app(SalesInvoiceService::class)->submit($invoice->fresh()), 'rental_period_empty');
        $this->assertRejected(fn () => app(SalesInvoiceService::class)->onApproved($invoice->fresh()), 'rental_period_empty');
    }

    #[Test]
    public function canceling_a_credit_note_is_guarded_when_the_period_was_billed_again(): void {
        $this->makeRentalOrder();
        $original = $this->period('2026-01-01', '2026-01-31');
        $this->approve($original);
        // Dikredit penuh, lalu periode yang sama ditagih ulang.
        DB::table('sales_invoice_items')->where('sales_invoice_id', $original->id)->update(['returned_quantity' => 10]);
        $this->approve($this->period('2026-01-01', '2026-01-31'));

        $this->assertRejected(fn () => app(RentalDurationService::class)->assertPeriodsFree($original->fresh(), $original->items()->get()), 'rental_period_billed');
    }
}
