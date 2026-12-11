<?php

namespace App\Services\Finances\Settlement;

use App\Enums\FormStatus;
use App\Models\Core\Branch;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Daftar tagihan terbuka satu pihak untuk isian alokasi (Finance Fase 4, Requirement 11.1; Task 10). Tiap tagihan dalam
 * mata uang fakturnya beserta nilai mata uang dasar pada kurs faktur; total per pihak dalam mata uang dasar (keputusan
 * pemilik produk 4 Desember 2026, UI-2). Hanya faktur pada cabang yang boleh diakses (UI-1); untuk form Payment Entry
 * (`$acrossBranches`): cabang yang dapat dijangkau pengguna, bukan hanya cabang aktif (keputusan pemilik produk 11 Desember 2026).
 *
 * Saldo buku besar pihak (`PartyLedgerService::balance`) mencakup seluruh cabang, jadi hanya diisi untuk pengguna tanpa
 * pembatasan cabang. Izin diperiksa pemanggil; `$onlyCreator` diteruskan dari izin `select` jenis fakturnya.
 */
final class OpenDocumentList {
    public const LIMIT  = 200;
    private const SCALE = 4;

    /** Sisa sebuah faktur pada 4 desimal; CAST agar MySQL menghitungnya sebagai desimal, bukan double. */
    private const OUTSTANDING = 'ROUND(CAST(amount AS DECIMAL(30, 4)) - CAST(COALESCE(paid_amount, 0) AS DECIMAL(30, 4)) - CAST(COALESCE(credited_amount, 0) AS DECIMAL(30, 4)), 4)';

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
     *     documents: list<array{type: string, id: string, code: string, date: ?string, currency_code: ?string, exchange_rate: ?string, amount: string, outstanding: string, outstanding_base: ?string, supported: bool, requires_payment_amount: bool, branch_id: ?string, branch_name: ?string}>,
     *     total_outstanding_base: ?string,
     *     balance_base: ?string,
     *     truncated: bool
     * }
     */
    public function forParty(string $invoiceClass, string $partyId, ?string $currency, bool $onlyCreator, bool $sameCurrencyOnly = false, bool $acrossBranches = false): array {
        $base      = $this->fx->baseCurrency();
        $minorUnit = min(self::SCALE, DocumentTaxSnapshot::minorUnitFor($base));
        $isSales   = $invoiceClass === SalesInvoice::class;

        $query = $invoiceClass::query()
            ->where($isSales ? 'customer_id' : 'supplier_id', $partyId)
            ->whereNull('return_against_id')
            ->where('outstanding_amount', '>', 0)
            // `outstanding_amount` bertipe double: sisa semu di bawah ketelitian 4 desimal bukan tagihan.
            ->whereRaw(self::OUTSTANDING . ' > 0')
            ->when($onlyCreator, fn ($mine) => $mine->where('created_by_id', Auth::id()));
        foreach (self::UNPAYABLE_STATUSES as $status) {
            $query->whereJsonDoesntContain('status', $status->value);
        }
        if ($acrossBranches) {
            // Aturan "dapat menjangkau" (keputusan pemilik produk 11 Desember 2026): cabang aktif tidak menyaring, termasuk
            // scope `HasBranch`; yang berlaku cabang miliknya yang aktif, atau semua cabang bagi pengguna tanpa batas.
            $query->withoutGlobalScope('branch');
            $this->branches->scopeReachable($query, $query->qualifyColumn('branch_id'));
        } else {
            $this->branches->scope($query);
        }

        $payment     = $currency === null || $currency === '' ? $base : $currency;
        $invoices    = (clone $query)->orderBy('date')->orderBy('id')->limit(self::LIMIT + 1)->get();
        $branchNames = $acrossBranches ? $this->branchNames($invoices->take(self::LIMIT)->pluck('branch_id')->filter()->unique()->values()->all()) : [];
        $documents   = [];
        foreach ($invoices->take(self::LIMIT) as $invoice) {
            $outstanding     = $this->outstanding($invoice);
            $invoiceCurrency = (string) $invoice->getAttribute('currency_code') ?: $base;
            $rate            = $this->rate($invoice, $invoiceCurrency, $base);
            $outstandingBase = $rate === null ? null : $outstanding->multipliedBy($rate)->toScale($minorUnit, RoundingMode::HalfUp);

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
                'branch_id'               => $invoice->getAttribute('branch_id') === null ? null : (string) $invoice->getAttribute('branch_id'),
                'branch_name'             => $branchNames[(string) $invoice->getAttribute('branch_id')] ?? null,
            ];
        }

        return [
            'base_currency'          => $base,
            'documents'              => $documents,
            'total_outstanding_base' => $this->totalBase($query, $base, $minorUnit),
            // Saldo buku besar mencakup faktur orang lain, jadi tidak diberikan pada izin "hanya milik sendiri".
            'balance_base' => $onlyCreator ? null : $this->balance($invoiceClass, $partyId, $acrossBranches),
            'truncated'    => $invoices->count() > self::LIMIT,
        ];
    }

    /**
     * Total sisa seluruh tagihan dalam mata uang dasar, dihitung database dengan rumus per baris yang sama dengan daftar:
     * tiap faktur dibulatkan ke unit terkecil lalu dijumlahkan. Null bila ada faktur valas tanpa kurs.
     *
     * @param  Builder<Model>  $query
     */
    private function totalBase(Builder $query, ?string $base, int $minorUnit): ?string {
        // Tanpa mata uang dasar tidak ada yang dikonversi.
        $foreign  = $base === null ? '1 = 0' : "(currency_code IS NOT NULL AND currency_code <> '' AND currency_code <> ?)";
        $rate     = 'CAST(exchange_rate AS DECIMAL(30, 8))';
        $bindings = $base === null ? [] : [$base, $base];

        $summary = (clone $query)->toBase()->selectRaw(
            'SUM(ROUND(' . self::OUTSTANDING . " * CASE WHEN {$foreign} THEN {$rate} ELSE 1 END, {$minorUnit})) AS total, "
            . "SUM(CASE WHEN {$foreign} AND (exchange_rate IS NULL OR {$rate} <= 0) THEN 1 ELSE 0 END) AS missing",
            $bindings,
        )->first();
        if ((int) ($summary->missing ?? 0) > 0) {
            return null;
        }
        $total = $summary->total ?? 0;

        return (string) BigDecimal::of(\is_float($total) ? \sprintf('%.4F', $total) : (string) $total)->toScale(self::SCALE, RoundingMode::HalfUp);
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

    /**
     * Nama cabang untuk kolom cabang pada daftar (satu query).
     *
     * @param  list<mixed>  $ids
     * @return array<string, string>
     */
    private function branchNames(array $ids): array {
        if ($ids === []) {
            return [];
        }

        return Branch::query()->withoutGlobalScope('country')->whereIn('branches.id', $ids)->pluck('branches.name', 'branches.id')->mapWithKeys(fn ($name, $id): array => [(string) $id => (string) $name])->all();
    }

    /**
     * Saldo pihak dalam mata uang dasar, positif = masih terutang; null bila pengguna dibatasi cabang. Pada daftar form
     * Payment Entry (`$acrossBranches`) yang menentukan adalah ada tidaknya batas, bukan cabang aktif: daftarnya mencakup
     * semua cabang bagi pengguna tanpa batas, sama dengan saldo buku besar.
     */
    private function balance(string $invoiceClass, string $partyId, bool $acrossBranches): ?string {
        if ($acrossBranches ? ! $this->branches->isUnrestricted() : $this->branches->allowedBranchIds() !== null) {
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
