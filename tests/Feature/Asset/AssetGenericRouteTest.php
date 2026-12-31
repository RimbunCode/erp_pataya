<?php

namespace Tests\Feature\Asset;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** QA W5D-7: rute aksi aset tidak boleh menelan komentar, tag, lampiran, penugasan, dan surel. */
class AssetGenericRouteTest extends TestCase {
    public function test_generic_document_routes_are_not_shadowed(): void {
        foreach (['comment', 'tag', 'file', 'assignee', 'email'] as $segment) {
            $route = Route::getRoutes()->match(Request::create("/assets/01abc/{$segment}", 'POST'));

            $this->assertNotSame('assets.action', $route->getName(), $segment);
        }
        $this->assertSame('assets.action', Route::getRoutes()->match(Request::create('/assets/01abc/scrap', 'POST'))->getName());
    }
}
