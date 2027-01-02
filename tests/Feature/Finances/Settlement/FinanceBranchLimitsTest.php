<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Asset\Asset;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalScheme;
use App\Models\Core\Branch;
use App\Models\Core\ModelConnection;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\PurchaseOrder;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\PurchaseInvoiceService;
use App\Services\Finances\SalesInvoiceService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Database\Eloquent\Model;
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
use Tests\Support\InitsDependentTables;
use Tests\TestCase;

/**
 * Batas cabang dokumen finance (Finance Fase 4, tugas lanjutan P3; keputusan pemilik produk 4 dan 5 Desember 2026, UI-1):
 * Sales Invoice, Purchase Invoice, dan Payment Entry hanya terbaca dan teraksi oleh pengguna yang memiliki cabang
 * dokumennya; pengguna cabang utama tetap melihat semua. Dokumen cabang lain dijawab 404 seperti dokumen yang tidak ada.
 */
class FinanceBranchLimitsTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;
    use InitsDependentTables;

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
        $this->initDependentTables();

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
     * Pengguna berbatas: dengan cabang sendiri terpilih, pembacaan faktur cabang B sudah tersaring global scope cabang
     * sesi, jadi dijawab 404 seperti faktur yang tidak ada dan isinya tidak pernah muncul.
     */
    public function test_return_form_of_an_invoice_in_another_branch_never_exposes_its_content(): void {
        $sales    = $this->http($this->limited, $this->branchA->id)->get(route('salesInvoices.create', "salesInvoice/{$this->salesB->id}"));
        $purchase = $this->http($this->limited, $this->branchA->id)->get(route('purchaseInvoices.create', "purchaseInvoice/{$this->purchaseB->id}"));

        // Jawaban sama dengan faktur yang tidak ada: 404 seragam (R-M1, 17 Desember 2026).
        $this->assertSame(404, $sales->getStatusCode());
        $this->assertSame(404, $purchase->getStatusCode());
        $this->assertStringNotContainsString($this->salesB->code, (string) $sales->getContent());
        $this->assertStringNotContainsString($this->purchaseB->code, (string) $purchase->getContent());
    }

    /**
     * Pengguna cabang utama boleh membuat dokumen turunan dari cabang mana pun, apa pun cabang aktifnya (keputusan pemilik
     * produk 11 dan 21 Desember 2026, Aturan Cabang butir 3; diubah 1 Januari 2027 dari 404).
     */
    public function test_a_main_user_on_a_regular_branch_may_use_an_invoice_of_another_branch_as_source(): void {
        // SQLite tidak punya `json_overlaps`, dipakai form retur.
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', fn (?string $a, ?string $b): int => array_intersect((array) json_decode($a ?? '[]', true), (array) json_decode($b ?? '[]', true)) !== [] ? 1 : 0, 2);
        $schedule = PaymentSchedule::query()->where('payment_scheduleable_id', $this->salesB->id)->firstOrFail();

        $this->http($this->user, $this->branchA->id)->get(route('salesInvoices.create', "salesInvoice/{$this->salesB->id}"))->assertOk();
        $this->http($this->user, $this->branchA->id)->get(route('purchaseInvoices.create', "purchaseInvoice/{$this->purchaseB->id}"))->assertOk();
        // Faktur B sudah punya pembayaran draft milik pengguna ini, jadi draft itu yang dibuka.
        $this->http($this->user, $this->branchA->id)->get(route('paymentEntries.create', "salesInvoice/{$this->salesB->id}"))->assertRedirect(route('paymentEntries.show', $this->paymentB));
        $this->http($this->user, $this->branchA->id)->get(route('paymentEntries.create', "purchaseInvoice/{$this->purchaseB->id}"))->assertOk();
        $this->http($this->user, $this->branchA->id)->get(route('paymentEntries.create', "paymentSchedule/{$schedule->id}"))->assertOk();
    }

    /**
     * Diubah 12 Desember 2026 (aturan cabang final pemilik produk, CLAUDE.md "Aturan Cabang"): pengguna cabang utama
     * tidak dibatasi untuk rincian dan tidak perlu berpindah cabang, jadi memilih cabang biasa tidak lagi membatasinya
     * (menggantikan U-10-4 untuk rincian dan aksi dokumen).
     */
    #[DataProvider('documentRoutes')]
    public function test_a_main_branch_user_on_a_regular_branch_is_not_limited_for_details(string $routeBase, string $own, string $other): void {
        $this->http($this->user, $this->branchA->id)->get(route("{$routeBase}.show", $this->{$own}->id))->assertOk();
        $this->http($this->user, $this->branchA->id)->get(route("{$routeBase}.show", $this->{$other}->id))->assertOk();
        $this->http($this->user, $this->branch->id)->get(route("{$routeBase}.show", $this->{$other}->id))->assertOk();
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
        // Tanpa pilihan cabang di sesi: global scope cabang sesi tidak menyembunyikan dokumen, sehingga yang menolak
        // benar-benar pemeriksaan cabang di service (cabang bawaan pengguna = A), dan galatnya harus galat validasi.
        session(['currentBranch' => null]);

        try {
            app($service)->{$method}($document);
            $this->fail('Aksi atas dokumen cabang lain harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
            $this->assertStringNotContainsString($this->branchB->name, json_encode($e->errors()));
        } catch (ModelNotFoundException) {
            // Sejak SEC-10 sesi yang memuat kunci cabang aktif kosong gagal-tertutup pada scope `HasBranch`: dokumen cabang lain
            // ditolak sebagai tidak ditemukan sebelum pemeriksaan cabang service. Keduanya penolakan tanpa efek.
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

    // ---- Langkah persetujuan lewat endpoint keputusan (bukan service langsung) --------------------------------------

    /**
     * Skema dua langkah: pengguna berbatas menjadi kandidat langkah PERTAMA, pengguna lain langkah kedua.
     *
     * @param  class-string  $class
     */
    private function twoStepApprovalOn(string $class, User $first, Model $document): ApprovalInstance {
        $scheme = ApprovalScheme::create([
            'name'          => 'Skema Uji',
            'permission_id' => Permission::query()->where('model', $class)->value('id'),
            'name_model'    => class_basename($class),
            'model'         => $class,
            'is_active'     => true,
            'trigger_on'    => 'submit',
        ]);
        foreach ([$first, User::factory()->create()] as $sequence => $approver) {
            $scheme->steps()->create(['sequence' => $sequence, 'approver_type' => 'user', 'approverable_type' => User::class, 'approverable_id' => $approver->id]);
        }

        // Tanpa pengaju login (sisa request sebelumnya), supaya langkah awal tidak disetujui otomatis.
        Auth::forgetUser();

        return ApprovalInstance::makeInstance($document);
    }

    /**
     * Pengguna berbatas yang menjadi kandidat langkah awal tidak dapat memajukan persetujuan dokumen cabang lain: langkah
     * tidak berubah dan jawabannya 404 seragam. Untuk dokumen cabang sendiri keputusan yang sama berjalan (kontrol positif).
     */
    #[DataProvider('documentRoutes')]
    public function test_a_first_step_approver_cannot_advance_approval_of_another_branch_document(string $routeBase, string $own, string $other): void {
        $foreign  = $this->{$other};
        $mine     = $this->{$own};
        $theirs   = $this->twoStepApprovalOn($foreign::class, $this->limited, $foreign);
        $step     = $theirs->steps()->where('sequence', 0)->firstOrFail();
        $stepsNow = fn () => $theirs->steps()->orderBy('sequence')->pluck('status')->map(fn ($status) => $status->value)->all();
        $before   = $stepsNow();

        foreach (['approve', 'reject'] as $decision) {
            $this->http($this->limited, $this->branchA->id)->postJson(route('approvalInstances.decision', $step->id), ['decision' => $decision, 'notes' => 'x'])->assertNotFound();
        }
        $this->assertSame($before, $stepsNow());
        $this->assertNull($step->fresh()->acted_by_id);

        Auth::forgetUser();
        $own = ApprovalInstance::makeInstance($mine);
        $this->assertSame('pending', $own->steps()->where('sequence', 0)->firstOrFail()->status->value);
        $this->http($this->limited, $this->branchA->id)->postJson(route('approvalInstances.decision', $own->steps()->where('sequence', 0)->firstOrFail()->id), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $own->steps()->where('sequence', 0)->firstOrFail()->status->value);
    }

    /**
     * Kotak masuk persetujuan: langkah dokumen cabang lain tidak tampil bagi kandidat yang dibatasi cabang, sedangkan
     * langkah dokumen cabang sendiri tetap tampil.
     */
    #[DataProvider('documentRoutes')]
    public function test_the_approval_inbox_hides_steps_of_other_branch_documents(string $routeBase, string $own, string $other): void {
        $foreign = $this->{$other};
        $mine    = $this->{$own};
        $theirs  = $this->twoStepApprovalOn($foreign::class, $this->limited, $foreign);
        $ours    = ApprovalInstance::makeInstance($mine);

        $inbox = fn (User $user, string $branchId): array => array_column($this->http($user, $branchId)->get(route('approvalInstances.index'), [
            'X-Inertia'                   => 'true',
            'X-Inertia-Version'           => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'Core/ApprovalInstanceIndex',
        ])->assertOk()->json('props.data.data'), 'id');
        $oursId   = $ours->steps()->where('sequence', 0)->firstOrFail()->id;
        $theirsId = $theirs->steps()->where('sequence', 0)->firstOrFail()->id;

        // Jenis dokumen lain mengikuti aturan daftar yang sama: cabang sendiri tampil.
        $this->purchaseOrder->forceFill(['branch_id' => $this->branchA->id])->saveQuietly();
        $unlimited   = $this->twoStepApprovalOn(PurchaseOrder::class, $this->limited, $this->purchaseOrder);
        $unlimitedId = $unlimited->steps()->where('sequence', 0)->firstOrFail()->id;

        $listed = $inbox($this->limited, $this->branchA->id);
        $this->assertContains($oursId, $listed);
        $this->assertContains($unlimitedId, $listed);
        $this->assertNotContains($theirsId, $listed);
    }

    /**
     * Pengguna cabang utama tidak dibatasi: ia melihat langkah dokumen semua cabang di kotak masuknya.
     */
    #[DataProvider('documentRoutes')]
    public function test_the_approval_inbox_shows_steps_of_every_branch_to_a_main_branch_user(string $routeBase, string $own, string $other): void {
        $foreign = $this->{$other};
        $theirs  = $this->twoStepApprovalOn($foreign::class, $this->user, $foreign);
        $ours    = ApprovalInstance::makeInstance($this->{$own});

        $listed = array_column($this->http($this->user, $this->branch->id)->get(route('approvalInstances.index'), [
            'X-Inertia'                   => 'true',
            'X-Inertia-Version'           => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'Core/ApprovalInstanceIndex',
        ])->assertOk()->json('props.data.data'), 'id');

        $this->assertContains($ours->steps()->where('sequence', 0)->firstOrFail()->id, $listed);
        $this->assertContains($theirs->steps()->where('sequence', 0)->firstOrFail()->id, $listed);
    }

    /**
     * Setiap model yang memakai `LimitsFinanceBranch` harus ada di daftar jenis yang disaring kotak masuk persetujuan.
     */
    public function test_every_branch_limited_model_is_covered_by_the_approval_inbox_filter(): void {
        $covered = (new \ReflectionClassConstant(FinanceBranchAccess::class, 'BRANCH_LIMITED_DOCUMENTS'))->getValue();
        $limited = [];
        foreach (glob(app_path('Models/*/*.php')) as $file) {
            if (preg_match('/^\s*use [^;]*\bLimitsFinanceBranch\b/m', (string) file_get_contents($file))) {
                $limited[] = 'App\\Models\\' . basename(\dirname($file)) . '\\' . basename($file, '.php');
            }
        }

        $this->assertEqualsCanonicalizing($limited, $covered);
    }

    /**
     * Diubah 12 Desember 2026 (aturan cabang final pemilik produk, menutup Requirement 11.6): pengguna yang memiliki
     * cabang A dan B dan sedang memilih A, membuka rincian dokumen cabang B, mendapat halaman KONFIRMASI pindah cabang
     * (tanpa perpindahan otomatis); aksi yang mengubah data juga tidak berpindah dan dijawab 404 seragam bila cabang
     * aktif bukan cabang dokumen.
     */
    #[DataProvider('documentRoutes')]
    public function test_a_multi_branch_user_gets_a_branch_confirmation_for_details_and_no_switch_for_actions(string $routeBase, string $own, string $other): void {
        $multi = User::factory()->create();
        $multi->branches()->attach([$this->branchA->id, $this->branchB->id]);
        $multi->forceFill(['default_branch_id' => $this->branchA->id])->save();
        BranchScopeCache::forget();

        $this->http($multi, $this->branchA->id)->get(route("{$routeBase}.show", $this->{$own}->id))->assertOk();
        $table  = $this->{$other}->getTable();
        $before = (array) DB::table($table)->where('id', $this->{$other}->id)->first();
        $this->http($multi, $this->branchA->id)->put(route("{$routeBase}.cancel", $this->{$other}->id))->assertNotFound();
        $this->assertSame($before, (array) DB::table($table)->where('id', $this->{$other}->id)->first());

        $this->http($multi, $this->branchA->id)->getJson(route("{$routeBase}.show", $this->{$other}->id))
            ->assertStatus(409)
            ->assertJsonPath('documentBranch.id', $this->branchB->id);
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    // ---- Pengguna yang memiliki cabang dokumen tetapi belum punya cabang terpilih atau bawaan yang sah ---------------

    /**
     * Diubah 12 Desember 2026 (aturan cabang final pemilik produk): pesan "pilih cabang dulu" untuk rincian digantikan
     * halaman konfirmasi pindah cabang bila cabang dokumen bukan cabang aktif. Pengguna yang cabang aktifnya sama membukanya langsung; dokumen cabang yang TIDAK
     * dimilikinya tetap 404 seragam, tanpa petunjuk apa pun.
     */
    #[DataProvider('documentRoutes')]
    public function test_a_user_who_owns_the_branch_but_has_no_chosen_branch_opens_it_directly(string $routeBase, string $own, string $other): void {
        $user = User::factory()->create();
        $user->branches()->attach($this->branchA->id);
        BranchScopeCache::forget();

        $this->http($user, null)->get(route("{$routeBase}.show", $this->{$own}->id))->assertOk();
        $this->assertSame($this->branchA->id, session('currentBranch'));

        $this->http($user, null)->get(route("{$routeBase}.show", $this->{$other}->id))->assertNotFound();
        $this->http($user, null)->put(route("{$routeBase}.cancel", $this->{$other}->id))->assertNotFound();

        // Aksi ubah data atas dokumen cabang milik sendiri yang BUKAN cabang aktif sesi: 404 dan data tidak berubah
        // (rincian cabang lain hanya menampilkan konfirmasi pindah cabang; tidak ada perpindahan otomatis).
        $user->branches()->attach($this->{$other}->branch_id);
        BranchScopeCache::forget();
        $before = $this->{$other}->fresh()->getAttributes();
        $this->http($user, $this->branchA->id)->put(route("{$routeBase}.cancel", $this->{$other}->id))->assertNotFound();
        $this->assertSame($before, $this->{$other}->fresh()->getAttributes());
        $this->assertSame($this->branchA->id, session('currentBranch'));
    }

    // ---- Mengubah draft tidak memindahkan cabang, dan kontrol positif aksi cabang sendiri --------------------------

    public function test_a_main_branch_user_may_change_a_draft_of_another_branch_without_switching(): void {
        $draft = $this->inBranch(SalesInvoice::create(['date' => now(), 'status' => [FormStatus::DRAFT], 'branch_id' => $this->branchA->id, 'created_by_id' => $this->limited->id]), $this->branchA);

        // Aturan Cabang butir 3: lolos penjaga cabang, lalu ditolak hanya oleh isian yang memang kosong.
        $this->http($this->user, $this->branchB->id)->putJson(route('salesInvoices.update', $draft->id), ['date' => now()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['customer.id', 'items']);
        $this->assertSame($this->branchA->id, $draft->fresh()->branch_id);
        $this->assertSame($this->branchB->id, session('currentBranch'));
    }

    #[DataProvider('documentRoutes')]
    public function test_own_branch_document_actions_pass_the_branch_guard(string $routeBase, string $own, string $other): void {
        // Kontrol positif: aksi pada dokumen cabang sendiri tidak ditolak oleh penjaga cabang (404/403); hasil akhirnya
        // ditentukan aturan dokumen lain (validasi, status), bukan batas cabang.
        foreach ([['put', 'update', ['date' => now()->toDateString()]], ['put', 'submit', []], ['put', 'cancel', []], ['put', 'amend', []]] as [$method, $action, $payload]) {
            $level  = DB::transactionLevel();
            $status = $this->http($this->limited, $this->branchA->id)->{$method . 'Json'}(route("{$routeBase}.{$action}", $this->{$own}->id), $payload)->getStatusCode();
            // Aksi yang berhenti oleh aturan dokumen dapat meninggalkan transaksi terbuka di SQLite uji: kembalikan ke level awal.
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            $this->assertNotContains($status, [404, 403], "{$routeBase}.{$action}");
        }
    }
    // ---- Sidebar dokumen terhubung ---------------------------------------------------------------------------------

    /**
     * @return array<string, array<string, mixed>> dokumen terhubung di sidebar rincian `$document`, menurut id dokumennya
     */
    private function sidebarConnections(User $user, ?string $session, SalesInvoice $document): array {
        $response = $this->http($user, $session)->get(route('salesInvoices.show', $document->id), [
            'X-Inertia'                   => 'true',
            'X-Inertia-Version'           => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'Finances/SalesInvoice/Show',
            'X-Inertia-Partial-Data'      => 'connections',
        ])->assertOk();

        return collect($response->json('props.connections'))->flatMap(fn (array $group): array => $group['items'])->keyBy('reference_id')->all();
    }

    /** Keputusan pemilik produk 2 Januari 2027: semua dokumen terhubung disebut; yang tidak boleh dibuka tanpa tautan. */
    public function test_the_connections_sidebar_names_documents_the_user_cannot_open(): void {
        ModelConnection::createConnection(['model' => $this->salesA, 'reference' => $this->salesB]);
        ModelConnection::createConnection(['model' => $this->salesA, 'reference' => $this->purchaseA]);

        $limited = $this->sidebarConnections($this->limited, $this->branchA->id, $this->salesA);
        $this->assertTrue($limited[$this->purchaseA->id]['can_open']);
        $this->assertFalse($limited[$this->salesB->id]['can_open']);
        $this->assertEqualsCanonicalizing(['id', 'reference_type', 'reference_id', 'reference_display', 'can_open'], array_keys($limited[$this->salesB->id]));

        $main = $this->sidebarConnections($this->user, $this->branch->id, $this->salesA);
        $this->assertTrue($main[$this->salesB->id]['can_open']);
        $this->assertTrue($main[$this->purchaseA->id]['can_open']);
    }
}
