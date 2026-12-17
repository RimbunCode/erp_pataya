<?php

namespace App\Services\Finances\Settlement;

use App\Enums\RateType;
use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Exceptions\Finances\NoExchangeRateException;
use App\Models\Finances\PaymentEntry;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

/**
 * Batas kurs tersirat pelunasan faktur mata uang asing yang dibayar dengan mata uang dasar (keputusan pemilik produk
 * 17 Desember 2026). Pada pelunasan seperti itu kurs pembayaran selalu 1, sehingga "kurs" yang sebenarnya dipakai adalah
 * `jumlah pembayaran / jumlah dialokasikan`. Bila kurs tersirat menyimpang dari kurs master (tipe `transaction`) pada
 * tanggal pembayaran lebih dari toleransi (`finance.payment_implied_rate_tolerance_percent`, bawaan 2 persen, dapat
 * diubah), pelunasannya diperlakukan seperti kurs ketikan: wajib izin `override_exchange_rate` dan alasan.
 *
 * - Alokasi dari Payment Entry: alasan dibaca dari `exchange_rate_override_reason` pembayaran, pelakunya dari
 *   `exchange_rate_override_by_id` (dicatat server saat disimpan pengguna berizin) atau pengguna berizin yang sedang
 *   bertindak. Tanpa keduanya ditolak.
 * - Pemakaian uang muka: pengguna yang sedang bertindak wajib berizin dan mengisi alasan pada baris; pelaku dan alasan
 *   dicatat di log audit Payment Entry.
 *
 * Bila master kurs tidak ada pada tanggal itu, pembanding adalah kurs yang tersimpan pada fakturnya.
 */
final class PaymentImpliedRateGuard {
    public const MASTER_SCALE = 8;
    private const SCALE       = 12;

    public function __construct(
        private readonly FxEngine $fx,
        private readonly FiscalPeriodService $periods,
    ) {}

    /** Toleransi persen yang berlaku (tidak pernah negatif). */
    public function tolerancePercent(): string {
        $value = Decimal::normalize((string) config('finance.payment_implied_rate_tolerance_percent', 2));

        return Decimal::compare($value, '0') < 0 ? '0' : $value;
    }

    /**
     * Apakah kurs tersirat `$paymentAmount / $amount` menyimpang dari kurs pembanding lebih dari toleransi.
     */
    public function deviates(Model $document, string $invoiceCurrency, string $baseCurrency, mixed $paymentDate, BigDecimal $amount, BigDecimal $paymentAmount): bool {
        if (! $amount->isPositive() || ! $paymentAmount->isPositive()) {
            return false;
        }

        $reference = $this->referenceRate($document, $invoiceCurrency, $baseCurrency, $paymentDate);
        if ($reference === null || $reference->isLessThanOrEqualTo(BigDecimal::zero())) {
            return false;
        }

        $implied = $paymentAmount->dividedBy($amount, self::SCALE, RoundingMode::HALF_UP);
        $percent = $implied->minus($reference)->abs()->multipliedBy(100)->dividedBy($reference, self::SCALE, RoundingMode::HALF_UP);

        return $percent->isGreaterThan(BigDecimal::of($this->tolerancePercent()));
    }

    /**
     * Alokasi dari Payment Entry: pelaku berizin dan alasan harus sudah ada pada pembayaran.
     *
     * @throws InvalidAllocationException pada `$field`
     */
    public function assertPaymentOverride(PaymentEntry $payment, string $field): void {
        if (! filled($payment->exchange_rate_override_by_id) && ! $this->mayOverride($payment)) {
            $this->reject($field, 'implied_rate_forbidden');
        }
        if (trim((string) $payment->exchange_rate_override_reason) === '') {
            $this->reject($field, 'implied_rate_reason_required');
        }
    }

    /**
     * Pemakaian uang muka: pengguna yang bertindak wajib berizin dan memberi alasan; dicatat di log audit.
     *
     * @throws InvalidAllocationException pada `$field`
     */
    public function assertAdvanceOverride(PaymentEntry $payment, ?string $reason, string $field): string {
        if (! $this->mayOverride($payment)) {
            $this->reject($field, 'implied_rate_forbidden');
        }
        $reason = trim((string) $reason);
        if ($reason === '') {
            $this->reject($field, 'implied_rate_reason_required');
        }

        return $reason;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function recordAdvanceOverride(PaymentEntry $payment, string $reason, array $context): void {
        event(new AuditableModelSaved($payment, 'implied_rate_override', [], [...$context, 'reason' => $reason, 'actor_id' => Auth::id()]));
    }

    /**
     * Izin dibaca dari sesi bila ada (request web: sama dengan controller dan kurs ketikan Task 10); di luar request web
     * (job, perintah, approval lewat antrean) sesi kosong, sehingga peran aktif pengguna dibaca dari database
     * (`FiscalPeriodService::userHolds`, hanya izin non-"hanya milik sendiri").
     */
    public function mayOverride(?PaymentEntry $payment): bool {
        $user = Auth::user();
        if ($user === null) {
            return false;
        }
        if (Session::has('permissions')) {
            return FinancePermission::allows(PaymentEntry::class, PaymentRateOverride::PERMISSION, $payment);
        }

        return $this->periods->userHolds($user, PaymentRateOverride::PERMISSION, PaymentEntry::class);
    }

    private function referenceRate(Model $document, string $invoiceCurrency, string $baseCurrency, mixed $paymentDate): ?BigDecimal {
        try {
            $day        = CarbonImmutable::parse($this->periods->documentDay($paymentDate))->startOfDay();
            $conversion = $this->fx->convert('1', $invoiceCurrency, $baseCurrency, $day, RateType::Transaction);
            $rate       = $conversion->inverse
                ? Decimal::divide('1', (string) $conversion->storedRate, self::MASTER_SCALE)
                : (string) $conversion->storedRate;

            return BigDecimal::of($rate);
        } catch (NoExchangeRateException) {
            $own = $document->getAttribute('exchange_rate');

            return $own === null || $own === '' ? null : BigDecimal::of(Decimal::normalize($own));
        }
    }

    private function reject(string $field, string $error): never {
        throw InvalidAllocationException::withMessages([$field => __("finances/paymentAllocation.errors.{$error}", ['percent' => $this->tolerancePercent()])]);
    }
}
