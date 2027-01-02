<?php

namespace Tests\Feature\Asset;

use App\Enums\AssetServiceType;
use App\Enums\FormStatus;
use App\Events\Asset\AssetServiceCompleted;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceActivity;
use App\Models\Asset\AssetServiceConsumedItem;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTask;
use App\Models\Core\Branch;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemUnit;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\User\User;
use App\Services\Asset\AssetServiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AssetServiceServiceTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        AssetService::initPermissions();
    }

    #[Test]
    public function complete_accepts_a_legacy_completed_service_without_a_completed_activity(): void {
        Event::fake([AssetServiceCompleted::class]);
        $service = AssetService::factory()->create([
            'type'            => AssetServiceType::REPAIR,
            'asset_id'        => Asset::factory()->create(['status' => [FormStatus::ACTIVE]])->id,
            'status'          => [FormStatus::COMPLETED],
            'completion_date' => null,
        ]);

        (new AssetServiceService)->complete($service);

        $this->assertNotNull($service->fresh()->completion_date);
    }

    #[Test]
    public function update_keeps_the_id_of_an_existing_consumed_item(): void {
        $variant = ItemVariant::factory()->create();
        $unit    = Unit::create(['code' => 'PCS-ID', 'name' => 'Pieces', 'conversion_factor' => 1]);
        $rowUnit = ItemUnit::create(['item_id' => $variant->item_id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => Asset::factory()->create()->id]);
        $row     = $service->consumedItems()->create(['item_id' => $variant->id, 'item_unit_id' => $rowUnit->id, 'quantity' => 1, 'valuation_rate' => 0]);

        (new AssetServiceService)->update($service, ['consumedItems' => [
            ['id' => $row->id, 'item' => ['id' => $variant->id], 'unit' => ['id' => $rowUnit->id], 'quantity' => 2],
        ]]);

        $this->assertSame([$row->id], $service->consumedItems()->pluck('id')->all());
        $this->assertSame(2.0, (float) $row->fresh()->quantity);
    }

    #[Test]
    public function submit_rejects_repair_when_asset_status_terminal(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::SCRAPPED]]);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);

        $this->expectException(ValidationException::class);
        (new AssetServiceService)->submit($service);
    }

    #[Test]
    public function submit_repair_goes_through_approval_and_sets_out_of_order(): void {
        Event::fake([AssetServiceCompleted::class]);

        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);

        (new AssetServiceService)->submit($service);

        $asset->refresh();
        $this->assertTrue(\in_array(FormStatus::OUT_OF_ORDER, $asset->status, true));

        // [FIXED] onApproved() sebelumnya hanya meng-update status Asset terkait,
        // tidak pernah meng-update status AssetService sendiri -- dokumen tetap
        // "draft" walau submit() sukses tanpa error.
        // NEED_CONFIRMATION (spec asset-service-progress-workflow Req 1 AC2)
        // -- APPROVED tidak lagi persisten setelah onApproved().
        $service->refresh();
        $this->assertTrue(\in_array(FormStatus::NEED_CONFIRMATION, $service->status, true));
    }

    /**
     * SUBMITTED bukan status "siap pakai" yang sah -- Asset::onApproved()
     * (App\Services\Asset\AssetService) selalu default available_for_use_date
     * ke sekarang kalau kosong, jadi Asset ter-approve langsung ACTIVE, tidak
     * pernah nyangkut permanen di SUBMITTED. setOutOfOrder() sengaja TIDAK
     * mengizinkan transisi dari SUBMITTED.
     */
    #[Test]
    public function submit_repair_rejected_when_asset_status_submitted(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::SUBMITTED]]);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);

        $this->expectException(ValidationException::class);

        (new AssetServiceService)->submit($service);
    }

    /**
     * [FIXED] cancel() sebelumnya hanya meng-update status AssetService
     * sendiri jadi CANCELED, tidak pernah me-rollback status Asset yang
     * di-set onApproved() (setOutOfOrder()) -- Asset tertinggal permanen
     * di out_of_order walau servisnya sudah dibatalkan.
     */
    #[Test]
    public function cancel_repair_reactivates_asset(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);

        (new AssetServiceService)->submit($service);
        $asset->refresh();
        $this->assertTrue(\in_array(FormStatus::OUT_OF_ORDER, $asset->status, true));

        (new AssetServiceService)->cancel($service);

        $asset->refresh();
        $this->assertTrue(\in_array(FormStatus::ACTIVE, $asset->status, true));
        $this->assertFalse(\in_array(FormStatus::OUT_OF_ORDER, $asset->status, true));

        $service->refresh();
        $this->assertTrue(\in_array(FormStatus::CANCELED, $service->status, true));
    }

    #[Test]
    public function cancel_maintenance_task_reactivates_asset(): void {
        $asset       = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);
        $task        = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id]);
        $service     = AssetService::factory()->create([
            'type'                      => AssetServiceType::MAINTENANCE_TASK,
            'asset_id'                  => null,
            'asset_maintenance_task_id' => $task->id,
        ]);

        (new AssetServiceService)->submit($service);
        $asset->refresh();
        $this->assertTrue(\in_array(FormStatus::IN_MAINTENANCE, $asset->status, true));

        (new AssetServiceService)->cancel($service);

        $asset->refresh();
        $this->assertTrue(\in_array(FormStatus::ACTIVE, $asset->status, true));
        $this->assertFalse(\in_array(FormStatus::IN_MAINTENANCE, $asset->status, true));
    }

    /**
     * cancel() tidak boleh gagal walau Asset sudah bukan di status yang
     * di-set servis ini lagi (mis. sudah di-scrap manual di luar alur ini).
     */
    #[Test]
    public function cancel_does_not_fail_when_asset_status_already_changed(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);

        (new AssetServiceService)->submit($service);
        $asset->refresh();
        $asset->scrap();

        // fresh() (bukan $service dari sebelumnya) -- $service->asset lama
        // sudah ter-cache dari submit(), tidak tahu soal scrap() yang baru
        // saja terjadi lewat referensi $asset terpisah. Model baru per
        // request HTTP nyata tidak kena isu ini.
        (new AssetServiceService)->cancel($service->fresh());

        $service->refresh();
        $this->assertTrue(\in_array(FormStatus::CANCELED, $service->status, true));

        $asset->refresh();
        $this->assertTrue(\in_array(FormStatus::SCRAPPED, $asset->status, true));
    }

    #[Test]
    public function submit_maintenance_task_bypasses_approval_and_sets_in_maintenance(): void {
        $asset       = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);
        $task        = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id]);
        $service     = AssetService::factory()->create([
            'type'                      => AssetServiceType::MAINTENANCE_TASK,
            'asset_id'                  => null,
            'asset_maintenance_task_id' => $task->id,
        ]);

        (new AssetServiceService)->submit($service);

        $service->refresh();
        $this->assertTrue(\in_array(FormStatus::NEED_CONFIRMATION, $service->status, true));

        $asset->refresh();
        $this->assertTrue(\in_array(FormStatus::IN_MAINTENANCE, $asset->status, true));
    }

    #[Test]
    public function complete_rejects_when_checklist_incomplete(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER]]);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);
        AssetServiceActivity::factory()->create(['asset_service_id' => $service->id, 'status' => FormStatus::IN_PROGRESS]);

        $this->expectException(LogicException::class);
        (new AssetServiceService)->complete($service);
    }

    #[Test]
    public function complete_repair_with_capitalize_adds_cost_to_asset(): void {
        Event::fake([AssetServiceCompleted::class]);

        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER], 'additional_asset_cost' => 0]);
        $service = AssetService::factory()->create([
            'type'                   => AssetServiceType::REPAIR,
            'asset_id'               => $asset->id,
            'capitalize_repair_cost' => true,
            'increase_in_asset_life' => 6,
        ]);
        AssetServiceActivity::factory()->create(['asset_service_id' => $service->id, 'status' => FormStatus::COMPLETED]);
        AssetServiceConsumedItem::factory()->create([
            'asset_service_id' => $service->id,
            'quantity'         => 2,
            'valuation_rate'   => 500,
        ]);

        // fresh() -- AssetServiceActivity::booted() sinkron status lewat
        // instance $activity->assetService (fetch terpisah), BUKAN $service
        // yang di-genggam di sini. Di alur nyata ini otomatis fresh karena
        // storeActivity dan complete adalah 2 HTTP request terpisah.
        (new AssetServiceService)->complete($service->fresh());

        $asset->refresh();
        $this->assertEqualsWithDelta(1000.0, (float) $asset->additional_asset_cost, 0.001);
        $this->assertSame(6, $asset->increase_in_asset_life);
        Event::assertDispatched(AssetServiceCompleted::class, fn ($e) => $e->assetService->is($service));
    }

    #[Test]
    public function complete_maintenance_task_regenerates_next_service_and_updates_task(): void {
        $asset       = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);
        $task        = AssetMaintenanceTask::factory()->create([
            'asset_maintenance_id' => $maintenance->id,
            'periodicity'          => 30,
        ]);
        $service = (new AssetServiceService)->generateForTask($task);
        AssetServiceActivity::factory()->create(['asset_service_id' => $service->id, 'status' => FormStatus::COMPLETED]);

        // 20:00 UTC sudah hari berikutnya di Asia/Jakarta: tanggal selesai mengikuti zona jadwal.
        $this->travelTo('2026-12-26 20:00:00');
        (new AssetServiceService)->complete($service->fresh());

        $task->refresh();
        $this->assertSame('2026-12-27', $task->last_completion_date->toDateString());
        $this->assertSame('2027-01-26', $task->next_due_date->toDateString());
        $this->assertCount(1, $task->services()->get());
        $this->assertSame([FormStatus::ACTIVE], $asset->fresh()->status);

        $this->travelTo($task->next_due_date->clone()->subDay()->setTime(5, 0));
        $this->artisan('assets:activate-maintenance')->assertSuccessful();
        $this->assertCount(1, $task->services()->get());

        $this->travelTo($task->next_due_date->clone()->setTime(5, 0));
        $this->artisan('assets:activate-maintenance')->assertSuccessful();
        $this->artisan('assets:activate-maintenance')->assertSuccessful();

        $newService = $task->services()->whereKeyNot($service->id)->sole();
        $this->assertSame([FormStatus::NEED_CONFIRMATION], $newService->status);
        $this->assertSame([FormStatus::IN_MAINTENANCE], $asset->fresh()->status);
    }

    /** Keputusan pemilik produk 28 Desember 2026: pembatalan hanya menggeser jadwal, tanpa membuat servis. */
    #[Test]
    public function cancelling_a_running_maintenance_service_only_moves_the_schedule(): void {
        $asset       = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);
        $task        = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id, 'periodicity' => 30, 'last_completion_date' => null]);
        $service     = (new AssetServiceService)->generateForTask($task);
        $this->travelTo('2026-12-26 20:00:00');

        (new AssetServiceService)->cancel($service);

        $this->assertCount(1, $task->services()->get());
        $this->assertSame('2027-01-26', $task->fresh()->next_due_date->toDateString());
        $this->assertNull($task->fresh()->last_completion_date);
        $this->assertSame([FormStatus::ACTIVE], $asset->fresh()->status);
    }

    #[Test]
    public function activate_maintenance_only_creates_services_for_due_tasks_without_an_open_service(): void {
        $make = function (array $assetStatus, array $task = []): AssetMaintenanceTask {
            $asset       = Asset::factory()->create(['status' => $assetStatus]);
            $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);

            return AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id, 'next_due_date' => now()->subDay(), ...$task]);
        };
        $scrapped = $make([FormStatus::SCRAPPED]);
        $sold     = $make([FormStatus::SOLD]);
        $notDue   = $make([FormStatus::ACTIVE], ['next_due_date' => now()->addDays(5)]);
        $deleted  = $make([FormStatus::ACTIVE]);
        $deleted->delete();
        $unplanned = $make([FormStatus::ACTIVE]);
        $unplanned->assetMaintenance->delete();
        $drafted = $make([FormStatus::ACTIVE]);
        $manual  = AssetService::factory()->create(['type' => AssetServiceType::MAINTENANCE_TASK, 'asset_id' => null, 'asset_maintenance_task_id' => $drafted->id]);
        $due     = $make([FormStatus::ACTIVE]);
        // Perbaikan yang ditolak bukan servis terbuka.
        $rejected = $make([FormStatus::ACTIVE]);
        AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => null, 'asset_maintenance_task_id' => $rejected->id, 'status' => [FormStatus::REJECTED]]);

        $this->artisan('assets:activate-maintenance')->assertSuccessful();

        $this->assertSame([FormStatus::NEED_CONFIRMATION], $due->services()->sole()->status);
        $this->assertSame([FormStatus::DRAFT], $manual->fresh()->status);
        $this->assertSame(2, $rejected->services()->count());
        $this->assertSame(1, $drafted->services()->count());
        foreach ([$scrapped, $sold, $notDue, $deleted, $unplanned] as $skipped) {
            $this->assertSame(0, AssetService::where('asset_maintenance_task_id', $skipped->id)->count());
        }
    }

    #[Test]
    public function a_failed_submission_leaves_no_draft_and_does_not_stop_other_tasks(): void {
        [$failing, $other] = array_map(function () {
            $asset       = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
            $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);

            return AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id, 'next_due_date' => now()->subDay()]);
        }, [1, 2]);
        AssetService::updating(function (AssetService $service) use ($failing): void {
            if ($service->asset_maintenance_task_id === $failing->id) {
                throw new LogicException('gagal');
            }
        });

        $this->artisan('assets:activate-maintenance')->assertSuccessful();

        $this->assertSame(0, $failing->services()->count());
        $this->assertSame([FormStatus::NEED_CONFIRMATION], $other->services()->sole()->status);
    }

    #[Test]
    public function completing_one_of_two_open_services_keeps_the_status_of_the_other(): void {
        foreach ([AssetServiceType::REPAIR, AssetServiceType::MAINTENANCE_TASK] as $finishFirst) {
            $asset       = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
            $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);
            $task        = AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id, 'periodicity' => 30]);
            $repair      = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id]);
            (new AssetServiceService)->submit($repair);
            // Aset sedang diperbaiki: tugas perawatan tetap tersimpan tanpa mengubah status.
            $planned = (new AssetServiceService)->generateForTask($task);
            $this->assertSame([FormStatus::OUT_OF_ORDER], $asset->fresh()->status);

            $first = $finishFirst === AssetServiceType::REPAIR ? $repair : $planned;
            AssetServiceActivity::factory()->create(['asset_service_id' => $first->id, 'status' => FormStatus::COMPLETED]);
            (new AssetServiceService)->complete($first->fresh());

            $expected = $finishFirst === AssetServiceType::REPAIR ? FormStatus::IN_MAINTENANCE : FormStatus::OUT_OF_ORDER;
            $this->assertSame([$expected], $asset->fresh()->status);
        }
    }

    #[Test]
    public function complete_twice_is_rejected_without_double_cost(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER], 'additional_asset_cost' => 0]);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'capitalize_repair_cost' => true]);
        AssetServiceConsumedItem::factory()->create(['asset_service_id' => $service->id, 'quantity' => 2, 'valuation_rate' => 500]);
        AssetServiceActivity::factory()->create(['asset_service_id' => $service->id, 'status' => FormStatus::COMPLETED]);
        (new AssetServiceService)->complete($service->fresh());

        try {
            (new AssetServiceService)->complete($service->fresh());
            $this->fail('Selesai kedua harus ditolak.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertEqualsWithDelta(1000.0, (float) $asset->fresh()->additional_asset_cost, 0.001);
    }

    /** Keputusan pemilik produk 26 Desember 2026: servis lama `completed` tanpa tanggal selesai bisa diselesaikan. */
    #[Test]
    public function complete_accepts_a_completed_service_without_completion_date(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER]]);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'asset_id' => $asset->id, 'status' => [FormStatus::COMPLETED]]);
        AssetServiceActivity::withoutEvents(fn () => AssetServiceActivity::factory()->create(['asset_service_id' => $service->id, 'status' => FormStatus::COMPLETED]));

        (new AssetServiceService)->complete($service);

        $this->assertNotNull($service->fresh()->completion_date);
        $this->assertSame([FormStatus::ACTIVE], $asset->fresh()->status);
    }

    #[Test]
    public function complete_repair_does_not_generate_new_service(): void {
        Event::fake([AssetServiceCompleted::class]);

        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER]]);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);
        AssetServiceActivity::factory()->create(['asset_service_id' => $service->id, 'status' => FormStatus::COMPLETED]);

        (new AssetServiceService)->complete($service->fresh());

        $this->assertSame(1, AssetService::count());
    }

    #[Test]
    public function the_spare_part_rate_follows_the_unit_of_the_line(): void {
        [$itemVariant, $branch] = $this->makeItemVariantWithStock(readyQuantity: 2);
        // Stok disimpan per dus isi 12, harga 1.200 per dus.
        Stock::query()->where('item_variant_id', $itemVariant->id)->firstOrFail()
            ->update(['conversion_factor' => 12, 'stock_queue' => [['quantity' => 2, 'rate' => 1200]]]);
        $piece   = ItemUnit::query()->where('item_id', $itemVariant->item_id)->firstOrFail();
        $box     = ItemUnit::create(['item_id' => $itemVariant->item_id, 'unit_id' => $piece->unit_id, 'conversion_factor' => 12]);
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'branch_id' => $branch->id]);
        $rate    = new \ReflectionMethod(AssetServiceService::class, 'stockRate');

        $this->assertSame(100.0, $rate->invoke(new AssetServiceService, $service, $itemVariant->id, $piece->id));
        $this->assertSame(1200.0, $rate->invoke(new AssetServiceService, $service, $itemVariant->id, $box->id));
    }

    /**
     * @return array{0: ItemVariant, 1: Branch}
     */
    private function makeItemVariantWithStock(float $readyQuantity = 10): array {
        $item        = Item::factory()->create(['is_fixed_asset' => false, 'is_stock_item' => true]);
        $itemVariant = ItemVariant::factory()->create(['item_id' => $item->id, 'is_stock_item' => true]);
        $unit        = Unit::create(['code' => 'PCS-' . fake()->unique()->numerify('####'), 'name' => 'Pieces', 'conversion_factor' => 1, 'is_default' => true]);
        $itemUnit    = ItemUnit::create(['item_id' => $item->id, 'unit_id' => $unit->id, 'conversion_factor' => 1, 'is_default' => true]);
        $branch      = Branch::create(['name' => 'Test Branch', 'is_main_branch' => true]);
        $warehouse   = Warehouse::create([
            'branch_id' => $branch->id,
            'name'      => 'Test Warehouse',
            'code'      => 'WH-' . fake()->unique()->numerify('####'),
        ]);

        // ready_quantity = (quantity - rented_quantity) - reserved_quantity,
        // kolom GENERATED (storedAs) -- isi via `quantity` mentah, biarkan
        // rented/reserved default 0 supaya ready_quantity == quantity.
        // stock_queue WAJIB diisi -- Stock::boot() saved() hook baca
        // array_column($model->stock_queue, 'quantity') tanpa null-guard.
        Stock::create([
            'item_variant_id'   => $itemVariant->id,
            'warehouse_id'      => $warehouse->id,
            'item_unit_id'      => $itemUnit->id,
            'quantity'          => $readyQuantity,
            'conversion_factor' => 1,
            'stock_queue'       => [['quantity' => $readyQuantity, 'rate' => 1000]],
        ]);

        return [$itemVariant, $branch];
    }

    #[Test]
    public function start_work_succeeds_when_stock_available(): void {
        [$itemVariant, $branch] = $this->makeItemVariantWithStock(readyQuantity: 5);
        $asset                  = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service                = AssetService::factory()->create([
            'type'      => AssetServiceType::REPAIR,
            'asset_id'  => $asset->id,
            'branch_id' => $branch->id,
            'status'    => [FormStatus::NEED_CONFIRMATION],
        ]);
        AssetServiceConsumedItem::factory()->create([
            'asset_service_id' => $service->id,
            'item_id'          => $itemVariant->id,
            'quantity'         => 2,
        ]);

        $result = (new AssetServiceService)->startWork($service);

        $this->assertNotNull($result->start_date);
        $this->assertSame(1, $result->activities()->count());
        $this->assertSame(FormStatus::IN_PROGRESS, $result->activities()->first()->status);
        $this->assertTrue(\in_array(FormStatus::IN_PROGRESS, $result->status, true));
    }

    #[Test]
    public function start_work_rejects_when_no_stock(): void {
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $branch  = Branch::create(['name' => 'Test Branch', 'is_main_branch' => true]);
        $service = AssetService::factory()->create([
            'type'      => AssetServiceType::REPAIR,
            'asset_id'  => $asset->id,
            'branch_id' => $branch->id,
            'status'    => [FormStatus::NEED_CONFIRMATION],
        ]);
        // consumedItem TANPA Stock sama sekali.
        AssetServiceConsumedItem::factory()->create(['asset_service_id' => $service->id]);

        try {
            (new AssetServiceService)->startWork($service);
            $this->fail('Expected LogicException tidak dilempar.');
        } catch (LogicException) {
            // expected
        }

        $this->assertNull($service->fresh()->start_date);
        $this->assertSame(0, $service->fresh()->activities()->count());
    }

    /** Keputusan pemilik produk 26 Desember 2026, no. 42. */
    #[Test]
    public function start_work_without_spare_parts_is_allowed_only_from_need_confirmation(): void {
        $service = AssetService::factory()->create(['type' => AssetServiceType::REPAIR, 'status' => [FormStatus::NEED_CONFIRMATION]]);

        $this->assertTrue((new AssetServiceService)->hasStockAvailable($service));
        (new AssetServiceService)->startWork($service);
        $this->assertSame([FormStatus::IN_PROGRESS], $service->fresh()->status);

        $service->fresh()->update(['status' => [FormStatus::COMPLETED]]);
        $this->expectException(LogicException::class);
        (new AssetServiceService)->startWork($service->fresh());
    }

    #[Test]
    public function mark_waiting_parts_only_affects_need_confirmation(): void {
        $needConfirmation = AssetService::factory()->create(['status' => [FormStatus::NEED_CONFIRMATION]]);
        $item1            = AssetServiceConsumedItem::factory()->create(['asset_service_id' => $needConfirmation->id]);

        $alreadyInProgress = AssetService::factory()->create(['status' => [FormStatus::IN_PROGRESS]]);
        $item2             = AssetServiceConsumedItem::factory()->create(['asset_service_id' => $alreadyInProgress->id]);

        (new AssetServiceService)->markWaitingPartsForConsumedItems([$item1->id, $item2->id]);

        $this->assertTrue(\in_array(FormStatus::WAITING_PARTS, $needConfirmation->fresh()->status, true));
        $this->assertTrue(\in_array(FormStatus::IN_PROGRESS, $alreadyInProgress->fresh()->status, true));
        $this->assertFalse(\in_array(FormStatus::WAITING_PARTS, $alreadyInProgress->fresh()->status, true));
    }

    #[Test]
    public function complete_sets_completion_date_from_activity_action_date_not_now(): void {
        Event::fake([AssetServiceCompleted::class]);

        $asset   = Asset::factory()->create(['status' => [FormStatus::OUT_OF_ORDER]]);
        $service = AssetService::factory()->create([
            'type'     => AssetServiceType::REPAIR,
            'asset_id' => $asset->id,
        ]);
        $backdatedActionDate = now()->subDays(3)->startOfSecond();
        AssetServiceActivity::factory()->create([
            'asset_service_id' => $service->id,
            'status'           => FormStatus::COMPLETED,
            'action_date'      => $backdatedActionDate,
        ]);

        (new AssetServiceService)->complete($service->fresh());

        $service->refresh();
        $this->assertNotNull($service->completion_date);
        $this->assertTrue($service->completion_date->equalTo($backdatedActionDate));
    }

    /** Keputusan pemilik produk 29 Desember 2026: cabang dari lokasi aset, pembuat dari penanggung jawab tugas. */
    #[Test]
    public function maintenance_services_take_the_asset_branch_and_a_creator_from_the_schedule(): void {
        $branch   = Branch::create(['name' => 'Cabang', 'code' => 'CB']);
        $other    = Branch::create(['name' => 'Lain', 'code' => 'LN']);
        $assignee = User::factory()->create();
        $previous = User::factory()->create();
        $make     = function (array $asset, array $task = []): AssetMaintenanceTask {
            $maintenance = AssetMaintenance::factory()->create(['asset_id' => Asset::factory()->create(['status' => [FormStatus::ACTIVE], ...$asset])->id]);

            return AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id, 'next_due_date' => now()->subDay(), ...$task]);
        };
        $located   = ['asset_location_id' => AssetLocation::factory()->create(['branch_id' => $branch->id])->id];
        $assigned  = $make($located, ['assign_to_id' => $assignee->id]);
        $inherited = $make($located, ['assign_to_id' => null]);
        $nowhere   = $make(['asset_location_id' => null]);
        $old       = AssetService::factory()->create(['type' => AssetServiceType::MAINTENANCE_TASK, 'asset_id' => null, 'asset_maintenance_task_id' => $inherited->id, 'status' => [FormStatus::COMPLETED], 'created_by_id' => $previous->id]);
        // Cabang yang dikirim form (cabang aktif) kalah oleh cabang aset.
        $this->assertSame($branch->id, $old->branch_id);
        $old->update(['branch_id' => $other->id]);
        $this->assertSame($branch->id, $old->fresh()->branch_id);

        $this->artisan('assets:activate-maintenance')->assertSuccessful();

        $first = $assigned->services()->sole();
        $this->assertSame([$branch->id, $assignee->id], [$first->branch_id, $first->created_by_id]);
        $this->assertSame($previous->id, $inherited->services()->whereKeyNot($old->id)->sole()->created_by_id);
        $this->assertNull($nowhere->services()->sole()->branch_id);

        // Migrasi mengisi data lama, aman diulang.
        DB::table('asset_services')->update(['branch_id' => null]);
        $migration = require database_path('migrations/2026_12_29_100001_fill_branch_on_maintenance_asset_services.php');
        $migration->up();
        $migration->up();
        $this->assertSame($branch->id, $first->fresh()->branch_id);
        $this->assertNull($nowhere->services()->sole()->branch_id);
    }

    /** Keputusan pemilik produk 29 Desember 2026: simpan servis perawatan aset cabang lain ditolak; tanpa lokasi ikut cabang aktif. */
    #[Test]
    public function a_branch_user_cannot_save_a_maintenance_service_for_an_asset_in_another_branch(): void {
        $branch = Branch::create(['name' => 'Cabang', 'code' => 'CB']);
        $other  = Branch::create(['name' => 'Lain', 'code' => 'LN']);
        $task   = function (?string $branchId): AssetMaintenanceTask {
            $asset       = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => $branchId ? AssetLocation::factory()->create(['branch_id' => $branchId])->id : null]);
            $maintenance = AssetMaintenance::factory()->create(['asset_id' => $asset->id]);

            return AssetMaintenanceTask::factory()->create(['asset_maintenance_id' => $maintenance->id]);
        };
        // Kolom ini ada di MySQL (ditambah migrasi transaksi) tetapi tidak di SQLite; isinya selalu kosong.
        if (! Schema::hasColumn('assets', 'branch_id')) {
            Schema::table('assets', fn ($table) => $table->ulid('branch_id')->nullable());
        }
        [$own, $foreign, $nowhere] = [$task($branch->id), $task($other->id), $task(null)];
        $data                      = fn (AssetMaintenanceTask $task) => ['type' => 'maintenance_task', 'asset_maintenance_task_id' => $task->id, 'branch_id' => $branch->id];
        $rejected                  = function (\Closure $save): void {
            try {
                $save();
                $this->fail('Aset cabang lain harus ditolak.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('asset_maintenance_task_id', $e->errors());
            }
        };
        $user = User::factory()->create();
        $user->branches()->attach($branch->id);
        $this->actingAs($user)->withSession(['currentBranch' => $branch->id]);
        $service = new AssetServiceService;

        $rejected(fn () => $service->create($data($foreign)));
        $saved = $service->create($data($own));
        $rejected(fn () => $service->update($saved, $data($foreign)));
        $this->assertSame($own->id, $saved->fresh()->asset_maintenance_task_id);
        $this->assertSame($branch->id, $service->create($data($nowhere))->branch_id);
        // Buatan jadwal untuk aset tanpa lokasi tetap tanpa cabang.
        $this->assertNull($service->generateForTask($task(null))->branch_id);
    }
}
