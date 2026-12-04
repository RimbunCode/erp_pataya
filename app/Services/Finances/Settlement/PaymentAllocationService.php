<?php

namespace App\Services\Finances\Settlement;

use App\Enums\FormStatus;
use App\Events\Finances\PaymentApplied;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Exceptions\Finances\UnsupportedCurrencyCombinationException;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use App\Utils;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * Satu-satunya penulis `payment_allocations` (Finance Fase 4, Requirement 5.2-5.7; design.md `PaymentAllocationService`).
 *
 * Dua jalur masuk:
 * - `allocatePaymentable()`: alur lama satu `paymentable` (Requirement 5.4). Menghasilkan satu alokasi senilai
 *   pembayaran dan menerapkan `paid_amount` Payment Entry ke dokumen lewat distribusi termin dan `PaymentApplied` yang
 *   dipindahkan dari `PaymentEntryService`.
 * - `allocate()`: alokasi eksplisit ke satu atau banyak dokumen untuk Payment Entry tanpa `paymentable`.
 *
 * Keduanya hanya berlaku sebagai bagian persetujuan (Requirement 5.7, 12.4): alokasi langsung menambah `paid_amount`
 * dokumen, jadi pemanggil wajib menyerahkan langkah persetujuannya (`$approve`) yang menjadikan Payment Entry `paid`;
 * bila sesudahnya tidak `paid`, seluruhnya digulung. `paid` adalah satu-satunya keadaan yang punya jalur pembalikan
 * (`cancel`). Alokasi atas Payment Entry yang sudah `paid` (uang muka) adalah `applyAdvance` (Task 8) dan belum ada.
 *
 * `paid_amount` dokumen hanya bertambah sebesar yang dialokasikan, dan dikurangi sebesar itu saat dibalik
 * (Requirement 5.6, 9.1b).
 *
 * Konkurensi (Requirement 12.4): dokumen dikunci lebih dulu (urut jenis lalu id), baru Payment Entry; sama dengan
 * `PaymentEntryService`. Sisa dokumen dihitung dari `paid_amount` baris yang TERKUNCI (pembacaan terkini) dan dari
 * jumlah alokasi aktif, diambil yang lebih besar. Jumlah alokasi sengaja dibaca tanpa kunci: di MySQL REPEATABLE READ
 * pembacaan berkunci atas rentang kosong memasang gap lock yang membuat dua persetujuan dokumen berbeda saling
 * deadlock. Pembacaan lama hanya dapat membuat sisa terlalu kecil (menolak), tidak pernah terlalu besar, selama setiap
 * penambahan alokasi juga menaikkan `paid_amount` di bawah kunci dokumen. Alokasi `credit_note` (Task 8) tidak
 * demikian: sebelum ditulis, jumlahnya di `remaining()` WAJIB dibaca di bawah kunci (lihat `tasks.md`, Task 8).
 *
 * Pembatalan memakai urutan yang sama (dokumen dulu, baru baris alokasi): daftar dokumen dibaca tanpa kunci, lalu
 * diperiksa ulang dengan pembacaan berkunci. Karena pembacaan tanpa kunci itu memulai snapshot, data yang dipakai
 * menulis sesudahnya (baris alokasi, jadwal) selalu dibaca berkunci.
 */
final class PaymentAllocationService {
    /** Skala kolom jumlah (`decimal(20,4)`). */
    private const SCALE = 4;

    /** Nilai terbesar yang muat di `decimal(20,4)` adalah di bawah ini. */
    private const AMOUNT_LIMIT = '10000000000000000';

    /** Toleransi pembulatan alur satu-dokumen, sama dengan `PaymentEntryRequest`. */
    private const PAYMENTABLE_TOLERANCE = '0.005';

    /** Dokumen yang dapat dialokasikan => arah pembayaran (`payment_type`) yang sah (Requirement 5.3). */
    private const DOCUMENT_DIRECTIONS = [
        SalesInvoice::class    => SettlementCalculator::RECEIVE,
        PurchaseInvoice::class => SettlementCalculator::PAY,
    ];

