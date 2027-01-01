<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceActivity;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Core\Tag;
use App\Models\Core\Todo;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;
use Database\Factories\Sales\SalesOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** ToDo pada dokumen mengikuti cabang dokumennya, walau pengguna adalah penerima tugasnya. */
class TodoBranchTest extends TestCase {
    use RefreshDatabase;

    private Branch $branchA;
    private Branch $branchB;
    private User $limited;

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
        foreach ([User::class, SalesOrder::class] as $model) {
            $model::initPermissions();
        }
        FormatingSeries::create(['model' => Todo::class, 'name' => 'ToDo', 'format' => 'TODO/@[yy]-@[mm]/@[iiii]', 'logs' => ['imy' => []]]);

        $this->branchA = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $this->branchB = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        $this->limited = User::factory()->create();
        $this->limited->branches()->attach([$this->branchA->id]);
        $this->limited->forceFill(['default_branch_id' => $this->branchA->id])->save();
        BranchScopeCache::forget();
    }

    private function todoOn(Branch $branch): Todo {
        $order = SalesOrderFactory::new()->create(['branch_id' => $branch->id]);

        return Todo::factory()->create([
            'allocated_to_id' => $this->limited->id, 'allocated_to_type' => 'user',
            'reference_type'  => SalesOrder::class, 'reference_id' => $order->id,
        ]);
    }

    private function asLimited(): static {
        return $this->withSession(['permissions' => [], 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branchA->id])
            ->withCookie('lang', 'en')->actingAs($this->limited);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array {
        return [
            'allocated_to' => ['id' => $this->limited->id, 'type' => 'user'], 'type' => 'task', 'description' => 'Uji',
            'priority'     => 'high', 'status' => 'open', ...$overrides,
        ];
    }

    public function test_todo_on_a_document_of_the_active_branch_works(): void {
        $todo = $this->todoOn($this->branchA);
        $ref  = ['reference_type' => SalesOrder::class, 'reference_id' => $todo->reference_id];

        $this->asLimited()->get(route('todos.show', $todo))->assertOk();
        $this->asLimited()->put(route('todos.update', $todo), $this->payload($ref))->assertRedirect();
        $this->assertSame('high', $todo->refresh()->priority);
        $this->asLimited()->withSession(['permissions' => $this->canReadOrders()])
            ->post(route('todos.store'), $this->payload($ref))->assertRedirect();
        $this->asLimited()->delete(route('todos.destroy', $todo))->assertRedirect();
        $this->assertSoftDeleted('todos', ['id' => $todo->id]);
    }

    /** @return array<string, mixed> */
    private function canReadOrders(): array {
        return [SalesOrder::class => [0 => [['model' => SalesOrder::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['read' => true]]]]];
    }

    public function test_linking_a_todo_to_a_document_needs_read_permission(): void {
        $reference = $this->todoOn($this->branchA)->reference_id;
        $ref       = ['reference_type' => SalesOrder::class, 'reference_id' => $reference];
        $free      = Todo::factory()->create(['allocated_to_id' => $this->limited->id, 'allocated_to_type' => 'user', 'reference_type' => null, 'reference_id' => null]);

        $this->asLimited()->post(route('todos.store'), $this->payload($ref))->assertForbidden();
        $this->asLimited()->put(route('todos.update', $free), $this->payload($ref))->assertForbidden();
        $this->asLimited()->put(route('todos.update', $free), $this->payload(['reference_id' => $reference]))->assertSessionHasErrors('reference_type');
        $this->asLimited()->post(route('todos.store'), $this->payload(['reference_type' => 'BukanModel', 'reference_id' => $reference]))->assertSessionHasErrors('reference_type');
    }

    public function test_reference_is_shown_as_identity_only(): void {
        $todo = $this->todoOn($this->branchA);

        $props = $this->asLimited()->get(route('todos.show', $todo))->assertOk()->inertiaProps('todo.reference');

        foreach (['id', 'code', 'route', 'thisModel', 'templateLink'] as $key) {
            $this->assertArrayHasKey($key, $props);
        }
        $this->assertArrayNotHasKey('branch_id', $props);
        $this->assertArrayNotHasKey('customer_id', $props);
    }

    public function test_reference_keeps_the_nested_values_its_label_names(): void {
        $activity = (new AssetServiceActivity)->forceFill(['id' => 'a1', 'action_date' => '2026-01-02', 'description' => 'rahasia']);
        $activity->setRelation('assetService', (new AssetService)->forceFill(['id' => 's1', 'code' => 'AS-1', 'notes' => 'rahasia']));
        $todo = (new Todo)->setRelation('reference', $activity);

        $reference = $todo->relationsToArray()['reference'];

        $this->assertSame(['code' => 'AS-1'], $reference['asset_service']);
        $this->assertArrayNotHasKey('description', $reference);
    }

    public function test_todo_on_a_document_of_an_unreachable_branch_is_not_found(): void {
        $todo   = $this->todoOn($this->branchB);
        $ref    = ['reference_type' => SalesOrder::class, 'reference_id' => $todo->reference_id];
        $before = $todo->refresh()->getAttributes();

        $this->asLimited()->get(route('todos.show', $todo))->assertNotFound();
        $this->asLimited()->put(route('todos.update', $todo), $this->payload($ref))->assertNotFound();
        $this->asLimited()->delete(route('todos.destroy', $todo))->assertNotFound();
        $this->asLimited()->post(route('todos.store'), $this->payload($ref))->assertNotFound();

        $this->assertSame($before, $todo->refresh()->getAttributes());
        $this->assertSame(1, Todo::count());
    }

    public function test_todo_cannot_be_moved_to_a_document_of_another_branch(): void {
        $todo  = $this->todoOn($this->branchA);
        $other = $this->todoOn($this->branchB);

        $this->asLimited()->put(route('todos.update', $todo), $this->payload(['reference_type' => SalesOrder::class, 'reference_id' => $other->reference_id]))
            ->assertNotFound();

        $this->assertNotSame($other->reference_id, $todo->refresh()->reference_id);
    }

    public function test_todo_on_a_document_of_another_owned_branch_asks_to_switch(): void {
        $this->limited->branches()->attach($this->branchB->id);
        BranchScopeCache::forget();
        $todo = $this->todoOn($this->branchB);

        $this->asLimited()->getJson(route('todos.show', $todo))
            ->assertStatus(409)->assertJsonPath('documentBranch.id', $this->branchB->id);
        // Aksi ubah tidak pernah memindahkan cabang.
        $this->asLimited()->delete(route('todos.destroy', $todo))->assertNotFound();
        $this->assertNotSoftDeleted('todos', ['id' => $todo->id]);
    }

    public function test_index_hides_todos_on_documents_of_other_branches(): void {
        $own   = $this->todoOn($this->branchA);
        $other = $this->todoOn($this->branchB);
        $free  = Todo::factory()->create(['allocated_to_id' => $this->limited->id, 'allocated_to_type' => 'user', 'reference_type' => null, 'reference_id' => null]);

        $ids = collect($this->asLimited()->get(route('todos.index'))->assertOk()->inertiaProps('data.data'))->pluck('id');

        $this->assertEqualsCanonicalizing([$own->id, $free->id], $ids->all());
        $this->assertNotContains($other->id, $ids);
    }

    public function test_tags_and_comments_follow_the_same_rules(): void {
        $tag     = Tag::create(['name' => 'penting']);
        $other   = $this->todoOn($this->branchB);
        $foreign = Todo::factory()->create(['allocated_to_id' => User::factory()->create()->id, 'assigned_by_id' => User::factory()->create()->id]);
        $own     = $this->todoOn($this->branchA);
        foreach ([$other, $foreign, $own] as $todo) {
            $todo->tags()->attach($tag->id);
        }

        $this->asLimited()->delete(route('todos.removeTag', [$other, $tag]))->assertNotFound();
        $this->asLimited()->post(route('todos.addTag', $other), ['id' => $tag->id])->assertNotFound();
        $this->asLimited()->post(route('todos.addComment', $other), ['comment' => 'uji'])->assertNotFound();
        $this->asLimited()->delete(route('todos.removeTag', [$foreign, $tag]))->assertForbidden();
        $this->asLimited()->delete(route('todos.removeTag', [$own, $tag]))->assertRedirect();

        $this->assertEqualsCanonicalizing([$other->id, $foreign->id], DB::table('taggables')->whereNull('deleted_at')->pluck('taggable_id')->all());
    }

    public function test_generic_lookup_only_returns_todos_of_documents_in_the_active_branch(): void {
        $own    = $this->todoOn($this->branchA);
        $other  = $this->todoOn($this->branchB);
        $select = [Todo::class => [0 => [['model' => Todo::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true]]]]];
        $free   = Todo::factory()->create(['allocated_to_id' => $this->limited->id, 'allocated_to_type' => 'user']);

        foreach (['model', 'model.selectData', 'model.datatable'] as $route) {
            $body = $this->asLimited()->withSession(['permissions' => $select])->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson(route($route), ['model' => Todo::class]);
            $body = (string) $body->assertOk()->getContent();

            $this->assertStringContainsString($own->id, $body, $route);
            $this->assertStringContainsString($free->id, $body, $route);
            $this->assertStringNotContainsString($other->id, $body, $route);
        }
        $this->assertStringNotContainsString($other->id, (string) $this->asLimited()->withSession(['permissions' => $select])->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson(route('model'), ['model' => Todo::class, 'id' => $other->id])->getContent());
    }

    public function test_generic_lookup_without_select_permission_only_returns_the_users_own_tasks(): void {
        $mine   = $this->todoOn($this->branchA);
        $theirs = Todo::factory()->create(['allocated_to_id' => User::factory()->create()->id, 'allocated_to_type' => 'user']);
        $lookup = fn (string $route, array $permissions, array $body = []) => (string) $this->asLimited()->withSession(['permissions' => $permissions])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->postJson(route($route), ['model' => Todo::class, ...$body])->getContent();
        $select = [Todo::class => [0 => [['model' => Todo::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true]]]]];

        foreach (['model', 'model.selectData'] as $route) {
            $this->assertStringContainsString($mine->id, $lookup($route, []), $route);
            $this->assertStringNotContainsString($theirs->id, $lookup($route, []), $route);
            $this->assertStringContainsString($theirs->id, $lookup($route, $select), $route);
        }
        $this->assertStringNotContainsString($theirs->id, $lookup('model', [], ['id' => $theirs->id]));
        $this->assertStringContainsString($mine->id, $lookup('model', [], ['id' => $mine->id]));
    }

    public function test_a_todo_with_a_foreign_image_is_rejected_before_anything_is_saved(): void {
        $count = Todo::count();

        $this->asLimited()->post(route('todos.store'), $this->payload(['description' => '<p><img src="https://luar.test/a.png"></p>']))
            ->assertSessionHasErrors('description');

        $this->assertSame($count, Todo::count());
    }
}
