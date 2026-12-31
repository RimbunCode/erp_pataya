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
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\ApprovalInstanceStep;
use App\Models\Core\Branch;
use App\Models\Inventory\Item;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Asset\AssetValueAdjustmentService;
use App\Services\Core\BranchScopeCache;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AffiliatesWithMainBranch;
use Tests\TestCase;

/** Keputusan persetujuan manual harus mengeksekusi dokumen aset (approve) atau mengembalikannya ke draft (reject). */
class AssetApprovalDecisionTest extends TestCase {
    use AffiliatesWithMainBranch, RefreshDatabase;

    private User $approver;

    protected function setUp(): void {
        parent::setUp();
        Event::fake([ApprovalDecided::class, AssetValueAdjustmentApproved::class]);
        $this->approver = User::factory()->create();
        $main           = $this->affiliateWithMainBranch($this->approver);
        session(['currentBranch' => $main->id]);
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
        $this->assertStatus($approved ? [FormStatus::SUBMITTED] : [FormStatus::REJECTED], $movement);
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

        $this->assertStatus($decision === 'approve' ? [FormStatus::ACTIVE] : [FormStatus::REJECTED], $asset);
    }

    #[Test]
    #[DataProvider('decisions')]
    public function repair_service(string $decision): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = AssetService::factory()->create(['asset_id' => $asset->id, 'type' => AssetServiceType::REPAIR]);

        $this->decideTwice($service, $decision);

