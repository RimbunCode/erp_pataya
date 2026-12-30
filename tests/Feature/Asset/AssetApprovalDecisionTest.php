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
use App\Models\Core\Branch;
use App\Models\User\Role;
use App\Models\User\User;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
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

    #[Test]
    public function resubmitting_a_rejected_document_opens_a_new_instance_and_keeps_the_history(): void {
        [$movement, $asset, $target] = $this->draftMovement();
        $this->scheme($movement);

        $first = $this->submit($movement);
        $this->decide($first, 'reject')->assertRedirect();
        $this->assertStatus([FormStatus::DRAFT], $movement);

        $second = $this->submit($movement);
        $this->assertNotSame($first->approval_instance_id, $second->approval_instance_id);
        $this->assertStatus([FormStatus::NEED_APPROVAL], $movement);
        $this->assertSame($second->approval_instance_id, $movement->fresh()->approvalable->id);
        $this->assertSame(
            ['rejected', 'pending'],
            ApprovalInstance::where('document_id', $movement->id)->orderBy('id')->get()->map(fn ($instance) => $instance->status->value)->all(),
        );

        // Hanya satu instance yang belum ditolak per dokumen, dijaga database.
        try {
            ApprovalInstance::findOrFail($second->approval_instance_id)->replicate(['open_marker'])->save();
            $this->fail('Instance kedua yang belum ditolak seharusnya ditolak database.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->decide($second, 'approve')->assertRedirect();
        $this->assertStatus([FormStatus::SUBMITTED], $movement);
        $this->assertSame($target, $asset->refresh()->asset_location_id);
    }

    #[Test]
    #[DataProvider('assetChanges')]
    public function a_movement_is_not_approved_when_the_asset_changed_after_submit(string $change): void {
        [$movement, $asset] = $this->draftMovement();
        $this->scheme($movement);
        $step = $this->submit($movement);

        match ($change) {
            'location'  => $asset->update(['asset_location_id' => AssetLocation::factory()->create()->id]),
            'status'    => $asset->update(['status' => [FormStatus::SCRAPPED]]),
            'custodian' => $asset->forceFill(['custodian_id' => User::factory()->create()->id])->saveQuietly(),
        };
        $location = $asset->fresh()->asset_location_id;

        $this->decide($step, 'approve')->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => __('asset/asset.changed_since_submit', ['code' => $asset->code])]);

        $this->assertStatus([FormStatus::NEED_APPROVAL], $movement);
        $this->assertSame($location, $asset->refresh()->asset_location_id);
        $this->assertSame('pending', $step->refresh()->status->value);
        $this->assertSame('pending', $step->approvalInstance->status->value);
        // Jalan keluarnya: tolak.
        $this->decide($step, 'reject')->assertRedirect();
        $this->assertStatus([FormStatus::DRAFT], $movement);
    }

    public static function assetChanges(): array {
        return ['lokasi' => ['location'], 'status' => ['status'], 'pemegang' => ['custodian']];
    }

    #[Test]
    public function a_value_adjustment_is_not_approved_when_the_book_value_changed_after_submit(): void {
        $asset      = Asset::factory()->create(['gross_purchase_amount' => 5000, 'net_purchase_amount' => 5000]);
        $adjustment = AssetValueAdjustment::factory()->create(['asset_id' => $asset->id, 'current_asset_value' => $asset->fresh()->bookValue(), 'new_asset_value' => $asset->fresh()->bookValue()]);
        $this->scheme($adjustment);
        $step = $this->submit($adjustment);

        $asset->update(['gross_purchase_amount' => 7000, 'net_purchase_amount' => 7000, 'additional_asset_cost' => 2000]);

        $this->decide($step, 'approve')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertStatus([FormStatus::NEED_APPROVAL], $adjustment);

        // Ajukan ulang memakai nilai buku yang baru, jadi selisihnya tidak basi.
        $this->decide($step, 'reject')->assertRedirect();
        $adjustment->refresh()->forceFill(['new_asset_value' => $asset->fresh()->bookValue()])->saveQuietly();
        $second = $this->submit($adjustment);
        $this->assertSame((float) $asset->fresh()->bookValue(), (float) $adjustment->refresh()->current_asset_value);
        $this->assertNotSame(5000.0, (float) $adjustment->current_asset_value);
        $this->decide($second, 'approve')->assertRedirect();
        $this->assertStatus([FormStatus::SUBMITTED], $adjustment);
    }

    #[Test]
    public function a_depreciation_status_added_while_waiting_does_not_block_approval(): void {
        [$movement, $asset] = $this->draftMovement();
        $this->scheme($movement);
        $step = $this->submit($movement);

        // Listener penyusutan menambahkan status, tidak mengganti `active`.
        $asset->update(['status' => [...$asset->fresh()->status, FormStatus::FULLY_DEPRECIATED]]);

        $this->decide($step, 'approve')->assertRedirect();
        $this->assertStatus([FormStatus::SUBMITTED], $movement);
    }

    #[Test]
    public function a_repair_is_not_approved_when_the_asset_was_scrapped_meanwhile(): void {
        $branch  = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => AssetLocation::factory()->create(['branch_id' => $branch->id])->id]);
        $service = AssetService::factory()->create(['asset_id' => $asset->id, 'type' => AssetServiceType::REPAIR, 'branch_id' => $branch->id]);
        $this->scheme($service);
        $step = $this->submit($service);

        $asset->update(['status' => [FormStatus::SCRAPPED]]);

        $this->decide($step, 'approve')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertStatus([FormStatus::NEED_APPROVAL], $service);
        $this->assertSame([FormStatus::SCRAPPED], array_values($asset->refresh()->status));
    }

    /** @return array{AssetMovement, Asset, string} */
    private function draftMovement(): array {
        $asset    = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $target   = AssetLocation::factory()->create()->id;
        $movement = AssetMovement::factory()->create();
        AssetMovementItem::factory()->create([
            'asset_movement_id'  => $movement->id,
            'asset_id'           => $asset->id,
            'source_location_id' => $asset->asset_location_id,
            'target_location_id' => $target,
        ]);

        return [$movement, $asset, $target];
    }

    public static function decisions(): array {
        return ['approve' => ['approve'], 'reject' => ['reject']];
    }

    private function assertStatus(array $expected, Model $document): void {
        $this->assertSame($expected, array_values($document->refresh()->status));
    }

    private function decideTwice(Model $document, string $decision): void {
        $this->scheme($document);
        $document->forceFill(['created_by_id' => User::factory()->create()->id])->saveQuietly();
        $instance = ApprovalInstance::makeInstance($document);
        $document->update(['status' => FormStatus::NEED_APPROVAL]);
        $step = ApprovalInstanceStep::where('approval_instance_id', $instance->id)->firstOrFail();

        $this->decide($step, $decision)->assertRedirect();
        $this->decide($step, $decision);
        Event::assertDispatchedTimes(ApprovalDecided::class, 1);
    }

    /** Skema satu langkah untuk jenis dokumen ini. */
    private function scheme(Model $document): void {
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
    }

    private function decide(ApprovalInstanceStep $step, string $decision): TestResponse {
        return $this->actingAs($this->approver)
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->postJson(route('approvalInstances.decision', $step->id), ['decision' => $decision, 'notes' => 'ok']);
    }

    /** Ajukan lewat Service sungguhan (snapshot aset ikut tersimpan), lalu kembalikan step yang menunggu. */
    private function submit(Model $document): ApprovalInstanceStep {
        $this->actingAs(User::factory()->create());
        $document->forceFill(['created_by_id' => auth()->id()])->saveQuietly();
        $document::initPermissions();
        app($document::$service)->submit($document->fresh());

        return $document->fresh()->approvalable->steps()->firstOrFail();
    }
}
