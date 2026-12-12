<?php

namespace Tests\Feature\Migration;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Migration `add_unique_index_to_desks_dashboard_id`: satu Dashboard hanya
 * boleh dipakai satu Desk. Indeks dilepas lewat down() dulu supaya data ganda
 * lama bisa disiapkan, lalu up() membersihkannya.
 */
class DesksDashboardUniqueMigrationTest extends TestCase {
    use RefreshDatabase;

    private function migration(): object {
        return require database_path('migrations/2026_12_13_100000_add_unique_index_to_desks_dashboard_id.php');
    }

    private function insertDashboard(): string {
        $id = (string) Str::ulid();
        DB::table('dashboards')->insert(['id' => $id, 'title' => 'D', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function insertDesk(?string $dashboardId): string {
        $id = (string) Str::ulid();
        DB::table('desks')->insert([
            'id'           => $id,
            'name'         => 'Desk ' . $id,
            'icon'         => 'home',
            'type'         => 'custom',
            'dashboard_id' => $dashboardId,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        return $id;
    }

    public function test_unique_index_rejects_second_desk_on_same_dashboard(): void {
        $dashboard = $this->insertDashboard();
        $this->insertDesk($dashboard);

        $this->expectException(QueryException::class);
        $this->insertDesk($dashboard);
    }

    public function test_many_desks_without_dashboard_are_allowed(): void {
        $this->insertDesk(null);
        $this->insertDesk(null);

        $this->assertSame(2, DB::table('desks')->whereNull('dashboard_id')->count());
    }

    public function test_up_detaches_duplicates_and_keeps_first_desk_and_dashboard_rows(): void {
        $migration = $this->migration();
        $migration->down();

        $dashboard = $this->insertDashboard();
        $first     = $this->insertDesk($dashboard);
        $second    = $this->insertDesk($dashboard);
        $other     = $this->insertDesk($this->insertDashboard());

        $migration->up();

        $keep = min($first, $second);
        $drop = max($first, $second);
        $this->assertSame($dashboard, DB::table('desks')->where('id', $keep)->value('dashboard_id'));
        $this->assertNull(DB::table('desks')->where('id', $drop)->value('dashboard_id'));
        $this->assertNotNull(DB::table('desks')->where('id', $other)->value('dashboard_id'));
        $this->assertSame(1, DB::table('dashboards')->where('id', $dashboard)->count());
    }
}
