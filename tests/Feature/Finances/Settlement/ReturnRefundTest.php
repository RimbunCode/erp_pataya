<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\PaymentEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\TestCase;

/**
 * Pengembalian dana retur (Finance Fase 4, keputusan pemilik produk 4 Desember 2026, R2): retur penjualan = uang keluar
 * ke pelanggan, retur pembelian = uang masuk dari pemasok; jenis pihak dan jenis dokumen mengikuti faktur returnya.
 */
class ReturnRefundTest extends TestCase {
    use BuildsFinanceFixtures, BuildsSettlementScenarios, CreatesExchangeRates, EnablesEnginePosting, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();

        // SQLite tidak punya json_overlaps (MySQL), dipakai `PaymentEntryController::create` mencari draft.
        DB::connection()->getPdo()->sqliteCreateFunction('json_overlaps', function (?string $a, ?string $b): int {
            return array_intersect(json_decode($a ?? '[]', true) ?? [], json_decode($b ?? '[]', true) ?? []) !== [] ? 1 : 0;
        }, 2);

        $this->setUpSettlement();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function switchPositions(): array {
        return ['sakelar mati' => [false], 'sakelar nyala' => [true]];
    }

    private function http(): static {
        $permission = ['model' => PaymentEntry::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true, 'create' => true, 'write' => true]];

        return $this
            ->withSession(['permissions' => [
                PaymentEntry::class => [0 => [$permission]],
                // Halaman buat-dari-faktur hanya memuat faktur yang boleh dibaca pengguna (pengetatan akses, 17 Desember 2026).
                SalesInvoice::class    => [0 => [['model' => SalesInvoice::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]],
                PurchaseInvoice::class => [0 => [['model' => PurchaseInvoice::class, 'level' => 0, 'only_creator' => false, 'permissions' => ['select' => true, 'read' => true]]]],
            ], 'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id])
            ->withCookie('lang', 'en')
            ->actingAs($this->user);
    }

    /**
     * Menyimpan Payment Entry persis dari nilai awal halaman "buat pembayaran" untuk satu faktur.
     */
    private function saveFromFormDefaults(string $ref, SalesInvoice|PurchaseInvoice $document, array $override = []): PaymentEntry {
        $defaults = $this->http()->get("/paymentEntries/create/{$ref}/{$document->id}")->assertOk()->viewData('page')['props']['defaultData'];

        $payload = [
            'date'           => now()->toDateString(),
            'payment_type'   => $defaults['payment_type'],
            'party_type'     => $defaults['party_type'],
            'partyable'      => ['id' => $defaults['partyable']['id']],
            'paymentable'    => ['id' => $defaults['paymentable']['id']],
            'paid_amount'    => $defaults['paid_amount'],
            'currency'       => ['code' => $defaults['currency']['code'] ?? 'IDR'],
            'exchange_rate'  => $defaults['exchange_rate'],
            'payment_method' => ['id' => $this->makeCashPaymentMethod($this->cash)->id],
            ...$override,
        ];

        $this->http()->post('/paymentEntries', $payload)->assertSessionHasNoErrors()->assertRedirect();

        return PaymentEntry::query()->withoutGlobalScopes()->where('paymentable_id', $document->id)->orderByDesc('id')->firstOrFail();
    }

    #[DataProvider('switchPositions')]
    public function test_a_sales_return_refund_saved_from_the_form_defaults_can_be_approved(bool $settlement): void {
        if ($settlement) {
            $this->enableSettlement();
        }
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 1000));
        $return = $this->bookedSalesReturn($original->fresh(), 300);

        $refund = $this->saveFromFormDefaults('salesInvoice', $return);

        $this->assertSame(['pay', 'customer', Customer::class, SalesInvoice::class], [$refund->payment_type, $refund->party_type, $refund->partyable_type, $refund->paymentable_type]);

        $this->approve($refund);

        $this->assertSame(300.0, $return->fresh()->paid_amount);
        $this->assertSame(0.0, $return->fresh()->outstanding_amount);
        $this->assertRefundLines([[$this->receivable->account_number, '300.00', '0.00'], [$this->cash->account_number, '0.00', '300.00']], $refund);

        app(PaymentEntryService::class)->cancel($refund->fresh());

        $this->assertSame(0.0, $return->fresh()->paid_amount);
    }

