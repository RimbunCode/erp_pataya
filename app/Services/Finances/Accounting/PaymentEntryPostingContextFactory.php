<?php

namespace App\Services\Finances\Accounting;

use App\Enums\AccountRole;
use App\Enums\FormStatus;
use App\Enums\PostingDocumentType;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Exceptions\Finances\NoExchangeRateException;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\Branch\SourceBranchRegistry;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Posting\Contexts\AllocationLine;
use App\Services\Finances\Posting\Contexts\PostingContext;
use App\Services\Finances\Posting\Rules\PaymentEntryRule;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentPartyOwnership;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pabrik `PostingContext` Payment Entry (Finance Fase 2, Task 7.2; diperluas Fase 4, Task 7.2). Milik domain Finances
 * (engine tidak mengenal model dokumen, P-8).
 *
 * Selalu:
 * - Tanggal = tanggal Payment Entry atau `now()`, `sourceType` FQCN: sama dengan `postPair` lama. `branchId` = cabang Payment Entry
 *   (Finance G1b, U-G1b-3): seluruh jurnal pembayaran dan pelunasan, termasuk baris akun kontrol faktur cabang lain, masuk ke
 *   cabang pembayaran; null bila tak tentu. Konteks guard tetap null.
 * - Akun master hanya `cash_or_bank` dari `default_account_id` Metode Pembayaran entri ini. Kolom akun dokumen
 *   (`account_paid_from_id`/`account_paid_to_id`) tidak dibaca (Requirement 7.4); lawan `receivable`/`payable`
 *   di-resolve dari profil. Metode pembayaran tanpa akun default tidak melempar di sini: resolver yang menolaknya
 *   karena engine selalu dipakai (Q-P2-23).
 * - Pihak (keputusan K1, 2 Desember 2026): `party` dari kolom `partyable_type`/`partyable_id` entri ini (bukan relasi),
 *   null bila salah satu kosong; rule menempelkannya pada baris akun kontrol.
 * - `paymentable_kind` null untuk dokumen yang dibayar selain Sales/Purchase Invoice: rule Fase 2 menolaknya.
 * - `internal_transfer` (T-4; keputusan pemilik produk 13 Desember 2026) memakai konteks tersendiri
 *   (`internalTransferContext`): akun asal/tujuan dipatok dari kolom akun dokumen, tanpa pihak dan tanpa Metode Pembayaran.
 *
 * Sakelar `finance_payment_allocation_enabled` mati (default): konteks Fase 2 apa adanya, jumlah = `paid_amount` entri ini
 * (bukan kumulatif; hotfix F-10) tanpa konversi mata uang (F-11).
 *
 * Sakelar nyala (Requirement 7): ditambah bendera `settlement`, `allocations` dari baris alokasi aktif pembayaran INI
 * (Requirement 7.1; pratinjau draft memakai alokasi yang akan terbentuk), dan bagian tak teralokasi:
 * `amounts['advance_base']` (uang muka; kolom asing pada `controlForeign`) atau `amounts['difference_base']` bila ada
 * alokasi dan sisanya receh (paling banyak 0,005 dalam mata uang pembayaran) atau nilainya tidak melebihi
 * `finance_payment_tolerance`.
 */
final class PaymentEntryPostingContextFactory {
    /** Dokumen yang dilunasi => [`paymentable_kind`, peran akun kontrol]. */
    private const DOCUMENTS = [
        SalesInvoice::class    => ['sales_invoice', AccountRole::Receivable],
        PurchaseInvoice::class => ['purchase_invoice', AccountRole::Payable],
    ];

    /** Arah pembayaran => jenis pihak pemilik uang muka. */
    private const ADVANCE_PARTIES = ['receive' => Customer::class, 'pay' => Supplier::class];

    public function __construct(private readonly ?SourceBranchRegistry $branches = null) {}

    /**
     * Konteks minimal tanpa query untuk guard cancel dan pembacaan mode; konteks lengkap (`forApproval`, membaca Metode
     * Pembayaran) hanya dibangun bila mode bukan `off` (Requirement 6.2).
     */
    public function forGuard(PaymentEntry $paymentEntry): PostingContext {
        return new PostingContext(PostingDocumentType::PaymentEntry, $paymentEntry->getMorphClass(), (string) $paymentEntry->getKey(), Carbon::instance($paymentEntry->date ?? now()), null, []);
    }

