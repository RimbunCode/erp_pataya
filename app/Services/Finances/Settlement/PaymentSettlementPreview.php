<?php

namespace App\Services\Finances\Settlement;

use App\Enums\FormStatus;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Models\Finances\FxRevaluation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Accounting\PaymentEntryPostingContextFactory;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/**
 * Pratinjau isian form Payment Entry (Finance Fase 4, Requirement 11.1 dan 11.2; Task 10): kurs yang akan dipakai beserta
 * jejaknya, estimasi selisih kurs per alokasi, dan ringkasan dibayar/teralokasi/sisa. Semuanya dihitung server dengan
 * fungsi yang sama dengan persetujuan (`PaymentAllocationService`, `PaymentEntryPostingContextFactory`); tidak menulis.
 *
 * Tidak memeriksa izin maupun cabang: pemanggil wajib memeriksanya untuk setiap dokumen pada input.
 */
final class PaymentSettlementPreview {
    private const SCALE = 4;

    /** Slug rute per jenis dokumen yang dialokasikan. */
    private const DOCUMENT_SLUGS = [SalesInvoice::class => 'salesInvoice', PurchaseInvoice::class => 'purchaseInvoice'];

    public function __construct(
        private readonly DocumentExchangeRateResolver $resolver,
        private readonly PaymentAllocationService $allocations,
        private readonly PaymentPartyOwnership $ownership,
        private readonly FxEngine $fx,
    ) {}

    /**
     * @param  array<string, mixed>  $input  hasil `PaymentSettlementPreviewRequest`
     * @return array{
     *     enabled: bool,
     *     rate: array<string, ?string>,
     *     rows: list<array<string, ?string>>,
     *     summary: ?array<string, string>,
     *     implied_rate: array{deviates: bool, tolerance: ?string},
     *     errors: array<string, string>,
     *     revaluation_as_of: ?string
     * }
     */
    public function preview(array $input): array {
        $currency = (string) ($input['currency']['code'] ?? '') ?: (string) $this->fx->baseCurrency();
        $date     = $input['date'] ?? null;
        $rate     = $this->rate($currency, $date, $input['exchange_rate'] ?? null);
        $enabled  = app(PaymentSettlementSwitch::class)->isEnabled();
        $result   = ['enabled' => $enabled, 'rate' => $rate, 'rows' => [], 'summary' => null, 'errors' => [], 'implied_rate' => ['deviates' => false, 'tolerance' => null]];
        // Hanya peringatan (V-21): pembayaran valas bertanggal pada atau sebelum revaluasi terposting tetap boleh disimpan.
        $result['revaluation_as_of'] = $currency === (string) $this->fx->baseCurrency() ? null : $this->revaluationOnOrAfter($date);
        if ($rate['error'] !== null) {
            $result['errors']['exchange_rate'] = $rate['error'];
        }

        $paymentType = $input['payment_type'] ?? null;
        if ($enabled && \in_array($paymentType, [SettlementCalculator::RECEIVE, SettlementCalculator::PAY], true)) {
            // Satu Payment Entry satu cabang: faktur lintas cabang atau di cabang nonaktif diberi tahu sebelum menyimpan,
            // dengan aturan dan pesan yang sama dengan simpan (`DerivedDocumentBranch`).
            try {
                app(DerivedDocumentBranch::class)->forPaymentEntry($input);
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $result['errors'][$field] = (string) ($messages[0] ?? '');
                }

                return $result;
            }
        }

        $paid = $this->amount($input['paid_amount'] ?? null);
        if (! $enabled || $rate['error'] !== null || $paid === null || ! $paid->isPositive()
            || ! \in_array($paymentType, [SettlementCalculator::RECEIVE, SettlementCalculator::PAY], true)) {
            return $result;
        }

        $payment = $this->draft($input, $paymentType, $currency, (string) $rate['exchange_rate'], $paid);
        try {
            $rows = $payment->paymentable_id !== null
                ? $this->allocations->previewPaymentable($payment)
                : array_values($this->allocations->previewAllocations($payment, $this->inputs($paymentType, $input['allocations'] ?? []), enforceImpliedRate: false));
        } catch (InvalidAllocationException|ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $result['errors'][$field] = (string) ($messages[0] ?? '');
            }

