<?php

namespace Tests\Feature\Core;

use App\Models\Core\Todo;
use App\Models\Sales\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Migrasi perapian dokumen rujukan pada log ToDo. */
class TodoLogReferenceCleanupTest extends TestCase {
    use RefreshDatabase;

    public function test_only_the_reference_data_of_todo_logs_is_trimmed_and_reruns_are_harmless(): void {
        $data = [
            'description'    => 'tetap',
            'meta'           => (object) [],
            'reference_type' => SalesOrder::class,
            'reference'      => ['id' => 'so-1', 'code' => 'SO-1', 'templateLink' => ':code', 'external_note' => 'isi'],
        ];
        $todoLog  = $this->log(Todo::class, $data);
        $otherLog = $this->log(SalesOrder::class, $data);
        $original = $this->read($otherLog);

        $migration = require database_path('migrations/2026_12_31_000001_trim_reference_in_todo_logs.php');
        $migration->up();
        $first = $this->read($todoLog);
        $migration->up();

        $this->assertSame($first, $this->read($todoLog));
        $this->assertSame('tetap', $first['description']);
        $this->assertStringContainsString('"meta":{}', (string) DB::table('logs')->where('id', $todoLog)->value('data_after'));
        $this->assertEquals(['id' => 'so-1', 'templateLink' => ':code', 'code' => 'SO-1'], $first['reference']);
        $this->assertSame($original, $this->read($otherLog));
    }

    public function test_numbers_of_other_keys_are_written_back_unchanged(): void {
        $numbers = '"big":123456789012345678901234,"long":0.1000000000000000055511,"money":1.50,"text":"a \\"1\\" 2"';
        $id      = $this->log(Todo::class, []);
        DB::table('logs')->where('id', $id)->update(['data_after' => '{' . $numbers . ',"reference":{"note":"isi","id":7}}']);

        (require database_path('migrations/2026_12_31_000001_trim_reference_in_todo_logs.php'))->up();

        $this->assertSame('{' . $numbers . ',"reference":{"id":7}}', DB::table('logs')->where('id', $id)->value('data_after'));
    }

    /** @param  array<string, mixed>  $data */
    private function log(string $type, array $data): string {
        DB::table('logs')->insert([
            'id'         => $id = (string) Str::ulid(), 'loggable_type' => $type, 'loggable_id' => (string) Str::ulid(),
            'activity'   => json_encode([]), 'data_after' => json_encode($data),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return array<string, mixed> */
    private function read(string $id): array {
        return json_decode((string) DB::table('logs')->where('id', $id)->value('data_after'), true);
    }
}