        $approved = $decision === 'approve';
        $this->assertStatus($approved ? [FormStatus::NEED_CONFIRMATION] : [FormStatus::REJECTED], $service);
        $this->assertSame($approved, \in_array(FormStatus::OUT_OF_ORDER, $asset->refresh()->status, true));
    }

    #[Test]
    #[DataProvider('decisions')]
    public function value_adjustment(string $decision): void {
        $asset   = Asset::factory()->create(['gross_purchase_amount' => 5000, 'status' => [FormStatus::ACTIVE]]);
        $account = fn (string $root, string $type): string => tap((string) Str::ulid(), fn (string $id) => DB::table('accounts')->insert([
            'id'          => $id, 'account_name' => $type, 'account_number' => $type, 'root_type' => $root, 'account_type' => $type,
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
        $this->assertStatus($approved ? [FormStatus::SUBMITTED] : [FormStatus::REJECTED], $adjustment);
        Event::assertDispatchedTimes(AssetValueAdjustmentApproved::class, $approved ? 1 : 0);
        $this->assertSame($approved ? 1 : 0, DB::table('gl_posting_statuses')->where('referenceable_id', $adjustment->id)->count());
    }

    #[Test]
    #[DataProvider('assetDocuments')]
    public function a_rejected_document_is_revised_by_amend_and_cannot_be_submitted_again(string $type): void {
        [$document, $asset] = $this->draft($type);
        $this->scheme($document);
        $before = $asset->fresh()->only(['status', 'asset_location_id', 'custodian_id', 'gross_purchase_amount']);
        $this->decide($this->submit($document), 'reject')->assertRedirect();
        $this->assertStatus([FormStatus::REJECTED], $document);

        try {
            app($document::$service)->submit($document->fresh());
            $this->fail('Dokumen ditolak tidak boleh diajukan lagi.');
        } catch (ValidationException $e) {
            $this->assertSame(__('core/errors.submit_not_draft'), $e->validator->errors()->first());
        }

        $code     = $document->fresh()->code;
        $rows     = $type === 'movement' ? $document->items()->count() : 0;
        $consumed = $type === 'repair' ? AssetServiceConsumedItem::factory()->create(['asset_service_id' => $document->id]) : null;

        // Lewat route amend sungguhan.
        $class = $document::class;
        $flags = [['model' => $class, 'level' => 0, 'only_creator' => false, 'permissions' => ['read' => true, 'write' => true, 'create' => true, 'amend' => true]]];
        $route = Str::camel(class_basename($class));
        $this->actingAs($this->approver)
            ->withSession(['currentBranch' => session('currentBranch'), 'permissions' => [$class => [0 => $flags]]])
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->put(route(Str::plural($route) . '.amend', $document->id))
            ->assertRedirect();
        $revised = $class::withoutGlobalScope('branch')->where('amended_from_id', $document->id)->firstOrFail();
        if ($consumed) {
            $copy = $revised->consumedItems()->firstOrFail();
            $this->assertSame([$consumed->item_id, (float) $consumed->quantity], [$copy->item_id, (float) $copy->quantity]);
        }

        $this->assertStatus([FormStatus::DRAFT], $revised);
        $this->assertSame("{$code}-1", $revised->code);
        $this->assertSame($document->id, $revised->amended_from_id);
        $this->assertNull($revised->submitted_at);
        $this->assertStatus([FormStatus::REJECTED], $document);
        // Pada dokumen Asset, asetnya adalah dokumennya sendiri.
        if ($type !== 'asset') {
            $this->assertEquals($before, $asset->fresh()->only(array_keys($before)), 'tolak dan amend tidak mengubah aset');
        }
        if ($type === 'movement') {
            $this->assertSame($rows, $revised->items()->count());
            $this->assertSame($rows, $document->items()->count());
            $this->assertNull($revised->items()->first()->applied_state);
        }

        // Revisinya berjalan normal: diajukan (instance sendiri) dan disetujui.
        $this->decide($this->submit($revised), 'approve')->assertRedirect();
        $this->assertSame("{$code}-1", $revised->refresh()->code, 'nomor tetap, hanya bertambah nomor versi');
        $this->assertNotContains(FormStatus::NEED_APPROVAL, $revised->refresh()->status);
        $this->assertNotContains(FormStatus::DRAFT, $revised->status);
    }

    public static function assetDocuments(): array {
        return ['movement' => ['movement'], 'penyesuaian nilai' => ['adjustment'], 'perbaikan' => ['repair'], 'aset' => ['asset']];
    }

    /** @return array{Model, Asset} */
    private function draft(string $type): array {
        if ($type === 'movement') {
            [$movement, $asset] = $this->draftMovement();

            return [$movement, $asset];
        }
        $branch = Branch::create(['name' => 'Cabang A', 'code' => 'CA']);
        $asset  = Asset::factory()->create([
            'status'                => $type === 'asset' ? [FormStatus::DRAFT] : [FormStatus::ACTIVE],
            'asset_location_id'     => AssetLocation::factory()->create(['branch_id' => $branch->id])->id,
            'item_id'               => $type === 'asset' ? Item::factory()->create()->id : null,
            'gross_purchase_amount' => 5000,
            'net_purchase_amount'   => 5000,
        ]);

        return [match ($type) {
            'asset'      => $asset,
            'repair'     => AssetService::factory()->create(['asset_id' => $asset->id, 'type' => AssetServiceType::REPAIR, 'branch_id' => $branch->id]),
            'adjustment' => AssetValueAdjustment::factory()->create(['asset_id' => $asset->id, 'current_asset_value' => $asset->fresh()->bookValue(), 'new_asset_value' => $asset->fresh()->bookValue()]),
        }, $asset];
    }

    #[Test]
    public function a_submitted_value_adjustment_cannot_be_submitted_again(): void {
        [$adjustment, $asset] = $this->draft('adjustment');
        app(AssetValueAdjustmentService::class)->submit($this->numbered($adjustment));
        $value = $adjustment->fresh()->current_asset_value;
        $asset->update(['gross_purchase_amount' => 9000, 'net_purchase_amount' => 9000, 'additional_asset_cost' => 4000]);

        try {
            app(AssetValueAdjustmentService::class)->submit($adjustment->fresh());
            $this->fail('Submit ulang harus ditolak.');
        } catch (ValidationException) {
        }

        $this->assertEquals($value, $adjustment->fresh()->current_asset_value);
    }

    #[Test]
    #[DataProvider('assetDocuments')]
    public function a_document_that_left_draft_can_neither_be_updated_nor_amended(string $type): void {
        [$document] = $this->draft($type);
        $document->forceFill(['status' => [FormStatus::NEED_APPROVAL]])->saveQuietly();
        $document = $document->fresh();

        foreach ([
            'core/errors.amend_not_allowed' => fn () => $document->amend(),
            'core/errors.update_not_draft'  => fn () => $type === 'asset'
                ? DB::transaction(fn () => $document->lockDraft('core/errors.update_not_draft'))
                : app($document::$service)->update($document, []),
        ] as $message => $attempt) {
            try {
                $attempt();
                $this->fail("Seharusnya ditolak: {$message}");
            } catch (ValidationException $e) {
                $this->assertSame(__($message), $e->validator->errors()->first());
            }
        }
        $this->assertSame(1, $document::class::withoutGlobalScope('branch')->count());
    }

    #[Test]
    public function submitting_a_movement_of_an_inactive_asset_is_a_validation_error_not_a_server_error(): void {
        [$movement, $asset] = $this->draftMovement();
        $this->numbered($movement);
        $asset->update(['status' => [FormStatus::SUBMITTED]]);

        $flags = [['model' => AssetMovement::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['read' => true, 'write' => true, 'submit' => true]]];
        $this->actingAs($this->approver)
            ->withSession(['currentBranch' => session('currentBranch'), 'permissions' => [AssetMovement::class => [0 => $flags]]])
            ->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, LanguageMiddleware::class])
            ->putJson(route('assetMovements.submit', $movement->id))
            ->assertUnprocessable()->assertJsonValidationErrors(['items' => __('asset/movement.asset_must_be_active', ['code' => $asset->code])]);
        $this->assertStatus([FormStatus::DRAFT], $movement);
    }

    #[Test]
    public function a_user_outside_the_document_branch_gets_404_and_a_main_branch_user_can_decide(): void {
        $main       = $this->approver->branches()->firstOrFail();
        $other      = Branch::create(['name' => 'Cabang B', 'code' => 'CB']);
        [$movement] = $this->draftMovement();
        $movement->forceFill(['branch_id' => $other->id])->saveQuietly();
        $this->scheme($movement);
        $step = $this->submit($movement);
        $own  = Branch::create(['name' => 'Cabang C', 'code' => 'CC']);
        $this->approver->branches()->sync([$own->id]);
        BranchScopeCache::forget();
        session(['currentBranch' => $own->id]);

        $this->decide($step, 'approve')->assertNotFound();
        $this->assertSame('pending', $step->refresh()->status->value);

        $this->approver->branches()->attach($main->id);
        BranchScopeCache::forget();
        $this->decide($step, 'approve')->assertRedirect();
        $this->assertStatus([FormStatus::SUBMITTED], $movement);
    }

    private function numbered(Model $document): Model {
        $document::initPermissions();

        return $document->fresh();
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
        $this->assertStatus([FormStatus::REJECTED], $movement);
    }

    public static function assetChanges(): array {
        return ['lokasi' => ['location'], 'status' => ['status'], 'pemegang' => ['custodian']];
    }

    #[Test]
    public function a_value_adjustment_is_not_approved_when_the_book_value_changed_after_submit(): void {
        $asset      = Asset::factory()->create(['gross_purchase_amount' => 5000, 'net_purchase_amount' => 5000, 'status' => [FormStatus::ACTIVE]]);
        $adjustment = AssetValueAdjustment::factory()->create(['asset_id' => $asset->id, 'current_asset_value' => $asset->fresh()->bookValue(), 'new_asset_value' => $asset->fresh()->bookValue()]);
        $this->scheme($adjustment);
        $step = $this->submit($adjustment);

        $asset->update(['gross_purchase_amount' => 7000, 'net_purchase_amount' => 7000, 'additional_asset_cost' => 2000]);

        $this->decide($step, 'approve')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertStatus([FormStatus::NEED_APPROVAL], $adjustment);

        $this->decide($step, 'reject')->assertRedirect();
        $this->assertStatus([FormStatus::REJECTED], $adjustment);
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
        $submitter = User::factory()->create();
        $this->affiliateWithMainBranch($submitter);
        $this->actingAs($submitter);
        $document->forceFill(['created_by_id' => $submitter->id])->saveQuietly();
        $document::initPermissions();
        app($document::$service)->submit($document->fresh());

        return $document->fresh()->approvalable->steps()->firstOrFail();
    }
}
