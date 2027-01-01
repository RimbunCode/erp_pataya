<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Http\Requests\Asset\AssetServiceActivityRequest;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetService;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketResponse;
use App\Models\User\User;
use App\Rules\NotInactiveUser;
use App\Services\Asset\Maintenance\AssetMaintenanceService;
use App\Services\Helpdesk\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Keputusan pemilik produk 1 Januari 2027: W5A-19, W5C-A3, AST-20, W6-1, W5C-A4. */
class QaSev21DecisionsBTest extends TestCase {
    use RefreshDatabase;

    public function test_an_inactive_user_cannot_be_newly_selected(): void {
        $inactive = User::factory()->create(['status' => FormStatus::INACTIVE]);
        $invited  = User::factory()->create(['status' => FormStatus::INVITED]);
        $passes   = fn (string $id, array $stored = []) => Validator::make(['user' => $id], ['user' => [new NotInactiveUser($stored)]])->passes();

        $this->assertFalse($passes($inactive->id));
        $this->assertTrue($passes($inactive->id, [$inactive->id]));
        $this->assertTrue($passes($invited->id));
        $this->assertTrue($passes(User::factory()->create()->id));
    }

    public function test_an_activity_dated_in_the_future_is_rejected(): void {
        $fails = fn (string $date) => Validator::make(['action_date' => $date], ['action_date' => (new AssetServiceActivityRequest)->rules()['action_date']])->fails();

        $this->assertTrue($fails(now()->addHour()->toJSON()));
        $this->assertFalse($fails(now()->toJSON()));
    }

    public function test_a_put_that_changes_the_ticket_is_recorded_once(): void {
        $this->actingAs(User::factory()->create());
        $ticket = Ticket::factory()->assignedToUser()->create(['subject' => 'Lama']);
        $data   = ['subject' => 'Baru', 'assign_to' => ['id' => $ticket->assign_to_id, 'type' => 'user']];

        app(TicketService::class)->update($ticket->fresh(), $data);
        app(TicketService::class)->update($ticket->fresh(), $data);

        $this->assertSame(['Baru'], TicketResponse::where('ticket_id', $ticket->id)->pluck('subject')->all());
    }

    public function test_open_services_keep_the_task_and_the_schedule(): void {
        AssetService::initPermissions();
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = new AssetMaintenanceService;
        $task    = $service->createTaskForAsset($asset->id, ['task_name' => 'Ganti oli', 'maintenance_type' => 'preventive', 'periodicity' => 30, 'next_due_date' => now()->addDays(30)]);
        $code    = $task->services()->sole()->code;

        foreach ([fn () => $service->deleteTask($task), fn () => $service->delete($task->assetMaintenance)] as $delete) {
            try {
                $delete();
                $this->fail('Penghapusan seharusnya ditolak.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString((string) $code, $e->errors()['delete'][0]);
            }
        }

        DB::table('asset_services')->update(['status' => json_encode([FormStatus::CANCELED->value])]);
        $service->deleteTask($task);
        $this->assertSoftDeleted($task);
    }

    public function test_a_second_schedule_is_rejected_and_a_deleted_one_comes_back_empty(): void {
        AssetService::initPermissions();
        $asset   = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $service = new AssetMaintenanceService;
        $first   = $service->create(['asset_id' => $asset->id]);
        $first->tasks()->create(['task_name' => 'Lama', 'maintenance_type' => 'preventive', 'periodicity' => 30, 'next_due_date' => now()]);

        try {
            $service->create(['asset_id' => $asset->id]);
            $this->fail('Jadwal kedua seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('asset.id', $e->errors());
        }

        $service->delete($first);
        $again = $service->create(['asset_id' => $asset->id]);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(0, $again->tasks()->count());
        $this->assertSame(1, AssetMaintenance::count());
    }
}