    /**
     * @param  bool|null  $settlement  nilai sakelar yang sudah dibaca pemanggil; null = baca sekarang (pratinjau)
     *
     * @throws InvalidAllocationException (sakelar nyala) alokasi pratinjau tidak sah, kurs kosong, atau uang muka tanpa
     *                                    pihak yang serasi
     */
    public function forApproval(PaymentEntry $paymentEntry, ?bool $settlement = null): PostingContext {
        if ($paymentEntry->payment_type === 'internal_transfer') {
            return $this->internalTransferContext($paymentEntry);
        }

        $cashAccountId = $paymentEntry->paymentMethod?->default_account_id;
        $context       = [
            'documentType'    => PostingDocumentType::PaymentEntry,
            'sourceType'      => $paymentEntry->getMorphClass(),
            'sourceId'        => (string) $paymentEntry->getKey(),
            'transactionDate' => Carbon::instance($paymentEntry->date ?? now()),
            'branchId'        => ($this->branches ?? app(SourceBranchRegistry::class))->branchIdFor($paymentEntry, Carbon::instance($paymentEntry->date ?? now())),
            'amounts'         => ['paid_amount' => (float) $paymentEntry->paid_amount],
            'flags'           => [
                'payment_type'     => $paymentEntry->payment_type,
                'paymentable_kind' => self::DOCUMENTS[$paymentEntry->paymentable_type][0] ?? null,
            ],
            'masterAccounts' => $cashAccountId !== null && $cashAccountId !== '' ? ['cash_or_bank' => (string) $cashAccountId] : [],
            'party'          => $this->party($paymentEntry->partyable_type, $paymentEntry->partyable_id),
        ];

        $settlement ??= app(PaymentSettlementSwitch::class)->isEnabled();
        if (! $settlement || ! isset(self::ADVANCE_PARTIES[$paymentEntry->payment_type])) {
            return new PostingContext(...$context);
        }

        return new PostingContext(...$this->settlementContext($paymentEntry, $context));
    }

    /**
     * Konteks pemindahan dana antar rekening (keputusan pemilik produk 13 Desember 2026, T-4): akun asal dan tujuan dipatok
     * dari kolom `account_paid_from_id`/`account_paid_to_id` pilihan pengguna (bukan Metode Pembayaran maupun profil),
     * tanpa pihak dan dokumen. `amounts['transfer_base']` = jumlah x kurs entri dalam mata uang dasar (dibulatkan ke
     * minor unit); transfer valas membawa jumlah asing dan kurs yang sama pada kedua baris (`controlForeign`), sehingga
     * kedua sisi sama persis dan tidak ada selisih kurs. Bila mata uang rekening tujuan berbeda dari rekening asal (T-4a), sisi debit
     * memakai `transfer_destination_base` (jumlah diterima x kurs master tujuan) dan jumlah asing tujuan sendiri, dan selisih nilai
     * dasar kedua sisi dibukukan rule ke `fx_gain`/`fx_loss`.
     *
     * @throws InvalidAllocationException bila kurs mata uang asing kosong
     */
    private function internalTransferContext(PaymentEntry $payment): PostingContext {
        $date         = Carbon::instance($payment->date ?? now());
        $baseCurrency = (string) app(FxEngine::class)->baseCurrency();
        $currency     = (string) $payment->currency_code;
        $isForeign    = $baseCurrency !== '' && $currency !== '' && $currency !== $baseCurrency;
        $minorUnit    = min(4, DocumentTaxSnapshot::minorUnitFor($baseCurrency === '' ? null : $baseCurrency));
        $amount       = (string) $this->decimal($payment->paid_amount);
        $rate         = '1';
        if ($isForeign) {
            $rate = Decimal::roundHalfUp(Decimal::normalize($payment->exchange_rate ?? 0), 8);
            if (Decimal::compare($rate, '0') <= 0) {
                throw InvalidAllocationException::withMessages(['exchange_rate' => __('finances/paymentAllocation.errors.exchange_rate_missing')]);
            }
        }

        $amounts            = ['transfer_base' => Decimal::roundHalfUp(Decimal::multiply($amount, $rate), $minorUnit)];
        $flags              = ['payment_type' => 'internal_transfer', 'paymentable_kind' => null];
        $destinationForeign = null;
        $transfers          = app(InternalTransferAccounts::class);
        if ($transfers->isCrossCurrency($payment->account_paid_to_id, $currency)) {
            [$destinationBase, $destinationForeign] = $this->crossCurrencyDestination($payment, $transfers, $baseCurrency, $minorUnit);
            $amounts['transfer_destination_base']   = $destinationBase;
            $flags['transfer_cross_currency']       = true;
        }

        return new PostingContext(
            documentType: PostingDocumentType::PaymentEntry,
            sourceType: $payment->getMorphClass(),
            sourceId: (string) $payment->getKey(),
            transactionDate: $date,
            branchId: ($this->branches ?? app(SourceBranchRegistry::class))->branchIdFor($payment, $date),
            amounts: $amounts,
            flags: $flags,
            controlForeign: $isForeign ? new ForeignAmount($currency, $amount, $rate, $payment->exchange_rate_id === null ? null : (string) $payment->exchange_rate_id) : null,
            pinnedAccounts: array_filter([
                PaymentEntryRule::TRANSFER_SOURCE      => $payment->account_paid_from_id === null ? null : (string) $payment->account_paid_from_id,
                PaymentEntryRule::TRANSFER_DESTINATION => $payment->account_paid_to_id === null ? null : (string) $payment->account_paid_to_id,
            ], static fn (?string $id): bool => $id !== null),
            destinationForeign: $destinationForeign,
        );
    }

