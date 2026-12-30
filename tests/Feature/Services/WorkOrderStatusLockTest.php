<?php

namespace Tests\Feature\Services;

use App\Enums\FormStatus;
use App\Models\Service\WorkOrder;
use App\Models\User\User;
use App\Services\Service\WorkOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\RecordsRowLocks;
use Tests\TestCase;

/** Mulai dan selesai Work Order memeriksa status di bawah kunci barisnya (klik ganda ditolak). */
class WorkOrderStatusLockTest extends TestCase {
    use RecordsRowLocks, RefreshDatabase;

    public function test_a_second_start_or_completion_from_a_stale_instance_is_refused(): void {
        WorkOrder::initPermissions();
        $user = User::factory()->create();
        $this->actingAs($user);
        $workOrder = WorkOrder::create(['code' => 'WO-LOCK-1', 'date' => now(), 'created_by_id' => $user->id]);
        DB::table('work_orders')->where('id', $workOrder->id)->update(['status' => json_encode([FormStatus::PENDING->value])]);
        $service = app(WorkOrderService::class);

        foreach (['start' => 'started_at', 'complate' => 'completed_at'] as $action => $timestamp) {
            $stale = $workOrder->fresh();

            $log = $this->recordRowLocks(fn () => $service->$action($stale));

            $this->assertLessThan(\count($log), $this->firstTouch($log, 'work_orders', $workOrder->id));
            $first = $workOrder->fresh()->$timestamp;
            $this->travel(1)->minutes();
            try {
                $service->$action($stale);
                $this->fail("{$action} kedua seharusnya ditolak.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('status', $exception->errors());
            }
            $this->assertEquals($first, $workOrder->fresh()->$timestamp, $action);
        }
    }
}
