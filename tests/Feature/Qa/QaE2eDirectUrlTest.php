<?php

namespace Tests\Feature\Qa;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Core\File;
use App\Models\Core\PrintTemplate;
use App\Models\Core\Tag;
use App\Models\CRM\Lead;
use App\Models\Inventory\ItemVariant;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Models\Service\WorkOrder;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Temuan uji e2e 21 Desember 2026: halaman `create` dan endpoint JSON yang dibuka langsung dari browser
 * (T-LANG-17, T-RBAC2-6, T-PURCHASE2-2, T-SETTINGS-22).
 */
class QaE2eDirectUrlTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([HandleInertiaRequests::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class, AppMiddleware::class]);

        $grant       = [0 => [['level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true]]]];
        $permissions = array_fill_keys([
            User::class, Supplier::class, Customer::class, Lead::class, WorkOrder::class, Branch::class,
            PrintTemplate::class, ItemVariant::class, Tag::class, File::class,
        ], $grant);

        $this->actingAs(User::factory()->create())
            ->withSession(['permissions' => $permissions, 'permissions_version' => '0|0|0|0'])
            ->withCookie('lang', 'en');
    }

    public function test_dialog_only_create_pages_redirect_to_their_list(): void {
        foreach (['users', 'suppliers', 'customers', 'leads', 'workOrders', 'branches', 'printTemplates'] as $name) {
            $this->get(route("{$name}.create"))->assertRedirect(route("{$name}.index", ['create' => 1]));
        }
        $this->get(route('itemVariants.create'))->assertRedirect(route('items.index'));
    }

    public function test_urls_without_a_page_redirect_to_dashboard(): void {
        foreach (['files.index', 'files.create', 'tags.index', 'tags.create', 'notifications.index'] as $route) {
            $this->get(route($route), ['Accept' => 'text/html'])->assertRedirect(route('dashboard'));
        }
    }

    public function test_json_callers_still_get_json(): void {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json, text/plain, */*'];

        $this->get(route('notifications.index'), $ajax)->assertOk()->assertJsonStructure(['notifications', 'unread_count']);
        $this->get(route('files.index'), $ajax)->assertOk()->assertJson([]);
        $this->get(route('tags.index'), $ajax)->assertOk()->assertJson([]);
    }
}