    /**
     * Sisi tujuan transfer lintas mata uang (T-4a, 13 Desember 2026): jumlah diterima x kurs master mata uang tujuan pada hari
     * dokumen (`FxEngine`; kurs kebalikan dibagi apa adanya), dibulatkan ke minor unit mata uang dasar. Selisihnya terhadap nilai
     * dasar sisi asal dibukukan `PaymentEntryRule` sebagai selisih kurs.
     *
     * @return array{0: string, 1: ForeignAmount|null} [nilai dasar sisi tujuan, jumlah asing tujuan (null bila tujuan mata uang dasar)]
     *
     * @throws InvalidAllocationException bila jumlah diterima kosong atau bernilai nol, atau kurs master tujuan tidak ada
     */
    private function crossCurrencyDestination(PaymentEntry $payment, InternalTransferAccounts $transfers, string $baseCurrency, int $minorUnit): array {
        $destination = (string) $transfers->destinationCurrency($payment->account_paid_to_id);
        $received    = Decimal::normalize($payment->transfer_received_amount ?? 0);
        if (Decimal::compare($received, '0') <= 0) {
            throw InvalidAllocationException::withMessages([InternalTransferAccounts::RECEIVED_FIELD => __('finances/paymentEntry.errors.transfer_received_required')]);
        }

        try {
            $conversion = $transfers->convertReceived($received, $destination, $payment->date ?? now());
        } catch (NoExchangeRateException) {
            throw InvalidAllocationException::withMessages(['account_paid_to' => __('finances/paymentEntry.errors.transfer_destination_rate_missing')]);
        }

        $base = Decimal::roundHalfUp($conversion->amount, $minorUnit);
        if (Decimal::compare($base, '0') <= 0) {
            throw InvalidAllocationException::withMessages([InternalTransferAccounts::RECEIVED_FIELD => __('finances/paymentEntry.errors.transfer_received_required')]);
        }
        $foreign = $destination === $baseCurrency ? null : new ForeignAmount($destination, $received, $conversion->rate, $conversion->exchangeRateId);

        return [$base, $foreign];
    }

