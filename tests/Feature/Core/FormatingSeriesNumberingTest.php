<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Core\Todo;
use App\Models\Inventory\DeliveryNote;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** QA W9A-3 dan GAPA-107. */
class FormatingSeriesNumberingTest extends TestCase {
    use RefreshDatabase;

    private function series(): FormatingSeries {
        FormatingSeries::query()->where('model', Todo::class)->delete();

        return FormatingSeries::create(['model' => Todo::class, 'name' => 'ToDo', 'format' => 'TD-@[iiii]', 'logs' => ['i' => []]]);
    }

    public function test_used_number_is_skipped(): void {
        $this->series();
        Todo::factory()->create(['code' => 'TD-0001']);
        Todo::factory()->create(['code' => 'TD-0002']);

        $this->assertSame('TD-0003', FormatingSeries::generate(Todo::class, []));
        $this->assertSame('TD-0004', FormatingSeries::generate(Todo::class, []));
    }

    public function test_missing_series_is_a_validation_error(): void {
        FormatingSeries::query()->where('model', Todo::class)->delete();

        $this->expectException(ValidationException::class);
        FormatingSeries::generate(Todo::class, []);
    }

    public function test_series_cannot_be_deleted(): void {
        $this->withoutMiddleware([AppMiddleware::class, EnsureUserIsOnboarded::class, HandleInertiaRequests::class, LanguageMiddleware::class]);
        $series = $this->series();

        $this->actingAs(User::factory()->create())
            ->withSession(['permissions' => [FormatingSeries::class => [0 => [[
                'model'        => FormatingSeries::class,
                'level'        => 0,
                'only_creator' => false,
                'permissions'  => ['read' => true, 'delete' => true],
            ]]]]])
            ->deleteJson(route('formatingSeries.destroy', $series->id))
            ->assertJsonValidationErrors(['delete']);

        $this->assertDatabaseHas('formating_series', ['id' => $series->id]);
    }

    public function test_branch_code_follows_the_document_branch(): void {
        $this->series()->update(['model' => DeliveryNote::class, 'format' => '@[branch_code]/DN-@[iiii]', 'logs' => ['branchi' => []]]);
        [$session, $document] = [Branch::factory()->create(['code' => 'AAA']), Branch::factory()->create(['code' => 'BBB'])];

        $code = FormatingSeries::generate(DeliveryNote::class, ['branch' => $session->toArray(), 'branch_id' => $document->id]);

        $this->assertStringStartsWith('BBB/', $code);
    }

    public function test_unknown_token_is_detected(): void {
        $this->assertSame(['FOO'], FormatingSeries::unknownTokens(Todo::class, 'TD/@[FOO]-@[iiii]/@[yy]'));
    }
}
