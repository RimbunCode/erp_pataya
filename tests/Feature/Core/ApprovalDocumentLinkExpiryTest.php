<?php

namespace Tests\Feature\Core;

use App\Http\Controllers\Core\ApprovalInstanceController;
use App\Models\Core\ApprovalInstance;
use App\Models\Model as AppModel;
use App\Models\User\User;
use App\Services\Core\Approval\ApprovalAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class ApprovalDocumentLinkExpiryTest extends TestCase {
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
            $request->setUserResolver(fn () => $user);

            return $request;
        };

        $this->assertTrue(ApprovalInstanceController::isValidDocumentLink($make(URL::temporarySignedRoute('linkdoc.show', now()->addDay(), ['linkDoc' => 7, 'u' => 5]))));
        $this->assertFalse(ApprovalInstanceController::isValidDocumentLink($make(URL::signedRoute('linkdoc.show', ['linkDoc' => 7, 'u' => 5]))));
        $this->assertFalse(ApprovalInstanceController::isValidDocumentLink($make(URL::temporarySignedRoute('linkdoc.show', now()->addDay(), ['linkDoc' => 7, 'u' => 9]))));
    }
}
