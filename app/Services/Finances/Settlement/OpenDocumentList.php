<?php

namespace App\Services\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Daftar tagihan terbuka satu pihak untuk isian alokasi (Finance Fase 4, Requirement 11.1; Task 10). Tiap tagihan dalam
 * mata uang fakturnya beserta nilai mata uang dasar pada kurs faktur; total per pihak dalam mata uang dasar (keputusan
 * pemilik produk 4 Desember 2026, UI-2). Hanya faktur pada cabang yang boleh diakses (UI-1).
 *
 * Saldo buku besar pihak (`PartyLedgerService::balance`) mencakup seluruh cabang, jadi hanya diisi untuk pengguna tanpa
 * pembatasan cabang. Izin diperiksa pemanggil; `$onlyCreator` diteruskan dari izin `select` jenis fakturnya.
 */
final class OpenDocumentList {
    public const LIMIT  = 200;
    private const SCALE = 4;

    /** Status yang belum atau tidak lagi menjadi tagihan (sama dengan `PaymentAllocationService`). */
    private const UNPAYABLE_STATUSES = [FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED];

    public function __construct(
        private readonly FinanceBranchAccess $branches,
        private readonly FxEngine $fx,
        private readonly PartyLedgerService $ledger,
    ) {}

    /**
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $invoiceClass
     * @param  string|null  $currency  mata uang pembayaran (atau retur); null bila belum dipilih
     * @param  bool  $sameCurrencyOnly  true untuk kredit retur: faktur harus semata uang
     * @return array{
     *     base_currency: ?string,
     *     documents: list<array{type: string, id: string, code: string, date: ?string, currency_code: ?string, exchange_rate: ?string, amount: string, outstanding: string, outstanding_base: ?string, supported: bool, requires_payment_amount: bool}>,
     *     total_outstanding_base: ?string,
     *     balance_base: ?string,
     *     truncated: bool
     * }
     */
    public function forParty(string $invoiceClass, string $partyId, ?string $currency, bool $onlyCreator, bool $sameCurrencyOnly = false): array {
        $base      = $this->fx->baseCurrency();
        $minorUnit = min(self::SCALE, DocumentTaxSnapshot::minorUnitFor($base));
        $isSales   = $invoiceClass === SalesInvoice::class;

        $query = $invoiceClass::query()
            ->where($isSales ? 'customer_id' : 'supplier_id', $partyId)
            ->whereNull('return_against_id')
            ->where('outstanding_amount', '>', 0)
            ->when($onlyCreator, fn ($mine) => $mine->where('created_by_id', Auth::id()))
            ->orderBy('date')
            ->orderBy('id');
        foreach (self::UNPAYABLE_STATUSES as $status) {
            $query->whereJsonDoesntContain('status', $status->value);
        }
        $this->branches->scope($query);

        $payment   = $currency === null || $currency === '' ? $base : $currency;
        $total     = BigDecimal::zero();
        $complete  = true;
        $documents = [];
        foreach ($query->get() as $invoice) {
            $outstanding = $this->outstanding($invoice);
            if (! $outstanding->isPositive()) {
                continue;
            }

            $invoiceCurrency = (string) $invoice->getAttribute('currency_code') ?: $base;
            $rate            = $this->rate($invoice, $invoiceCurrency, $base);
            $outstandingBase = $rate === null ? null : $outstanding->multipliedBy($rate)->toScale($minorUnit, RoundingMode::HalfUp);
            if ($outstandingBase === null) {
                $complete = false;
            } else {
                $total = $total->plus($outstandingBase);
            }

            $same        = $invoiceCurrency === $payment;
            $documents[] = [
                'type'                    => $isSales ? 'salesInvoice' : 'purchaseInvoice',
                'id'                      => (string) $invoice->getKey(),
                'code'                    => (string) $invoice->getAttribute('code'),
                'date'                    => $invoice->getAttribute('date')?->toDateString(),
                'currency_code'           => $invoiceCurrency,
                'exchange_rate'           => $rate === null ? null : (string) $rate,
                'amount'                  => (string) $this->decimal($invoice->getAttribute('amount')),
                'outstanding'             => (string) $outstanding,
                'outstanding_base'        => $outstandingBase === null ? null : (string) $outstandingBase->toScale(self::SCALE),
                'supported'               => $same || (! $sameCurrencyOnly && $payment === $base),
                'requires_payment_amount' => ! $same && ! $sameCurrencyOnly && $payment === $base,
            ];
        }

        return [
            'base_currency'          => $base,
            'documents'              => \array_slice($documents, 0, self::LIMIT),
            'total_outstanding_base' => $complete ? (string) $total->toScale(self::SCALE) : null,
            // Saldo buku besar mencakup faktur orang lain, jadi tidak diberikan pada izin "hanya milik sendiri".
            'balance_base' => $onlyCreator ? null : $this->balance($invoiceClass, $partyId),
            'truncated'    => \count($documents) > self::LIMIT,
        ];
    }

    private function outstanding(Model $invoice): BigDecimal {
        return $this->decimal($invoice->getAttribute('amount'))
            ->minus($this->decimal($invoice->getAttribute('paid_amount')))
            ->minus($this->decimal($invoice->getAttribute('credited_amount')));
    }

    private function rate(Model $invoice, string $currency, ?string $base): ?BigDecimal {
        if ($base === null || $currency === $base) {
            return BigDecimal::one();
        }

        $rate = BigDecimal::of(Decimal::normalize($invoice->getAttribute('exchange_rate') ?? 0))->toScale(8, RoundingMode::HalfUp);

        return $rate->isPositive() ? $rate : null;
    }

    /** Saldo pihak dalam mata uang dasar, positif = masih terutang; null bila pengguna dibatasi cabang. */
    private function balance(string $invoiceClass, string $partyId): ?string {
        if ($this->branches->allowedBranchIds() !== null) {
            return null;
        }

        $class   = PaymentPartyOwnership::partyClassFor($invoiceClass);
        $balance = BigDecimal::of($this->ledger->balance(['type' => (new $class)->getMorphClass(), 'id' => $partyId], CarbonImmutable::now()));

        return (string) ($invoiceClass === SalesInvoice::class ? $balance : $balance->negated());
    }

    private function decimal(mixed $value): BigDecimal {
        return BigDecimal::of(Decimal::normalize($value ?? 0))->toScale(self::SCALE, RoundingMode::HalfUp);
    }
}
