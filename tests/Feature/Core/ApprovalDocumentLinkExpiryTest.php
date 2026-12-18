<?php

namespace Tests\Feature\Core;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Core\ApprovalInstanceController;
use App\Models\Core\ApprovalInstance;
use App\Models\Model as AppModel;
use App\Models\User\User;
use App\Services\Core\Approval\ApprovalAccessService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ApprovalDocumentLinkExpiryTest extends TestCase {
    use RefreshDatabase;

    private function redirectUrlFor(): string {
        Route::get('linkdoc/{linkDoc}', fn () => 'ok')->name('linkdoc.show');
        Route::getRoutes()->refreshNameLookups();

        $document = new class extends AppModel
        {
            protected $table = 'users';
            public $route    = 'linkdoc';
        };
        $document->id    = 7;
        $document->route = 'linkdoc';

        $instance = new ApprovalInstance;
        $instance->setRelation('document', $document);

        $access = $this->createMock(ApprovalAccessService::class);
        $access->method('canAccessInstance')->willReturn(true);
        $this->app->instance(ApprovalAccessService::class, $access);

        $user     = new User;
        $user->id = 5;
        $request  = Request::create('/approvals/x');
        $request->setUserResolver(fn () => $user);

        $response = app(ApprovalInstanceController::class)->show($request, $instance);

        return $response->getTargetUrl();
    }

    public function test_tautan_dokumen_memuat_kedaluwarsa_30_hari_secara_bawaan(): void {
        $this->freezeTime();
        $url = $this->redirectUrlFor();

        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('expires', $query);
        $this->assertSame(now()->addDays(30)->getTimestamp(), (int) $query['expires']);
        $this->assertSame('5', $query['u']);
    }

    public function test_masa_berlaku_mengikuti_config(): void {
        $this->freezeTime();
        config(['auth.document_link.expire_days' => 10]);

        parse_str(parse_url($this->redirectUrlFor(), PHP_URL_QUERY), $query);

        $this->assertSame(now()->addDays(10)->getTimestamp(), (int) $query['expires']);
    }

    public function test_tautan_kedaluwarsa_dan_tautan_lama_tanpa_expires_ditolak(): void {
        $url = $this->redirectUrlFor();
        $this->assertTrue(Request::create($url)->hasValidSignature());

        $this->travel(31)->days();
        $this->assertFalse(Request::create($url)->hasValidSignature());
        $this->travelBack();

        $legacy = URL::signedRoute('linkdoc.show', ['linkDoc' => 7, 'u' => 5]);
        $this->assertArrayNotHasKey('expires', Request::create($legacy)->query());
    }

    public function test_pemeriksa_tautan_menolak_tautan_tanpa_expires_dan_milik_pengguna_lain(): void {
        Route::get('linkdoc/{linkDoc}', fn () => 'ok')->name('linkdoc.show');
        Route::getRoutes()->refreshNameLookups();
        $user     = new User;
        $user->id = 5;

        $make = function (string $url) use ($user): Request {
            $request = Request::create($url);
            $request->setRouteResolver(fn () => Route::getRoutes()->getByName('linkdoc.show'));
            $request->setUserResolver(fn () => $user);

            return $request;
        };

        $this->assertTrue(ApprovalInstanceController::isValidDocumentLink($make(URL::temporarySignedRoute('linkdoc.show', now()->addDay(), ['linkDoc' => 7, 'u' => 5]))));
        $this->assertFalse(ApprovalInstanceController::isValidDocumentLink($make(URL::signedRoute('linkdoc.show', ['linkDoc' => 7, 'u' => 5]))));
        $this->assertFalse(ApprovalInstanceController::isValidDocumentLink($make(URL::temporarySignedRoute('linkdoc.show', now()->addDay(), ['linkDoc' => 7, 'u' => 9]))));
    }

    public function test_tautan_hanya_sah_untuk_method_aman_pada_rute_show(): void {
        Route::get('linkdoc/{linkDoc}', fn () => 'ok')->name('linkdoc.show');
        Route::put('linkdoc/{linkDoc}', fn () => 'ok')->name('linkdoc.update');
        Route::getRoutes()->refreshNameLookups();
        $user     = new User;
        $user->id = 5;

        $url  = URL::temporarySignedRoute('linkdoc.show', now()->addDay(), ['linkDoc' => 7, 'u' => 5]);
        $make = function (string $method, string $routeName) use ($url, $user): Request {
            $request = Request::create($url, $method);
            $request->setUserResolver(fn () => $user);
            $request->setRouteResolver(fn () => Route::getRoutes()->getByName($routeName));

            return $request;
        };

        $this->assertTrue(ApprovalInstanceController::isValidDocumentLink($make('GET', 'linkdoc.show')));
        $this->assertFalse(ApprovalInstanceController::isValidDocumentLink($make('PUT', 'linkdoc.update')));
        $this->assertFalse(ApprovalInstanceController::isValidDocumentLink($make('DELETE', 'linkdoc.update')));
        $this->assertFalse(ApprovalInstanceController::isValidDocumentLink($make('PUT', 'linkdoc.show')));
        $this->assertFalse(ApprovalInstanceController::isValidDocumentLink($make('GET', 'linkdoc.update')));
    }

    public function test_put_dan_delete_dengan_tautan_sah_tanpa_izin_dijawab_403(): void {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Route::middleware('web')->get('linkdoc/{linkDoc}', [LinkDocProbeController::class, 'show'])->name('linkdoc.show');
        Route::middleware('web')->put('linkdoc/{linkDoc}', [LinkDocProbeController::class, 'update'])->name('linkdoc.update');
        Route::middleware('web')->delete('linkdoc/{linkDoc}', [LinkDocProbeController::class, 'destroy'])->name('linkdoc.destroy');
        Route::getRoutes()->refreshNameLookups();

        $this->withoutVite();
        $user = User::factory()->create();
        $url  = URL::temporarySignedRoute('linkdoc.show', now()->addDay(), ['linkDoc' => 7, 'u' => $user->id]);
        $this->actingAs($user);

        $this->get($url)->assertOk();
        $this->put($url)->assertForbidden();
        $this->delete($url)->assertForbidden();
    }
}

class LinkDocProbeController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, User::class);
    }

    public function show(): string {
        return 'ok';
    }

    public function update(): string {
        return 'ok';
    }

    public function destroy(mixed $id): string {
        return 'ok';
    }
}
