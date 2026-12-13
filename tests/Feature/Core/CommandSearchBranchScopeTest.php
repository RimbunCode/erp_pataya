<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Core\Command;
use App\Models\Core\CommandRecent;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\JournalVoucher;
use App\Models\Finances\SalesInvoice;
use App\Models\Helpdesk\Ticket;
use App\Models\Inventory\DeliveryNote;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\BranchAccess;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\CommandSearchIndexService;
use Database\Factories\Finances\JournalVoucherFactory;
use Database\Factories\Finances\SalesInvoiceFactory;
use Database\Factories\Helpdesk\TicketFactory;
use Database\Factories\Inventory\DeliveryNoteFactory;
use Database\Factories\Purchase\PurchaseOrderFactory;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pencarian command dan daftar "terakhir dibuka" dibatasi cabang aktif (lanjutan SEC-10, 13 Desember 2026): dokumen dari
 * model ber-cabang hanya tampil bila lolos aturan daftar; pengguna cabang utama dan model tanpa cabang (termasuk Ticket
 * Helpdesk) tidak berubah.
 */
class CommandSearchBranchScopeTest extends TestCase {
    use RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private Branch $branchC;
    private Branch $mainBranch;
    private User $limited;

    /** @var array<string, mixed> */
    private array $permissions;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware(LanguageMiddleware::class);
        $this->withoutVite();