    /**
     * @param  array<string, mixed>  $context  argumen konteks Fase 2
     * @return array<string, mixed>
     */
    private function settlementContext(PaymentEntry $payment, array $context): array {
        $rows = $this->allocationRows($payment);
        // Draft belum punya alokasi: pratinjau memakai alokasi dan pihak yang akan terbentuk saat disetujui (K-2).
        if ($rows === [] && $this->isUnapplied($payment) && $payment->paymentable_type !== null) {
            $rows = app(PaymentAllocationService::class)->previewPaymentable($payment);
            if ($context['party'] === null) {
                $document         = $payment->paymentable_type::query()->find($payment->paymentable_id);
                $owner            = $document === null ? null : app(PaymentPartyOwnership::class)->ownerForEntry($payment, $document);
                $context['party'] = $this->party($owner['partyable_type'] ?? null, $owner['partyable_id'] ?? null);
            }
        }

        // Draft tanpa `paymentable` dengan baris alokasi tersimpan (Task 10): pratinjau memakai baris itu.
        if ($rows === [] && $this->isUnapplied($payment) && $payment->paymentable_type === null && ($payment->allocation_lines ?? []) !== []) {
            $rows = array_values(app(PaymentAllocationService::class)->previewAllocations($payment, AllocationInput::fromStored($payment->allocation_lines)));
        }

        $baseCurrency = (string) app(FxEngine::class)->baseCurrency();
        $minorUnit    = min(4, DocumentTaxSnapshot::minorUnitFor($baseCurrency === '' ? null : $baseCurrency));
        $documents    = $this->documents($rows);
        $lines        = [];
        $kinds        = [];
        $allocated    = BigDecimal::zero();

        foreach ($rows as $row) {
            [$kind, $role] = self::DOCUMENTS[$row->allocatable_type];
            $document      = $documents[$row->allocatable_type][$row->allocatable_id] ?? null;
            $currency      = (string) ($document->currency_code ?? '');
            $baseAtInvoice = $this->decimal($row->base_at_invoice_rate);
            $adjustment    = BigDecimal::zero();
            $foreign       = null;
            $kinds[$kind]  = true;
            $allocated     = $allocated->plus($this->decimal($row->payment_amount));

            if ($baseCurrency !== '' && $currency !== '' && $currency !== $baseCurrency) {
                $amount     = (string) $this->decimal($row->allocated_amount);
                $rate       = Decimal::normalize($row->invoice_rate);
                $adjustment = $baseAtInvoice->minus(Decimal::roundHalfUp(Decimal::multiply($amount, $rate), $minorUnit));
                $foreign    = new ForeignAmount($currency, $amount, $rate, $document->exchange_rate_id === null ? null : (string) $document->exchange_rate_id);
            }

            $lines[] = new AllocationLine(
                documentType: (string) $row->allocatable_type,
                documentId: (string) $row->allocatable_id,
                controlRole: $role,
                baseAtInvoice: (string) $baseAtInvoice,
                baseAtPayment: (string) $this->decimal($row->base_at_payment_rate),
                realizedFx: (string) $this->decimal($row->realized_fx),
                roundingAdjustment: (string) $adjustment,
                foreign: $foreign,
                party: $context['party'],
                reference: $document?->code,
            );
        }

        [$amounts, $advanceForeign] = $this->unallocated($payment, $allocated, $lines !== [], $context['party'], $baseCurrency, $minorUnit);

        $context['amounts']        = [...$context['amounts'], ...$amounts];
        $context['flags']          = [...$context['flags'], 'settlement' => true];
        $context['allocations']    = $lines;
        $context['controlForeign'] = $advanceForeign;
        // Pembayaran tanpa `paymentable` (alokasi eksplisit): jenis lawan untuk pencatatan akun diambil dari alokasinya.
        if ($context['flags']['paymentable_kind'] === null && \count($kinds) === 1) {
            $context['flags']['paymentable_kind'] = array_key_first($kinds);
        }

        return $context;
    }

    /**
     * D-17: sisa pembayaran yang melunasi dokumen dibukukan sebagai selisih kecil, bukan uang muka (pembayaran tanpa
     * alokasi selalu uang muka). Receh pembulatan (mata uang pembayaran) selalu selisih, walau
     * `finance_payment_tolerance` 0 (Requirement 7.8). Dipakai jurnal dan estimasi antarmuka (Task 10).
     */
    public static function isSmallDifference(BigDecimal $unallocated, string $unallocatedBase): bool {
        return $unallocated->isLessThanOrEqualTo(PaymentAllocationService::ROUNDING_TOLERANCE)
            || Decimal::compare($unallocatedBase, app(PaymentSettlementSwitch::class)->tolerance()) <= 0;
    }