            return $result;
        }

        $result['rows'] = array_map(fn (object $row): array => [
            'document_type'        => self::DOCUMENT_SLUGS[$row->allocatable_type] ?? null,
            'document_id'          => $row->allocatable_id,
            'allocated_amount'     => $row->allocated_amount,
            'payment_amount'       => $row->payment_amount,
            'invoice_rate'         => $row->invoice_rate,
            'payment_rate'         => $row->payment_rate,
            'base_at_invoice_rate' => $row->base_at_invoice_rate,
            'base_at_payment_rate' => $row->base_at_payment_rate,
            'realized_fx'          => $row->realized_fx,
        ], $rows);
        // Kurs tersirat di luar toleransi hanya ditandai di layar; penolakannya (izin dan alasan) terjadi saat disimpan.
        $result['implied_rate'] = ['deviates' => collect($rows)->contains(fn (object $row): bool => (bool) ($row->implied_rate_deviates ?? false)), 'tolerance' => app(PaymentImpliedRateGuard::class)->tolerancePercent()];
        $result['summary']      = $this->summary($rows, $paid, (string) $rate['exchange_rate']);

        return $result;
    }

    /** Tanggal revaluasi terposting terbaru yang tidak lebih lama dari hari pembayaran, atau null. */
    private function revaluationOnOrAfter(mixed $date): ?string {
        $day    = app(FiscalPeriodService::class)->documentDay($date);
        $latest = FxRevaluation::query()
            ->where('status', FxRevaluation::STATUS_POSTED)
            ->whereDate('as_of_date', '>=', $day)
            ->orderByDesc('as_of_date')
            ->first();

        return $latest?->as_of_date->toDateString();
    }

    /**
     * @return array{currency_code: ?string, base_currency_code: ?string, exchange_rate: ?string, exchange_rate_type: ?string, exchange_rate_date: ?string, exchange_rate_source: ?string, master_rate: ?string, error: ?string}
     */
    private function rate(string $currency, mixed $date, mixed $typedRate): array {
        $base = $this->fx->baseCurrency();
        $info = [
            'currency_code'        => $currency === '' ? null : $currency,
            'base_currency_code'   => $base,
            'exchange_rate'        => null,
            'exchange_rate_type'   => null,
            'exchange_rate_date'   => null,
            'exchange_rate_source' => null,
            'master_rate'          => null,
            'error'                => null,
        ];

        try {
            $resolved = $this->resolver->resolve($currency, $date, $typedRate);
        } catch (ValidationException $e) {
            $info['error'] = (string) collect($e->errors())->flatten()->first();

            return $info;
        }

        try {
            $master = $this->resolver->resolve($currency, $date, null);
        } catch (ValidationException) {
            $master = null;
        }

        return [
            ...$info,
            'exchange_rate'        => (string) $resolved['exchange_rate'],
            'exchange_rate_type'   => $resolved['exchange_rate_type'],
            'exchange_rate_date'   => $resolved['exchange_rate_date'],
            'exchange_rate_source' => $resolved['exchange_rate_source'],
            'master_rate'          => $master === null ? null : (string) $master['exchange_rate'],
        ];
    }

    /** Payment Entry draft yang tidak disimpan, dengan kolom pihak seperti yang akan disimpan service. */
    private function draft(array $input, string $paymentType, string $currency, string $rate, BigDecimal $paid): PaymentEntry {
        $paymentableId = $input['paymentable']['id'] ?? null;
        $partyType     = $input['party_type'] ?? null;
        $invoiceClass  = $this->ownership->invoiceClass($paymentType, $paymentableId, $partyType);
        $partyId       = $input['partyable']['id'] ?? null;
        $party         = PaymentPartyOwnership::isFilled($partyId)
            ? ['party_type' => $partyType, 'partyable_type' => PaymentPartyOwnership::partyClassFor($invoiceClass), 'partyable_id' => $partyId]
            : $this->ownership->ownerFor($paymentType, $paymentableId, $partyType);

        return (new PaymentEntry)->forceFill([
            'payment_type'     => $paymentType,
            'date'             => $input['date'] ?? now(),
            'paid_amount'      => (string) $paid,
            'currency_code'    => $currency,
            'exchange_rate'    => $rate,
            'party_type'       => $party['party_type'] ?? $partyType,
            'partyable_type'   => $party['partyable_type'] ?? null,
            'partyable_id'     => $party['partyable_id'] ?? null,
            'paymentable_type' => $paymentableId === null ? null : $invoiceClass,
            'paymentable_id'   => $paymentableId,
            'status'           => [FormStatus::DRAFT],
        ]);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<AllocationInput>
     */
    private function inputs(string $paymentType, array $rows): array {
        $class = $paymentType === SettlementCalculator::PAY ? PurchaseInvoice::class : SalesInvoice::class;

        return array_map(fn (mixed $row): AllocationInput => new AllocationInput(
            $class,
            data_get($row, 'id'),
            data_get($row, 'amount'),
            PaymentPartyOwnership::isFilled(data_get($row, 'payment_amount')) ? data_get($row, 'payment_amount') : null,
        ), array_values($rows));
    }

    /**
     * Ringkasan dalam mata uang pembayaran (kecuali `*_base` dan `total_realized_fx`: mata uang dasar). `treatment`:
     * sisa yang tidak dialokasikan menjadi uang muka, dibukukan sebagai selisih kecil, atau tidak ada.
     *
     * @param  list<object>  $rows
     * @return array{paid: string, allocated: string, unallocated: string, unallocated_base: string, treatment: string, total_realized_fx: string}
     */
    private function summary(array $rows, BigDecimal $paid, string $rate): array {
        $allocated = BigDecimal::zero();
        $realized  = BigDecimal::zero();
        foreach ($rows as $row) {
            $allocated = $allocated->plus($row->payment_amount);
            $realized  = $realized->plus($row->realized_fx);
        }

        $unallocated = $paid->minus($allocated);
        $base        = (string) $this->fx->baseCurrency();
        $minorUnit   = min(self::SCALE, DocumentTaxSnapshot::minorUnitFor($base === '' ? null : $base));
        $inBase      = $unallocated->isPositive()
            ? Decimal::roundHalfUp(Decimal::multiply((string) $unallocated, Decimal::normalize($rate)), $minorUnit)
            : '0';
        $treatment = match (true) {
            Decimal::compare($inBase, '0') <= 0                                                         => 'none',
            $rows !== [] && PaymentEntryPostingContextFactory::isSmallDifference($unallocated, $inBase) => 'difference',
            default                                                                                     => 'advance',
        };

        return [
            'paid'              => (string) $paid,
            'allocated'         => (string) $allocated->toScale(self::SCALE),
            'unallocated'       => (string) ($unallocated->isPositive() ? $unallocated : BigDecimal::zero())->toScale(self::SCALE),
            'unallocated_base'  => $inBase,
            'treatment'         => $treatment,
            'total_realized_fx' => (string) $realized->toScale(self::SCALE),
        ];
    }

    private function amount(mixed $value): ?BigDecimal {
        if (! \is_string($value) && ! \is_int($value) && ! \is_float($value)) {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }

        return BigDecimal::of(Decimal::roundHalfUp(Decimal::normalize($value), self::SCALE));
    }
}
