<?php

namespace Tests\Unit\Sales;

use App\Models\Sales\SalesOrder;
use Tests\TestCase;

/** W6-4: isian sewa kosong tidak boleh menjadi waktu sekarang. */
class SalesOrderRentDateTest extends TestCase {
    public function test_an_empty_rent_date_stays_empty(): void {
        $order           = new SalesOrder;
        $order->rentDate = ['from' => null, 'to' => null];

        $this->assertNull($order->getAttributes()['start_date']);
        $this->assertNull($order->getAttributes()['end_date']);
    }
}
