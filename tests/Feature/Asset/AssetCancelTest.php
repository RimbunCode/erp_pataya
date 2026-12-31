<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Events\Asset\AssetDepreciationDue;
use App\Http\Controllers\Asset\AssetController;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\Asset\AssetService as AssetServiceDocument;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Core\Branch;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\PostingProfile;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\DeliveryNoteItem;
use App\Models\Sales\SalesOrder;
use App\Models\Sales\SalesOrderItem;
use App\Models\User\User;
use App\Services\Asset\AssetMovementService;
use App\Services\Asset\AssetService;
use App\Services\Asset\AssetServiceService;
use App\Services\Asset\AssetValueAdjustmentService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BuildsAssetFixtures;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/** Spec asset-cancel-and-purchase-return, Requirement 1. */
class AssetCancelTest extends TestCase {
    use BuildsAssetFixtures, BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([
            PostingProfile::class, FiscalYear::class, FiscalPeriod::class, Asset::class, AssetMovement::class, AssetValueAdjustment::class, AssetServiceDocument::class,
            SalesOrder::class, DeliveryNote::class, SalesInvoice::class,
        ]);
        $this->enableEnginePosting();
    }

    /** Tengah tahun dan tengah hari: tahun UTC sama dengan tahun hari kerja perusahaan, tidak bergantung jam CI. */
    private function travelToMidYear(): void {
        $this->travelTo(now()->setDate(now()->year + 1, 6, 15)->setTime(5, 0));
    }

    private function cancel(Asset $asset): void {
        app(AssetService::class)->cancel($asset->fresh());
    }

    private function refusal(Asset $asset): string {
        try {
            $this->cancel($asset);
        } catch (ValidationException $e) {
            return $e->errors()['status'][0];
        }
        $this->fail('Pembatalan harus ditolak.');
    }

    public function test_can_cancel_only_after_approval_and_never_delete(): void {
        foreach ([FormStatus::SUBMITTED, FormStatus::ACTIVE, FormStatus::PARTIALLY_DEPRECIATED, FormStatus::FULLY_DEPRECIATED] as $status) {
            $this->assertTrue((new Asset)->forceFill(['status' => [$status]])->canCancel(), $status->value);
        }
        foreach ([FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED] as $status) {
            $this->assertFalse((new Asset)->forceFill(['status' => [$status]])->canCancel(), $status->value);
        }
        $this->assertFalse((new Asset)->canDelete());
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function blockedStates(): array {
        return [
            'disewakan sebagian' => [['asset_quantity' => 2, 'allow_bulk_quantity' => true, 'rental_quantity' => 1, 'status' => [FormStatus::ACTIVE, FormStatus::PARTIALLY_RENTED]], 'rented'],
            'terjual sebagian'   => [['asset_quantity' => 2, 'allow_bulk_quantity' => true, 'sold_quantity' => 1, 'status' => [FormStatus::ACTIVE, FormStatus::PARTIALLY_SOLD]], 'sold'],
            'terjual seluruhnya' => [['sold_quantity' => 1, 'status' => [FormStatus::SOLD]], 'sold'],
            'scrapped'           => [['status' => [FormStatus::SCRAPPED]], 'scrapped'],
            'issued'             => [['status' => [FormStatus::ISSUED]], 'issued'],
            'dalam perawatan'    => [['status' => [FormStatus::IN_MAINTENANCE]], 'in_maintenance'],
            'rusak'              => [['status' => [FormStatus::OUT_OF_ORDER]], 'out_of_order'],
        ];
    }

    #[DataProvider('blockedStates')]
    public function test_an_asset_in_use_is_refused_with_its_cause(array $attributes, string $state): void {
        $asset = Asset::factory()->create($attributes);

        $this->assertSame(__('asset/asset.cancel_blocked_state', ['code' => $asset->code, 'state' => __("asset/asset.cancel_states.{$state}")]), $this->refusal($asset));
        $this->assertFalse($asset->fresh()->isCanceled());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function documents(): array {
        return [
            'Asset Movement' => ['movement'], 'Value Adjustment' => ['adjustment'], 'Asset Service' => ['service'],
            'Sales Order'    => ['order'], 'Delivery Note' => ['delivery'], 'Sales Invoice' => ['invoice'],
        ];
    }

    /** Dokumen dengan status `$status` yang memakai aset; mengembalikan nomornya. */
    private function documentUsing(Asset $asset, string $kind, FormStatus $status): string {
        $attributes = ['status' => [$status]];
        $document   = match ($kind) {
            'movement'   => tap(AssetMovement::factory()->create($attributes), fn ($header) => AssetMovementItem::factory()->create(['asset_movement_id' => $header->id, 'asset_id' => $asset->id])),
            'adjustment' => AssetValueAdjustment::factory()->create(['asset_id' => $asset->id, ...$attributes]),
            'service'    => AssetServiceDocument::factory()->create(['asset_id' => $asset->id, ...$attributes]),
            'order'      => tap(SalesOrder::findOrFail(DeliveryNote::factory()->create()->referenceable_id), fn ($header) => SalesOrderItem::create([
                'sales_order_id' => $header->id, 'item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1, 'price' => 0,
            ])),
            'delivery' => tap(DeliveryNote::factory()->create(), fn ($header) => DeliveryNoteItem::factory()->create([
                'delivery_note_id' => $header->id, 'item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1,
            ])),
            'invoice' => tap(SalesInvoice::factory()->create(), fn ($header) => SalesInvoiceItem::factory()->create([
                'sales_invoice_id' => $header->id, 'item_id' => null, 'asset_id' => $asset->id, 'quantity' => 1,
            ])),
        };
        $code = "DOC-{$kind}-{$status->value}";
        $document->forceFill(['code' => $code, ...$attributes])->saveQuietly();

        return $code;
    }

    #[DataProvider('documents')]
    public function test_a_document_in_effect_blocks_until_it_is_canceled(string $kind): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $code  = $this->documentUsing($asset, $kind, FormStatus::NEED_APPROVAL);

        $this->assertSame(__('asset/asset.cancel_blocked_document', ['code' => $asset->code, 'document' => $code]), $this->refusal($asset));
    }

    #[DataProvider('documents')]
    public function test_draft_rejected_and_canceled_documents_do_not_block(string $kind): void {
        foreach ([FormStatus::DRAFT, FormStatus::REJECTED, FormStatus::CANCELED] as $status) {
            $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
            $this->documentUsing($asset, $kind, $status);

            $this->cancel($asset);

            $this->assertTrue($asset->fresh()->isCanceled(), $status->value);
        }
    }

    public function test_canceling_reverses_posted_depreciation_and_closes_every_schedule(): void {
        ['asset' => $asset, 'accum' => $accum] = $this->makeAssetWithAccounts(['calculate_depreciation' => true, 'is_depreciable' => true]);
        $schedule                              = fn (string $date) => AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => $date, 'depreciation_amount' => 100]);
        $posted                                = $schedule(now()->subDay()->toDateString());
        $this->artisan('assets:post-depreciation')->assertSuccessful();
        $failed = $schedule(now()->subDay()->toDateString());
        GlPostingStatus::create(['referenceable_type' => AssetDepreciationSchedule::class, 'referenceable_id' => $failed->id, 'status' => FormStatus::FAILED]);
        $future = $schedule(now()->addMonth()->toDateString());

        $this->cancel($asset);

        $asset = $asset->fresh();
        $this->assertSame([FormStatus::CANCELED], $asset->status);
        $this->assertNotNull($asset->canceled_at);
        $this->assertSame(0.0, $asset->accumulatedDepreciation());
        $this->assertSame(0, $asset->depreciationSchedules()->count());
        $this->assertEqualsWithDelta(0.0, (float) $accum->fresh()->balance_amount, 0.001);
        foreach ([$posted, $failed] as $row) {
            $this->assertSame(FormStatus::SKIPPED, GlPostingStatus::where('referenceable_id', $row->id)->sole()->status);
        }
        $this->assertNull(GlPostingStatus::where('referenceable_id', $future->id)->first());

        // Job yang telanjur antre tidak memposting apa pun.
        AssetDepreciationDue::dispatch($future, now());
        $this->assertSame(0.0, $asset->accumulatedDepreciation());
        $this->assertSame(0, $asset->depreciationSchedules()->count());
    }

    public function test_a_closed_period_refuses_the_cancel_without_changes(): void {
        $this->travelToMidYear();
        ['asset' => $asset] = $this->makeAssetWithAccounts();
        $schedule           = AssetDepreciationSchedule::factory()->create(['asset_id' => $asset->id, 'schedule_date' => now()->subDay(), 'depreciation_amount' => 100]);
        foreach (array_unique([now()->subDay()->year, now()->year]) as $year) {
            app(FiscalPeriodService::class)->generateYear($year);
        }
        $this->artisan('assets:post-depreciation')->assertSuccessful();
        app(FiscalPeriodService::class)->resolve(now())->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $this->switchPeriodEnforcement();

        $this->assertStringStartsWith(explode(':reason', __('asset/asset.cancel_period_closed'))[0], $this->refusal($asset));
        $this->assertContains(FormStatus::ACTIVE, $asset->fresh()->status);
        $this->assertSame(FormStatus::POSTED, GlPostingStatus::where('referenceable_id', $schedule->id)->sole()->status);
    }

    public function test_maintenance_stops_creating_services_and_the_asset_cannot_be_sold(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $task  = AssetMaintenanceTask::factory()->create([
            'asset_maintenance_id' => AssetMaintenance::factory()->create(['asset_id' => $asset->id])->id,
            'next_due_date'        => now()->subDay(),
        ]);
        $this->cancel($asset);

        $this->assertNull(app(AssetServiceService::class)->generateDueTask($task, now()->toDateString()));
        $this->expectException(ValidationException::class);
        $asset->fresh()->addSoldQuantity(1);
    }

    public function test_approving_a_sales_order_for_a_canceled_asset_is_refused(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::CANCELED]]);

        $this->expectException(ValidationException::class);
        Asset::assertNoneCanceled([$asset->id]);
    }

    public function test_a_canceled_asset_cannot_be_submitted_in_a_movement_or_value_adjustment(): void {
        $asset    = Asset::factory()->create(['status' => [FormStatus::CANCELED]]);
        $movement = AssetMovement::factory()->create(['status' => [FormStatus::DRAFT]]);
        AssetMovementItem::factory()->create(['asset_movement_id' => $movement->id, 'asset_id' => $asset->id]);
        $adjustment = AssetValueAdjustment::factory()->create(['asset_id' => $asset->id, 'status' => [FormStatus::DRAFT]]);

        foreach ([AssetMovementService::class => $movement, AssetValueAdjustmentService::class => $adjustment] as $service => $document) {
            try {
                app($service)->submit($document->fresh());
                $this->fail('Pengajuan harus ditolak.');
            } catch (ValidationException $e) {
                $this->assertSame(__('asset/asset.is_canceled', ['code' => $asset->code]), $e->errors()['items'][0]);
            }
        }
    }

    /** QA RT35A-1: controller tanpa service menjawab 422, bukan TypeError. */
    public function test_a_controller_without_a_service_refuses_the_cancel(): void {
        $asset      = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $reflection = new ReflectionClass(AssetController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('model')->setValue($controller, Asset::class);

        try {
            $controller->cancel($asset->id);
            $this->fail('Harus ditolak.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame(__('core/errors.cancel_not_allowed'), $e->getMessage());
        }
    }

    public function test_cancel_route_needs_the_cancel_permission_and_the_active_branch(): void {
        $other    = Branch::create(['name' => 'Cabang', 'code' => 'CB']);
        $asset    = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => AssetLocation::factory()->create(['branch_id' => $this->branch->id])->id]);
        $outsider = User::factory()->create();
        $outsider->branches()->attach($other->id);
        $send = fn (User $user, string $branchId, array $permissions) => $this->actingAs($user)
            ->withSession(['currentBranch' => $branchId, 'permissions_version' => '0|0|0|0', 'permissions' => [Asset::class => [0 => [[
                'model' => Asset::class, 'level' => 0, 'only_creator' => false, 'permissions' => array_fill_keys($permissions, true),
            ]]]]])
            ->withCookie('lang', 'en')
            ->put(route('assets.cancel', $asset));

        $send($this->user, $this->branch->id, ['select', 'read', 'write'])->assertForbidden();
        $send($outsider, $other->id, ['select', 'read', 'write', 'cancel'])->assertNotFound();
        $this->assertFalse($asset->fresh()->isCanceled());

        $send($this->user, $this->branch->id, ['select', 'read', 'write', 'cancel'])->assertRedirect();
        $this->assertTrue($asset->fresh()->isCanceled());
    }

    public function test_an_amended_split_piece_keeps_its_quantity_without_a_receipt(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_quantity' => 3, 'allow_bulk_quantity' => true]);
        $this->cancel($asset);

        $revision = $asset->fresh()->amend();

        $this->assertSame(3, (int) $revision->asset_quantity);
        $this->assertSame([FormStatus::DRAFT], $revision->status);
        $this->assertSame($asset->id, $revision->amended_from_id);
        $this->assertNull($revision->disposal_date);
    }
}
