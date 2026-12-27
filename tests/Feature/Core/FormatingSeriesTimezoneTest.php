<?php

namespace Tests\Feature\Core;

use App\Models\Core\FormatingSeries;
use App\Models\Core\Todo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Reset nomor dibandingkan di zona waktu perusahaan (GAPA-106): 1 Januari 00:00-07:00 WIB masih 31 Desember di UTC. */
class FormatingSeriesTimezoneTest extends TestCase {
    use RefreshDatabase;

    public function test_counter_does_not_restart_while_utc_is_still_in_the_previous_month(): void {
        FormatingSeries::query()->where('model', Todo::class)->delete();
        FormatingSeries::create(['name' => 'Todo', 'model' => Todo::class, 'format' => '@[yyyy]-@[mm]-@[iiii]', 'logs' => ['imy' => []]]);
        $this->travelTo('2026-12-31 18:00:00');

        $this->assertSame('2027-01-0001', FormatingSeries::generate(Todo::class, []));
        $this->assertSame('2027-01-0002', FormatingSeries::generate(Todo::class, []));
    }
}
