<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\Tax;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\Unit;
use App\Models\Model as BaseModel;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\InvoiceRateOverride;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Tax\TaxRuleVersionService;
use Database\Factories\Inventory\ItemVariantFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Kurs ketikan pada Sales Invoice dan Purchase Invoice (Finance Fase 4, tugas lanjutan U-10-2; disetujui pemilik produk 8 Desember 2026;
 * kurs yang persis sama dengan kurs dokumen sumber bukan override): izin `override_exchange_rate` dan alasan, diperiksa di server saat simpan, dengan catatan pelaku yang
 * wajib saat pengajuan dan persetujuan, mengikuti aturan Payment Entry (P1, N-1). Berlaku selagi sakelar pelunasan nyala.
 */
class InvoiceRateOverrideTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const FULL = ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'submit' => true, 'cancel' => true, 'delete' => true, 'amend' => true];

    private Tax $tax;
    private string $customerBranchId;
    private string $itemUnitId;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->withoutVite();
        $this->makeRate('USD', 'IDR', '15600', now()->toDateString());

        $versions  = app(TaxRuleVersionService::class);
        $this->tax = Tax::query()->create(['name' => 'Bebas pajak', 'rate' => 0, 'category' => Tax::CATEGORY_PPN_STANDARD]);
        $versions->activate($versions->createDraft($this->tax, ['effective_from' => '2026-01-01', 'rate' => 0, 'dpp_numerator' => 1, 'dpp_denominator' => 1]));

        $this->customerBranchId = Branch::create([
            'name'            => 'Alamat pelanggan',
            'code'            => 'AP-' . Str::random(4),
            'branchable_type' => Customer::class,
            'branchable_id'   => $this->customerId,
            'is_main_branch'  => true,
        ])->id;
        $item             = ItemVariantFactory::new()->create()->item;
        $unit             = Unit::create(['code' => 'PCS-' . Str::random(4), 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $this->itemUnitId = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true])->id;
    }

    /**
     * @return array<string, array{0: class-string<SalesInvoice|PurchaseInvoice>, 1: string}> kelas faktur dan awalan URL
     */
    public static function invoiceTypes(): array {
        return ['sales invoice' => [SalesInvoice::class, '/salesInvoices'], 'purchase invoice' => [PurchaseInvoice::class, '/purchaseInvoices']];
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(string $class, array $extra = []): array {
        $variant = ItemVariantFactory::new()->create();
        $row     = ['id' => (string) Str::ulid(), 'item' => ['id' => $variant->id], 'taxes' => [['id' => $this->tax->id]], 'quantity' => 1];
        $base    = ['date' => now()->toDateString(), 'currency' => ['code' => 'USD'], 'exchange_rate' => 9000, 'payment_schedules' => []];

        return $class === SalesInvoice::class
            ? [...$base, 'customer' => ['id' => $this->customerId], 'customer_branch' => ['id' => $this->customerBranchId], 'items' => [[...$row, 'unit' => ['id' => $this->itemUnitId], 'price' => 100]], ...$extra]
            : [...$base, 'supplier' => ['id' => $this->supplierId], 'purchase_order' => ['id' => $this->purchaseOrder->id], 'items' => [[...$row, 'unit' => ['id' => $this->itemUnitId], 'rate' => 100]], ...$extra];
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @return array<class-string, array<string, bool>>
     */
    private function permissions(string $class, bool $canOverride): array {
        return [$class => [...self::FULL, 'manage_off_source_items' => true, 'override_exchange_rate' => $canOverride]];
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    private function http(string $class, bool $canOverride, ?User $user = null): static {
        $rows = [];
        foreach ($this->permissions($class, $canOverride) as $model => $actions) {
            $rows[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]];
        }

        $this->flushSession();
        // Izin diperiksa di konstruktor controller; instance-nya disimpan pada Route.
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }

        return $this
            ->withCredentials()
            ->withSession(['permissions' => $rows, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')
            ->actingAs($user ?? $this->user);
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    private function only(string $class): SalesInvoice|PurchaseInvoice {
        return $class::query()->withoutGlobalScopes()->sole();
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    private function message(string $class, string $key): string {
        $file = $class === SalesInvoice::class ? 'salesInvoice' : 'purchaseInvoice';

        return trans("finances/{$file}.validation.{$key}", [], 'en');
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_a_typed_rate_needs_the_permission_and_a_reason(string $class, string $url): void {
        $this->enableSettlement();
        $payload = $this->payload($class);

        $this->http($class, false)->post($url, $payload)->assertSessionHasErrors(['exchange_rate' => $this->message($class, 'override_forbidden')]);
        $this->http($class, true)->post($url, $payload)->assertSessionHasErrors(['exchange_rate_override_reason' => $this->message($class, 'override_reason_required')]);
        $this->assertSame(0, $class::query()->withoutGlobalScopes()->count());

        $this->http($class, true)->post($url, [...$payload, 'exchange_rate_override_reason' => 'Kurs bank'])->assertSessionHasNoErrors();
        $invoice = $this->only($class);
        $this->assertSame(['manual_input', 9000.0, 'Kurs bank', $this->user->id], [
            $invoice->exchange_rate_source, $invoice->exchange_rate, $invoice->exchange_rate_override_reason, $invoice->exchange_rate_override_by_id,
        ]);
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_the_master_rate_needs_no_permission_and_stores_no_trail(string $class, string $url): void {
        $this->enableSettlement();

        $this->http($class, false)->post($url, [...$this->payload($class, ['exchange_rate' => null]), 'exchange_rate_override_reason' => 'diabaikan'])->assertSessionHasNoErrors();

        $invoice = $this->only($class);
        $this->assertSame([15600.0, null, null], [$invoice->exchange_rate, $invoice->exchange_rate_override_reason, $invoice->exchange_rate_override_by_id]);
        $this->assertNotNull($invoice->exchange_rate_id);
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_nothing_changes_while_the_switch_is_off(string $class, string $url): void {
        $this->http($class, false)->post($url, $this->payload($class))->assertSessionHasNoErrors();

        $invoice = $this->only($class);
        $this->assertSame(['manual_input', 9000.0, null, null], [
            $invoice->exchange_rate_source, $invoice->exchange_rate, $invoice->exchange_rate_override_reason, $invoice->exchange_rate_override_by_id,
        ]);
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_the_actor_cannot_be_supplied_and_an_unchanged_override_can_be_saved_again(string $class, string $url): void {
        $this->enableSettlement();
        $colleague = User::factory()->create();
        $colleague->branches()->attach($this->branch->id);
        $payload = [...$this->payload($class), 'exchange_rate_override_reason' => 'Kurs bank'];

        $this->http($class, true)->post($url, [...$payload, 'exchange_rate_override_by_id' => $colleague->id])->assertSessionHasNoErrors();
        $invoice = $this->only($class);
        $this->assertSame($this->user->id, $invoice->exchange_rate_override_by_id);

        // Tanpa izin: override yang tidak berubah boleh disimpan ulang dan pelakunya tetap; mengubah kurs atau alasan ditolak.
        $same = [...$payload, 'items' => $invoice->items->map(fn ($item): array => $this->rowOf($class, $item))->all(), 'exchange_rate_override_by_id' => $colleague->id];
        $this->http($class, false, $colleague)->put("{$url}/{$invoice->id}", $same)->assertSessionHasNoErrors();
        $this->assertSame($this->user->id, $invoice->fresh()->exchange_rate_override_by_id);
        $this->http($class, false, $colleague)->put("{$url}/{$invoice->id}", [...$same, 'exchange_rate' => 8000])
            ->assertSessionHasErrors(['exchange_rate' => $this->message($class, 'override_forbidden')]);
        $this->http($class, false, $colleague)->put("{$url}/{$invoice->id}", [...$same, 'exchange_rate_override_reason' => 'Alasan lain'])
            ->assertSessionHasErrors(['exchange_rate' => $this->message($class, 'override_forbidden')]);
        $this->assertSame([9000.0, 'Kurs bank'], [$invoice->fresh()->exchange_rate, $invoice->fresh()->exchange_rate_override_reason]);
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @return array<string, mixed>
     */
    private function rowOf(string $class, mixed $item): array {
        return [
            'id'                                                => $item->id,
            'item'                                              => ['id' => $item->item_id],
            'unit'                                              => ['id' => $this->itemUnitId],
            'taxes'                                             => [['id' => $this->tax->id]],
            'quantity'                                          => 1,
            ($class === SalesInvoice::class ? 'price' : 'rate') => 100,
        ];
    }

    /**
     * Persetujuan kurs melekat pada transaksinya (N-1): mengganti pihak menggugurkannya.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_changing_the_party_needs_the_rate_to_be_approved_again(string $class, string $url): void {
        $this->enableSettlement();
        $colleague = User::factory()->create();
        $colleague->branches()->attach($this->branch->id);
        $payload = [...$this->payload($class), 'exchange_rate_override_reason' => 'Kurs bank'];
        $this->http($class, true)->post($url, $payload)->assertSessionHasNoErrors();
        $invoice = $this->only($class);
        $same    = [...$payload, 'items' => $invoice->items->map(fn ($item): array => $this->rowOf($class, $item))->all()];

        $other = $class === SalesInvoice::class
            ? ['customer' => ['id' => $this->makeCustomerId()]]
            : ['supplier' => ['id' => $this->makeSupplierId()]];
        if ($class === SalesInvoice::class) {
            $other['customer_branch'] = ['id' => $this->customerBranchId];
        }

        $this->http($class, false, $colleague)->put("{$url}/{$invoice->id}", [...$same, ...$other])
            ->assertSessionHasErrors(['exchange_rate' => $this->message($class, 'override_forbidden')]);
        // Pengguna berizin menyimpannya ulang dan menjadi pelaku baru.
        $this->http($class, true, $colleague)->put("{$url}/{$invoice->id}", [...$same, ...$other])->assertSessionHasNoErrors();
        $this->assertSame($colleague->id, $invoice->fresh()->exchange_rate_override_by_id);
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_a_manual_rate_saved_while_off_cannot_be_submitted_or_approved_once_the_switch_is_on(string $class, string $url): void {
        $this->http($class, false)->post($url, $this->payload($class))->assertSessionHasNoErrors();
        $invoice = $this->only($class);
        $service = $class === SalesInvoice::class ? app(SalesInvoiceService::class) : app(PurchaseInvoiceService::class);

        $this->enableSettlement();
        foreach (['submit', 'onApproved'] as $action) {
            try {
                $service->{$action}($invoice->fresh());
                $this->fail("{$action} seharusnya menolak kurs ketikan tanpa catatan.");
            } catch (ValidationException $e) {
                $this->assertSame($this->message($class, 'override_unrecorded'), $e->errors()['exchange_rate'][0]);
            }
        }
        $this->assertContains(FormStatus::DRAFT, $invoice->fresh()->status);

        // Dengan sakelar mati kembali, persetujuan tidak diperiksa (perilaku lama).
        app(PaymentSettlementSwitch::class)->disable();
        app(InvoiceRateOverride::class)->assertRecorded($invoice->fresh());
        $this->addToAssertionCount(1);
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_the_rate_trail_is_not_copied_by_amend(string $class, string $url): void {
        $this->enableSettlement();
        $this->http($class, true)->post($url, [...$this->payload($class), 'exchange_rate_override_reason' => 'Kurs bank'])->assertSessionHasNoErrors();
        $invoice = $this->only($class);
        $this->assertSame($this->user->id, $invoice->exchange_rate_override_by_id);

        DB::table($invoice->getTable())->where('id', $invoice->id)->update(['status' => json_encode(['canceled'])]);
        Auth::login($this->user);
        $copy = $class::query()->withoutGlobalScopes()->findOrFail($invoice->id)->amend()->fresh();

        $this->assertNotSame($invoice->id, $copy->id);
        $this->assertSame([null, null], [$copy->exchange_rate_override_reason, $copy->exchange_rate_override_by_id]);
        $this->assertSame('Kurs bank', $invoice->fresh()->exchange_rate_override_reason);
    }

    /**
     * Catatan pelaku melekat pada satu transaksi (N-1): pihak, dokumen asal, dan faktur yang diretur. Pengguna tanpa izin
     * hanya mempertahankan catatan bila ketiganya tidak berubah.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_the_recorded_rate_actor_belongs_to_one_transaction(string $class, string $url): void {
        $this->enableSettlement();
        $this->http($class, true)->post($url, [...$this->payload($class), 'exchange_rate_override_reason' => 'Kurs bank'])->assertSessionHasNoErrors();
        $existing = $this->only($class);
        $isSales  = $class === SalesInvoice::class;
        $party    = $isSales ? 'customer_id' : 'supplier_id';
        $order    = $isSales ? 'sales_order_id' : 'purchase_order_id';
        $stored   = $existing->only([$party, $order, 'return_against_id']);
        $rate     = [
            'exchange_rate' => '9000', 'exchange_rate_source' => 'manual_input', 'exchange_rate_date' => $existing->exchange_rate_date,
            'currency_code' => 'USD', 'exchange_rate_override_reason' => 'Kurs bank',
        ];

        $this->http($class, false);
        $overrider = app(InvoiceRateOverride::class);
        $actorFor  = fn (array $change): ?string => $overrider->recordedActor($existing, $class, [...$rate, ...$stored, ...$change]);

        $this->assertSame($this->user->id, $actorFor([]), 'transaksi sama');
        $this->assertNull($actorFor([$party => (string) Str::ulid()]), 'pihak diganti');
        $this->assertNull($actorFor([$order => (string) Str::ulid()]), 'dokumen asal diganti');
        $this->assertNull($actorFor(['return_against_id' => (string) Str::ulid()]), 'faktur yang diretur diganti');
        $this->assertNull($actorFor(['exchange_rate' => '8000']), 'kurs diganti');
    }

    /**
     * Pengguna tanpa izin yang menyimpan ulang draft tetap mengirim alasan tersimpan: form harus menerimanya dari rincian.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_the_detail_page_carries_the_stored_reason_and_the_permission_flag(string $class, string $url): void {
        $this->enableSettlement();
        $this->http($class, true)->post($url, [...$this->payload($class), 'exchange_rate_override_reason' => 'Kurs bank'])->assertSessionHasNoErrors();
        $invoice = $this->only($class);
        $prop    = $class === SalesInvoice::class ? 'salesInvoice' : 'purchaseInvoice';

        $this->http($class, true)->get("{$url}/{$invoice->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where("{$prop}.exchange_rate_override_reason", 'Kurs bank')
            ->where('rateSettings.canOverrideRate', true));
        $this->http($class, false)->get("{$url}/{$invoice->id}")->assertOk()->assertInertia(fn ($page) => $page
            ->where("{$prop}.exchange_rate_override_reason", 'Kurs bank')
            ->where('rateSettings.canOverrideRate', false));
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_the_form_offers_the_reason_field_only_to_permitted_users_while_the_rule_applies(string $class, string $url): void {
        $overrider = app(InvoiceRateOverride::class);

        $this->http($class, true);
        $this->assertSame(['canOverrideRate' => false], $overrider->pageProps($class), 'sakelar mati');

        $this->enableSettlement();
        $this->assertSame(['canOverrideRate' => true], $overrider->pageProps($class));

        $this->http($class, false);
        $this->assertSame(['canOverrideRate' => false], $overrider->pageProps($class));
    }

    // ---- Kurs yang sama persis dengan dokumen sumber bukan override (keputusan 8 Desember 2026) ---------------------

    /**
     * Dokumen sumber (SO/PO) dengan mata uang USD dan kurs 9000 yang dibawa ke faktur.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     * @return array<string, mixed> tambahan payload yang menunjuk dokumen sumber
     */
    private function sourceOrder(string $class, string $currency = 'USD', ?float $rate = 9000): array {
        if ($class === SalesInvoice::class) {
            $order = BaseModel::withoutEvents(fn () => SalesOrder::create(['code' => 'SO-SRC-' . Str::random(4), 'date' => now(), 'created_by_id' => $this->user->id]));
            DB::table('sales_orders')->where('id', $order->id)->update(['currency_code' => $currency, 'exchange_rate' => $rate]);

            return ['sales_order' => ['id' => $order->id]];
        }
        DB::table('purchase_orders')->where('id', $this->purchaseOrder->id)->update(['currency_code' => $currency, 'exchange_rate' => $rate]);

        return ['purchase_order' => ['id' => $this->purchaseOrder->id]];
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_a_rate_equal_to_the_source_order_rate_needs_no_permission_but_a_changed_rate_does(string $class, string $url): void {
        $this->enableSettlement();
        $payload = $this->payload($class, $this->sourceOrder($class));

        // Kurs 9000 sama persis dengan kurs SO/PO: diterima pengguna tanpa izin dan tanpa alasan, tanpa catatan pelaku.
        $this->http($class, false)->post($url, $payload)->assertSessionHasNoErrors();
        $invoice = $this->only($class);
        $this->assertSame(['manual_input', 9000.0, null, null], [$invoice->exchange_rate_source, $invoice->exchange_rate, $invoice->exchange_rate_override_reason, $invoice->exchange_rate_override_by_id]);
        app(InvoiceRateOverride::class)->assertRecorded($invoice);

        // Kurs yang diubah dari sumbernya tetap butuh izin dan alasan.
        $this->http($class, false)->put("{$url}/{$invoice->id}", [...$payload, 'items' => $invoice->items->map(fn ($item): array => $this->rowOf($class, $item))->all(), 'exchange_rate' => 9001])
            ->assertSessionHasErrors(['exchange_rate' => $this->message($class, 'override_forbidden')]);
        $this->assertSame(9000.0, $invoice->fresh()->exchange_rate);
    }

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_a_source_rate_in_another_currency_or_without_a_rate_is_not_inherited(string $class, string $url): void {
        $this->enableSettlement();

        $this->http($class, false)->post($url, $this->payload($class, $this->sourceOrder($class, 'EUR')))->assertSessionHasErrors(['exchange_rate' => $this->message($class, 'override_forbidden')]);
        $this->http($class, false)->post($url, $this->payload($class, $this->sourceOrder($class, 'USD', null)))->assertSessionHasErrors(['exchange_rate' => $this->message($class, 'override_forbidden')]);
        $this->assertSame(0, $class::query()->withoutGlobalScopes()->count());
    }

    /**
     * Retur memakai kurs faktur asal (mata uang yang sama): bukan override. Kurs yang berbeda dari faktur asal tetap kurs
     * ketikan.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_a_return_rate_equal_to_the_original_invoice_rate_is_not_an_override(string $class, string $url): void {
        $this->enableSettlement();
        $original = $class === SalesInvoice::class ? $this->makeUnpaidSalesInvoice(100) : $this->makeUnpaidPurchaseInvoice(100);
        DB::table($original->getTable())->where('id', $original->id)->update(['currency_code' => 'USD', 'exchange_rate' => 9000]);
        $party = $class === SalesInvoice::class ? ['customer_id' => $this->customerId] : ['supplier_id' => $this->supplierId];
        $this->http($class, false);
        $overrider = app(InvoiceRateOverride::class);
        $check     = fn (mixed $rate): ?array => $overrider->check(null, $class, 'USD', now()->toDateString(), $rate, '', [...$party, 'return_against_id' => $original->id]);

        $this->assertNull($check(9000));
        $this->assertNull($check('9000.0'));
        $this->assertSame('exchange_rate', $check(9001)[0] ?? null);
        $this->assertSame('exchange_rate', $overrider->check(null, $class, 'USD', now()->toDateString(), 9000, '', $party)[0] ?? null, 'tanpa faktur asal kurs itu kurs ketikan');
    }

    // ---- Retur terhadap faktur cabang lain ditolak saat simpan (P3) ------------------------------------------------

    /**
     * Pengguna berbatas tidak dapat menunjuk faktur cabang lain sebagai faktur yang diretur, baik saat membuat maupun
     * mengubah draft. Pesan galatnya sama dengan faktur yang tidak ada, dan tidak ada yang tertulis.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    #[DataProvider('invoiceTypes')]
    public function test_a_return_against_an_invoice_of_another_branch_is_refused_on_store_and_update(string $class, string $url): void {
        $own   = Branch::create(['name' => 'Cabang Sendiri', 'code' => 'CS']);
        $other = Branch::create(['name' => 'Cabang Lain', 'code' => 'CL']);
        $user  = User::factory()->create();
        $user->branches()->attach($own->id);
        $user->forceFill(['default_branch_id' => $own->id])->save();
        $make    = fn (Branch $branch) => tap($class === SalesInvoice::class ? $this->makeUnpaidSalesInvoice(100) : $this->makeUnpaidPurchaseInvoice(100), fn ($invoice) => DB::table($invoice->getTable())->where('id', $invoice->id)->update(['branch_id' => $branch->id]));
        $mine    = $make($own);
        $foreign = $make($other);
        $before  = $class::query()->withoutGlobalScopes()->count();
        $errorOf = fn (string $id): array => $this->http($class, true, $user)->post($url, $this->payload($class, ['return_against' => ['id' => $id]]))->assertSessionHasErrors('return_against.id')->baseResponse->getSession()->get('errors')->get('return_against.id');

        $missing = $errorOf((string) Str::ulid());
        $this->assertSame($missing, $errorOf($foreign->id), 'faktur cabang lain dan faktur yang tidak ada dijawab sama');
        $this->assertSame($before, $class::query()->withoutGlobalScopes()->count());

        // Faktur cabang sendiri tidak ditolak oleh batas cabang (galat lain, mis. aturan retur, boleh muncul).
        $this->http($class, true, $user)->post($url, $this->payload($class, ['return_against' => ['id' => $mine->id]]));
        $this->assertNotSame($missing, session('errors')?->get('return_against.id'));

        // Mengubah draft cabang sendiri agar menunjuk faktur cabang lain juga ditolak.
        $this->http($class, true, $user)->post($url, $this->payload($class))->assertSessionHasNoErrors();
        $draft = $class::query()->withoutGlobalScopes()->whereNull('return_against_id')->where('branch_id', $own->id)->latest('created_at')->firstOrFail();
        $this->http($class, true, $user)->put("{$url}/{$draft->id}", [...$this->payload($class), 'items' => $draft->items->map(fn ($item): array => $this->rowOf($class, $item))->all(), 'return_against' => ['id' => $foreign->id]])
            ->assertSessionHasErrors('return_against.id');
        $this->assertNull($draft->fresh()->return_against_id);
    }
}
