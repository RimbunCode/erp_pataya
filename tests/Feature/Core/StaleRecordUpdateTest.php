<?php

namespace Tests\Feature\Core;

use App\Http\Middleware\AppMiddleware;
use App\Http\Middleware\EnsureUserIsOnboarded;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LanguageMiddleware;
use App\Models\Core\Country;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** QA GAPB-4: simpan dengan `updated_at` basi ditolak 409; tanpa `updated_at` tetap diterima. */
class StaleRecordUpdateTest extends TestCase {
    use RefreshDatabase;

    private Country $country;

    protected function setUp(): void {
        parent::setUp();

        $this->withoutMiddleware([
            AppMiddleware::class,
            EnsureUserIsOnboarded::class,
            HandleInertiaRequests::class,
            LanguageMiddleware::class,
        ]);
        $this->country = Country::factory()->create(['code' => 'JP', 'name' => 'Japan']);
    }

    /** @param array<string, mixed> $extra */
    private function save(array $extra): TestResponse {
        return $this->actingAs(User::factory()->create())
            ->withSession(['permissions' => [Country::class => [0 => [[
                'model'        => Country::class,
                'level'        => 0,
                'only_creator' => false,
                'permissions'  => ['read' => true, 'write' => true],
            ]]]]])
            ->putJson(route('countries.update', $this->country), ['code' => 'JP', 'name' => 'Nippon', ...$extra]);
    }

    public function test_stale_updated_at_is_rejected(): void {
        $this->save(['updated_at' => $this->country->updated_at->subMinute()->toJSON()])
            ->assertStatus(409)
            ->assertJson(['message' => __('core/errors.record_stale')]);

        $this->assertDatabaseHas('countries', ['name' => 'Japan']);
    }

    public function test_current_or_missing_updated_at_is_accepted(): void {
        $this->save(['updated_at' => $this->country->updated_at->toJSON()])->assertRedirect();
        $this->save([])->assertRedirect();

        $this->assertDatabaseHas('countries', ['name' => 'Nippon']);
    }
}
