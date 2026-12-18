<?php

namespace Tests\Feature\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Core\CoreSetting;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\PaymentEntryService;
use App\Services\Finances\Settlement\PartyLedgerService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Finance Fase 4, Task 7.4, P-1 dan P-2: pembayaran acak (seed tetap) atas invoice penjualan dan pembelian valas pada
 * mata uang dasar berminor unit 2 dan 0: parsial lewat satu dokumen (termasuk pajak potong dan pembatalan), dibayar
 * dalam mata uang dasar, serta banyak alokasi dengan uang muka. Setiap jurnal pelunasan seimbang, kas sama dengan nilai
 * invoice yang dilepas, selisih kurs, dan uang muka, dan sesudah lunas saldo akun kontrol invoice tepat nol.
 */
class PaymentSettlementPropertyTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpSettlement();
        $this->enableSettlement();
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string, 3: bool, 4: bool}> seed, mata uang dasar, arah, pajak potong, dengan pembatalan
     */
    public static function scenarios(): array {
        return [
            'dasar 2 desimal'               => [11, 'IDR', 'receive', false, false],
            'dasar 2 desimal, pajak potong' => [23, 'IDR', 'receive', true, false],
            'dasar 2 desimal, dibatalkan'   => [37, 'IDR', 'receive', false, true],
            'dasar tanpa desimal'           => [41, 'JPY', 'receive', false, false],
            'dasar tanpa desimal, potong'   => [53, 'JPY', 'receive', true, true],
            'utang, dasar 2 desimal'        => [61, 'IDR', 'pay', false, false],
            'utang, dibatalkan'             => [67, 'IDR', 'pay', false, true],
            'utang, dasar tanpa desimal'    => [71, 'JPY', 'pay', false, true],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_p1_p2_random_partial_payments_balance_and_clear_the_invoice(int $seed, string $base, string $direction, bool $withholding, bool $cancel): void {
        $this->useBaseCurrency($base);
        $random = new Randomizer(new Mt19937($seed));

        $invoiceRate = $this->randomRate($random);
        $units       = $random->getInt(50_000, 900_000);
        if ($withholding) {
            $withheld = intdiv($units, 50);
            $invoice  = $this->bookedWithholdingInvoice($this->cents($units + $withheld), $this->cents($withheld), $invoiceRate);
        } else {
            $invoice = $this->bookedForeignInvoice($direction, $units, $invoiceRate);
        }
        $booked = $this->invoiceBase($invoice);
        $this->assertTrue($booked->isPositive());

        $remaining = $units;
        $payments  = [];
        $cancelled = ! $cancel;
        for ($i = 1; $remaining > 0; $i++) {
            $this->assertLessThanOrEqual(30, $i, 'Generator tidak boleh berputar tanpa henti.');
            // Pembayaran ke-10 dan sesudahnya melunasi seluruh sisa.
            $part   = $i >= 10 ? $remaining : min($remaining, $random->getInt(1, max(1, intdiv($units, 6))));
            $amount = (float) $this->cents($part);

            $rate    = $this->randomRate($random);
            $payment = $this->approve($direction === 'receive' ? $this->receipt($invoice->fresh(), $amount, $rate) : $this->disbursement($invoice->fresh(), $amount, $rate));
            $this->assertSettlementBalances($payment);
            $remaining -= $part;
            $payments[] = [$payment, $part];

            // Sekali per skenario: batalkan satu pembayaran terdahulu, lalu bagiannya dibayar lagi pada putaran berikut.
            if (! $cancelled && \count($payments) === 3) {
                $cancelled        = true;
                [$victim, $freed] = array_splice($payments, 1, 1)[0];
                app(PaymentEntryService::class)->cancel($victim->fresh());
                $remaining += $freed;
            }
        }

        $this->assertFullyReleased($invoice, $booked);
        $this->assertSame('0.0000', $this->partyBalance($direction), 'Saldo habis persis di buku besar.');
        $this->assertSame([], $this->openItemsOf($direction));
        $this->assertBaseAmountsFollowTheMinorUnit($base);
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: string}> seed, mata uang dasar, arah
     */
    public static function explicitScenarios(): array {
        return [
            'piutang, dasar 2 desimal'     => [101, 'IDR', 'receive'],
            'utang, dasar 2 desimal'       => [103, 'IDR', 'pay'],
            'piutang, dasar tanpa desimal' => [107, 'JPY', 'receive'],
            'utang, dasar tanpa desimal'   => [109, 'JPY', 'pay'],
        ];
    }

    #[DataProvider('explicitScenarios')]
    public function test_p1_p2_foreign_invoices_paid_in_the_base_currency_balance_and_clear(int $seed, string $base, string $direction): void {
        $this->useBaseCurrency($base);
        $random = new Randomizer(new Mt19937($seed));
        $minor  = $base === 'JPY' ? 0 : 2;

        $units   = $random->getInt(50_000, 300_000);
        $invoice = $this->bookedForeignInvoice($direction, $units, $this->randomRate($random));
        $booked  = $this->invoiceBase($invoice);

        $remaining = $units;
        for ($i = 1; $remaining > 0; $i++) {
            $this->assertLessThanOrEqual(12, $i);
            $part = $i >= 8 ? $remaining : min($remaining, $random->getInt(1, intdiv($units, 4)));
            $paid = Decimal::roundHalfUp(Decimal::multiply($this->cents($part), $this->randomRate($random)), $minor);

            // Kurs tersirat acak jauh dari master: sejak 17 Desember 2026 wajib izin dan alasan (pelaku tercatat), jadi
            // pembayaran dibuat seperti hasil simpan oleh pengguna berizin. Asersi akuntansinya tidak berubah.
            $entry = $this->unlinked($direction, (float) $paid);
            $entry->forceFill(['exchange_rate_override_reason' => 'Uji properti kurs tersirat', 'exchange_rate_override_by_id' => $this->user->id])->save();
            $payment = $this->approveWithAllocations($entry->fresh(), [[$invoice->fresh(), $this->cents($part), $paid]]);
            $this->assertSettlementBalances($payment);
            $remaining -= $part;
        }

        $this->assertFullyReleased($invoice, $booked);
        $this->assertSame('0.0000', $this->partyBalance($direction));
        $this->assertSame([], $this->openItemsOf($direction));
        $this->assertBaseAmountsFollowTheMinorUnit($base);
    }

    #[DataProvider('explicitScenarios')]
    public function test_p1_p2_many_allocations_with_advances_balance_and_leave_only_the_advances(int $seed, string $base, string $direction): void {
        $this->useBaseCurrency($base);
        $random = new Randomizer(new Mt19937($seed));
        $minor  = $base === 'JPY' ? 0 : 2;

        $invoices = [];
        foreach (range(0, 2) as $index) {
            $units            = $random->getInt(20_000, 200_000);
            $invoice          = $this->bookedForeignInvoice($direction, $units, $this->randomRate($random));
            $invoices[$index] = ['model' => $invoice, 'remaining' => $units, 'booked' => $this->invoiceBase($invoice)];
        }

        $advanceBase  = BigDecimal::zero();
        $advanceUnits = 0;
        $multiple     = 0;
        $advances     = 0;
        for ($i = 1; array_sum(array_column($invoices, 'remaining')) > 0; $i++) {
            $this->assertLessThanOrEqual(12, $i);
            $open   = array_keys(array_filter($invoices, fn (array $row): bool => $row['remaining'] > 0));
            $chosen = array_values(array_filter($open, fn (): bool => $random->getInt(0, 3) > 0)) ?: [$open[0]];
            $rows   = [];
            $total  = 0;
            foreach ($chosen as $index) {
                $left   = $invoices[$index]['remaining'];
                $part   = $i >= 8 ? $left : min($left, $random->getInt(1, 60_000));
                $rows[] = [$invoices[$index]['model']->fresh(), $this->cents($part)];
                $invoices[$index]['remaining'] -= $part;
                $total += $part;
            }
            // Paling sedikit satu sen (di atas batas receh), atau tidak ada sisa sama sekali.
            $extra   = $i % 3 === 0 ? 0 : $random->getInt(1, 40_000);
            $rate    = $this->randomRate($random);
            $advance = $extra === 0 ? '0' : Decimal::roundHalfUp(Decimal::multiply($this->cents($extra), $rate), $minor);

            $payment = $this->approveWithAllocations($this->unlinked($direction, (float) $this->cents($total + $extra), $rate), $rows);
            $this->assertSettlementBalances($payment, $advance);

            $advanceBase = $advanceBase->plus($advance);
            $advanceUnits += $extra;
            $multiple += \count($rows) > 1 ? 1 : 0;
            $advances += $extra > 0 ? 1 : 0;
        }

        $this->assertGreaterThan(0, $multiple, 'Seed ini harus menghasilkan pembayaran dengan banyak alokasi.');
        $this->assertGreaterThan(0, $advances, 'Seed ini harus menghasilkan uang muka.');
        foreach ($invoices as $row) {
            $this->assertFullyReleased($row['model'], $row['booked']);
        }
        // Pelanggan: uang muka bersaldo kredit; pemasok: bersaldo debit.
        $signed = $direction === 'receive' ? $advanceBase->negated() : $advanceBase;
        $this->assertTrue($signed->isEqualTo($this->partyBalance($direction)), "Saldo {$this->partyBalance($direction)} != {$signed}");
        $items = collect($this->openItemsOf($direction));
        $this->assertSame(['advance'], $items->pluck('kind')->unique()->values()->all());
        $sum = fn (string $key): BigDecimal => $items->reduce(fn (BigDecimal $total, array $item) => $total->plus($item[$key]), BigDecimal::zero());
        $this->assertTrue($sum('outstanding_base')->isEqualTo($signed), "Uang muka {$sum('outstanding_base')} != {$signed}");
        $this->assertTrue($sum('outstanding')->isEqualTo($this->cents($advanceUnits)));
        $this->assertBaseAmountsFollowTheMinorUnit($base);
    }

    private function useBaseCurrency(string $base): void {
        CoreSetting::current()->forceFill(['default_currency_id' => $base])->save();
        app(SettingsService::class)->forget(CoreSetting::class);
        $this->assertSame($base, app(FxEngine::class)->baseCurrency());
    }

    private function bookedForeignInvoice(string $direction, int $units, string $rate): SalesInvoice|PurchaseInvoice {
        $amount = (float) $this->cents($units);

        return $direction === 'receive' ? $this->bookedSalesInvoice($amount, $rate) : $this->bookedPurchaseInvoice($amount, $rate);
    }

    /** Pembayaran tanpa `paymentable`: valas bila `$rate` diisi, selain itu mata uang dasar. */
    private function unlinked(string $direction, float $amount, ?string $rate = null): PaymentEntry {
        return $this->unlinkedReceipt($amount, $rate, $direction === 'receive' ? [] : [
            'payment_type'         => 'pay',
            'partyable_type'       => Supplier::class,
            'partyable_id'         => $this->supplierId,
            'account_paid_from_id' => $this->cash->id,
        ]);
    }

    /**
     * P-1: debit = kredit. P-2: akun kontrol melepas nilai alokasi pada kurs invoice, kas sama dengan nilai pada kurs
     * pembayaran ditambah uang muka, dan selisihnya persis untung/rugi kurs.
     *
     * @param  string  $advance  nilai dasar uang muka yang diharapkan
     */
    private function assertSettlementBalances(PaymentEntry $payment, string $advance = '0'): void {
        $journal = $this->journalOf($payment);
        $sum     = fn (string $column, ?string $accountId = null): BigDecimal => DB::table('general_ledgers')
            ->where('journal_id', $journal->id)
            ->when($accountId !== null, fn ($query) => $query->where('account_id', $accountId))
            ->pluck($column)
            ->reduce(fn (BigDecimal $total, $value) => $total->plus(number_format((float) $value, 4, '.', '')), BigDecimal::zero()->toScale(4));

        $this->assertTrue($sum('debit')->isEqualTo($sum('credit')), 'Jurnal tidak seimbang.');

        $receive     = $payment->payment_type === 'receive';
        $credit      = fn (string $accountId): BigDecimal => $sum('credit', $accountId)->minus($sum('debit', $accountId));
        $released    = fn (string $accountId): BigDecimal => $receive ? $credit($accountId) : $credit($accountId)->negated();
        $allocations = PaymentAllocation::query()->where('payment_entry_id', $payment->id)->get();
        $total       = fn (string $column): BigDecimal => $allocations->reduce(fn (BigDecimal $sum, PaymentAllocation $row) => $sum->plus($row->{$column}), BigDecimal::zero());

        $control = $released(($receive ? $this->receivable : $this->payable)->id);
        $held    = $released(($receive ? $this->customerAdvance : $this->supplierAdvance)->id);
        $gain    = $credit($this->fxGain->id)->plus($credit($this->fxLoss->id));
        $money   = $released($this->cash->id)->negated();

        $this->assertTrue($control->isEqualTo($total('base_at_invoice_rate')), "Kontrol {$control} != {$total('base_at_invoice_rate')}");
        $this->assertTrue($held->isEqualTo($advance), "Uang muka {$held} != {$advance}");
        $this->assertTrue($money->isEqualTo($total('base_at_payment_rate')->plus($held)), "Kas {$money} != {$total('base_at_payment_rate')} + {$held}");
        $this->assertTrue($gain->isEqualTo($total('realized_fx')), "Kurs {$gain} != {$total('realized_fx')}");
        $this->assertTrue($money->isEqualTo($control->plus($receive ? $gain : $gain->negated())->plus($held)), "Kas {$money} != kontrol {$control}, kurs {$gain}, uang muka {$held}");
    }

    private function assertFullyReleased(SalesInvoice|PurchaseInvoice $invoice, BigDecimal $booked): void {
        $released = PaymentAllocation::query()->where('status', PaymentAllocation::STATUS_ACTIVE)->where('allocatable_id', $invoice->id)->get()
            ->reduce(fn (BigDecimal $total, PaymentAllocation $row) => $total->plus($row->base_at_invoice_rate), BigDecimal::zero());

        $this->assertTrue($released->isEqualTo($booked), "Nilai dasar dilepas {$released} dari {$booked}.");
        $this->assertContains(FormStatus::PAID, $invoice->fresh()->status);
    }

    /** Mata uang dasar tanpa desimal: tidak ada nilai dasar berpecahan di jurnal invoice maupun pelunasan. */
    private function assertBaseAmountsFollowTheMinorUnit(string $base): void {
        if ($base !== 'JPY') {
            return;
        }

        $amounts = DB::table('general_ledgers')->get(['debit', 'credit'])->flatMap(fn (object $row) => [(float) $row->debit, (float) $row->credit]);
        $this->assertGreaterThan(0, $amounts->count());
        $this->assertSame([], $amounts->filter(fn (float $amount) => $amount !== floor($amount))->values()->all());
    }

    private function partyBalance(string $direction): string {
        return $direction === 'receive' ? $this->customerBalance() : $this->supplierBalance();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openItemsOf(string $direction): array {
        $party = $direction === 'receive' ? ['type' => Customer::class, 'id' => $this->customerId] : ['type' => Supplier::class, 'id' => $this->supplierId];

        return app(PartyLedgerService::class)->openItems($party, now()->addDay()->format('Y-m-d'));
    }

    /** Nilai dasar invoice di buku besar, positif untuk piutang maupun utang. */
    private function invoiceBase(SalesInvoice|PurchaseInvoice $invoice): BigDecimal {
        return BigDecimal::of(app(PartyLedgerService::class)->documentBalance($invoice))->abs();
    }

    private function randomRate(Randomizer $random): string {
        return $random->getInt(90, 17_000) . '.' . str_pad((string) $random->getInt(0, 99_999_999), 8, '0', STR_PAD_LEFT);
    }

    private function cents(int $units): string {
        return intdiv($units, 100) . '.' . str_pad((string) ($units % 100), 2, '0', STR_PAD_LEFT);
    }
}