        foreach (Schema::getTables() as $tableInfo) {
            $table = $tableInfo['name'];
            if (! Schema::hasColumn($table, 'is_example')) {
                Schema::table($table, fn ($t) => $t->boolean('is_example')->default(false));
            }
        }
        $models = [SalesOrder::class, PurchaseOrder::class, DeliveryNote::class, SalesInvoice::class, JournalVoucher::class, Customer::class, Supplier::class, Ticket::class];
        foreach ([User::class, FormatingSeries::class, ...$models] as $model) {
            $model::initPermissions();
        }
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);

        config()->set('command_search.enabled', true);
        config()->set('have_transactions.enabled', false);

        $this->branchA    = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB    = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->branchC    = Branch::create(['name' => 'Cabang C', 'code' => 'CC']);
        $this->mainBranch = Branch::create(['name' => 'Cabang Utama', 'code' => 'CU', 'is_main_branch' => true]);

        $this->limited = User::factory()->create();
        $this->limited->branches()->attach([$this->branchA->id, $this->branchC->id]);
        $this->limited->forceFill(['default_branch_id' => $this->branchA->id])->save();

        $actions           = ['select' => true, 'read' => true, 'write' => true, 'create' => true, 'delete' => true, 'submit' => true, 'cancel' => true, 'amend' => true, 'print' => true, 'export' => true, 'share' => true];
        $this->permissions = [];
        foreach ($models as $model) {
            $this->permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $actions]]];
        }
        BranchScopeCache::forget();
    }

    /**
     * @return array<string, array{0: class-string<Model>}>
     */
    public static function branchModels(): array {
        return [
            'sales order'     => [SalesOrder::class],
            'purchase order'  => [PurchaseOrder::class],
            'delivery note'   => [DeliveryNote::class],
            'sales invoice'   => [SalesInvoice::class],
            'journal voucher' => [JournalVoucher::class],
        ];
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function makeIn(string $model, ?Branch $branch, string $code): Model {
        $attributes = ['branch_id' => $branch?->id, 'code' => $code];

        $created = match ($model) {
            SalesOrder::class     => SalesOrderFactory::new()->create($attributes),
            PurchaseOrder::class  => PurchaseOrderFactory::new()->create($attributes),
            DeliveryNote::class   => DeliveryNoteFactory::new()->create($attributes),
            SalesInvoice::class   => SalesInvoiceFactory::new()->create($attributes),
            JournalVoucher::class => JournalVoucherFactory::new()->create($attributes),
            Customer::class       => Customer::query()->create(['name' => $code, 'is_disabled' => false]),
        };
        app(CommandSearchIndexService::class)->syncFromModel($created);

        return $created;
    }

    /**
     * @return list<string>
     */
    private function documentIds(string $query, ?string $currentBranch = null, ?User $user = null): array {
        $response = $this->httpAs($currentBranch, $user)->getJson('/commands/search?q=' . urlencode($query))->assertOk();

        return collect($response->json('data.documents'))->pluck('target_model_id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('branchModels')]
    public function test_user_of_branch_a_does_not_see_documents_of_branch_b(string $model): void {
        $own   = $this->makeIn($model, $this->branchA, 'ZQX-1001');
        $other = $this->makeIn($model, $this->branchB, 'ZQX-1002');

        $ids = $this->documentIds('ZQX');

        $this->assertContains((string) $own->getKey(), $ids);
        $this->assertNotContains((string) $other->getKey(), $ids);
    }

    public function test_titles_of_other_branch_documents_are_not_in_the_response_body(): void {
        $this->makeIn(SalesOrder::class, $this->branchB, 'ZQX-7777');

        $body = $this->httpAs()->getJson('/commands/search?q=ZQX-7777')->assertOk()->getContent();

        $this->assertStringNotContainsString('ZQX-7777', (string) $body);
    }

    public function test_search_follows_the_active_branch_of_a_multi_branch_user(): void {
        $inA = $this->makeIn(SalesOrder::class, $this->branchA, 'ZQX-2001');
        $inC = $this->makeIn(SalesOrder::class, $this->branchC, 'ZQX-2002');

        $this->assertSame([(string) $inA->getKey()], $this->documentIds('ZQX', $this->branchA->id));
        $this->assertSame([(string) $inC->getKey()], $this->documentIds('ZQX', $this->branchC->id));
    }

    public function test_main_branch_user_sees_documents_of_every_branch(): void {
        $inA  = $this->makeIn(SalesOrder::class, $this->branchA, 'ZQX-3001');
        $inB  = $this->makeIn(SalesOrder::class, $this->branchB, 'ZQX-3002');
        $main = User::factory()->create();
        $main->branches()->attach($this->mainBranch->id);

        $ids = $this->documentIds('ZQX', $this->mainBranch->id, $main);

        $this->assertContains((string) $inA->getKey(), $ids);
        $this->assertContains((string) $inB->getKey(), $ids);
    }

    public function test_model_without_branch_column_is_not_restricted(): void {
        $customer = $this->makeIn(Customer::class, null, 'ZQX Pelanggan');

        $this->assertContains((string) $customer->getKey(), $this->documentIds('ZQX Pelanggan'));
    }

    public function test_helpdesk_ticket_stays_cross_branch(): void {
        $ticket = TicketFactory::new()->create(['code' => 'ZQX-4001', 'subject' => 'Tiket lintas cabang']);
        app(CommandSearchIndexService::class)->syncFromModel($ticket);

        $this->assertContains((string) $ticket->getKey(), $this->documentIds('ZQX-4001'));
    }

    public function test_recent_entries_pointing_to_other_branch_documents_are_filtered(): void {
        $own   = $this->makeIn(SalesOrder::class, $this->branchA, 'ZQX-5001');
        $other = $this->makeIn(SalesOrder::class, $this->branchB, 'ZQX-5002');
        foreach ([$own, $other] as $order) {
            $this->recentFor($order);
        }

        $response = $this->httpAs()->getJson('/commands/search')->assertOk();
        $targets  = collect($response->json('data.recent'))->pluck('target_model_id')->map(fn ($id) => (string) $id)->all();

        $this->assertSame([(string) $own->getKey()], $targets);
        $this->assertStringNotContainsString('ZQX-5002', (string) $response->getContent());
    }

    public function test_tracking_a_document_outside_the_active_branch_returns_nothing(): void {
        $other = $this->makeIn(SalesOrder::class, $this->branchB, 'ZQX-6001');
        $own   = $this->makeIn(SalesOrder::class, $this->branchA, 'ZQX-6002');

        $blocked = $this->httpAs()->postJson('/commands/recent', ['command' => ['signature' => $this->signatureOf($other)]])->assertOk();
        $allowed = $this->httpAs()->postJson('/commands/recent', ['command' => ['signature' => $this->signatureOf($own)]])->assertOk();

        $this->assertNull($blocked->json('data'));
        $this->assertStringNotContainsString('ZQX-6001', (string) $blocked->getContent());
        $this->assertSame('ZQX-6002', $allowed->json('data.title'));
        $this->assertSame(1, CommandRecent::query()->count());
    }

    public function test_branch_guard_set_matches_the_detail_guard(): void {
        foreach (self::branchModels() as [$model]) {
            $this->assertTrue(BranchAccess::isDocumentGuarded($model), $model);
        }
        $this->assertFalse(BranchAccess::isDocumentGuarded(Ticket::class));
        $this->assertFalse(BranchAccess::isDocumentGuarded(Customer::class));
    }

    private function signatureOf(Model $model): string {
        return (string) Command::query()
            ->where('type', 'record')
            ->where('target_model_type', $model::class)
            ->where('target_model_id', (string) $model->getKey())
            ->value('signature');
    }

    private function recentFor(Model $model): void {
        $command = Command::query()
            ->where('type', 'record')
            ->where('target_model_type', $model::class)
            ->where('target_model_id', (string) $model->getKey())
            ->firstOrFail();

        CommandRecent::query()->create([
            'user_id'           => $this->limited->id,
            'recent_key'        => $command->signature,
            'signature'         => $command->signature,
            'type'              => 'record',
            'title'             => $command->title,
            'subtitle'          => $command->subtitle,
            'route_name'        => $command->route_name,
            'route_params'      => $command->route_params,
            'target_model_type' => $command->target_model_type,
            'target_model_id'   => $command->target_model_id,
            'source_model_type' => $command->source_model_type,
            'source_model_id'   => $command->source_model_id,
        ]);
    }

    private function httpAs(?string $currentBranch = null, ?User $user = null): static {
        BranchScopeCache::forget();

        return $this
            ->withSession(['permissions' => $this->permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => $currentBranch ?? $this->branchA->id])
            ->withCookie('lang', 'en')
            ->actingAs($user ?? $this->limited);
    }
}