    /**
     * Bagian pembayaran yang tidak dialokasikan, dalam mata uang dasar pada kurs pembayaran.
     *
     * @param  array{type: string, id: string}|null  $party
     * @return array{0: array<string, string>, 1: ForeignAmount|null}
     */
    private function unallocated(PaymentEntry $payment, BigDecimal $allocated, bool $hasAllocations, ?array $party, string $baseCurrency, int $minorUnit): array {
        $amount = $this->decimal($payment->paid_amount)->minus($allocated);
        if (! $amount->isPositive()) {
            return [[], null];
        }

        $currency  = (string) $payment->currency_code;
        $isForeign = $baseCurrency !== '' && $currency !== '' && $currency !== $baseCurrency;
        $rate      = '1';
        if ($isForeign) {
            $rate = Decimal::roundHalfUp(Decimal::normalize($payment->exchange_rate ?? 0), 8);
            if (Decimal::compare($rate, '0') <= 0) {
                throw InvalidAllocationException::withMessages(['exchange_rate' => __('finances/paymentAllocation.errors.exchange_rate_missing')]);
            }
        }

        $base = Decimal::roundHalfUp(Decimal::multiply((string) $amount, $rate), $minorUnit);
        if (Decimal::compare($base, '0') <= 0) {
            return [[], null];
        }

        if ($hasAllocations && self::isSmallDifference($amount, $base)) {
            return [['difference_base' => $base], null];
        }

        // Baris akun kontrol harus berpihak, dan akun uang muka hanya untuk arah yang serasi (pelanggan membayar di muka,
        // atau perusahaan membayar pemasok di muka).
        if ($party === null) {
            throw InvalidAllocationException::withMessages(['partyable' => __('finances/paymentAllocation.errors.advance_party_required')]);
        }
        if ($party['type'] !== self::ADVANCE_PARTIES[$payment->payment_type]) {
            throw InvalidAllocationException::withMessages(['paid_amount' => __('finances/paymentAllocation.errors.advance_party_direction')]);
        }

        $foreign = $isForeign
            ? new ForeignAmount($currency, (string) $amount, $rate, $payment->exchange_rate_id === null ? null : (string) $payment->exchange_rate_id)
            : null;

        return [['advance_base' => $base], $foreign];
    }

    /**
     * Alokasi `invoice` aktif milik pembayaran ini. Alokasi uang muka dan nota kredit (Task 8) punya jurnalnya sendiri.
     *
     * @return list<object>
     */
    private function allocationRows(PaymentEntry $payment): array {
        return DB::table('payment_allocations')
            ->where('payment_entry_id', $payment->getKey())
            ->where('status', PaymentAllocation::STATUS_ACTIVE)
            ->where('kind', PaymentAllocation::KIND_INVOICE)
            ->orderBy('allocatable_type')
            ->orderBy('allocatable_id')
            ->get(['allocatable_type', 'allocatable_id', 'allocated_amount', 'payment_amount', 'invoice_rate', 'base_at_invoice_rate', 'base_at_payment_rate', 'realized_fx'])
            ->all();
    }

    /**
     * @param  list<object>  $rows
     * @return array<string, array<string, object>> jenis => id => baris dokumen (termasuk soft-deleted dan data contoh)
     */
    private function documents(array $rows): array {
        $documents = [];
        foreach (collect($rows)->groupBy('allocatable_type') as $type => $group) {
            $documents[$type] = DB::table((new $type)->getTable())
                ->whereIn('id', $group->pluck('allocatable_id')->all())
                ->get(['id', 'code', 'currency_code', 'exchange_rate_id'])
                ->keyBy('id')
                ->all();
        }

        return $documents;
    }

    private function isUnapplied(PaymentEntry $payment): bool {
        $status = (array) $payment->status;

        return \in_array(FormStatus::DRAFT, $status, true) || \in_array(FormStatus::NEED_APPROVAL, $status, true);
    }

    /**
     * @return array{type: string, id: string}|null
     */
    private function party(?string $type, mixed $id): ?array {
        return $type !== null && $id !== null ? ['type' => $type, 'id' => (string) $id] : null;
    }

    private function decimal(float|int|string|null $value): BigDecimal {
        return BigDecimal::of(Decimal::roundHalfUp(Decimal::normalize($value ?? 0), 4));
    }
}