    /** Status dokumen yang belum atau tidak lagi menjadi tagihan. */
    private const UNPAYABLE_STATUSES = [FormStatus::DRAFT, FormStatus::NEED_APPROVAL, FormStatus::REJECTED, FormStatus::CANCELED];

    public function __construct(
        private readonly SettlementCalculator $calculator,
        private readonly PaymentPartyOwnership $ownership,
        private readonly FxEngine $fx,
        private readonly FiscalPeriodService $periods,
    ) {}

    /**
     * Alur satu-`paymentable` (Requirement 5.4): satu alokasi `invoice` ke dokumen yang dibayar, yang diterapkan ke
     * dokumen. Pembayaran yang melebihi sisa dokumen ditolak (Requirement 5.3), dengan toleransi pembulatan 0,005
     * seperti pada form; alokasi paling banyak sebesar sisa, dan dokumen tanpa sisa selalu ditolak.
     *
     * @param  Closure(PaymentEntry): mixed  $approve  langkah persetujuan; wajib menjadikan Payment Entry `paid`
     * @return Collection<int, PaymentAllocation>
     *
     * @throws InvalidAllocationException
     * @throws LogicException bila sesudah `$approve` Payment Entry tidak `paid`
     */
    public function allocatePaymentable(PaymentEntry $payment, Closure $approve): Collection {
        return DB::transaction(function () use ($payment, $approve): Collection {
            $type = (string) $payment->paymentable_type;
            if (! isset(self::DOCUMENT_DIRECTIONS[$type])) {
                $this->reject('paymentable', 'document_invalid');
            }

            $document = $this->lockDocument($type, (string) $payment->paymentable_id, 'paymentable');
            $locked   = $this->lockPayment($payment);
            if ($locked->paymentable_type !== $type || (string) $locked->paymentable_id !== (string) $payment->paymentable_id) {
                $this->reject('paymentable', 'document_invalid');
            }

            $this->assertPaymentApplicable($locked);
            if ($this->activeAllocations($locked)->exists()) {
                $this->reject('status', 'already_allocated');
            }

            $this->assertDocumentPayable($document, 'paymentable');
            // Retur diselesaikan lewat Payment Entry berarah terbalik (alur lama, arah retur masih pertanyaan terbuka T-3),
            // jadi arah hanya diperiksa pada dokumen biasa.
            if ($document->getAttribute('return_against_id') === null && self::DOCUMENT_DIRECTIONS[$type] !== $locked->payment_type) {
                $this->reject('paymentable', 'direction');
            }
            if ($this->ownership->conflictsWithInvoice($locked, $document)) {
                throw InvalidAllocationException::withMessages(['partyable' => __('finances/paymentEntry.errors.party_not_invoice_owner_approval')]);
            }

            $currencies = $this->currencies($locked, $document);
            if ($currencies['invoice'] !== $currencies['payment']) {
                // Satu isian jumlah tidak cukup: jumlah dalam mata uang invoice tidak dapat diturunkan (Task 10).
                $key = $currencies['payment'] === $currencies['base'] ? 'invoice_amount_unknown' : 'unsupported_currencies';
                $this->reject('currency', $key);
            }

            $paid = $this->decimal($locked->paid_amount);
            if (! $paid->isPositive()) {
                $this->reject('paid_amount', 'amount_not_positive');
            }

            $remaining = $this->remaining($document);
            if (! $remaining->isPositive() || $paid->isGreaterThan($remaining->plus(self::PAYMENTABLE_TOLERANCE))) {
                throw InvalidAllocationException::withMessages(['paid_amount' => __('finances/paymentEntry.errors.paid_amount_exceeds_outstanding')]);
            }

            $allocated  = $paid->isGreaterThan($remaining) ? $remaining : $paid;
            $amounts    = $this->settle($locked, $document, $currencies, $allocated, $allocated, 'currency');
            $allocation = $this->persist($locked, $document, $allocated, $allocated, $amounts);

            $this->applyToDocument($document, $allocated);
            $this->completeApproval($locked, $approve);

            return new Collection([$allocation]);
        });
    }

