<?php

namespace Tests\Feature\Asset;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssetDepreciationRateMigrationTest extends TestCase {
    use RefreshDatabase;

    public function test_per_period_rates_become_annual(): void {
        // Kembali ke bentuk sebelum migrasi, yang menambah kolom ini sendiri.
        Schema::table('assets', fn (Blueprint $table) => $table->dropColumn('manual_depreciation_amount'));

        $ids = [];
        foreach (['monthly' => [1.5, 1], 'fraction' => [0.05, 3], 'capped' => [20, 1], 'yearly' => [25, 12]] as $key => [$rate, $frequency]) {
            $ids[$key] = (string) Str::ulid();
            DB::table('assets')->insert([
                'id'                        => $ids[$key], 'asset_name' => $key, 'code' => $key, 'rate_of_depreciation' => $rate,
                'frequency_of_depreciation' => $frequency,
            ]);
        }

        $migration = require database_path('migrations/2026_12_31_200001_add_manual_depreciation_amount_to_assets_table.php');
        $migration->up();

        $rates = fn (): array => array_map(fn (string $id): float => (float) DB::table('assets')->where('id', $id)->value('rate_of_depreciation'), $ids);
        $this->assertSame(['monthly' => 18.0, 'fraction' => 20.0, 'capped' => 100.0, 'yearly' => 25.0], $rates());

        // Termasuk tarif rendah yang diisi sesudah migrasi: per periodenya di bawah 1 persen.
        DB::table('assets')->where('id', $ids['monthly'])->update(['rate_of_depreciation' => 5]);
        $migration->down();
        $migration->up();

        $this->assertSame(['monthly' => 5.0, 'fraction' => 20.0, 'capped' => 100.0, 'yearly' => 25.0], $rates());
    }
}
