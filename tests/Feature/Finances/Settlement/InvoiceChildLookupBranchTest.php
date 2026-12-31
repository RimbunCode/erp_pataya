<?php

namespace Tests\Feature\Finances\Settlement;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Core\Branch;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Model as BaseModel;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Sales\SalesOrder;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\RolePermission;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Seeders\AdministratorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Tugas lanjutan "kebocoran data lewat dropdown/id" (bagian A, 10 Desember 2026): baris anak faktur dan jadwal pembayaran
 * pada endpoint lookup umum hanya keluar untuk pengguna yang boleh membaca dokumen induknya (izin `select` induk dan batas
 * cabang). Pemanggil sah (form retur, form pembayaran, pemilih baris faktur) tetap berfungsi.
 */
class InvoiceChildLookupBranchTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const SELECT = ['select' => true, 'read' => true];

    private Branch $branchA;
    private Branch $branchB;
    private User $limited;
    private SalesInvoice $salesA;
    private SalesInvoice $salesB;
    private PurchaseInvoice $purchaseA;
    private PurchaseInvoice $purchaseB;
    private SalesOrder $salesOrderA;
    private SalesOrder $salesOrderB;
    private PurchaseOrder $purchaseOrderA;
    private PurchaseOrder $purchaseOrderB;

    /** @var array<string, string> id baris anak per kunci (`salesA`, `salesB`, ...) */
    private array $salesItem = [];

    private array $purchaseItem = [];
    private array $schedule     = [];

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        SalesOrder::initPermissions();

        $this->branchA = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);

        $this->limited = User::factory()->create();
        $this->limited->branches()->attach($this->branchA->id);
        $this->limited->forceFill(['default_branch_id' => $this->branchA->id])->save();
        BranchScopeCache::forget();

        $this->salesA    = $this->inBranch($this->makeUnpaidSalesInvoice(100), $this->branchA);
        $this->salesB    = $this->inBranch($this->makeUnpaidSalesInvoice(200), $this->branchB);
        $this->purchaseA = $this->inBranch($this->makeUnpaidPurchaseInvoice(100), $this->branchA);
        $this->purchaseB = $this->inBranch($this->makeUnpaidPurchaseInvoice(200), $this->branchB);

        foreach (['A' => $this->salesA, 'B' => $this->salesB] as $key => $invoice) {
            $this->salesItem[$key] = SalesInvoiceItem::factory()->create(['sales_invoice_id' => $invoice->id, 'quantity' => 1, 'price' => 100])->id;
        }
        foreach (['A' => $this->purchaseA, 'B' => $this->purchaseB] as $key => $invoice) {
            $this->purchaseItem[$key] = $this->makePurchaseItem($invoice);
        }

        $this->salesOrderA    = $this->makeSalesOrder($this->branchA, 'SO-A');
        $this->salesOrderB    = $this->makeSalesOrder($this->branchB, 'SO-B');
        $this->purchaseOrderA = $this->makePurchaseOrder($this->branchA, 'PO-A');
        $this->purchaseOrderB = $this->makePurchaseOrder($this->branchB, 'PO-B');

        foreach (['salesA' => $this->salesA, 'salesB' => $this->salesB, 'purchaseA' => $this->purchaseA, 'purchaseB' => $this->purchaseB,
            'salesOrderA'  => $this->salesOrderA, 'salesOrderB' => $this->salesOrderB, 'purchaseOrderA' => $this->purchaseOrderA, 'purchaseOrderB' => $this->purchaseOrderB] as $key => $parent) {
            $this->schedule[$key] = $this->scheduleFor($parent);
        }
    }

    private function inBranch(SalesInvoice|PurchaseInvoice $document, Branch $branch): SalesInvoice|PurchaseInvoice {
        DB::table($document->getTable())->where('id', $document->id)->update(['branch_id' => $branch->id]);

        return $document->fresh();
    }

    private function makePurchaseItem(PurchaseInvoice $invoice): string {
        return PurchaseInvoiceItem::create([
            'purchase_invoice_id' => $invoice->id,
            // Item aset tetap: pemilih form Asset (`model` tanpa pencarian) hanya menampilkan baris jenis ini.
            'item_id'  => ItemVariant::factory()->create(['item_id' => Item::factory()->create(['is_fixed_asset' => true, 'is_stock_item' => false])->id])->id,
            'quantity' => 1,
            'rate'     => 100,
            'tax_rate' => 0,
        ])->id;
    }

    private function makeSalesOrder(Branch $branch, string $code): SalesOrder {
        return BaseModel::withoutEvents(fn () => SalesOrder::create(['code' => $code, 'date' => now(), 'branch_id' => $branch->id, 'created_by_id' => $this->user->id]));
    }

    private function makePurchaseOrder(Branch $branch, string $code): PurchaseOrder {
        return BaseModel::withoutEvents(fn () => PurchaseOrder::create(['code' => $code, 'date' => now(), 'branch_id' => $branch->id, 'created_by_id' => $this->user->id]));
    }

    private function scheduleFor(SalesInvoice|PurchaseInvoice|SalesOrder|PurchaseOrder $parent): string {
        $existing = PaymentSchedule::query()->where('payment_scheduleable_type', $parent::class)->where('payment_scheduleable_id', $parent->id)->value('id');
        if ($existing !== null) {
            return $existing;
        }

        return PaymentSchedule::create([
            'payment_scheduleable_type' => $parent::class,
            'payment_scheduleable_id'   => $parent->id,
            'invoice_portion'           => 100,
            'payment_amount'            => 50,
            'paid_amount'               => 0,
            'for_internal'              => false,
            'due_date'                  => now()->addDays(10),
        ])->id;
    }

    /**
     * @param  array<class-string, array<string, bool>>  $grants
     * @param  list<class-string>  $onlyCreator  model yang izinnya hanya atas data buatan sendiri
     */
    private function http(User $user, ?string $currentBranch, array $grants, array $onlyCreator = []): static {
        $rows = [];
        foreach ($grants as $model => $actions) {
            $rows[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => \in_array($model, $onlyCreator, true), 'permissions' => $actions]]];
        }

        $this->flushSession();
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        BranchScopeCache::forget();

        return $this
            ->withCredentials()
            ->withSession(['permissions' => $rows, 'permissions_version' => '0|0|0|0', 'currentBranch' => $currentBranch])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($user);
    }

    /** @return array<class-string, array<string, bool>> */
    private function everything(): array {
        return [
            SalesInvoice::class  => self::SELECT, PurchaseInvoice::class => self::SELECT, SalesOrder::class => self::SELECT,
            PurchaseOrder::class => self::SELECT, PaymentSchedule::class => self::SELECT,
        ];
    }

    /**
     * @return array<string, array{0: class-string, 1: string}> model dan nama properti id baris anak
     */
    public static function childModels(): array {
        return [
            'sales invoice item'    => [SalesInvoiceItem::class, 'salesItem'],
            'purchase invoice item' => [PurchaseInvoiceItem::class, 'purchaseItem'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function lookupRoutes(): array {
        return ['model.datatable' => ['model.datatable', 'data.data'], 'model.selectData' => ['model.selectData', 'data.data'], 'model' => ['model', 'data']];
    }

    /**
     * @return array<string, array{0: class-string, 1: string, 2: string, 3: string}>
     */
    public static function childRoutes(): array {
        $cases = [];
        foreach (self::childModels() as $name => [$model, $property]) {
            foreach (self::lookupRoutes() as $routeName => [$route, $path]) {
                $cases["{$name} via {$routeName}"] = [$model, $property, $route, $path];
            }
        }

        return $cases;
    }

    /**
     * Rute untuk pengguna berbatas cabang. Pemilih baris Purchase Invoice lewat `model` tanpa pencarian (form Asset) memuat
     * syarat "belum jadi aset" yang membaca tabel aset, dan tabel itu tidak punya kolom cabang; selagi pengguna berbatas
     * memilih cabang, query itu gagal. Itu sudah terjadi sebelum perubahan ini dan dicatat pada laporan, jadi kasusnya
     * dikecualikan di sini dan diuji lewat pengguna cabang utama.
     *
     * @return array<string, array{0: class-string, 1: string, 2: string, 3: string}>
     */
    public static function restrictedChildRoutes(): array {
        return array_diff_key(self::childRoutes(), ['purchase invoice item via model' => true]);
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('restrictedChildRoutes')]
    public function test_invoice_child_rows_follow_the_branch_of_their_invoice(string $model, string $property, string $route, string $path): void {
        $ids = array_column($this->http($this->limited, $this->branchA->id, $this->everything())->postJson(route($route), ['model' => $model])->assertOk()->json($path), 'id');

        $this->assertContains($this->{$property}['A'], $ids);
        $this->assertNotContains($this->{$property}['B'], $ids);
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('restrictedChildRoutes')]
    public function test_invoice_child_rows_of_a_user_without_chosen_branch_are_empty_like_the_listing(string $model, string $property, string $route, string $path): void {
        // Aturan listing gagal-tertutup (SEC-5): tanpa cabang terpilih pengguna berbatas tidak mendapat baris apa pun, baik
        // milik cabangnya sendiri maupun cabang lain. Ini berbeda dari daftar status posting GL (bagian C), yang memakai
        // cabang bawaan lewat `FinanceBranchAccess`; perbedaannya dicatat di decision log.
        $ids = array_column($this->http($this->limited, null, $this->everything())->postJson(route($route), ['model' => $model])->assertOk()->json($path), 'id');

        $this->assertSame([], $ids);
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('childRoutes')]
    public function test_main_branch_user_reads_child_rows_of_every_branch(string $model, string $property, string $route, string $path): void {
        $ids = array_column($this->http($this->user, $this->branch->id, $this->everything())->postJson(route($route), ['model' => $model])->assertOk()->json($path), 'id');

        $this->assertContains($this->{$property}['A'], $ids);
        $this->assertContains($this->{$property}['B'], $ids);
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('childModels')]
    public function test_a_child_row_of_another_branch_cannot_be_read_by_id(string $model, string $property): void {
        $own = $this->http($this->limited, $this->branchA->id, $this->everything())->postJson(route('model'), ['model' => $model, 'id' => $this->{$property}['A']])->assertOk();
        $this->assertSame($this->{$property}['A'], $own->json('id'));

        $other = $this->http($this->limited, $this->branchA->id, $this->everything())->postJson(route('model'), ['model' => $model, 'id' => $this->{$property}['B']])->assertOk();
        $this->assertNull($other->json('id'));
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('childRoutes')]
    public function test_invoice_child_rows_need_select_on_the_invoice(string $model, string $property, string $route): void {
        // Izin atas jadwal pembayaran atau dokumen lain tidak menggantikan izin atas faktur induknya.
        $grants = [PaymentSchedule::class => self::SELECT, SalesOrder::class => self::SELECT, PurchaseOrder::class => self::SELECT];
        $parent = $model === SalesInvoiceItem::class ? PurchaseInvoice::class : SalesInvoice::class;

        $this->http($this->user, $this->branch->id, [...$grants, $parent => self::SELECT])->postJson(route($route), ['model' => $model])->assertForbidden();
        $this->http($this->user, $this->branch->id, [])->postJson(route($route), ['model' => $model])->assertForbidden();
    }

    public function test_a_child_row_cannot_be_read_by_id_without_select_on_the_invoice(): void {
        $this->http($this->user, $this->branch->id, [PaymentSchedule::class => self::SELECT])
            ->postJson(route('model'), ['model' => SalesInvoiceItem::class, 'id' => $this->salesItem['A']])->assertForbidden();
    }

    /**
     * Relasi `items` yang diminta lewat faktur (form retur) mengikuti izin dan batas cabang yang sama.
     */
    public function test_the_return_form_still_reads_items_of_an_own_branch_invoice_through_the_invoice_lookup(): void {
        $response = $this->http($this->limited, $this->branchA->id, $this->everything())
            ->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $this->salesA->id, 'with' => ['items']])->assertOk();

        $this->assertSame([$this->salesItem['A']], array_column($response->json('items'), 'id'));

        $other = $this->http($this->limited, $this->branchA->id, $this->everything())
            ->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $this->salesB->id, 'with' => ['items']])->assertOk();
        $this->assertNull($other->json('id'));
    }

    public function test_the_purchase_return_form_reads_items_through_the_invoice_lookup(): void {
        $response = $this->http($this->limited, $this->branchA->id, [PurchaseInvoice::class => self::SELECT])
            ->postJson(route('model'), ['model' => PurchaseInvoice::class, 'with' => ['items']])->assertOk();

        $rows = $response->json('data');
        $this->assertSame([$this->purchaseA->id], array_column($rows, 'id'));
        $this->assertSame([$this->purchaseItem['A']], array_column($rows[0]['items'], 'id'));
    }

    public function test_the_item_picker_for_assets_keeps_working_for_an_authorised_user(): void {
        $payload = ['model' => PurchaseInvoiceItem::class, 'with' => ['item']];

        $rows = $this->http($this->user, $this->branch->id, $this->everything())->postJson(route('model'), $payload)->assertOk()->json('data');

        $this->assertEqualsCanonicalizing(array_values($this->purchaseItem), array_column($rows, 'id'));
    }

    // ---- Jadwal pembayaran ----------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function scheduleParents(): array {
        return [
            'sales invoice'  => ['salesA', 'salesB'],
            'purchase inv'   => ['purchaseA', 'purchaseB'],
            'sales order'    => ['salesOrderA', 'salesOrderB'],
            'purchase order' => ['purchaseOrderA', 'purchaseOrderB'],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function scheduleCases(): array {
        $cases = [];
        foreach (self::scheduleParents() as $name => [$own, $other]) {
            foreach (self::lookupRoutes() as $routeName => [$route, $path]) {
                $cases["{$name} via {$routeName}"] = [$own, $other, $route, $path];
            }
        }

        return $cases;
    }

    #[DataProvider('scheduleCases')]
    public function test_payment_schedules_follow_the_branch_of_their_document(string $own, string $other, string $route, string $path): void {
        $ids = array_column($this->http($this->limited, $this->branchA->id, $this->everything())->postJson(route($route), ['model' => PaymentSchedule::class])->assertOk()->json($path), 'id');

        $this->assertContains($this->schedule[$own], $ids);
        $this->assertNotContains($this->schedule[$other], $ids);
    }

    #[DataProvider('scheduleCases')]
    public function test_main_branch_user_reads_payment_schedules_of_every_branch(string $own, string $other, string $route, string $path): void {
        $ids = array_column($this->http($this->user, $this->branch->id, $this->everything())->postJson(route($route), ['model' => PaymentSchedule::class])->assertOk()->json($path), 'id');

        $this->assertContains($this->schedule[$own], $ids);
        $this->assertContains($this->schedule[$other], $ids);
    }

    public function test_a_payment_schedule_of_another_branch_cannot_be_read_by_id(): void {
        $own = $this->http($this->limited, $this->branchA->id, $this->everything())->postJson(route('model'), ['model' => PaymentSchedule::class, 'id' => $this->schedule['salesA']])->assertOk();
        $this->assertSame($this->schedule['salesA'], $own->json('id'));

        $other = $this->http($this->limited, $this->branchA->id, $this->everything())->postJson(route('model'), ['model' => PaymentSchedule::class, 'id' => $this->schedule['salesB']])->assertOk();
        $this->assertNull($other->json('id'));
    }

    public function test_payment_schedules_need_select_on_one_of_their_document_types(): void {
        foreach (['model', 'model.selectData', 'model.datatable'] as $route) {
            $this->http($this->user, $this->branch->id, [PaymentSchedule::class => self::SELECT])->postJson(route($route), ['model' => PaymentSchedule::class])->assertForbidden();
        }
    }

    public function test_payment_schedules_are_limited_to_the_document_types_the_user_may_select(): void {
        $ids = array_column(
            $this->http($this->user, $this->branch->id, [SalesInvoice::class => self::SELECT])->postJson(route('model'), ['model' => PaymentSchedule::class])->assertOk()->json('data'),
            'id',
        );

        $this->assertContains($this->schedule['salesA'], $ids);
        $this->assertContains($this->schedule['salesB'], $ids);
        $this->assertNotContains($this->schedule['purchaseA'], $ids);
        $this->assertNotContains($this->schedule['salesOrderA'], $ids);
        $this->assertNotContains($this->schedule['purchaseOrderA'], $ids);
    }

    /**
     * Form pembayaran memuat jadwal lewat faktur (`with paymentSchedules`): tetap berfungsi bagi pengguna yang berhak.
     */
    public function test_the_payment_form_still_reads_schedules_through_the_invoice_lookup(): void {
        $response = $this->http($this->limited, $this->branchA->id, $this->everything())
            ->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $this->salesA->id, 'with' => ['paymentSchedules']])->assertOk();

        $this->assertContains($this->schedule['salesA'], array_column($response->json('payment_schedules'), 'id'));
    }

    public function test_schedules_requested_through_an_invoice_without_select_on_it_are_not_returned(): void {
        // Izin hanya atas dokumen lain. Diubah 11 Desember 2026 (butir E(3), pemilik produk "Wajibkan izin select"): faktur
        // sendiri kini juga dijaga izin lookup, jadi permintaan langsung atas faktur tanpa izin dijawab 403 (sebelumnya 200
        // dengan jadwal kosong). Pengetatan; jadwal faktur tanpa izin tetap tidak keluar lewat pemilih jadwal.
        $grants = [SalesInvoice::class => self::SELECT, PaymentSchedule::class => self::SELECT];
        $this->http($this->user, $this->branch->id, $grants)
            ->postJson(route('model'), ['model' => PurchaseInvoice::class, 'id' => $this->purchaseA->id, 'with' => ['paymentSchedules']])->assertForbidden();

        $ids = array_column($this->http($this->user, $this->branch->id, $grants)->postJson(route('model'), ['model' => PaymentSchedule::class])->assertOk()->json('data'), 'id');
        $this->assertContains($this->schedule['salesA'], $ids);
        $this->assertNotContains($this->schedule['purchaseA'], $ids);
    }

    // ---- Biaya query ----------------------------------------------------------------------------------------------

    /**
     * Jumlah seluruh query permintaan: selisihnya terhadap pengguna cabang utama (tanpa penyaring induk) tidak boleh
     * bertambah ketika baris bertambah. Pemuatan relasi per baris yang sudah ada sebelum perubahan ini sama untuk kedua
     * pengguna, sehingga tidak ikut dihitung sebagai selisih.
     */
    public function test_the_child_scope_does_not_add_a_query_per_row(): void {
        $total = function (User $user, string $branchId): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->http($user, $branchId, $this->everything())->postJson(route('model'), ['model' => SalesInvoiceItem::class])->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $overhead = fn (): int => $total($this->limited, $this->branchA->id) - $total($this->user, $this->branch->id);

        // Pemanasan: query sekali per proses (skema, pengaturan awal) tidak boleh masuk hitungan.
        $overhead();
        $baseline = $overhead();
        $this->assertGreaterThan(0, $baseline);
        foreach (range(1, 5) as $unused) {
            SalesInvoiceItem::factory()->create(['sales_invoice_id' => $this->salesA->id, 'quantity' => 1, 'price' => 10]);
        }

        $this->assertSame($baseline, $overhead());
    }

    // ---- Izin hanya atas data buatan sendiri (M-1, keputusan 10 Desember 2026) ---------------------------------------------

    /**
     * Izin `select` atas induk yang hanya mencakup data buatan sendiri tidak cukup untuk baris anak: baris anak tidak bisa
     * dibatasi pada pembuat induknya, jadi ditolak seperti model terbatas lain.
     *
     * @param  class-string  $model
     */
    #[DataProvider('onlyCreatorChildRoutes')]
    public function test_child_rows_are_rejected_for_an_only_creator_select_on_the_parent(string $model, string $route): void {
        $this->http($this->user, $this->branch->id, $this->everything(), array_keys($this->everything()))
            ->postJson(route($route), ['model' => $model])->assertForbidden();
    }

    /**
     * @return array<string, array{0: class-string, 1: string}>
     */
    public static function onlyCreatorChildRoutes(): array {
        $cases = [];
        foreach ([SalesInvoiceItem::class, PurchaseInvoiceItem::class, PaymentSchedule::class] as $model) {
            foreach (['model', 'model.selectData', 'model.datatable'] as $route) {
                $cases[class_basename($model) . " via {$route}"] = [$model, $route];
            }
        }

        return $cases;
    }

    /** Form faktur menyalin termin SO/PO: izin "hanya data sendiri" berlaku untuk pesanan buatannya sendiri saja. */
    public function test_an_only_creator_gets_the_terms_of_their_own_order_only(): void {
        $own     = $this->makeSalesOrder($this->branchA, 'SO-OWN');
        $foreign = $this->makeSalesOrder($this->branchB, 'SO-FOREIGN');
        DB::table('sales_orders')->whereIn('id', [$own->id, $foreign->id])->update(['created_by_id' => $this->limited->id]);
        $terms = fn (SalesInvoice|SalesOrder $parent): array => array_column(
            $this->http($this->limited, $this->branchA->id, $this->everything(), array_keys($this->everything()))
                ->postJson(route('model'), ['model' => PaymentSchedule::class, 'filters' => ['payment_scheduleable_id' => $parent->id]])
                ->assertOk()->json('data'),
            'id',
        );
        $mine = $this->scheduleFor($own);
        $this->scheduleFor($foreign);

        $this->assertSame([$mine], $terms($own));
        $this->assertSame([], $terms($this->salesOrderA), 'pesanan buatan orang lain');
        $this->assertSame([], $terms($foreign), 'pesanan sendiri di cabang lain');
        $this->assertSame([], $terms($this->salesA), 'faktur');
    }

    public function test_children_reached_through_an_invoice_are_empty_for_an_only_creator_select_on_it(): void {
        $response = $this->http($this->user, $this->branch->id, $this->everything(), [SalesInvoice::class])
            ->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $this->salesA->id, 'with' => ['items', 'paymentSchedules']])->assertOk();

        $this->assertSame([], $response->json('items') ?? []);
        $this->assertSame([], $response->json('payment_schedules') ?? []);
    }

    public function test_a_full_select_on_the_parent_still_returns_the_children(): void {
        $response = $this->http($this->user, $this->branch->id, $this->everything())
            ->postJson(route('model'), ['model' => SalesInvoice::class, 'id' => $this->salesA->id, 'with' => ['items', 'paymentSchedules']])->assertOk();

        $this->assertNotEmpty($response->json('items'));
        $this->assertNotEmpty($response->json('payment_schedules'));
    }

    // ---- Peran Finance Officer bawaan (I-1, keputusan 10 Desember 2026) -------------------------------------------------

    /**
     * Peran bawaan hasil seeder: pengguna cabang utama dengan peran itu dan izin yang sama persis seperti saat login.
     */
    private function asFinanceOfficer(): static {
        PurchaseOrder::initPermissions();
        $this->branch->forceFill(['is_main_branch' => true])->save();
        $this->seed(AdministratorSeeder::class);

        $officer = User::factory()->create();
        $officer->roles()->sync([Role::where('name', 'Finance Officer')->firstOrFail()->id]);
        $officer->branches()->attach($this->branch->id);
        $officer->forceFill(['default_branch_id' => $this->branch->id])->save();

        $this->flushSession();
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        BranchScopeCache::forget();

        return $this->withCredentials()
            ->withSession(['permissions' => AppMiddleware::resolvePermissionsFor($officer->id), 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->withCookie('lang', 'en')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->actingAs($officer);
    }

    public function test_the_default_finance_officer_role_may_select_sales_and_purchase_orders_only(): void {
        PurchaseOrder::initPermissions();
        $this->branch->forceFill(['is_main_branch' => true])->save();
        $this->seed(AdministratorSeeder::class);

        foreach ([SalesOrder::class, PurchaseOrder::class] as $model) {
            $grant = RolePermission::where('role_id', Role::where('name', 'Finance Officer')->firstOrFail()->id)
                ->where('permission_id', Permission::where('model', $model)->firstOrFail()->id)->firstOrFail()->permissions;

            $this->assertTrue($grant['select'], "Finance Officer harus memegang select pada {$model}.");
            $this->assertSame(['select'], array_keys(array_filter($grant)), "Finance Officer hanya boleh select pada {$model}.");
        }
    }

    public function test_the_default_finance_officer_gets_the_payment_schedules_of_a_sales_order_and_a_purchase_order(): void {
        // Relasi `paymentSchedules` pada SO/PO bukan kolom lookup, jadi `with` pada pengambilan satu record tidak
        // mengembalikannya (E1, sama dengan jalur daftar); jadwalnya dibaca lewat lookup `PaymentSchedule` sendiri.
        $ids = array_column(
            $this->asFinanceOfficer()->postJson(route('model'), ['model' => PaymentSchedule::class])->assertOk()->json('data'),
            'id',
        );

        $this->assertContains($this->schedule['salesOrderA'], $ids);
        $this->assertContains($this->schedule['purchaseOrderA'], $ids);
    }

    /**
     * Jalur nyata jadwal SO/PO ke faktur (butir I-1): halaman "buat faktur dari SO/PO" menyalin jadwal di server, dan
     * jadwal itu hanya terbaca oleh peran yang boleh `select` induknya. Finance Officer bawaan mendapat jadwalnya.
     */
    public function test_the_default_finance_officer_gets_the_schedules_copied_into_an_invoice_created_from_an_order(): void {
        // SQLite tidak punya `json_overlaps` (MySQL punya), yang dipakai halaman buat faktur untuk mencari draf yang ada.
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', fn (?string $a, ?string $b): int => array_intersect((array) json_decode($a ?? '[]', true), (array) json_decode($b ?? '[]', true)) === [] ? 0 : 1);
        $officer = $this->asFinanceOfficer();
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];

        $sales    = $officer->get(route('salesInvoices.create', ['ref' => "salesOrder/{$this->salesOrderA->id}"]), $headers)->assertOk();
        $purchase = $officer->get(route('purchaseInvoices.create', ['ref' => "purchaseOrder/{$this->purchaseOrderA->id}"]), $headers)->assertOk();

        $this->assertCount(1, $sales->json('props.defaultData.payment_schedules'));
        $this->assertCount(1, $purchase->json('props.defaultData.payment_schedules'));
    }

    /**
     * Pengambilan satu record dengan `id` hanya mengembalikan relasi yang dikenal kolom model (E1): `paymentSchedules`
     * pada SO/PO bukan kolom lookup, jadi tidak ikut walau diminta lewat `with` (sama dengan jalur daftar).
     */
    public function test_a_by_id_lookup_drops_a_relation_that_is_not_a_lookup_column(): void {
        $response = $this->asFinanceOfficer()->postJson(route('model'), ['model' => SalesOrder::class, 'id' => $this->salesOrderA->id, 'with' => ['paymentSchedules']])->assertOk();

        $this->assertArrayNotHasKey('payment_schedules', $response->json());
    }

    /**
     * Proses di luar endpoint lookup (posting, pelunasan, pembatalan) membaca baris anak tanpa batas ini.
     */
    public function test_reads_outside_the_lookup_endpoints_are_not_limited(): void {
        $this->actingAs($this->limited);
        session(['currentBranch' => $this->branchA->id]);

        $this->assertSame(2, SalesInvoiceItem::query()->whereIn('id', array_values($this->salesItem))->count());
        $this->assertNotNull(PaymentSchedule::query()->find($this->schedule['salesB']));
    }
}
