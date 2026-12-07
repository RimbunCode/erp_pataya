<?php

namespace Tests\Feature\Finances;

use App\Models\Finances\PaymentSchedule;
use App\Models\Finances\SalesInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Feature\Finances\Settlement\BuildsSettlementScenarios;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * `PaymentSchedule::refresh()` memuat ulang relasi yang sudah terpasang pada instans. Relasi polimorfik `referenceTo`
 * dulu didaftarkan dengan nama `payment_scheduleable`, sehingga pemuatan relasi (saat dibuat atau eager load) ikut
 * memasang relasi bernama `payment_scheduleable` yang tidak punya method, dan `refresh()` melempar
 * `RelationNotFoundException`.
 */
class PaymentScheduleRefreshTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
    }

    public function test_refresh_works_on_a_schedule_that_was_just_created(): void {
        $invoice  = $this->bookedSalesInvoice(1000, null, null);
        $schedule = $this->makeSchedule($invoice, 1000);

        $schedule->refresh();

        $this->assertSame(1000.0, $schedule->payment_amount);
        $this->assertTrue($schedule->referenceTo->is($invoice));
    }

    public function test_refresh_works_after_the_reference_was_eager_loaded(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->makeSchedule($invoice, 1000);

        $schedule              = PaymentSchedule::query()->with('referenceTo')->sole();
        $schedule->paid_amount = 250;
        $schedule->save();
        $schedule->refresh();

        $this->assertSame(250.0, $schedule->paid_amount);
        $this->assertInstanceOf(SalesInvoice::class, $schedule->referenceTo);
    }

    public function test_the_polymorphic_reference_is_registered_under_the_name_of_its_method(): void {
        $invoice = $this->bookedSalesInvoice(1000, null, null);
        $this->makeSchedule($invoice, 1000);

        $schedule = PaymentSchedule::query()->with('referenceTo')->sole();

        $this->assertSame(['referenceTo'], array_values(array_intersect(array_keys($schedule->getRelations()), ['referenceTo', 'payment_scheduleable'])));
        $this->assertSame('referenceTo', $schedule->referenceTo()->getRelationName());
    }
}
