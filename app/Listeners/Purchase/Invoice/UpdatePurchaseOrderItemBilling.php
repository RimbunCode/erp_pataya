<?php

namespace App\Listeners\Purchase\Invoice;

use App\Services\Core\DerivedQuantity;
use App\Events\Purchase\Invoice\PurchaseOrderItemBillingChanged;

class UpdatePurchaseOrderItemBilling {
    public function handle(PurchaseOrderItemBillingChanged $event): void {
        DerivedQuantity::add($event->purchaseOrderItem, 'billed_quantity', $event->operator === 'decrement' ? -$event->quantity : $event->quantity);
        if ($event->returnAgainstItem) {
            DerivedQuantity::add($event->returnAgainstItem, 'returned_quantity', $event->returnedQuantity ?? $event->quantity);
        }
    }
}