    #[DataProvider('switchPositions')]
    public function test_a_purchase_return_refund_saved_from_the_form_defaults_can_be_approved(bool $settlement): void {
        if ($settlement) {
            $this->enableSettlement();
        }
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $this->approve($this->disbursement($original, 1000));
        $return = $this->bookedPurchaseReturn($original->fresh(), 300);

        $refund = $this->saveFromFormDefaults('purchaseInvoice', $return);

        $this->assertSame(['receive', 'supplier', Supplier::class, PurchaseInvoice::class], [$refund->payment_type, $refund->party_type, $refund->partyable_type, $refund->paymentable_type]);

        $this->approve($refund);

        $this->assertSame(300.0, $return->fresh()->paid_amount);
        $this->assertRefundLines([[$this->payable->account_number, '0.00', '300.00'], [$this->cash->account_number, '300.00', '0.00']], $refund);
    }

    public function test_a_foreign_sales_return_refund_posts_the_receivable_at_the_return_rate_and_the_difference_as_a_loss(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, '15500');
        $this->approve($this->receipt($original, 1000, '15500'));
        $return = $this->bookedSalesReturn($original->fresh(), 300, '15600');

        $refund = $this->receipt($return, 300, '15800', ['payment_type' => 'pay']);
        $this->approve($refund);