    /**
     * Alokasi eksplisit untuk Payment Entry tanpa `paymentable` (Requirement 5.2-5.3). Seluruh baris divalidasi sebelum
     * apa pun ditulis; satu baris tidak sah menggagalkan semuanya. Daftar kosong menyetujui pembayaran tanpa alokasi
     * (seluruhnya uang muka).
     *
     * Lebih ketat daripada alur satu-dokumen: pihak Payment Entry dan pemilik dokumen wajib ada dan sama, dan dokumen
     * retur ditolak (retur memakai alokasi `credit_note`, Task 8).
     *
     * @param  list<AllocationInput>  $inputs
     * @param  Closure(PaymentEntry): mixed  $approve  langkah persetujuan; wajib menjadikan Payment Entry `paid`
     * @return Collection<int, PaymentAllocation>
     *
     * @throws InvalidAllocationException kunci galat `allocations.{indeks}.{field}` atau field Payment Entry
     * @throws LogicException bila sesudah `$approve` Payment Entry tidak `paid`
     */
    public function allocate(PaymentEntry $payment, array $inputs, Closure $approve): Collection {
        $requests = $this->parseInputs($inputs);

        return DB::transaction(function () use ($payment, $requests, $approve): Collection {
            $documents = [];
            foreach ($requests as $index => $request) {
                $documents[$index] = $this->lockDocument($request['type'], $request['id'], "allocations.{$index}.document");
            }
            $locked = $this->lockPayment($payment);

            $this->assertPaymentApplicable($locked);
            if ($locked->paymentable_id !== null) {
                $this->reject('paymentable', 'has_paymentable');
            }

            $total = $this->sum($this->activeAllocations($locked)->pluck('payment_amount'));
            $plan  = [];
            foreach ($requests as $index => $request) {
                $field    = "allocations.{$index}";
                $document = $documents[$index];

                $this->assertDocumentPayable($document, "{$field}.document");
                if ($document->getAttribute('return_against_id') !== null) {
                    $this->reject("{$field}.document", 'return_document');
                }
                if (self::DOCUMENT_DIRECTIONS[$request['type']] !== $locked->payment_type) {
                    $this->reject("{$field}.document", 'direction');
                }
                if (! $this->ownership->isProvenOwner($locked, $document)) {
                    $this->reject("{$field}.document", 'party_not_owner');
                }

                $currencies    = $this->currencies($locked, $document);
                $amount        = $request['amount'];
                $paymentAmount = $request['payment_amount'];
                if ($currencies['invoice'] === $currencies['payment']) {
                    if ($paymentAmount !== null && ! $paymentAmount->isEqualTo($amount)) {
                        $this->reject("{$field}.payment_amount", 'payment_amount_mismatch');
                    }
                    $paymentAmount = $amount;
                } elseif ($currencies['payment'] !== $currencies['base']) {
                    $this->reject("{$field}.document", 'unsupported_currencies');
                } elseif ($paymentAmount === null) {
                    $this->reject("{$field}.payment_amount", 'payment_amount_required');
                }

                if ($amount->isGreaterThan($this->remaining($document))) {
                    $this->reject("{$field}.amount", 'exceeds_remaining');
                }
                $total = $total->plus($paymentAmount);
                if ($total->isGreaterThan($this->decimal($locked->paid_amount))) {
                    // Galat pada isian yang jumlahnya dibandingkan dengan pembayaran (mata uang pembayaran).
                    $this->reject($currencies['invoice'] === $currencies['payment'] ? "{$field}.amount" : "{$field}.payment_amount", 'exceeds_payment');
                }

                $plan[] = [$document, $amount, $paymentAmount, $this->settle($locked, $document, $currencies, $amount, $paymentAmount, "{$field}.amount")];
            }

            $allocations = new Collection;
            foreach ($plan as [$document, $amount, $paymentAmount, $amounts]) {
                $allocations->push($this->persist($locked, $document, $amount, $paymentAmount, $amounts));
                $this->applyToDocument($document, $amount);
            }

            $this->completeApproval($locked, $approve);

            return $allocations;
        });
    }

