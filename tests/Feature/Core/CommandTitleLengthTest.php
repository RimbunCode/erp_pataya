<?php

namespace Tests\Feature\Core;

use App\Models\Core\Command;
use App\Services\Core\CommandSearchIndexService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class CommandTitleLengthTest extends TestCase {
    use RefreshDatabase;

    public function test_long_title_and_subtitle_are_cut_to_column_length(): void {
        $method = new ReflectionMethod(CommandSearchIndexService::class, 'upsertCommand');
        $method->invoke(app(CommandSearchIndexService::class), [
            'signature' => 'record:test:1',
            'type'      => 'record',
            'title'     => str_repeat('é', 300),
            'subtitle'  => str_repeat('b', 300),
        ]);

        $command = Command::query()->where('signature', 'record:test:1')->firstOrFail();
        $this->assertSame(255, mb_strlen($command->title));
        $this->assertSame(255, mb_strlen($command->subtitle));
    }
}
