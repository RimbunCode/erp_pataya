<?php

namespace App\Listeners\Sales\Invoice;

use App\Events\Sales\Invoice\SalesOrderItemBillingChanged;
use App\Services\Core\DerivedQuantity;

class UpdateSalesOrderItemBilling {
    public function handle(SalesOrderItemBillingChanged $event): void {
        DerivedQuantity::add($event->salesOrderItem, 'billed_quantity', $event->operator === 'decrement' ? -$event->quantity : $event->quantity);
        if ($event->returnAgainstItem) {
            DerivedQuantity::add($event->returnAgainstItem, 'returned_quantity', $event->returnedQuantity ?? $event->quantity);
        }
    }
}
