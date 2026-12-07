<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Core\Branch;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
 * Batas cabang dokumen finance (Finance Fase 4, tugas lanjutan P3; keputusan pemilik produk 4 dan 5 Desember 2026, UI-1):
 * Sales Invoice, Purchase Invoice, dan Payment Entry hanya terbaca dan teraksi oleh pengguna yang memiliki cabang
 * dokumennya; pengguna cabang utama tetap melihat semua. Dokumen cabang lain dijawab 404 seperti dokumen yang tidak ada.
 */
class FinanceBranchLimitsTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    private const FULL = ['select' => true, 'read' => true, 'create' => true, 'write' => true, 'submit' => true, 'cancel' => true, 'delete' => true, 'amend' => true, 'print' => true, 'export' => true];

    private Branch $branchA;
    private Branch $branchB;
    private User $limited;
    private SalesInvoice $salesA;
    private SalesInvoice $salesB;
    private PurchaseInvoice $purchaseA;
    private PurchaseInvoice $purchaseB;
    private PaymentEntry $paymentA;
    private PaymentEntry $paymentB;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        Asset::initPermissions();
        $this->withoutVite();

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
        $this->paymentA  = $this->inBranch($this->receipt($this->salesA, 10), $this->branchA);
        $this->paymentB  = $this->inBranch($this->receipt($this->salesB, 10), $this->branchB);
        // Daftar Payment Entry menampilkan draft milik pembuatnya atau yang sudah diajukan; yang diuji di sini batas cabang.
        DB::table('payment_entries')->update(['submitted_at' => now()]);
    }

    /**
     * @template T of SalesInvoice|PurchaseInvoice|PaymentEntry
     *
     * @param  T  $document
     * @return T
     */
    private function inBranch(SalesInvoice|PurchaseInvoice|PaymentEntry $document, Branch $branch): SalesInvoice|PurchaseInvoice|PaymentEntry {
        DB::table($document->getTable())->where('id', $document->id)->update(['branch_id' => $branch->id]);

        return $document->fresh();
    }

    /** @return array<class-string, array<string, bool>> */
    private function allPermissions(): array {
        return [SalesInvoice::class => self::FULL, PurchaseInvoice::class => self::FULL, PaymentEntry::class => self::FULL, PaymentSchedule::class => self::FULL];
    }

    /**
     * Pengguna berbatas memilih cabang A di sesi (kasus biasa), atau tanpa pilihan sesi (nilai basi) sehingga cabang
     * bawaannya yang dipakai.
     */
    private function http(User $user, ?string $currentBranch): static {
        $rows = [];
        foreach ($this->allPermissions() as $model => $actions) {
            $rows[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]];
        }

        $this->flushSession();
        // Izin dan batas cabang diperiksa di konstruktor controller; instance-nya disimpan pada Route.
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

    /**
     * @return array<string, array{0: ?string}> pilihan cabang di sesi: cabang sendiri, atau kosong (cabang bawaan dipakai)
     */
    public static function sessionChoices(): array {
        return ['cabang sendiri dipilih' => ['own'], 'belum memilih cabang' => [null]];
    }

    private function choice(?string $choice): ?string {
        return $choice === 'own' ? $this->branchA->id : null;
    }

    // ---- Daftar dan lookup ------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: class-string, 1: string, 2: string}>
     */
    public static function listedModels(): array {
        return [
            'sales invoice'    => [SalesInvoice::class, 'salesA', 'salesB'],
            'purchase invoice' => [PurchaseInvoice::class, 'purchaseA', 'purchaseB'],
            'payment entry'    => [PaymentEntry::class, 'paymentA', 'paymentB'],
        ];
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('listedModels')]
    public function test_lookup_lists_only_documents_of_the_branches_the_user_owns(string $model, string $own, string $other): void {
        foreach (['model.datatable' => 'data.data', 'model.selectData' => 'data.data', 'model' => 'data'] as $route => $path) {
            $ids = array_column($this->http($this->limited, $this->branchA->id)->postJson(route($route), ['model' => $model])->assertOk()->json($path), 'id');

            $this->assertContains($this->{$own}->id, $ids, $route);
            $this->assertNotContains($this->{$other}->id, $ids, $route);
        }
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('listedModels')]
    public function test_lookup_for_a_user_without_chosen_branch_still_lists_only_owned_branches(string $model, string $own, string $other): void {
        $ids = array_column($this->http($this->limited, null)->postJson(route('model.datatable'), ['model' => $model])->assertOk()->json('data.data'), 'id');

        $this->assertNotContains($this->{$other}->id, $ids);
    }

    /**
     * @param  class-string  $model
     */
    #[DataProvider('listedModels')]
    public function test_main_branch_user_lists_documents_of_every_branch(string $model, string $own, string $other): void {
        $ids = array_column($this->http($this->user, $this->branch->id)->postJson(route('model.datatable'), ['model' => $model])->assertOk()->json('data.data'), 'id');

        $this->assertContains($this->{$own}->id, $ids);
        $this->assertContains($this->{$other}->id, $ids);
    }

    // ---- Rincian dan aksi per dokumen ------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function documentRoutes(): array {
        return [
            'sales invoice'    => ['salesInvoices', 'salesA', 'salesB'],
            'purchase invoice' => ['purchaseInvoices', 'purchaseA', 'purchaseB'],
            'payment entry'    => ['paymentEntries', 'paymentA', 'paymentB'],
        ];
    }

    #[DataProvider('documentRoutes')]
    public function test_show_works_on_own_branch_and_answers_not_found_for_other_branch(string $routeBase, string $own, string $other): void {
        foreach ([$this->branchA->id, null] as $session) {
            $this->http($this->limited, $session)->get(route("{$routeBase}.show", $this->{$own}->id))->assertOk();
            $this->http($this->limited, $session)->get(route("{$routeBase}.show", $this->{$other}->id))->assertNotFound();
        }
    }

    #[DataProvider('documentRoutes')]
    public function test_main_branch_user_opens_documents_of_every_branch(string $routeBase, string $own, string $other): void {
        $this->http($this->user, $this->branch->id)->get(route("{$routeBase}.show", $this->{$own}->id))->assertOk();
        $this->http($this->user, $this->branch->id)->get(route("{$routeBase}.show", $this->{$other}->id))->assertOk();
    }

    /**
     * Pada sesi yang masih menunjuk cabang lain, dokumen cabang lain tetap ditolak sebab penjaga memakai cabang yang
     * dimiliki, bukan sekadar pilihan di sesi.
     */
    #[DataProvider('documentRoutes')]
    public function test_write_actions_on_other_branch_documents_are_not_found_and_change_nothing(string $routeBase, string $own, string $other): void {
        $id     = $this->{$other}->id;
        $table  = $this->{$other}->getTable();
        $before = (array) DB::table($table)->where('id', $id)->first();

        $calls = [
            ['put', route("{$routeBase}.update", $id), ['date' => now()->toDateString()]],
            ['put', route("{$routeBase}.submit", $id), []],
            ['put', route("{$routeBase}.cancel", $id), []],
            ['put', route("{$routeBase}.amend", $id), []],
            ['delete', route("{$routeBase}.destroy", $id), []],
            ['post', route("{$routeBase}.addComment", $id), ['comment' => 'x']],
            ['post', route("{$routeBase}.addTag", $id), ['tag' => 'x']],
        ];
        foreach ([$this->branchA->id, null] as $session) {
            foreach ($calls as [$method, $url, $payload]) {
                $this->http($this->limited, $session)->{$method . 'Json'}($url, $payload)->assertNotFound();
            }
            $this->http($this->limited, $session)->get(route("{$routeBase}.print", $id))->assertNotFound();
        }

        $this->assertSame($before, (array) DB::table($table)->where('id', $id)->first());
    }

    #[DataProvider('documentRoutes')]
    public function test_bulk_delete_with_a_foreign_id_deletes_nothing(string $routeBase, string $own, string $other): void {
        $this->http($this->limited, $this->branchA->id)
            ->deleteJson(route("{$routeBase}.destroyMany"), ['ids' => [$this->{$own}->id, $this->{$other}->id]])
            ->assertNotFound();

        $this->assertNotNull($this->{$own}->fresh());
        $this->assertNotNull($this->{$other}->fresh());
    }

    public function test_delete_of_an_own_branch_draft_is_allowed(): void {
        $draft = $this->inBranch(SalesInvoice::create(['date' => now(), 'status' => [FormStatus::DRAFT], 'branch_id' => $this->branchA->id, 'created_by_id' => $this->limited->id]), $this->branchA);

        $this->http($this->limited, $this->branchA->id)->deleteJson(route('salesInvoices.destroy', $draft->id))->assertRedirect();

        $row = DB::table('sales_invoices')->where('id', $draft->id)->first();
        $this->assertTrue($row === null || $row->deleted_at !== null);
    }

    public function test_answers_for_other_branch_and_missing_document_are_alike(): void {
        $missing = (string) Str::ulid();

        $foreign = $this->http($this->limited, $this->branchA->id)->get(route('salesInvoices.show', $this->salesB->id));
        $absent  = $this->http($this->limited, $this->branchA->id)->get(route('salesInvoices.show', $missing));

        $this->assertSame($absent->getStatusCode(), $foreign->getStatusCode());
        $this->assertStringNotContainsString($this->branchB->name, (string) $foreign->getContent());
        $this->assertStringNotContainsString($this->salesB->code, (string) $foreign->getContent());
    }

    // ---- Pembuatan lewat referensi ---------------------------------------------------------------------------------

    /**
     * Pilihan cabang di sesi diisi ulang middleware, jadi dokumen cabang lain tidak terbaca (formulir kosong) atau
     * dijawab 404 oleh penjaga; isinya tidak pernah muncul pada jawaban.
     */
    public function test_return_form_of_an_invoice_in_another_branch_never_exposes_its_content(): void {
        foreach ([$this->branchA->id, null] as $session) {
            $sales    = $this->http($this->limited, $session)->get(route('salesInvoices.create', "salesInvoice/{$this->salesB->id}"));
            $purchase = $this->http($this->limited, $session)->get(route('purchaseInvoices.create', "purchaseInvoice/{$this->purchaseB->id}"));

            $this->assertContains($sales->getStatusCode(), [200, 404]);
            $this->assertContains($purchase->getStatusCode(), [200, 404]);
            $this->assertStringNotContainsString($this->salesB->code, (string) $sales->getContent());
            $this->assertStringNotContainsString($this->purchaseB->code, (string) $purchase->getContent());
        }
    }

    public function test_payment_form_from_an_invoice_or_schedule_of_another_branch_is_forbidden(): void {
        $scheduleB = PaymentSchedule::query()->where('payment_scheduleable_id', $this->salesB->id)->firstOrFail();
        $scheduleA = PaymentSchedule::query()->where('payment_scheduleable_id', $this->salesA->id)->firstOrFail();

        $this->http($this->limited, $this->branchA->id)->get(route('paymentEntries.create', "paymentSchedule/{$scheduleB->id}"))->assertForbidden();
        $this->http($this->limited, $this->branchA->id)->get(route('paymentEntries.create', "paymentSchedule/{$scheduleA->id}"))->assertOk();
        $this->http($this->limited, $this->branchA->id)->get(route('paymentEntries.create', "salesInvoice/{$this->salesB->id}"))->assertForbidden();
        $this->http($this->limited, $this->branchA->id)->get(route('paymentEntries.create', 'paymentSchedule/' . Str::ulid()))->assertForbidden();
    }

    // ---- Persetujuan, penolakan, dan aksi service (tidak lewat controller dokumen) ---------------------------------

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function serviceActions(): array {
        return [
            'SI disetujui'  => [SalesInvoiceService::class, 'onApproved', 'salesB'],
            'SI ditolak'    => [SalesInvoiceService::class, 'onRejected', 'salesB'],
            'SI diajukan'   => [SalesInvoiceService::class, 'submit', 'salesB'],
            'SI dibatalkan' => [SalesInvoiceService::class, 'cancel', 'salesB'],
            'PI disetujui'  => [PurchaseInvoiceService::class, 'onApproved', 'purchaseB'],
            'PI ditolak'    => [PurchaseInvoiceService::class, 'onRejected', 'purchaseB'],
            'PI diajukan'   => [PurchaseInvoiceService::class, 'submit', 'purchaseB'],
            'PI dibatalkan' => [PurchaseInvoiceService::class, 'cancel', 'purchaseB'],
            'PE ditolak'    => [PaymentEntryService::class, 'onRejected', 'paymentB'],
            'PE dibatalkan' => [PaymentEntryService::class, 'cancel', 'paymentB'],
        ];
    }

    #[DataProvider('serviceActions')]
    public function test_service_actions_on_other_branch_documents_are_refused_before_any_effect(string $service, string $method, string $property): void {
        $document = $this->{$property};
        $before   = (array) DB::table($document->getTable())->where('id', $document->id)->first();
        $journals = DB::table('journals')->count();
        Auth::login($this->limited);
        session(['currentBranch' => $this->branchA->id]);

        try {
            app($service)->{$method}($document);
            $this->fail('Aksi atas dokumen cabang lain harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
            $this->assertStringNotContainsString($this->branchB->name, json_encode($e->errors()));
        } catch (ModelNotFoundException) {
            // Pembayaran yang tersaring cabang sesi tidak ditemukan sama sekali: tetap tertolak sebelum efek.
            $this->addToAssertionCount(1);
        }

        $this->assertSame($before, (array) DB::table($document->getTable())->where('id', $document->id)->first());
        $this->assertSame($journals, DB::table('journals')->count());
    }

    public function test_service_actions_for_main_branch_user_are_not_blocked_by_branch(): void {
        Auth::login($this->user);
        session(['currentBranch' => $this->branch->id]);

        $rejected = app(SalesInvoiceService::class)->onRejected($this->salesB);

        $this->assertContains(FormStatus::REJECTED, (array) $rejected->fresh()->status);
    }

    public function test_service_actions_without_a_login_are_not_limited(): void {
        Auth::logout();

        $rejected = app(PurchaseInvoiceService::class)->onRejected($this->purchaseB);

        $this->assertContains(FormStatus::REJECTED, (array) $rejected->fresh()->status);
    }
}
