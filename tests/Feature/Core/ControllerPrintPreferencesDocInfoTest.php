<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\CoreSetting;
use App\Models\Core\PrintTemplate;
use App\Models\Sales\SalesOrder;
use App\Models\User\User;
use App\Services\Core\Setting\SettingsService;
use BeyondCode\QueryDetector\QueryDetectorMiddleware;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\CreatesModuleSettingTables;
use Tests\TestCase;

class ControllerPrintPreferencesDocInfoTest extends TestCase {
    use CreatesModuleSettingTables;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([
            AppMiddleware::class,
            EnsureUserIsOnboarded::class,
            LanguageMiddleware::class,
            QueryDetectorMiddleware::class,
        ]);

        if (! Schema::hasTable('preferences')) {
            Schema::create('preferences', function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->text('value');
                $table->boolean('is_example')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('print_templates')) {
            Schema::create('print_templates', function (Blueprint $table): void {
                $table->char('id', 26)->primary();
                $table->string('name');
                $table->char('permission_id', 26)->nullable();
                $table->boolean('is_letter_head')->default(false);
                $table->char('letter_head_id', 26)->nullable();
                $table->string('name_model')->nullable();
                $table->string('model')->nullable();
                $table->longText('html')->nullable();
                $table->longText('css')->nullable();
                $table->json('template')->nullable();
                $table->json('used_relations')->nullable();
                $table->boolean('is_default')->default(false);
                $table->boolean('is_example')->default(false);
                $table->string('default_language')->nullable();
                $table->string('font_family')->nullable();
                $table->string('paper')->nullable();
                $table->string('page_number')->nullable();
                $table->string('orientation')->default('portrait');
                $table->double('width')->nullable();
                $table->double('height')->nullable();
                $table->double('margin_top')->nullable();
                $table->double('margin_bottom')->nullable();
                $table->double('margin_left')->nullable();
                $table->double('margin_right')->nullable();
                $table->boolean('show_absolute_values')->default(false);
                $table->string('unit')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('sales_orders')) {
            Schema::create('sales_orders', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('referenceable_type')->nullable();
                $table->char('referenceable_id', 26)->nullable();
                $table->char('customer_id', 26)->nullable();
                $table->string('customer_name')->nullable();
                $table->char('customer_branch_id', 26)->nullable();
                $table->string('customer_branch_name')->nullable();
                $table->char('reference_so_id', 26)->nullable();
                $table->boolean('is_rent')->default(false);
                $table->timestamp('date')->nullable();
                $table->timestamp('start_date')->nullable();
                $table->timestamp('end_date')->nullable();
                $table->text('external_note')->nullable();
                $table->string('currency_code')->nullable();
                $table->string('base_currency_code')->nullable();
                $table->double('exchange_rate')->nullable();
                $table->double('discount_amount')->default(0);
                $table->double('discount_rate')->default(0);
                $table->string('discount_on')->nullable();
                $table->double('amount')->default(0);
                $table->boolean('is_example')->default(false);
                $table->string('code')->nullable();
                $table->json('status')->nullable();
                $table->char('created_by_id', 26)->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('canceled_at')->nullable();
                $table->integer('revision_number')->default(0);
                $table->json('additional_data')->nullable();
                $table->string('submitted_format')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->char('id', 26)->primary();
                $table->string('name');
                $table->string('username')->nullable();
                $table->string('email')->unique();
                $table->timestamp('email_verified_at')->nullable();
                $table->string('password')->nullable();
                $table->string('remember_token', 100)->nullable();
                $table->string('status')->default('pending');
                $table->string('image')->nullable();
                $table->char('default_branch_id', 26)->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('branches')) {
            Schema::create('branches', function (Blueprint $table): void {
                $table->char('id', 26)->primary();
                $table->string('name');
                $table->nullableUlidMorphs('branchable');
                $table->boolean('is_main_branch')->default(false);
                $table->boolean('is_example')->default(false);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('user_branch')) {
            Schema::create('user_branch', function (Blueprint $table): void {
                $table->char('user_id', 26);
                $table->char('branch_id', 26);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('roles')) {
            Schema::create('roles', function (Blueprint $table): void {
                $table->char('id', 26)->primary();
                $table->string('name');
                $table->boolean('is_disabled')->default(false);
                $table->boolean('is_example')->default(false);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('user_role')) {
            Schema::create('user_role', function (Blueprint $table): void {
                $table->char('user_id', 26);
                $table->char('role_id', 26);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('permissions')) {
            Schema::create('permissions', function (Blueprint $table): void {
                $table->char('id', 26)->primary();
                $table->string('name');
                $table->string('model')->nullable();
                $table->string('module')->nullable();
                $table->json('permissions')->nullable();
                $table->boolean('is_submitable')->default(false);
                $table->boolean('allow_only_creator')->default(false);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('formating_series')) {
            Schema::create('formating_series', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->string('name');
                $table->string('model')->unique();
                $table->json('logs')->nullable();
                $table->string('format');
                $table->boolean('is_example')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('changelogs')) {
            Schema::create('changelogs', function (Blueprint $table): void {
                $table->char('id', 26)->primary();
                $table->string('version')->unique();
                $table->string('environment');
                $table->text('content_raw');
                $table->text('content_html');
                $table->timestamp('deployed_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('changelog_reads')) {
            Schema::create('changelog_reads', function (Blueprint $table): void {
                $table->char('id', 26)->primary();
                $table->char('changelog_id', 26);
                $table->char('user_id', 26);
                $table->timestamp('read_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->string('notifiable_type');
                $table->char('notifiable_id', 26);
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sales_order_items')) {
            Schema::create('sales_order_items', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->char('sales_order_id', 26)->nullable();
                $table->string('name')->nullable();
                $table->boolean('is_example')->default(false);
                $table->softDeletes();
                $table->timestamps();
            });
        }

        // RecordAuditLog listener mencatat audit log utk SEMUA model
        // created/updated tanpa syarat user terautentikasi -- User::factory()
        // di test ini memicunya. Stub tabel `logs` (test ini tidak pakai
        // RefreshDatabase). Skema identik migration create_logs_table +
        // add_action_to_logs_table.
        if (! Schema::hasTable('logs')) {
            Schema::create('logs', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->longText('activity');
                $table->json('comment_json')->nullable();
                $table->text('notes')->nullable();
                $table->string('type')->default('log');
                $table->string('action')->nullable();
                $table->json('data_before')->nullable();
                $table->json('data_after')->nullable();
                $table->ulidMorphs('loggable');
                $table->char('user_id', 26)->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
        $this->createModuleSettingTables();
    }

    public function test_print_response_contains_preferences_prop_with_correct_key_value_data(): void {
        $user          = User::factory()->create();
        $printTemplate = $this->createPrintTemplate();
        $salesOrder    = $this->createSalesOrder();

        app(SettingsService::class)->update(CoreSetting::class, [
            'company_name' => 'PT Test Company',
            'phone'        => '021-12345',
            'email'        => 'test@company.com',
        ]);

        $response = $this->actingAs($user)
            ->withSession(['permissions' => $this->makePermissions()])
            ->get(route('salesOrders.print', ['salesOrder' => $salesOrder->id, 'printTemplate' => $printTemplate->id]));

        $response->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page
                ->component('Core/Print')
                ->has('preferences')
                ->where('preferences.company_name', 'PT Test Company')
                ->where('preferences.phone', '021-12345')
                ->where('preferences.email', 'test@company.com'),
        );
    }

    /**
     * docInfo.doc_name berisi translation key path (mis. "sales.salesOrder.name"),
     * bukan nomor/kode dokumen — dipakai untuk resolve label via __() di
     * Controller::printPdf() dan token Handlebar {{docInfo.doc_name}}.
     */
    public function test_print_response_contains_doc_info_prop_with_translate_key(): void {
        $user          = User::factory()->create();
        $printTemplate = $this->createPrintTemplate();
        $salesOrder    = $this->createSalesOrder(['code' => 'SO-001/2025']);

        $response = $this->actingAs($user)
            ->withSession(['permissions' => $this->makePermissions()])
            ->get(route('salesOrders.print', ['salesOrder' => $salesOrder->id, 'printTemplate' => $printTemplate->id]));

        $response->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page
                ->component('Core/Print')
                ->has('docInfo')
                ->where('docInfo.doc_name', $salesOrder->translateKey . '.name'),
        );
    }

    /**
     * Slot "Dibuat oleh" (role="creator") di pratinjau klien dibaca dari prop
     * `creatorSignature`: hasil resolver yang sama dengan render PDF server,
     * dengan `date` selalu null.
     */
    public function test_print_response_contains_creator_signature_prop(): void {
        $user          = User::factory()->create(['name' => 'Pembuat Dokumen']);
        $printTemplate = $this->createPrintTemplate();
        $salesOrder    = $this->createSalesOrder(['created_by_id' => $user->id]);

        $response = $this->actingAs($user)
            ->withSession(['permissions' => $this->makePermissions()])
            ->get(route('salesOrders.print', ['salesOrder' => $salesOrder->id, 'printTemplate' => $printTemplate->id]));

        $response->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page
                ->component('Core/Print')
                ->where('creatorSignature.name', 'Pembuat Dokumen')
                ->where('creatorSignature.date', null)
                ->where('creatorSignature.hasSignature', false),
        );
    }

    public function test_print_response_creator_signature_is_null_without_creator(): void {
        $user          = User::factory()->create();
        $printTemplate = $this->createPrintTemplate();
        $salesOrder    = $this->createSalesOrder();

        $response = $this->actingAs($user)
            ->withSession(['permissions' => $this->makePermissions()])
            ->get(route('salesOrders.print', ['salesOrder' => $salesOrder->id, 'printTemplate' => $printTemplate->id]));

        $response->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page
                ->component('Core/Print')
                ->where('creatorSignature', null),
        );
    }

    private function createPrintTemplate(array $overrides = []): PrintTemplate {
        return PrintTemplate::create(array_merge([
            'name'           => 'Test Print Template',
            'name_model'     => 'SalesOrders',
            'model'          => SalesOrder::class,
            'is_default'     => true,
            'orientation'    => 'portrait',
            'used_relations' => ['_none'],
        ], $overrides));
    }

    private function createSalesOrder(array $overrides = []): SalesOrder {
        $id   = (string) Str::ulid();
        $data = array_merge([
            'id'         => $id,
            'code'       => 'SO-TEST-001',
            'date'       => now(),
            'status'     => json_encode(['draft']),
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);

        DB::table('sales_orders')->insert($data);

        return SalesOrder::withoutGlobalScopes()->find($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function makePermissions(): array {
        return [
            SalesOrder::class => [
                0 => [
                    [
                        'model'        => SalesOrder::class,
                        'level'        => 0,
                        'only_creator' => false,
                        'permissions'  => [
                            'select' => true,
                            'read'   => true,
                            'write'  => true,
                            'create' => true,
                            'delete' => true,
                            'print'  => true,
                        ],
                    ],
                ],
            ],
        ];
    }
}
