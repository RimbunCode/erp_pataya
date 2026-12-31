<?php

namespace Tests\Feature\Core;

use App\Models\User\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tighten\Ziggy\BladeRouteGenerator;

/** QA UIX-1 dan W11C-9. */
class ErrorPageAndEditorJsonTest extends TestCase {
    use RefreshDatabase;

    public function test_full_load_error_page_defines_ziggy(): void {
        config(['app.debug' => false]);
        $this->withoutVite();
        Route::middleware('web')->get('/_uji/hilang', fn () => abort(404));
        // Keadaan yang memunculkan halaman putih: `@routes` sudah pernah ditulis di proses yang sama.
        BladeRouteGenerator::$generated = true;

        $this->actingAs(User::factory()->create())->get('/_uji/hilang')
            ->assertStatus(404)
            ->assertSee('const Ziggy', false);
    }

    public function test_editor_json_text_keeps_surrounding_spaces(): void {
        Route::middleware('web')->post('/_uji/json', fn (Request $request) => response()->json($request->all()));

        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->postJson('/_uji/json', ['title' => ' a ', 'content_json' => ['content' => [['text' => 'satu ']]]])
            ->assertJson(['title' => 'a', 'content_json' => ['content' => [['text' => 'satu ']]]]);
    }
}