    /**
     * Membalik penerapan Payment Entry (dipakai saat pembatalan, di dalam transaksi yang sama yang menjadikannya
     * `canceled`): total terbayar, status pembayaran, dan jadwal dokumen, lalu alokasi aktif ditandai `reversed`.
     * Payment Entry yang tidak pernah diterapkan tidak mengubah apa pun. Payment Entry lama yang sudah `paid` tanpa
     * baris alokasi (sebelum backfill, Task 9) dibalik dari `paid_amount`-nya seperti sebelumnya. GL tidak disentuh di
     * sini: baris GL di-soft-delete hook `Submitable` saat status berubah (D-13).
     *
     * @param  CarbonInterface|null  $effectiveDate  hari efektif pembalikan (`reversed_at`); default hari ini
     * @param  array<string, Model|null>|null  $documents  hasil `lockDocuments()` bila pemanggil sudah mengunci dokumen
     *                                                     sebelum Payment Entry; tidak dibaca atau dikunci ulang
     *
     * @throws ValidationException bila dokumen hilang atau pembalikan membuat total terbayar negatif
     */
    public function reverse(PaymentEntry $payment, ?CarbonInterface $effectiveDate = null, ?array $documents = null): void {
        DB::transaction(function () use ($payment, $effectiveDate, $documents): void {
            // Dokumen tidak dikunci lagi sesudah Payment Entry terkunci (urutan kunci).
            $documents ??= $this->lockDocuments($payment);
            $locked = $this->lockPayment($payment);
            if (\in_array(FormStatus::CANCELED, (array) $locked->status, true)) {
                return;
            }

            $rows   = PaymentAllocation::query()->withoutGlobalScopes()->where('payment_entry_id', $locked->getKey())->orderBy('id')->lockForUpdate()->get();
            $active = $rows->where('status', PaymentAllocation::STATUS_ACTIVE);

            // Pembayaran lama (sebelum backfill, Task 9) tidak punya baris: dibalik dari `paid_amount`-nya seperti dulu.
            if ($rows->isEmpty() && $locked->paymentable_type !== null && \in_array(FormStatus::PAID, (array) $locked->status, true)) {
                $this->reverseFromDocument($documents[$this->documentKey($locked->paymentable_type, $locked->paymentable_id)] ?? null, (float) $locked->paid_amount, fromAllocations: false);
            }

            // Selain itu yang dikurangi persis jumlah yang dialokasikan, per dokumen.
            foreach ($active->groupBy(fn (PaymentAllocation $allocation): string => $this->documentKey($allocation->allocatable_type, $allocation->allocatable_id)) as $key => $group) {
                if (! \array_key_exists($key, $documents)) {
                    // Alokasi baru muncul sesudah daftar dokumen dibaca: dokumennya belum terkunci, jadi ulangi.
                    $this->reject('status', 'allocations_changed');
                }
                $this->reverseFromDocument($documents[$key], $this->sum($group->pluck('allocated_amount'))->toFloat(), fromAllocations: true);
            }

            $reversedAt = $this->periods->businessDay($effectiveDate ?? CarbonImmutable::now());
            foreach ($active as $allocation) {
                $allocation->forceFill(['status' => PaymentAllocation::STATUS_REVERSED, 'reversed_at' => $reversedAt])->save();
            }
        });
    }

