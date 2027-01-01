<?php

namespace Tests\Feature\Core;

use App\Models\Core\Log;
use App\Models\Core\SavedFilter;
use App\Models\User\User;
use App\Services\Core\FilterEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityLogFilterTest extends TestCase {
    use RefreshDatabase;

    public function test_the_document_filter_matches_type_and_id_even_when_the_document_is_gone(): void {
        $wanted = $this->log('App\\Models\\Core\\ToDo', 'doc-1');
        $other  = $this->log('App\\Models\\Core\\Tag', 'doc-1');
        $value  = ['type' => 'App\\Models\\Core\\ToDo', 'id' => 'doc-1'];

        $this->assertSame([$wanted->id], $this->filtered('loggable', '=', $value));
        $this->assertSame([$other->id], $this->filtered('loggable', '!=', $value));
    }

    public function test_logs_can_be_filtered_by_module(): void {
        $wanted = $this->log('App\\Models\\Core\\ToDo', 'doc-1');
        $this->log('App\\Models\\Core\\Tag', 'doc-2');

        $this->assertSame([$wanted->id], $this->filtered('loggable_type', '=', 'App\\Models\\Core\\ToDo'));
    }

    public function test_an_unnamed_filter_is_not_written_to_the_log(): void {
        $user  = User::factory()->create();
        $draft = SavedFilter::create(['user_id' => $user->id, 'model' => User::class, 'name' => 'x', 'filter' => [], 'is_saved' => false]);
        $named = SavedFilter::create(['user_id' => $user->id, 'model' => User::class, 'name' => 'y', 'filter' => [], 'is_saved' => true]);

        $this->assertFalse(Log::where('loggable_id', $draft->id)->exists());
        $this->assertTrue(Log::where('loggable_id', $named->id)->exists());
    }

    private function log(string $type, string $id): Log {
        return Log::create(['loggable_type' => $type, 'loggable_id' => $id, 'action' => 'created', 'activity' => ['en' => 'x', 'id' => 'x']]);
    }

    /** @return list<string> */
    private function filtered(string $column, string $op, mixed $value): array {
        $query = Log::query();
        (new FilterEvaluator(Log::getColumns(1)))->apply($query, ['root' => ['k' => 'and', 'c' => ['a' => ['k' => $column, 'o' => $op, 'v' => $value]]]]);

        return $query->pluck('logs.id')->all();
    }
}
