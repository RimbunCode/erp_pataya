<?php

namespace Tests\Feature\Core;

use App\Exceptions\Core\BusinessRuleException;
use App\Models\Asset\Maintenance\AssetMaintenance;
use App\Models\Asset\Maintenance\AssetMaintenanceTeam;
use App\Models\Helpdesk\Ticket;
use App\Services\Helpdesk\TicketService;
use App\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QaSev21GuardsTest extends TestCase {
    use RefreshDatabase;

    public function test_a_maintenance_team_in_use_cannot_be_deleted(): void {
        $team = AssetMaintenanceTeam::factory()->create();
        AssetMaintenance::factory()->create(['maintenance_team_id' => $team->id]);

        $this->expectException(BusinessRuleException::class);
        // Halaman daftar dan rincian menghapus lewat model (`Controller::destroyRecord`), bukan lewat service.
        $team->delete();
    }

    public function test_a_done_ticket_cannot_be_changed(): void {
        $ticket = Ticket::factory()->create(['status' => 'done']);

        $this->expectException(BusinessRuleException::class);
        app(TicketService::class)->update($ticket, ['subject' => 'Diubah']);
    }

    public function test_translated_options_are_read_per_value(): void {
        $options = Utils::translateOptions('inventory.category.types');

        $this->assertSame('Vehicle', $options['vehicle']);
        $this->assertSame([], Utils::translateOptions('inventory.category.tidak_ada'));
    }
}
