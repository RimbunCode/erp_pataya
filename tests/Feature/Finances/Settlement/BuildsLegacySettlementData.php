<?php

namespace Tests\Feature\Finances\Settlement;

use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Settlement\SettlementReadiness;
use App\Services\Finances\Settlement\VerifiedSettlementReadiness;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Data lama dan pemanggilan perintah untuk uji Task 9 (backfill, rekonsiliasi, readiness). Dipakai bersama
 * `BuildsSettlementScenarios`.
 */
trait BuildsLegacySettlementData {
    /** Pembayaran seperti sebelum alokasi ada: diterapkan dan diposting selagi sakelar mati, tanpa baris alokasi. */
    protected function legacyPayment(PaymentEntry $payment): PaymentEntry {
        $payment = $this->approveLegacy($payment);
        DB::table('payment_allocations')->where('payment_entry_id', $payment->getKey())->delete();

        return $payment;
    }

    /** Pengembalian dana atas retur penjualan: uang keluar kepada pelanggan. */
    protected function salesRefund(SalesInvoice $return, float $amount): PaymentEntry {
        return $this->makePaymentEntry($return, $amount, $this->cash, $this->receivable, [
            'partyable_id'      => $this->customerId,
            'payment_type'      => 'pay',
            'payment_method_id' => $this->makeCashPaymentMethod($this->cash)->id,
        ]);
    }

    /**
     * Perintah konsol dijalankan tanpa pengguna login, seperti pada server.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string} kode keluar dan keluaran
     */
    protected function runConsole(string $command, array $options = []): array {
        $this->app['auth']->forgetGuards();
        $exit   = Artisan::call($command, $options);
        $output = Artisan::output();
        $this->actingAs($this->user);

        return [$exit, $output];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    protected function backfill(array $options = []): string {
        [$exit, $output] = $this->runConsole('finance:backfill-allocations', $options);
        $this->assertSame(0, $exit, $output);

        return $output;
    }

    protected function assertSummary(string $label, int $count, string $output): void {
        $this->assertMatchesRegularExpression('/\|\s*' . preg_quote($label, '/') . '\s*\|\s*' . $count . '\s*\|/', $output);
    }

    /** Memakai pemeriksa syarat aktivasi yang asli sesudah diganti `enableSettlement()`. */
    protected function realReadiness(): SettlementReadiness {
        $this->app->bind(SettlementReadiness::class, VerifiedSettlementReadiness::class);

        return app(SettlementReadiness::class);
    }

    /** Seluruh angka historis yang tidak boleh diubah backfill. */
    protected function historySnapshot(): string {
        $tables = ['journals', 'general_ledgers', (new SalesInvoice)->getTable(), (new PurchaseInvoice)->getTable(), 'payment_schedules', (new PaymentEntry)->getTable()];

        return (string) json_encode(array_combine($tables, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), $tables)));
    }
}
