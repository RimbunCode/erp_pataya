<?php

namespace Tests\Feature\Core;

use App\Models\Asset\AssetCategory;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockEntryItem;
use App\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Judul kolom di panel cari dan pilihan kolom tidak pernah berupa kunci terjemahan mentah. */
class ColumnTitleFallbackTest extends TestCase {
    use RefreshDatabase;

    public function test_every_column_has_a_readable_title(): void {
        foreach ([AssetCategory::class, StockEntry::class, StockEntryItem::class] as $model) {
            $columns = array_column($model::getColumns(1), null, 'name');
            $this->assertSame('core.form.id', $columns['id']['titleTrans']);
            foreach ($columns as $name => $column) {
                $key = $column['titleTrans'] ?? null;
                $this->assertTrue($key === null ? ($column['title'] ?? '') !== '' : Utils::translate($key, 'id') !== $key, "{$model}.{$name}");
            }
        }
    }
}
