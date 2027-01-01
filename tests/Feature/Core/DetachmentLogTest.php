<?php

namespace Tests\Feature\Core;

use App\Models\Core\Log;
use App\Models\Core\Todo;
use App\Models\Sales\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** W9B-A3: pelepasan lampiran, tag, dan penugasan tercatat di log dokumen. */
class DetachmentLogTest extends TestCase {
    use RefreshDatabase;

    public function test_deleting_a_todo_is_logged_on_its_document(): void {
        $documentId = (string) Str::ulid();
        $todo       = Todo::factory()->create(['reference_type' => SalesOrder::class, 'reference_id' => $documentId]);
        $before     = Log::where('loggable_type', SalesOrder::class)->where('loggable_id', $documentId)->count();

        $todo->delete();

        $this->assertSame($before + 1, Log::where('loggable_type', SalesOrder::class)->where('loggable_id', $documentId)->count());
    }

    public function test_the_name_is_escaped_in_the_activity(): void {
        $id = (string) Str::ulid();

        Log::recordRemoval(SalesOrder::class, $id, ':user removed the attachment', ':user melepas lampiran', '<img src=x>.pdf');

        $activity = Log::where('loggable_id', $id)->first()->activity;
        $this->assertStringContainsString('&lt;img src=x&gt;.pdf', $activity->id);
        $this->assertStringNotContainsString('<img', $activity->en);
    }
}
