<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Migrasi widget bawaan: tanggal beku menjadi relatif, filter ubahan pengguna tidak disentuh. */
class DefaultDashboardWidgetFixTest extends TestCase {
    use RefreshDatabase;

    #[Test]
    public function hanya_kartu_bawaan_yang_menjadi_relatif(): void {
        $seeded = $this->card('Total SO Bulan Ini', ['operator' => 'between', 'startDate' => '2026-02-01', 'endDate' => '2026-02-28']);
        $today  = $this->card('Aktivitas Hari Ini', ['operator' => 'is', 'startDate' => '2026-02-10']);
        $edited = $this->card('Total PO Bulan Ini', ['operator' => 'between', 'startDate' => '2026-02-01', 'endDate' => '2026-02-15']);

        (require database_path('migrations/2026_12_24_100002_fix_default_dashboard_widgets.php'))->up();

        $this->assertSame('this_month', $this->relative($seeded));
        $this->assertSame('today', $this->relative($today));
        $this->assertNull($this->relative($edited));
    }

    /** @param  array<string, string>  $period */
    private function card(string $label, array $period): string {
        $id = (string) Str::ulid();
        DB::table('number_cards')->insert([
            'id'          => $id,
            'label'       => $label,
            'source_type' => 'document_type',
            'function'    => 'count',
            'filters'     => json_encode(['root' => ['k' => 'and', 'c' => ['f0' => ['k' => 'date', 'o' => 'in_period', 'v' => ['period' => 'day', ...$period]]]]]),
        ]);

        return $id;
    }

    private function relative(string $id): ?string {
        return json_decode((string) DB::table('number_cards')->where('id', $id)->value('filters'), true)['root']['c']['f0']['v']['relative'] ?? null;
    }
}
