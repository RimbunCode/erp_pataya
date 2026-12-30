<?php

namespace Tests\Feature\Core;

use App\Enums\FormStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Sales\SalesOrderController;
use App\Http\Controllers\Service\WorkOrderController;
use App\Models\Sales\SalesOrder;
use App\Models\Service\WorkOrder;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

class DocumentStatusGuardTest extends TestCase {
    /** @return array<string, array{0: class-string<Controller>, 1: class-string, 2: ?string, 3: bool}> */
    public static function updates(): array {
        return [
            'work order biasa'             => [WorkOrderController::class, WorkOrder::class, null, true],
            'work order mulai'             => [WorkOrderController::class, WorkOrder::class, 'start', false],
            'work order selesai'           => [WorkOrderController::class, WorkOrder::class, 'complate', false],
            'level start pada sales order' => [SalesOrderController::class, SalesOrder::class, 'start', true],
        ];
    }

    /**
     * Rute `{level?}` ada pada semua dokumen submitable; pengecualian hanya milik Work Order.
     */
    #[DataProvider('updates')]
    public function test_only_work_order_actions_skip_the_draft_guard(string $controllerClass, string $model, ?string $level, bool $guarded): void {
        $route = new Route('PUT', 'documents/{level?}', []);
        $route->bind(Request::create('documents' . ($level === null ? '' : "/{$level}"), 'PUT'));
        request()->setRouteResolver(fn () => $route);

        $controller = (new ReflectionClass($controllerClass))->newInstanceWithoutConstructor();
        (new ReflectionClass(Controller::class))->getProperty('model')->setValue($controller, $model);

        $this->assertSame($guarded, (new ReflectionClass(Controller::class))->getMethod('guardsDocumentStatus')->invoke($controller, 'update'));
    }

    public function test_a_sales_order_with_over_delivery_or_over_billing_cannot_be_canceled(): void {
        foreach ([FormStatus::OVER_DELIVERED, FormStatus::OVER_BILLED] as $status) {
            $this->assertFalse((new SalesOrder)->forceFill(['status' => [$status]])->canCancel(), $status->value);
        }
    }
}
