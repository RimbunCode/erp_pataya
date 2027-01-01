<?php

namespace Tests\Feature\Core;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PrintTemplateCreateRouteTest extends TestCase {
    public function test_create_print_template_route_only_accepts_post(): void {
        $route = Route::getRoutes()->getByName('salesOrders.createPrintTemplate');

        $this->assertSame(['POST'], $route->methods());
    }
}