    /**
     * Mengunci dokumen yang tersentuh pembatalan Payment Entry, SEBELUM Payment Entry dikunci (urutan sama dengan
     * persetujuan): `paymentable`, atau dokumen pada alokasi aktifnya. Dokumen soft-deleted ikut dikunci dan dibalik.
     * Harus dipanggil di dalam transaksi.
     *
     * Daftar dokumen dari alokasi dibaca TANPA kunci agar urutan kuncinya dokumen dulu, sama dengan
     * `assertDocumentNotAllocated`; `reverse()` memeriksanya ulang dengan pembacaan berkunci.
     *
     * @return array<string, Model|null> kunci `jenis|id`; null bila dokumennya tidak ditemukan
     */
    public function lockDocuments(PaymentEntry $payment): array {
        if ($payment->paymentable_type !== null) {
            $references = [[(string) $payment->paymentable_type, (string) $payment->paymentable_id]];
        } else {
            $references = $this->activeAllocations($payment)
                ->get(['allocatable_type', 'allocatable_id'])
                ->map(fn (object $row): array => [(string) $row->allocatable_type, (string) $row->allocatable_id])
                ->all();
        }

        sort($references);

        $documents = [];
        foreach ($references as [$type, $id]) {
            $documents[$this->documentKey($type, $id)] = $type::withTrashed()->where('id', $id)->lockForUpdate()->first();
        }

        return $documents;
    }

    /**
     * Pembatalan dokumen yang masih punya alokasi aktif ditolak: dokumen batal dengan pembayaran aktif membuat
     * sub-ledger tidak cocok. Batalkan pembayarannya lebih dulu. Mengunci baris dokumen sehingga persetujuan
     * pembayaran yang bersamaan tidak dapat menyelip. Harus dipanggil di dalam transaksi pembatalan.
     *
     * @throws InvalidAllocationException
     */
    public function assertDocumentNotAllocated(Model $document): void {
        DB::transaction(function () use ($document): void {
            $document::query()->withTrashed()->whereKey($document->getKey())->lockForUpdate()->first();

            // Pembacaan berkunci (terkini): snapshot transaksi pembatalan dapat lebih tua dari alokasi yang baru disimpan.
            $allocation = DB::table('payment_allocations')
                ->where('allocatable_type', $document->getMorphClass())
                ->where('allocatable_id', $document->getKey())
                ->where('status', PaymentAllocation::STATUS_ACTIVE)
                ->lockForUpdate()
                ->first(['id']);

            if ($allocation !== null) {
                $this->reject('status', 'document_has_allocations');
            }
        });
    }

    /**
     * @param  array<mixed>  $inputs
     * @return array<int, array{type: class-string<Model>, id: string, amount: BigDecimal, payment_amount: BigDecimal|null}>
     *                                                                                                                       kunci = indeks input, terurut menurut jenis lalu id dokumen (urutan kunci)
     */
    private function parseInputs(array $inputs): array {
        $requests = [];
        $seen     = [];
        foreach (array_values($inputs) as $index => $input) {
            $field = "allocations.{$index}";
            if (! $input instanceof AllocationInput || ! \is_string($input->documentType) || ! isset(self::DOCUMENT_DIRECTIONS[$input->documentType])
                || ! \is_string($input->documentId) || $input->documentId === '') {
                $this->reject("{$field}.document", 'document_invalid');
            }

            $key = $this->documentKey($input->documentType, $input->documentId);
            if (isset($seen[$key])) {
                $this->reject("{$field}.document", 'document_duplicate');
            }
            $seen[$key] = true;

            $requests[$index] = [
                'type'           => $input->documentType,
                'id'             => $input->documentId,
                'amount'         => $this->inputAmount($input->amount, "{$field}.amount"),
                'payment_amount' => $input->paymentAmount === null ? null : $this->inputAmount($input->paymentAmount, "{$field}.payment_amount"),
            ];
        }

        uasort($requests, fn (array $a, array $b): int => [$a['type'], $a['id']] <=> [$b['type'], $b['id']]);

        return $requests;
    }