        $this->assertJournalLines([
            [$this->receivable, 4_680_000, 0, 300],
            [$this->fxLoss, 60_000, 0],
            [$this->cash, 0, 4_740_000],
        ], $this->journalOf($refund));
        $this->assertSame(0.0, (float) $this->customerBalance(), 'Piutang retur dan pengembalian dananya habis di sub-ledger.');
    }

    public function test_a_foreign_purchase_return_refund_posts_the_payable_at_the_return_rate_and_the_difference_as_a_gain(): void {
        $this->enableSettlement();
        $original = $this->bookedPurchaseInvoice(1000, '15500');
        $this->approve($this->disbursement($original, 1000, '15500'));
        $return = $this->bookedPurchaseReturn($original->fresh(), 300, '15600');

        $refund = $this->disbursement($return, 300, '15800', ['payment_type' => 'receive']);
        $this->approve($refund);

        $this->assertJournalLines([
            [$this->payable, 0, 4_680_000, 300],
            [$this->cash, 4_740_000, 0],
            [$this->fxGain, 0, 60_000],
        ], $this->journalOf($refund));
    }

    #[DataProvider('switchPositions')]
    public function test_a_refund_in_the_wrong_direction_is_rejected(bool $settlement): void {
        if ($settlement) {
            $this->enableSettlement();
        }
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 1000));
        $return  = $this->bookedSalesReturn($original->fresh(), 300);
        $payment = $this->receipt($return, 300);

        $this->assertRefundRejected($payment, 'paymentable');

        $this->assertSame(0.0, $return->fresh()->paid_amount);
    }

    public function test_a_refund_to_someone_else_is_rejected_when_saved(): void {
        $original = $this->bookedSalesInvoice(1000, null, null);
        $return   = $this->bookedSalesReturn($original, 300);

        try {
            app(PaymentEntryService::class)->create([
                'date'      => now()->toDateString(), 'payment_type' => 'pay', 'party_type' => 'customer', 'paid_amount' => 100,
                'partyable' => ['id' => $this->makeCustomerId()], 'paymentable' => ['id' => $return->id],
                'currency'  => ['code' => 'IDR'],
            ]);
            $this->fail('Pihak yang bukan pelanggan retur seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('partyable', $e->errors());
        }
    }

    public function test_a_refund_saved_without_a_party_takes_the_owner_of_the_return(): void {
        $original = $this->bookedPurchaseInvoice(1000, null, null);
        $return   = $this->bookedPurchaseReturn($original, 300);

        $refund = app(PaymentEntryService::class)->create([
            'date'        => now()->toDateString(), 'payment_type' => 'receive', 'party_type' => 'supplier', 'paid_amount' => 100,
            'paymentable' => ['id' => $return->id], 'currency' => ['code' => 'IDR'],
        ]);

        $this->assertSame([$this->supplierId, Supplier::class, PurchaseInvoice::class], [$refund->partyable_id, $refund->partyable_type, $refund->paymentable_type]);
    }

    #[DataProvider('switchPositions')]
    public function test_a_refund_above_what_is_left_of_the_return_is_rejected_when_saved(bool $settlement): void {
        if ($settlement) {
            $this->enableSettlement();
        }
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 1000));
        $return = $this->bookedSalesReturn($original->fresh(), 300);
        $first  = $this->saveFromFormDefaults('salesInvoice', $return, ['paid_amount' => 100]);
        $this->approve($first);

        // Sisa kredit retur 200: simpan baru maupun ubah draft di atasnya ditolak, tepat sebesar sisanya diterima.
        $payload = $this->refundPayload($return);
        $this->http()->post('/paymentEntries', [...$payload, 'paid_amount' => 200.01])
            ->assertSessionHasErrors(['paid_amount' => __('finances/paymentEntry.errors.paid_amount_exceeds_outstanding', locale: 'en')]);
        $this->assertSame(1, PaymentEntry::query()->withoutGlobalScopes()->where('paymentable_id', $return->id)->count());

        $this->http()->post('/paymentEntries', [...$payload, 'paid_amount' => 200])->assertSessionHasNoErrors();
        $draft = PaymentEntry::query()->withoutGlobalScopes()->where('paymentable_id', $return->id)->where('id', '!=', $first->id)->sole();

        $this->http()->put("/paymentEntries/{$draft->id}", [...$payload, 'paid_amount' => 250])->assertSessionHasErrors('paid_amount');
        $this->assertSame(200.0, (float) $draft->fresh()->paid_amount);
    }

    public function test_credit_already_used_on_a_return_lowers_what_can_be_refunded(): void {
        $this->enableSettlement();
        $original = $this->bookedSalesInvoice(1000, null, null);
        $this->approve($this->receipt($original, 900));
        // Faktur asal bersisa 100: dari retur 300, 100 dipakai nota kredit dan 200 tetap terbuka.
        $return = $this->bookedSalesReturn($original->fresh(), 300);

        $this->http()->post('/paymentEntries', [...$this->refundPayload($return), 'paid_amount' => 201])->assertSessionHasErrors('paid_amount');
        $this->http()->post('/paymentEntries', [...$this->refundPayload($return), 'paid_amount' => 200])->assertSessionHasNoErrors();
    }

    /**
     * @return array<string, mixed>
     */
    private function refundPayload(SalesInvoice $return): array {
        return [
            'date'           => now()->toDateString(),
            'payment_type'   => 'pay',
            'party_type'     => 'customer',
            'partyable'      => ['id' => $return->customer_id],
            'paymentable'    => ['id' => $return->id],
            'currency'       => ['code' => 'IDR'],
            'payment_method' => ['id' => $this->makeCashPaymentMethod($this->cash)->id],
        ];
    }

    private function assertRefundRejected(PaymentEntry $payment, string $field): void {
        try {
            $this->approve($payment);
            $this->fail('Persetujuan seharusnya ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $expected  nomor akun, debit, kredit
     */
    private function assertRefundLines(array $expected, PaymentEntry $payment): void {
        $actual = DB::table('general_ledgers as gl')
            ->join('accounts as a', 'a.id', '=', 'gl.account_id')
            ->where('gl.referenceable_type', PaymentEntry::class)
            ->where('gl.referenceable_id', $payment->id)
            ->whereNull('gl.deleted_at')
            ->get(['a.account_number', 'gl.debit', 'gl.credit'])
            ->map(fn (object $row): array => [(string) $row->account_number, number_format((float) $row->debit, 2, '.', ''), number_format((float) $row->credit, 2, '.', '')])
            ->all();
        sort($actual);
        sort($expected);

        $this->assertSame($expected, $actual);
    }
}
