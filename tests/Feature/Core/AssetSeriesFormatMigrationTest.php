<?php

namespace Tests\Feature\Core;

use App\Models\Asset\Asset;
use App\Models\Asset\AssetMovement;
use App\Models\Core\FormatingSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssetSeriesFormatMigrationTest extends TestCase {
    use RefreshDatabase;

    public function test_it_replaces_only_the_shared_default_format(): void {
        $this->storeSeries(Asset::class, '@[iiii]');
        $this->storeSeries(AssetMovement::class, 'PINDAH-@[iiii]');

        $migration = require database_path('migrations/2027_01_03_200001_distinguish_default_asset_series_formats.php');
        $migration->up();
        $migration->up();

        $this->assertSame('AST-@[iiii]/@[yy]', FormatingSeries::where('model', Asset::class)->value('format'));
        $this->assertSame('PINDAH-@[iiii]', FormatingSeries::where('model', AssetMovement::class)->value('format'));
        $this->assertMatchesRegularExpression('#^AST-0001/\d{2}$#', FormatingSeries::generate(Asset::class, []));
    }

    private function storeSeries(string $model, string $format): void {
        FormatingSeries::withoutGlobalScopes()->where('model', $model)->delete();
        FormatingSeries::create([
            'model'  => $model,
            'name'   => class_basename($model),
            'format' => $format,
            'logs'   => [FormatingSeries::generateKeyLogsForInit($model, $format) => []],
        ]);
    }
}
