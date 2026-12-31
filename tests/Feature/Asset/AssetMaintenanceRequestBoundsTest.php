<?php

namespace Tests\Feature\Asset;

use App\Http\Requests\Asset\AssetMaintenanceRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Isian tugas perawatan yang ekstrem menjadi pesan validasi, bukan galat database atau tanggal yang berubah diam-diam. */
class AssetMaintenanceRequestBoundsTest extends TestCase {
    public function test_oversized_task_values_are_rejected(): void {
        $rules = array_filter((new AssetMaintenanceRequest)->rules(), fn (string $key) => str_starts_with($key, 'tasks.*.'), ARRAY_FILTER_USE_KEY);
        unset($rules['tasks.*.assign_to_id']);

        $errors = Validator::make(['tasks' => [[
            'task_name'        => str_repeat('a', 256),
            'maintenance_type' => str_repeat('a', 256),
            'periodicity'      => 4294967296,
            'next_due_date'    => '10000-01-01',
            'description'      => str_repeat('a', 16001),
        ]]], $rules)->errors();

        foreach (['task_name', 'maintenance_type', 'periodicity', 'next_due_date', 'description'] as $field) {
            $this->assertTrue($errors->has("tasks.0.{$field}"), $field);
        }
    }
}
