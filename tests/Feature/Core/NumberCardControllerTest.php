<?php

namespace Tests\Feature\Core;

use App\Enums\DeskType;
use App\Http\Controllers\Core\NumberCardController;
use App\Models\Core\Dashboard;
use App\Models\Core\Desk;
use App\Models\Core\NumberCard;
use App\Models\Model as AppModel;
use App\Models\User\Permission as PermissionModel;
use App\Models\User\User;
use App\Services\Core\Desk\DeskResolverService;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NumberCardTargetRecord extends AppModel {
    use DataTable, HasUlids;

    protected $table   = 'number_card_target_records';
    protected $guarded = ['id'];
}

class NumberCardControllerTest extends TestCase {
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void {
        parent::setUp();

        if (! Schema::hasTable('number_card_target_records')) {
            Schema::create('number_card_target_records', function ($t) {
                $t->ulid('id')->primary();
                $t->decimal('amount', 15, 2)->default(0);
                $t->timestamps();
            });
        }

        $this->user = User::factory()->create();
    }

    /** Full CRUD ke NumberCard sendiri, plus (opsional) Select ke target model. */
    private function actingWith(array $targetPermissions = []): static {
        $permissions = [
            NumberCard::class => [0 => [[
                'model'       => NumberCard::class, 'level' => 0, 'only_creator' => false,
                'permissions' => ['select' => true, 'create' => true, 'write' => true, 'delete' => true, 'read' => true],
            ]]],
        ];
        foreach ($targetPermissions as $class) {
            $permissions[$class] = [0 => [[
                'model'       => $class, 'level' => 0, 'only_creator' => false,
                'permissions' => ['select' => true, 'read' => true],
            ]]];
        }

        return $this
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->withCookie('lang', 'en')
            ->withHeader('Accept', 'application/json')
            ->withHeader('X-Inertia', 'true')
            ->actingAs($this->user);
    }