    private function inputAmount(mixed $value, string $field): BigDecimal {
        if (! \is_string($value) && ! \is_int($value) && ! \is_float($value)) {
            $this->reject($field, 'amount_invalid');
        }

        try {
            $normalized = Decimal::normalize($value);
        } catch (InvalidArgumentException) {
            $this->reject($field, 'amount_invalid');
        }

        if (Decimal::scale($normalized) > self::SCALE) {
            $this->reject($field, 'amount_precision');
        }

        $amount = BigDecimal::of($normalized);
        if (! $amount->isPositive()) {
            $this->reject($field, 'amount_not_positive');
        }
        if ($amount->isGreaterThanOrEqualTo(self::AMOUNT_LIMIT)) {
            $this->reject($field, 'amount_invalid');
        }

        return $amount;
    }

    private function lockDocument(string $type, string $id, string $field): Model {
        $document = $type::query()->whereKey($id)->lockForUpdate()->first();
        if ($document === null) {
            $this->reject($field, 'document_not_found');
        }

        return $document;
    }

    private function lockPayment(PaymentEntry $payment): PaymentEntry {
        return PaymentEntry::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertPaymentApplicable(PaymentEntry $payment): void {
        $status = (array) $payment->status;
        if (! \in_array(FormStatus::DRAFT, $status, true) && ! \in_array(FormStatus::NEED_APPROVAL, $status, true)) {
            $this->reject('status', 'payment_not_applicable');
        }
        if (! \in_array($payment->payment_type, [SettlementCalculator::RECEIVE, SettlementCalculator::PAY], true)) {
            $this->reject('payment_type', 'payment_type_unsupported');
        }
    }

    private function assertDocumentPayable(Model $document, string $field): void {
        foreach ((array) $document->getAttribute('status') as $status) {
            if (\in_array($status, self::UNPAYABLE_STATUSES, true)) {
                $this->reject($field, 'document_status');
            }
        }
    }

    private function activeAllocations(PaymentEntry $payment): Builder {
        return DB::table('payment_allocations')
            ->where('payment_entry_id', $payment->getKey())
            ->where('status', PaymentAllocation::STATUS_ACTIVE);
    }

    /**
     * Sisa dokumen (Requirement 5.6): `amount - alokasi aktif invoice/uang muka - alokasi credit_note`. Selama data lama
     * belum di-backfill, `paid_amount` bisa lebih besar daripada jumlah alokasinya, jadi diambil yang lebih besar. Tidak
     * pernah negatif.
     */
    private function remaining(Model $document): BigDecimal {
        $rows = DB::table('payment_allocations')
            ->where('allocatable_type', $document->getMorphClass())
            ->where('allocatable_id', $document->getKey())
            ->where('status', PaymentAllocation::STATUS_ACTIVE)
            ->get(['kind', 'allocated_amount']);

        $creditNotes = $this->sum($rows->where('kind', PaymentAllocation::KIND_CREDIT_NOTE)->pluck('allocated_amount'));
        $settled     = $this->sum($rows->where('kind', '!=', PaymentAllocation::KIND_CREDIT_NOTE)->pluck('allocated_amount'));
        $paid        = $this->decimal($document->getAttribute('paid_amount'));

        $remaining = $this->decimal($document->getAttribute('amount'))
            ->minus($paid->isGreaterThan($settled) ? $paid : $settled)
            ->minus($creditNotes);

        return $remaining->isNegative() ? BigDecimal::zero() : $remaining;
    }

    /**
     * Mata uang invoice, pembayaran, dan dasar. Kolom mata uang kosong berarti mata uang dasar. Bila mata uang dasar
     * belum diatur dan kedua dokumen tidak berbeda, pasangan itu diperlakukan sebagai satu mata uang tanpa konversi.
     *
     * @return array{invoice: string, payment: string, base: string}
     */
    private function currencies(PaymentEntry $payment, Model $document): array {
        $base    = (string) $this->fx->baseCurrency();
        $invoice = (string) $document->getAttribute('currency_code') ?: $base;
        $paying  = (string) $payment->currency_code ?: $base;

        if ($base === '') {
            $invoice = $invoice ?: $paying;
            $paying  = $paying ?: $invoice;
            $base    = $invoice === $paying ? $invoice : '';
        }

        return ['invoice' => $invoice, 'payment' => $paying, 'base' => $base];
    }

    /**
     * @param  array{invoice: string, payment: string, base: string}  $currencies
     */
    private function settle(PaymentEntry $payment, Model $document, array $currencies, BigDecimal $amount, BigDecimal $paymentAmount, string $field): SettlementAmounts {
        $invoiceRate = $currencies['invoice'] === $currencies['base'] ? '1' : $this->rate($document->getAttribute('exchange_rate'), $field);
        $paymentRate = $currencies['payment'] === $currencies['base'] ? '1' : $this->rate($payment->exchange_rate, $field);

        try {
            return $this->calculator->calculate(
                (string) $payment->payment_type,
                $currencies['invoice'],
                $currencies['payment'],
                $currencies['base'],
                (string) $amount,
                (string) $paymentAmount,
                $invoiceRate,
                $paymentRate,
                min(self::SCALE, DocumentTaxSnapshot::minorUnitFor($currencies['base'] === '' ? null : $currencies['base'])),
            );
        } catch (UnsupportedCurrencyCombinationException) {
            $this->reject($field, 'unsupported_currencies');
        }
    }

    /** Kurs mata uang asing wajib terisi (> 0); default kolom `payment_entries.exchange_rate` adalah 0. */
    private function rate(float|int|string|null $rate, string $field): string {
        $rounded = Decimal::roundHalfUp(Decimal::normalize($rate ?? 0), 8);
        if (Decimal::compare($rounded, '0') <= 0) {
            $this->reject($field, 'exchange_rate_missing');
        }

        return $rounded;
    }

    private function persist(PaymentEntry $payment, Model $document, BigDecimal $amount, BigDecimal $paymentAmount, SettlementAmounts $amounts): PaymentAllocation {
        return PaymentAllocation::query()->forceCreate([
            'payment_entry_id'     => $payment->getKey(),
            'allocatable_type'     => $document->getMorphClass(),
            'allocatable_id'       => $document->getKey(),
            'kind'                 => PaymentAllocation::KIND_INVOICE,
            'allocated_amount'     => (string) $amount->toScale(self::SCALE),
            'payment_amount'       => (string) $paymentAmount->toScale(self::SCALE),
            'invoice_rate'         => $amounts->invoiceRate,
            'payment_rate'         => $amounts->paymentRate,
            'base_at_invoice_rate' => $amounts->baseAtInvoiceRate,
            'base_at_payment_rate' => $amounts->baseAtPaymentRate,
            'realized_fx'          => $amounts->realizedFx,
            'status'               => PaymentAllocation::STATUS_ACTIVE,
            // Tanggal transaksi jurnal pembayaran (K2): tanggal Payment Entry dalam zona waktu perusahaan.
            'allocated_at' => $this->periods->businessDay($payment->date ?? CarbonImmutable::now()),
            'legacy'       => false,
        ]);
    }

    /** Menambah total terbayar dokumen sebesar yang dialokasikan, lalu mendistribusikannya ke termin. */
    private function applyToDocument(Model $document, BigDecimal $allocated): void {
        $newPaidAmount = round((float) $document->getAttribute('paid_amount') + $allocated->toFloat(), self::SCALE);

        $this->allocateToSchedules($document, $newPaidAmount);
        event(new PaymentApplied($document, $newPaidAmount));
    }

    /**
     * Menjalankan langkah persetujuan, lalu memastikan alokasi tidak tersimpan pada Payment Entry yang tidak `paid`.
     *
     * @param  Closure(PaymentEntry): mixed  $approve
     */
    private function completeApproval(PaymentEntry $payment, Closure $approve): void {
        $approve($payment);

        if (! \in_array(FormStatus::PAID, (array) $this->lockPayment($payment)->status, true)) {
            throw new LogicException("Payment allocations require payment entry {$payment->getKey()} to be paid by the approval step.");
        }
    }

    /**
     * Membalik penerapan pada satu dokumen: total terbayar, status pembayaran, dan jadwal.
     *
     * @param  bool  $fromAllocations  jumlah berasal dari baris alokasi: sisanya dijaga persis dan statusnya mengikuti
     *                                 aturan 4 desimal yang sama dengan penerapan (K-5). False untuk pembayaran lama tanpa
     *                                 baris, yang tetap memakai toleransi 0,005 seperti sebelumnya
     */
    private function reverseFromDocument(?Model $paymentable, float $amount, bool $fromAllocations): void {
        if ($paymentable === null) {
            throw ValidationException::withMessages([
                'status' => __('finances/paymentEntry.errors.cancel_paymentable_missing'),
            ]);
        }

        $newPaid = (float) $paymentable->paid_amount - $amount;
        if ($newPaid < -0.005) {
            throw ValidationException::withMessages([
                'status' => __('finances/paymentEntry.errors.cancel_exceeds_paid'),
            ]);
        }
        if ($fromAllocations) {
            $newPaid = max(0.0, round($newPaid, self::SCALE));
            $target  = PaymentStatusResolver::resolve($newPaid, (float) $paymentable->amount);
        } else {
            $newPaid = $newPaid < 0.005 ? 0.0 : $newPaid;
            $target  = match (true) {
                $newPaid <= 0.005                                => FormStatus::UNPAID,
                $newPaid + 0.005 >= (float) $paymentable->amount => FormStatus::PAID,
                default                                          => FormStatus::PARTIALLY_PAID,
            };
        }

        $this->allocateToSchedules($paymentable, $newPaid);

        $paymentable->paid_amount = $newPaid;
        $paymentable->status      = Utils::replaceStatus(
            (array) $paymentable->status,
            [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID, FormStatus::PAID],
            $target,
            forceInsert: true,
        );
        $paymentable->save();
    }

    /**
     * Mengalokasikan total terbayar ke jadwal pembayaran secara berurutan (jatuh tempo, lalu id): setiap jadwal
     * menerima paling banyak `payment_amount`-nya. Dihitung dari total, bukan dari delta, sehingga dipakai sama
     * untuk approve dan pembatalan dan tidak me-reset jadwal yang sudah lunas. Kelebihan tidak dialokasikan.
     */
    private function allocateToSchedules(Model $paymentable, float $totalPaid): void {
        $remaining = max(0.0, $totalPaid);

        // Dibaca berkunci (terkini): snapshot transaksi pembatalan dapat lebih tua daripada kunci dokumen.
        $schedules = $paymentable->paymentSchedules()->reorder()->orderBy('due_date')->orderBy('id')->lockForUpdate()->get();
        foreach ($schedules as $schedule) {
            $allocated = min((float) $schedule->payment_amount, $remaining);
            if (abs($allocated - (float) $schedule->paid_amount) > 1e-6) {
                $schedule->update(['paid_amount' => $allocated]);
            }
            $remaining -= $allocated;
        }
    }

    private function documentKey(string $type, mixed $id): string {
        return $type . '|' . $id;
    }

    /** Nilai kolom jumlah (float pada kolom `double`, string pada `decimal`) sebagai desimal 4 digit. */
    private function decimal(float|int|string|null $value): BigDecimal {
        return BigDecimal::of(Decimal::roundHalfUp(Decimal::normalize($value ?? 0), self::SCALE));
    }

    /**
     * @param  Collection<int, mixed>  $values
     */
    private function sum(Collection $values): BigDecimal {
        return $values->reduce(fn (BigDecimal $total, mixed $value): BigDecimal => $total->plus($this->decimal($value)), BigDecimal::zero());
    }

    /**
     * @throws InvalidAllocationException
     */
    private function reject(string $field, string $error): never {
        throw InvalidAllocationException::withMessages([$field => __("finances/paymentAllocation.errors.{$error}")]);
    }
}
