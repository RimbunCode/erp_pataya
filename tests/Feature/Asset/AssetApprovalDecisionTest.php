<?php

namespace Tests\Feature\Asset;

use App\Contracts\SubmitableService;
use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Events\Asset\AssetValueAdjustmentApproved;
use App\Events\Core\ApprovalDecided;
use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategoryAccount;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\User\Role;
use App\Models\User\User;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Keputusan persetujuan manual harus mengeksekusi dokumen aset (approve) atau mengembalikannya ke draft (reject). */
class AssetApprovalDecisionTest extends TestCase {
    use RefreshDatabase;

    private User $approver;

    protected function setUp(): void {
        parent::setUp();
        Event::fake([ApprovalDecided::class, AssetValueAdjustmentApproved::class]);
        $this->approver = User::factory()->create();
    }

    #[Test]
    public function every_submitable_model_exposes_a_submitable_service(): void {
        $checked = 0;
        foreach (File::allFiles(app_path('Models')) as $file) {
            $class = 'App\\Models\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (! class_exists($class) || ! \in_array(Submitable::class, class_uses_recursive($class), true)) {
                continue;
            }
            // `??` pada properti yang tidak terlihat menghasilkan null tanpa error, sama seperti di controller.
            $service = $class::$service ?? null;
            $this->assertNotNull($service, "{$class}::\$service tidak terbaca dari luar");
            $this->assertTrue(is_subclass_of($service, SubmitableService::class), $class);
            $checked++;
        }
        $this->assertGreaterThan(10, $checked);
    }

    #[Test]
    #[DataProvider('decisions')]
    public function movement(string $decision): void {
        $asset    = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $source   = $asset->asset_location_id;
        $target   = AssetLocation::factory()->create()->id;
        $movement = AssetMovement::factory()->create();
        AssetMovementItem::factory()->create([
            'asset_movement_id'  => $movement->id,
            'asset_id'           => $asset->id,
            'source_location_id' => $source,
            'target_location_id' => $target,
        ]);

        $this->decideTwice($movement, $decision);

        $approved = $decision === 'approve';
        $this->assertStatus($approved ? [FormStatus::SUBMITTED] : [FormStatus::DRAFT], $movement);
        $this->assertSame($approved ? $target : $source, $asset->refresh()->asset_location_id);
        $this->assertSame($approved ? 1 : 0, (int) data_get($movement->items()->first()->applied_state, 'sequence', 0));
    }

    #[Test]
    #[DataProvider('decisions')]
    public function asset(string $decision): void {
        $asset = Asset::factory()->create([
            'available_for_use_date' => now()->subDay(),
        ]);

        $this->decideTwice($asset, $decision);

        $this->assertStatus($decision === 'approve' ? [FormStatus::ACTIVE] : [FormStatus::DRAFT], $asset);
    }

    #[Test]
    #[DataProvider('decisions')]
    public function repair_service(string $decision): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = AssetService::factory()->create(['asset_id' => $asset->id, 'type' => AssetServiceType::REPAIR]);

        $this->decideTwice($service, $decision);

        $approved = $decision === 'approve';
        $this->assertStatus($approved ? [FormStatus::NEED_CONFIRMATION] : [FormStatus::DRAFT], $service);
        $this->assertSame($approved, \in_array(FormStatus::OUT_OF_ORDER, $asset->refresh()->status, true));
    }

    #[Test]
    #[DataProvider('decisions')]
    public function value_adjustment(string $decision): void {
        $asset   = Asset::factory()->create(['gross_purchase_amount' => 5000]);
        $account = fn (string $root, string $type): string => tap((string) Str::ulid(), fn (string $id) => DB::table('accounts')->insert([
            'id' => $id, 'account_name' => $type, 'account_number' => $type, 'root_type' => $root, 'account_type' => $type,
            'report_type' => 'balance_sheet', 'created_at' => now(), 'updated_at' => now(),
        ]));
        AssetCategoryAccount::factory()->create([
            'asset_category_id'      => $asset->asset_category_id,
            'branch_id'              => $asset->branch()->id,
            'fixed_asset_account_id' => $account('asset', 'fixed_asset'),
        ]);
        $adjustment = AssetValueAdjustment::factory()->create([
            'asset_id'              => $asset->id,
            'current_asset_value'   => 5000,
            'new_asset_value'       => 6000,
            'difference_account_id' => $account('income', 'revaluation_gain'),
        ]);

        $this->decideTwice($adjustment, $decision);

        $approved = $decision === 'approve';
        $this->assertStatus($approved ? [FormStatus::SUBMITTED] : [FormStatus::DRAFT], $adjustment);
        Event::assertDispatchedTimes(AssetValueAdjustmentApproved::class, $approved ? 1 : 0);
        $this->assertSame($approved ? 1 : 0, DB::table('gl_posting_statuses')->where('referenceable_id', $adjustment->id)->count());
    }

    public static function decisions(): array {
        return ['approve' => ['approve'], 'reject' => ['reject']];
    }

    private function assertStatus(array $expected, Model $document): void {
        $this->assertSame($expected, array_values($document->refresh()->status));
    }

    /** Skema satu langkah, dokumen menunggu persetujuan, lalu keputusan yang sama dikirim dua kali. */
    private function decideTwice(Model $document, string $decision): void {
        $role = Role::create(['name' => 'Approver Aset', 'description' => '']);
        DB::table('user_role')->insert(['user_id' => $this->approver->id, 'role_id' => $role->id, 'created_at' => now(), 'updated_at' => now()]);

        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert([
            'id'    => $permissionId, 'module' => 'test', 'name' => class_basename($document), 'model' => $document::class,
            'route' => 'test', 'permissions' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $schemeId = (string) Str::ulid();
        DB::table('approval_schemes')->insert([
            'id'         => $schemeId, 'name' => 'Skema', 'permission_id' => $permissionId, 'name_model' => class_basename($document),
            'model'      => $document::class, 'is_active' => 1, 'trigger_on' => 'submit',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('approval_scheme_steps')->insert([
            'id'                => (string) Str::ulid(), 'sequence' => 0, 'approval_scheme_id' => $schemeId, 'approver_type' => 'role',
            'approverable_type' => Role::class, 'approverable_id' => $role->id, 'is_advanced' => 0,
            'created_at'        => now(), 'updated_at' => now(),
        ]);

        $document->forceFill(['created_by_id' => User::factory()->create()->id])->saveQuietly();
        $instance = ApprovalInstance::makeInstance($document);
        $document->update(['status' => FormStatus::NEED_APPROVAL]);
        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->firstOrFail();

        $send = fn (): TestResponse => $this->actingAs($this->approver)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $step->id), ['decision' => $decision, 'notes' => 'ok']);

        $send()->assertRedirect();
        $send();
        Event::assertDispatchedTimes(ApprovalDecided::class, 1);
    }
}