    public function test_store_and_show_happy_path(): void {
        $permission = PermissionModel::create(['model' => NumberCardTargetRecord::class, 'module' => 'Core', 'name' => 'Number Card Target Record']);

        $response = $this->actingWith([NumberCardTargetRecord::class])->post(route('numberCards.store'), [
            'label' => 'Total Records', 'source_type' => 'document_type', 'function' => 'count',
            'model' => ['id' => $permission->id, 'model' => NumberCardTargetRecord::class],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('number_cards', ['label' => 'Total Records', 'model_class' => NumberCardTargetRecord::class]);
    }

    /**
     * Feedback user: "Compare Against" (stats_time_interval) membingungkan
     * kalau dibiarkan opsional saat "Show Percentage Stats" aktif — backend
     * punya default implisit (match's `default` arm di
     * NumberCardService::resolveAsOfDate() jatuh ke "daily"), tapi itu tidak
     * jelas bagi user yang mengisi form. Sekarang wajib diisi eksplisit.
     */
    public function test_store_rejects_missing_stats_time_interval_when_percentage_stats_enabled(): void {
        $permission = PermissionModel::create(['model' => NumberCardTargetRecord::class, 'module' => 'Core', 'name' => 'Number Card Target Record']);

        $response = $this->actingWith([NumberCardTargetRecord::class])->post(route('numberCards.store'), [
            'label'                 => 'Total Records', 'source_type' => 'document_type', 'function' => 'count',
            'model'                 => ['id' => $permission->id, 'model' => NumberCardTargetRecord::class],
            'show_percentage_stats' => true,
        ]);

        // Accept: application/json (set di actingWith()) -> Laravel balikin
        // 422 JSON body, bukan redirect+session flash.
        $response->assertJsonValidationErrors(['stats_time_interval']);
        $this->assertDatabaseMissing('number_cards', ['label' => 'Total Records']);
    }

    public function test_store_accepts_stats_time_interval_when_percentage_stats_enabled(): void {
        $permission = PermissionModel::create(['model' => NumberCardTargetRecord::class, 'module' => 'Core', 'name' => 'Number Card Target Record']);

        $response = $this->actingWith([NumberCardTargetRecord::class])->post(route('numberCards.store'), [
            'label'                 => 'Total Records', 'source_type' => 'document_type', 'function' => 'count',
            'model'                 => ['id' => $permission->id, 'model' => NumberCardTargetRecord::class],
            'show_percentage_stats' => true,
            'stats_time_interval'   => 'weekly',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('number_cards', ['label' => 'Total Records', 'stats_time_interval' => 'weekly']);
    }

    /**
     * Daftar kartu (`NumberCardController::scopeVisible()` sungguhan, bukan lewat halaman Inertia index() yang butuh
     * Vite manifest). Requirement 8.1: izin `select` atas model sumber membuat kartu terlihat tanpa share.
     *
     * @param  list<class-string>  $selectOn
     * @return Collection<int, string>
     */
    private function visibleCardIds(array $selectOn): Collection {
        $permissions = [];
        foreach ($selectOn as $class) {
            $permissions[$class] = [0 => [['model' => $class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true]]]];
        }

        $request = Request::create('/');
        $request->setUserResolver(fn () => $this->user);
        $session = app('session.store');
        $session->put('permissions', $permissions);
        $request->setLaravelSession($session);

        $method     = new \ReflectionMethod(NumberCardController::class, 'scopeVisible');
        $controller = (new \ReflectionClass(NumberCardController::class))->newInstanceWithoutConstructor();

        return $method->invoke($controller, NumberCard::query(), $request)->pluck('id');
    }

    public function test_visible_when_has_target_permission_without_share(): void {
        $card = NumberCard::create(['label' => 'X', 'model_class' => NumberCardTargetRecord::class]);

        $this->assertTrue($this->visibleCardIds([NumberCardTargetRecord::class])->contains($card->id));
        $this->assertFalse($this->visibleCardIds([])->contains($card->id));
    }

    /**
     * Requirement 8.2 (diubah, SEC-18): kartu yang dibagikan tetap butuh izin `select` atas model sumbernya agar
     * tampil; tanpa izin itu kartu tersembunyi walau `is_shared_all`. Kartu tanpa model sumber (custom) cukup
     * dibagikan.
     */
    public function test_shared_all_card_without_target_permission_is_hidden_unless_it_has_no_source_model(): void {
        $shared = NumberCard::create(['label' => 'Shared', 'model_class' => NumberCardTargetRecord::class, 'is_shared_all' => true]);
        $custom = NumberCard::create(['label' => 'Custom', 'source_type' => 'custom', 'is_shared_all' => true]);

        $withoutPermission = $this->visibleCardIds([]);
        $withPermission    = $this->visibleCardIds([NumberCardTargetRecord::class]);

        $this->assertFalse($withoutPermission->contains($shared->id));
        $this->assertTrue($withoutPermission->contains($custom->id));
        $this->assertTrue($withPermission->contains($shared->id));
    }

    /**
     * Requirement 8.4: endpoint value WAJIB re-cek gate per request — card
     * yang tidak visible (tanpa permission target & tanpa share) ditolak 403,
     * bukan cuma diam-diam disaring di listing.
     */
    public function test_get_value_rejected_when_not_visible(): void {
        $card = NumberCard::create(['label' => 'Private', 'model_class' => NumberCardTargetRecord::class, 'function' => 'count']);

        $response = $this->actingWith([])->post(route('numberCards.getValue', $card));

        $response->assertStatus(403);
    }

    public function test_get_value_allowed_when_visible(): void {
        NumberCardTargetRecord::create(['amount' => 10]);
        NumberCardTargetRecord::create(['amount' => 20]);
        $card = NumberCard::create(['label' => 'X', 'model_class' => NumberCardTargetRecord::class, 'function' => 'count']);

        $response = $this->actingWith([NumberCardTargetRecord::class])->post(route('numberCards.getValue', $card));

        $response->assertOk();
        $this->assertEquals(2.0, $response->json('value'));
    }

    /** GAPA-2 (mengubah gate lama): izin baca model sumber cukup; izin atas entitas Number Card tidak diperlukan. */
    public function test_get_value_needs_the_source_model_permission_and_visibility(): void {
        $card = NumberCard::create(['label' => 'X', 'model_class' => NumberCardTargetRecord::class, 'function' => 'count']);

        $this
            ->withSession(['permissions' => [NumberCardTargetRecord::class => [0 => [[
                'model'       => NumberCardTargetRecord::class, 'level' => 0, 'only_creator' => false,
                'permissions' => ['select' => true, 'read' => true],
            ]]]], 'permissions_version' => '0|0|0|0', 'currentBranch' => null])
            ->actingAs($this->user);

        $this->postJson(route('numberCards.getValue', $card))->assertForbidden();

        $card->update(['is_shared_all' => true]);
        $this->postJson(route('numberCards.getValue', $card))->assertOk();
    }

    /** GAPA-2: kartu tanpa model sumber butuh visibilitas, yaitu dibagikan atau terpasang di desk yang terlihat. */
    public function test_custom_source_card_needs_share_or_a_visible_desk(): void {
        $card = NumberCard::create(['label' => 'Ghost', 'model_class' => 'App\\Models\\NonExistentClass', 'function' => 'count']);
        $post = fn () => $this->actingWith([])->post(route('numberCards.getValue', $card));

        $post()->assertForbidden();

        $dashboard = Dashboard::create(['title' => 'D', 'created_by_id' => $this->user->id]);
        Desk::create(['name' => 'Desk', 'icon' => 'Home', 'type' => DeskType::Custom, 'owner_id' => $this->user->id, 'dashboard_id' => $dashboard->id]);
        $dashboard->widgets()->create(['type' => 'card', 'number_card_id' => $card->id, 'order' => 0, 'width' => 'full']);
        app()->forgetInstance(DeskResolverService::class);

        $post()->assertOk();
    }

    /** Requirement 1.4: model_class sudah tidak exists -> empty state, bukan 500. */
    public function test_get_value_handles_missing_model_class_gracefully(): void {
        $card = NumberCard::create([
            'label'    => 'Ghost', 'model_class' => 'App\\Models\\NonExistentClass',
            'function' => 'count', 'is_shared_all' => true,
        ]);

        $response = $this->actingWith([])->post(route('numberCards.getValue', $card));

        $response->assertOk();
        $this->assertEquals(0.0, $response->json('value'));
    }
}
