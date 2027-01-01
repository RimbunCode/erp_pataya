<?php

namespace Tests\Feature\Finances;

use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\PaymentTermAmounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/** PUR-29: jumlah seluruh termin 100% sama dengan total dokumen. */
class PaymentTermAmountsTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    public function test_the_rounding_remainder_goes_to_the_last_term(): void {
        $this->setUpFinanceFixtures([SalesInvoice::class, PaymentSchedule::class]);
        $invoice = $this->makeUnpaidSalesInvoice(100, [33.33, 33.33, 33.34]);
        DB::table('sales_invoices')->where('id', $invoice->id)->update(['amount' => 100.01]);

        PaymentTermAmounts::sync($invoice->fresh());

        // 100,01 x 33,33% = 33,33; sisa 100,01 - 66,66 = 33,35
        $amounts = $invoice->paymentSchedules()->orderBy('due_date')->pluck('payment_amount')->map(fn ($amount): float => (float) $amount)->all();
        $this->assertEqualsWithDelta([33.33, 33.33, 33.35], $amounts, 0.00001);
    }

    public function test_a_due_date_before_the_document_day_is_rejected(): void {
        $this->assertTrue(PaymentTermAmounts::isDueBefore('2027-01-01', '2027-01-02'));
        $this->assertFalse(PaymentTermAmounts::isDueBefore('2027-01-02', '2027-01-02'));
        $this->assertFalse(PaymentTermAmounts::isDueBefore(null, '2027-01-02'));
    }
}
