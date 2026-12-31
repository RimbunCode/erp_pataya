<?php

namespace App\Services\Finances\Settlement;

use App\Enums\AccountRole;
use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Events\Finances\PaymentApplied;
use App\Exceptions\Finances\InvalidAllocationException;
use App\Exceptions\Finances\UnsupportedCurrencyCombinationException;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Services\Finances\Accounting\AllocationReclassPoster;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\ForeignAmount;
use App\Services\Finances\Ledger\JournalReversalService;
use App\Services\Finances\Posting\Rules\PaymentSettlementRule;
use App\Services\Finances\Tax\DocumentTaxSnapshot;
use App\Utils;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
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
 * Dua jalur masuk lewat persetujuan pembayaran:
 * - `allocatePaymentable()`: alur lama satu `paymentable` (Requirement 5.4). Menghasilkan satu alokasi senilai
 *   pembayaran dan menerapkan `paid_amount` Payment Entry ke dokumen lewat distribusi termin dan `PaymentApplied` yang
 *   dipindahkan dari `PaymentEntryService`.
 * - `allocate()`: alokasi eksplisit ke satu atau banyak dokumen untuk Payment Entry tanpa `paymentable`.
 *
 * Keduanya hanya berlaku sebagai bagian persetujuan (Requirement 5.7, 12.4): alokasi langsung menambah `paid_amount`
 * dokumen, jadi pemanggil wajib menyerahkan langkah persetujuannya (`$approve`) yang menjadikan Payment Entry `paid`;
 * bila sesudahnya tidak `paid`, seluruhnya digulung. `paid` adalah satu-satunya keadaan yang punya jalur pembalikan
 * (`cancel`).
 *
 * Jalur sesudah persetujuan, hanya saat sakelar jurnal pelunasan nyala (Requirement 5.8 dan 6; keputusan pemilik
 * produk 4 Desember 2026, R1):
 * - `autoAllocateCreditNote()`: nota kredit otomatis saat retur disetujui; `allocateCredit()`: sisa kredit retur ke
 *   faktur lain milik pihak yang sama. Alokasinya tanpa Payment Entry (`source_type`/`source_id` = retur).
 * - `applyAdvance()`: uang muka Payment Entry yang sudah `paid` dipakai melunasi faktur, dengan jurnal reklasifikasi.
 * `reverseAllocation()` (kedua posisi sakelar) membatalkan satu alokasi dari jalur itu.
 *
 * Pemindahan data lama (Task 9, `finance:backfill-allocations`; kedua posisi sakelar): `backfillLegacyPayments()`,
 * `backfillPaymentJournal()`, `backfillReturnCredit()`; `assessReturnCredit()` dipakai juga rekonsiliasi dan readiness.
 *
 * `allocateCredit()`, `applyAdvance()`, dan `reverseAllocation()` belum punya pemanggil HTTP (UI di Task 10). Seperti
 * method lain di sini, ketiganya TIDAK memeriksa izin maupun cabang: pemanggil wajib memeriksa izin pengguna dan bahwa
 * seluruh dokumen berada pada cabang yang boleh diaksesnya.
 *
 * `paid_amount` dokumen hanya bertambah sebesar uang yang dialokasikan (invoice dan uang muka). Nota kredit menambah
 * `credited_amount` pada kedua ujungnya: kredit yang diterima faktur dan kredit yang sudah dipakai retur
 * (Requirement 5.6, 6, 9.1b). Keduanya dikurangi sebesar itu saat dibalik.
 *
 * Konkurensi (Requirement 12.4): dokumen dikunci lebih dulu (urut jenis lalu id), baru Payment Entry; sama dengan
 * `PaymentEntryService`. Sisa dokumen dihitung dari `paid_amount` baris yang TERKUNCI (pembacaan terkini) dan dari
 * jumlah alokasi aktif, diambil yang lebih besar. Jumlah alokasi sengaja dibaca tanpa kunci: di MySQL REPEATABLE READ
 * pembacaan berkunci atas rentang kosong memasang gap lock yang membuat dua persetujuan dokumen berbeda saling
 * deadlock. Pembacaan lama hanya dapat membuat sisa terlalu kecil (menolak), tidak pernah terlalu besar, selama setiap
 * penambahan alokasi juga menaikkan `paid_amount` di bawah kunci dokumen. Nota kredit tidak dibaca dari baris alokasi:
 * jumlahnya `credited_amount` pada baris dokumen yang terkunci (pembacaan terkini tanpa gap lock), yang selalu ditulis
 * di bawah kunci kedua dokumen.
 *
 * Pembatalan memakai urutan yang sama (dokumen dulu, baru baris alokasi): daftar dokumen dibaca tanpa kunci, lalu
 * diperiksa ulang dengan pembacaan berkunci. Karena pembacaan tanpa kunci itu memulai snapshot, data yang dipakai
 * menulis sesudahnya (baris alokasi, jadwal) selalu dibaca berkunci.
 *
 * Sakelar `finance_payment_allocation_enabled` (Finance Fase 4, Requirement 12.1) dibaca sekali per persetujuan dan
 * diteruskan ke `$approve`, sehingga alokasi yang disimpan dan jurnalnya memakai nilai yang sama. Sakelar nyala
 * menambah dua hal pada alokasi invoice mata uang asing: riwayat campuran ditolak (`assertHistoryNotMixed`,
 * Requirement 7.10), dan pelunasan terakhir memakai sisa nilai dasar invoice di buku besar (`absorbRounding`,
 * Requirement 7.9).
 */
final class PaymentAllocationService {
    /** Skala kolom jumlah (`decimal(20,4)`). */
    private const SCALE = 4;

    /** Nilai terbesar yang muat di `decimal(20,4)` adalah di bawah ini. */
    private const AMOUNT_LIMIT = '10000000000000000';

    /**
     * Toleransi pembulatan dalam mata uang pembayaran, sama dengan `PaymentEntryRequest`: batas kelebihan alur
     * satu-dokumen, dan (sakelar nyala) sisa tak teralokasi yang dibukukan sebagai selisih, bukan uang muka.
     */
    public const ROUNDING_TOLERANCE = '0.005';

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
        private readonly PaymentImpliedRateGuard $impliedRate,
    ) {}

    /**
     * Alur satu-`paymentable` (Requirement 5.4): satu alokasi `invoice` ke dokumen yang dibayar, yang diterapkan ke
     * dokumen. Pembayaran yang melebihi sisa dokumen ditolak (Requirement 5.3), dengan toleransi pembulatan 0,005
     * seperti pada form; alokasi paling banyak sebesar sisa, dan dokumen tanpa sisa selalu ditolak.
     *
     * @param  Closure(PaymentEntry, bool): mixed  $approve  langkah persetujuan; wajib menjadikan Payment Entry `paid`.
     *                                                       Argumen kedua = sakelar jurnal pelunasan nyala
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

            $settlement            = app(PaymentSettlementSwitch::class)->isEnabled();
            [$allocated, $amounts] = $this->planPaymentable($locked, $document, $settlement);
            $allocation            = $this->persist($locked, $document, $allocated, $allocated, $amounts);

            $this->applyToDocument($document, $allocated);
            $this->completeApproval($locked, $settlement, $approve);

            return new Collection([$allocation]);
        });
    }

    /**
     * Alokasi eksplisit untuk Payment Entry tanpa `paymentable` (Requirement 5.2-5.3). Seluruh baris divalidasi sebelum
     * apa pun ditulis; satu baris tidak sah menggagalkan semuanya. Hanya berlaku saat sakelar nyala (keputusan pemilik
     * produk 4 Desember 2026, D2); daftar kosong menyetujui pembayaran tanpa alokasi (seluruhnya uang muka).
     *
     * Lebih ketat daripada alur satu-dokumen: pihak Payment Entry dan pemilik dokumen wajib ada dan sama, dan dokumen
     * retur ditolak (retur memakai alokasi `credit_note`, Task 8).
     *
     * @param  list<AllocationInput>  $inputs
     * @param  Closure(PaymentEntry, bool): mixed  $approve  langkah persetujuan; sama dengan `allocatePaymentable()`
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
            // Pembayaran tanpa dokumen butuh akun uang muka, yang tidak ada pada perilaku Fase 2 (keputusan pemilik
            // produk 4 Desember 2026, D2).
            if (! app(PaymentSettlementSwitch::class)->isEnabled()) {
                $this->reject('paymentable', 'unlinked_needs_settlement');
            }

            $total = $this->sum($this->activeAllocations($locked)->pluck('payment_amount'));
            $plan  = $this->planAllocations($locked, $requests, $documents, $total);

            $allocations = new Collection;
            foreach ($plan as [$document, $amount, $paymentAmount, $amounts]) {
                $allocations->push($this->persist($locked, $document, $amount, $paymentAmount, $amounts));
                $this->applyToDocument($document, $amount);
            }

            $this->completeApproval($locked, true, $approve);

            return $allocations;
        });
    }

    /**
     * Pemeriksaan dan nilai seluruh baris alokasi eksplisit; dipakai persetujuan (`allocate()`) dan pratinjau.
     *
     * @param  array<int, array{type: class-string<Model>, id: string, amount: BigDecimal, payment_amount: BigDecimal|null}>  $requests
     * @param  array<int, Model>  $documents  kunci sama dengan `$requests`
     * @param  BigDecimal  $total  bagian pembayaran yang sudah dialokasikan sebelumnya (mata uang pembayaran)
     * @param  bool  $locking  false hanya untuk pratinjau: riwayat alokasi tidak dibaca ulang dengan kunci
     * @param  bool  $enforceImpliedRate  false hanya untuk pratinjau layar: kurs tersirat di luar toleransi ditandai, tidak ditolak
     * @return array<int, array{0: Model, 1: BigDecimal, 2: BigDecimal, 3: SettlementAmounts, 4: bool}> kunci = indeks input
     *
     * @throws InvalidAllocationException
     */
    private function planAllocations(PaymentEntry $payment, array $requests, array $documents, BigDecimal $total, bool $locking = true, bool $enforceImpliedRate = true): array {
        $paymentId = $payment->getKey() === null ? null : (string) $payment->getKey();
        $plan      = [];
        foreach ($requests as $index => $request) {
            $field    = "allocations.{$index}";
            $document = $documents[$index];

            $this->assertDocumentPayable($document, "{$field}.document");
            if ($document->getAttribute('return_against_id') !== null) {
                $this->reject("{$field}.document", 'return_document');
            }
            if (self::DOCUMENT_DIRECTIONS[$request['type']] !== $payment->payment_type) {
                $this->reject("{$field}.document", 'direction');
            }
            if (! $this->ownership->isProvenOwner($payment, $document)) {
                $this->reject("{$field}.document", 'party_not_owner');
            }

            $currencies    = $this->currencies($payment, $document);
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

            $remaining = $this->remaining($document);
            if ($amount->isGreaterThan($remaining)) {
                $this->reject("{$field}.amount", 'exceeds_remaining');
            }
            // Kurs tersirat pelunasan valas dengan mata uang dasar dibatasi (keputusan 17 Desember 2026).
            $deviates = $this->impliedRateDeviates($payment, $document, $currencies, $amount, $paymentAmount);
            if ($deviates && $enforceImpliedRate) {
                $this->impliedRate->assertPaymentOverride($payment, "{$field}.payment_amount");
            }
            $total = $total->plus($paymentAmount);
            if ($total->isGreaterThan($this->decimal($payment->paid_amount))) {
                // Galat pada isian yang jumlahnya dibandingkan dengan pembayaran (mata uang pembayaran).
                $this->reject($currencies['invoice'] === $currencies['payment'] ? "{$field}.amount" : "{$field}.payment_amount", 'exceeds_payment');
            }

            $this->assertHistoryNotMixed($paymentId, $document, $currencies, "{$field}.document", $locking);
            $amounts = $this->settle($payment, $document, $currencies, $amount, $paymentAmount, "{$field}.amount");
            if ($amount->isEqualTo($remaining)) {
                $amounts = $this->absorbRounding((string) $payment->payment_type, $document, $currencies, $amount, $amounts, "{$field}.amount", $locking);
            }
            $plan[$index] = [$document, $amount, $paymentAmount, $amounts, $deviates];
        }

        return $plan;
    }

    /**
     * Alokasi yang akan terbentuk bila baris pada Payment Entry tanpa `paymentable` disetujui, untuk validasi draft,
     * estimasi selisih kurs (Requirement 11.2), dan pratinjau jurnal. Pemeriksaan dan nilainya sama dengan
     * `allocate()`; tidak menulis dan tidak mengunci apa pun. Payment Entry boleh belum tersimpan. Tidak memeriksa izin
     * maupun cabang.
     *
     * @param  list<AllocationInput>  $inputs
     * @return array<int, object{allocatable_type: string, allocatable_id: string, allocated_amount: string, payment_amount: string, invoice_rate: string, payment_rate: string, base_at_invoice_rate: string, base_at_payment_rate: string, realized_fx: string}>
     *                                                                                                                                                                                                                                                             kunci = indeks input
     *
     * @throws InvalidAllocationException kunci galat seperti `allocate()`, atau `allocations` bila sakelar mati
     */
    public function previewAllocations(PaymentEntry $payment, array $inputs, bool $enforceImpliedRate = true): array {
        $requests = $this->parseInputs($inputs);
        if (! app(PaymentSettlementSwitch::class)->isEnabled()) {
            $this->reject('allocations', 'settlement_off');
        }
        $this->assertPaymentApplicable($payment);

        $documents = [];
        foreach ($requests as $index => $request) {
            // Tanpa saringan cabang aktif: draft Payment Entry boleh menunjuk faktur cabang lain yang dapat dijangkau pengguna
            // (keputusan 11 Desember 2026); hak akses cabangnya sudah diperiksa pemanggil (request, service, atau controller).
            $documents[$index] = $request['type']::query()->withoutGlobalScope('branch')->find($request['id'])
                ?? $this->reject("allocations.{$index}.document", 'document_not_found');
        }

        $rows = [];
        foreach ($this->planAllocations($payment, $requests, $documents, BigDecimal::zero(), locking: false, enforceImpliedRate: $enforceImpliedRate) as $index => [$document, $amount, $paymentAmount, $amounts, $deviates]) {
            $rows[$index] = $this->previewRow($document, $amount, $paymentAmount, $amounts, $deviates);
        }
        ksort($rows);

        return $rows;
    }

    /**
     * Mengunci dokumen pada baris alokasi dalam urutan tetap, untuk pemanggil yang harus mengunci Payment Entry sebelum
     * `allocate()` (urutan kunci: dokumen dulu). Harus dipanggil di dalam transaksi.
     *
     * @param  list<AllocationInput>  $inputs
     *
     * @throws InvalidAllocationException
     */
    public function lockInputDocuments(array $inputs): void {
        foreach ($this->parseInputs($inputs) as $index => $request) {
            $this->lockDocument($request['type'], $request['id'], "allocations.{$index}.document");
        }
    }

    /**
     * Uang muka sebuah Payment Entry yang masih dapat dipakai `applyAdvance()`, dalam mata uang pembayaran, untuk
     * antarmuka. Null bila tidak ada atau pembayarannya bukan sumber uang muka (termasuk sakelar mati).
     */
    public function availableAdvance(PaymentEntry $payment): ?string {
        try {
            $this->assertSettlementEnabled();
            $this->assertAdvanceSource($payment);
            if ($this->advanceBalance($payment) === null) {
                return null;
            }
        } catch (InvalidAllocationException) {
            return null;
        }

        $available = $this->decimal($payment->paid_amount)->minus($this->sum($this->activeAllocations($payment)->pluck('payment_amount')));

        return $available->isPositive() ? (string) $available->toScale(self::SCALE) : null;
    }

    /**
     * Kredit terbuka sebuah retur yang masih dapat dipakai `allocateCredit()`, dalam mata uang retur, untuk antarmuka.
     * Null bila tidak ada atau dokumennya bukan retur terposting (termasuk sakelar mati).
     */
    public function availableCredit(Model $return): ?string {
        if (! isset(self::DOCUMENT_DIRECTIONS[$return::class]) || ! app(PaymentSettlementSwitch::class)->isEnabled() || ! $this->isPostedReturn($return)) {
            return null;
        }

        $remaining = $this->remaining($return);

        return $remaining->isPositive() ? (string) $remaining->toScale(self::SCALE) : null;
    }

    private function previewRow(Model $document, BigDecimal $amount, BigDecimal $paymentAmount, SettlementAmounts $amounts, bool $impliedRateDeviates = false): object {
        return (object) [
            'allocatable_type'      => $document->getMorphClass(),
            'allocatable_id'        => (string) $document->getKey(),
            'allocated_amount'      => (string) $amount->toScale(self::SCALE),
            'payment_amount'        => (string) $paymentAmount->toScale(self::SCALE),
            'invoice_rate'          => $amounts->invoiceRate,
            'payment_rate'          => $amounts->paymentRate,
            'base_at_invoice_rate'  => $amounts->baseAtInvoiceRate,
            'base_at_payment_rate'  => $amounts->baseAtPaymentRate,
            'realized_fx'           => $amounts->realizedFx,
            'implied_rate_deviates' => $impliedRateDeviates,
        ];
    }

    /**
     * Alokasi yang akan terbentuk bila Payment Entry draft ber-`paymentable` disetujui dengan sakelar nyala, untuk
     * pratinjau jurnal. Pemeriksaannya sama dengan `allocatePaymentable()`; tidak menulis dan tidak mengunci apa pun.
     *
     * @return list<object{allocatable_type: string, allocatable_id: string, allocated_amount: string, payment_amount: string, invoice_rate: string, payment_rate: string, base_at_invoice_rate: string, base_at_payment_rate: string, realized_fx: string}>
     *
     * @throws InvalidAllocationException
     */
    public function previewPaymentable(PaymentEntry $payment): array {
        $type = (string) $payment->paymentable_type;
        if (! isset(self::DOCUMENT_DIRECTIONS[$type])) {
            $this->reject('paymentable', 'document_invalid');
        }

        $document = $type::query()->withoutGlobalScope('branch')->find($payment->paymentable_id);
        if ($document === null) {
            $this->reject('paymentable', 'document_not_found');
        }
        $this->assertPaymentApplicable($payment);
        [$allocated, $amounts] = $this->planPaymentable($payment, $document, settlement: true, locking: false);

        return [$this->previewRow($document, $allocated, $allocated, $amounts)];
    }

    /**
     * Langkah pertama urutan kunci persetujuan dan pembatalan retur: mengunci retur, faktur asalnya, dan faktur lain yang
     * menjadi target alokasi aktif kredit retur itu, dalam satu urutan jenis lalu id (sama dengan jalur alokasi
     * pembayaran dan kredit), tanpa bergantung pada sakelar pelunasan. Urutan global kedua jalur: header SO/PO, faktur (beserta retur),
     * item faktur asal, lalu item SO/PO atau baris receipt. Target alokasi dibaca tanpa kunci hanya untuk
     * menentukan dokumen yang dikunci; `reverseReturnCredits` membaca ulang alokasinya di bawah kunci. Tidak menulis
     * apa pun. Harus dipanggil di dalam transaksi.
     *
     * @return array{0: Model|null, 1: Model|null}|null [retur, faktur asal] (null bila tidak ditemukan); null bila
     *                                                  dokumennya bukan retur yang dikenal
     */
    public function lockReturnDocuments(Model $return): ?array {
        $originalId = $return->getAttribute('return_against_id');
        if (! isset(self::DOCUMENT_DIRECTIONS[$return::class]) || $originalId === null) {
            return null;
        }

        $type       = $return::class;
        $references = [[$type, (string) $return->getKey()], [$type, (string) $originalId]];
        $targets    = PaymentAllocation::query()->withoutGlobalScopes()
            ->where('source_type', $return->getMorphClass())
            ->where('source_id', $return->getKey())
            ->where('status', PaymentAllocation::STATUS_ACTIVE)
            ->get(['allocatable_type', 'allocatable_id']);
        foreach ($targets as $target) {
            $references[] = [(string) $target->allocatable_type, (string) $target->allocatable_id];
        }
        $documents = $this->lockExisting($references);

        return [$documents[$this->documentKey($type, $return->getKey())], $documents[$this->documentKey($type, $originalId)]];
    }

    /**
     * Dipanggil sebelum efek apa pun pada persetujuan retur. Selalu mengunci retur dan faktur asalnya lebih dulu
     * (`lockReturnDocuments`), baik sakelar nyala maupun mati. Bila sakelar nyala dan nota kredit otomatisnya akan
     * ditolak karena riwayat pelunasan faktur asal campuran (Requirement 7.10) atau akun selisih kursnya tidak
     * ter-resolve (keputusan pemilik produk 4 Desember 2026, D3), persetujuannya ditolak sekarang. Perlu terpisah karena
     * pada posting lewat antrean nota kredit baru dibuat sesudah persetujuan tersimpan. Tidak membutuhkan jurnal retur
     * dan tidak menulis apa pun.
     *
     * @throws InvalidAllocationException kunci galat `return_against`
     * @throws ValidationException akun selisih kurs tidak ter-resolve (kunci `status`)
     */
    public function assertReturnCreditNotRefused(Model $return): void {
        if (! isset(self::DOCUMENT_DIRECTIONS[$return::class]) || $return->getAttribute('return_against_id') === null) {
            return;
        }

        DB::transaction(function () use ($return): void {
            [$locked, $original] = $this->lockReturnDocuments($return);
            if (! app(PaymentSettlementSwitch::class)->isEnabled()) {
                return;
            }

            if ($locked !== null && $original !== null && $this->canReceiveReturnCredit($locked, $original) && $this->remaining($original)->isPositive()) {
                $currencies = $this->documentCurrencies($original, $locked);
                $this->assertHistoryNotMixed(null, $original, $currencies, 'return_against');
                $this->assertExchangeAccountAvailable($locked, $original, $currencies);
            }
        });
    }

    /**
     * Akun selisih kurs yang akan dipakai nota kredit otomatis retur harus ter-resolve. Nilainya direncanakan dengan
     * fungsi yang sama dengan penulisan kreditnya, termasuk selisih receh pembulatan pada kurs yang sama.
     *
     * @param  array{invoice: string, payment: string, base: string}  $currencies
     */
    private function assertExchangeAccountAvailable(Model $return, Model $original, array $currencies): void {
        $open     = $this->remaining($original);
        $credit   = $this->remaining($return);
        $amount   = $open->isLessThan($credit) ? $open : $credit;
        $realized = BigDecimal::of($this->creditAmounts($return, $original, $amount, $currencies, 'return_against', returnBooked: false)->realizedFx);
        if ($realized->isZero()) {
            return;
        }

        app(AllocationReclassPoster::class)->assertCreditNoteAccount(
            $realized->isPositive() ? AccountRole::FxGain : AccountRole::FxLoss,
            $return,
            $this->latestDate(CarbonImmutable::now(), $original->getAttribute('date')),
        );
    }

    /** Syarat faktur asal untuk menerima nota kredit otomatis dari returnya. */
    private function canReceiveReturnCredit(Model $return, Model $original): bool {
        return $this->isPayable($original) && $original->getAttribute('return_against_id') === null
            && $this->hasSameOwner($return, $original) && $this->hasSameCurrency($return, $original);
    }

    /**
     * Nota kredit otomatis saat retur disetujui (Requirement 6.1; keputusan pemilik produk 4 Desember 2026, R1): retur
     * diserap faktur asalnya sebesar yang terkecil dari sisa faktur asal dan sisa kredit retur; selebihnya tetap kredit
     * terbuka pihak. Dipanggil service invoice di dalam transaksi persetujuan dan listener posting GL (mode antrean).
     *
     * Tidak melakukan apa pun (null) bila sakelar mati, dokumennya bukan retur yang sudah disetujui, jurnal retur belum
     * diposting, retur itu sudah pernah diberi nota kredit ke faktur asalnya (termasuk yang sudah dibatalkan), faktur
     * asal bukan tagihan terbuka, mata uang atau pihaknya berbeda atau pihaknya kosong, atau tidak ada yang dapat
     * diserap.
     *
     * @throws InvalidAllocationException riwayat alokasi invoice valas tidak sah (Requirement 7.9, 7.10) atau kurs kosong
     * @throws ValidationException peran akun selisih kurs tidak ter-resolve
     */
    public function autoAllocateCreditNote(Model $return): ?PaymentAllocation {
        $originalId = $return->getAttribute('return_against_id');
        if (! isset(self::DOCUMENT_DIRECTIONS[$return::class]) || $originalId === null || ! app(PaymentSettlementSwitch::class)->isEnabled()) {
            return null;
        }

        return DB::transaction(function () use ($return, $originalId): ?PaymentAllocation {
            $type      = $return::class;
            $documents = $this->lockExisting([[$type, (string) $return->getKey()], [$type, (string) $originalId]]);
            $locked    = $documents[$this->documentKey($type, $return->getKey())];
            $original  = $documents[$this->documentKey($type, $originalId)];

            if ($locked === null || $original === null || ! $this->isPostedReturn($locked) || ! $this->canReceiveReturnCredit($locked, $original)) {
                return null;
            }

            $alreadyCredited = DB::table('payment_allocations')
                ->where('source_type', $locked->getMorphClass())
                ->where('source_id', $locked->getKey())
                ->where('allocatable_id', $original->getKey())
                ->exists();
            if ($alreadyCredited) {
                return null;
            }

            $open   = $this->remaining($original);
            $credit = $this->remaining($locked);
            $amount = $open->isLessThan($credit) ? $open : $credit;

            return $amount->isPositive() ? $this->applyCredit($locked, $original, $amount, 'return_against') : null;
        });
    }

    /**
     * Pembayaran lama yang belum dipindahkan (Requirement 10.1, 12.2c): Payment Entry `paid`/`approved` yang menunjuk
     * dokumen tetapi tidak punya satu pun baris alokasi. Uang muka tanpa dokumen tidak termasuk (keputusan
     * 4 Desember 2026, R3). Dibaca tanpa global scope: data contoh, semua cabang, dan baris terhapus ikut. Read-only.
     *
     * @return Builder atas `payment_entries as p`
     */
    public function legacyPaymentsQuery(): Builder {
        return DB::table('payment_entries as p')
            ->whereNotNull('p.paymentable_type')
            ->whereNotNull('p.paymentable_id')
            ->where(fn (Builder $applied) => $applied
                ->whereJsonContains('p.status', FormStatus::PAID->value)
                ->orWhereJsonContains('p.status', FormStatus::APPROVED->value))
            ->whereJsonDoesntContain('p.status', FormStatus::CANCELED->value)
            ->whereNotExists(fn (Builder $rows) => $rows->select(DB::raw('1'))
                ->from('payment_allocations as pa')
                ->whereColumn('pa.payment_entry_id', 'p.id'));
    }

    /**
     * Memindahkan seluruh pembayaran lama satu dokumen menjadi alokasi `invoice` bertanda `legacy` (Requirement
     * 10.1-10.3). Satu transaksi per dokumen: dokumen dikunci, lalu Payment Entry urut id. Tidak mengubah total
     * terbayar, status, jadwal, atau jurnal apa pun (tanpa restatement): jumlah alokasi sama dengan `paid_amount`
     * Payment Entry, yaitu jumlah yang dulu ditambahkan ke dokumen. Aman diulang: pembayaran yang sudah punya baris
     * tidak terbaca lagi.
     *
     * Dinilai per dokumen, bukan per pembayaran: bila jumlah alokasi sesudahnya akan melebihi `paid_amount` dokumen,
     * tidak ada cara menentukan pembayaran mana yang benar, sehingga semuanya dibiarkan dan dilaporkan.
     *
     * @param  bool  $dryRun  true: hanya menilai; tidak mengunci dan tidak menulis
     * @return array{document_code: string|null, paid: string|null, total: string|null, warnings: list<string>, payments: list<array{id: string, code: string|null, amount: string, problem: string|null, warnings: list<string>}>}
     *                                                                                                                                                                                                                              `problem` terisi = tidak dipindahkan
     */
    public function backfillLegacyPayments(string $type, string $id, bool $dryRun = false): array {
        if ($dryRun) {
            return $this->processLegacyPayments($type, $id, write: false);
        }

        return DB::transaction(fn (): array => $this->processLegacyPayments($type, $id, write: true));
    }

    /**
     * Mengisi `journal_id` alokasi `invoice` aktif sebuah Payment Entry `paid` yang masih kosong (mis. dibuat sebelum
     * jurnalnya ditautkan) dengan jurnal pembayaran itu sendiri (Requirement 5.7). Hanya bila jurnalnya tepat satu.
     *
     * @return string `linked`, `journal_missing`, `journal_ambiguous`, atau `skipped` (tidak ada lagi yang perlu diisi)
     */
    public function backfillPaymentJournal(string $paymentId, bool $dryRun = false): string {
        $process = function () use ($paymentId, $dryRun): string {
            $payment = PaymentEntry::query()->withoutGlobalScopes()->whereKey($paymentId)->first();
            if ($payment === null) {
                return 'skipped';
            }
            if (! $dryRun) {
                $this->lockDocuments($payment);
                $payment = PaymentEntry::query()->withoutGlobalScopes()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            }
            $status = (array) $payment->status;
            if (! \in_array(FormStatus::PAID, $status, true) || \in_array(FormStatus::CANCELED, $status, true)
                || ! $this->activeAllocations($payment)->where('kind', PaymentAllocation::KIND_INVOICE)->whereNull('journal_id')->exists()) {
                return 'skipped';
            }

            $journals = $this->ownJournals($paymentId);
            if ($journals->count() !== 1) {
                return $journals->isEmpty() ? 'journal_missing' : 'journal_ambiguous';
            }
            if (! $dryRun) {
                $this->attachJournal($payment, (string) $journals->first()->id);
            }

            return 'linked';
        };

        return $dryRun ? $process() : DB::transaction($process);
    }

    /**
     * Menilai sebuah retur terposting tanpa nota kredit aktif tanpa menulis atau mengunci apa pun (Requirement 9.1(e),
     * 10.5, 12.2(e)).
     *
     * @param  BigDecimal|null  $planned  nota kredit yang direncanakan ke faktur asal yang sama pada dry-run ini
     * @param  bool  $restoreReversed  nilai juga retur yang nota kreditnya pernah dibalik (keputusan 4 Desember 2026, J1)
     * @param  bool  $assumeLegacyMigrated  dry-run backfill: anggap pembayaran lama yang dapat dipindahkan sudah dipindahkan
     */
    public function assessReturnCredit(Model $return, ?BigDecimal $planned = null, bool $restoreReversed = false, bool $assumeLegacyMigrated = false): ReturnCreditAssessment {
        $originalId = $return->getAttribute('return_against_id');
        $original   = $originalId === null || ! isset(self::DOCUMENT_DIRECTIONS[$return::class])
            ? null
            : $this->unscoped($return::class)->whereKey($originalId)->first();

        return $this->assessCredit($return, $original, $planned ?? BigDecimal::zero(), $restoreReversed, $assumeLegacyMigrated);
    }

    /**
     * Memindahkan satu retur yang disetujui sebelum sakelar nyala menjadi nota kredit ke faktur asalnya (Requirement
     * 10.5; keputusan 4 Desember 2026, R1), dengan aturan, jumlah, dan jurnal selisih kurs yang sama dengan nota kredit
     * otomatis. Berlaku pada kedua posisi sakelar. Tanggal alokasi dan jurnalnya sama dengan nota kredit otomatis: yang
     * paling akhir di antara hari ini dan tanggal faktur asal, sehingga tanggal lampau tidak berubah.
     *
     * Retur yang nota kreditnya pernah dibalik dilewati (U-8-5), kecuali operator memintanya (`$restoreReversed`;
     * keputusan 4 Desember 2026, J1). Hanya `finance:backfill-allocations` yang memanggil method ini.
     *
     * @return ReturnCreditAssessment `moved` bila nota kreditnya ditulis; selain itu alasan tidak dipindahkan
     */
    public function backfillReturnCredit(Model $return, bool $restoreReversed = false): ReturnCreditAssessment {
        $originalId = $return->getAttribute('return_against_id');
        if (! isset(self::DOCUMENT_DIRECTIONS[$return::class]) || $originalId === null) {
            return new ReturnCreditAssessment(ReturnCreditAssessment::NOT_APPLICABLE, 'not_return');
        }

        try {
            return DB::transaction(function () use ($return, $originalId, $restoreReversed): ReturnCreditAssessment {
                $type       = $return::class;
                $references = [[$type, (string) $return->getKey()], [$type, (string) $originalId]];
                sort($references);
                $documents = [];
                foreach ($references as [$documentType, $documentId]) {
                    $documents[$documentId] = $this->unscoped($documentType)->whereKey($documentId)->lockForUpdate()->first();
                }
                $locked   = $documents[(string) $return->getKey()];
                $original = $documents[(string) $originalId];
                if ($locked === null) {
                    return new ReturnCreditAssessment(ReturnCreditAssessment::NOT_APPLICABLE, 'not_return');
                }

                $assessment = $this->assessCredit($locked, $original, BigDecimal::zero(), $restoreReversed, false);
                if ($assessment->status !== ReturnCreditAssessment::MOVABLE) {
                    return $assessment;
                }
                $this->applyCredit($locked, $original, BigDecimal::of($assessment->amount), 'return_against');

                return new ReturnCreditAssessment(ReturnCreditAssessment::MOVED, amount: $assessment->amount);
            });
        } catch (ValidationException $e) {
            return $this->rejectedAssessment($e);
        }
    }

    private function assessCredit(Model $return, ?Model $original, BigDecimal $planned, bool $restoreReversed, bool $assumeLegacyMigrated): ReturnCreditAssessment {
        $skip  = fn (string $reason): ReturnCreditAssessment => new ReturnCreditAssessment(ReturnCreditAssessment::NOT_APPLICABLE, $reason);
        $block = fn (string $reason): ReturnCreditAssessment => new ReturnCreditAssessment(ReturnCreditAssessment::BLOCKED, $reason);
        $never = fn (string $reason): ReturnCreditAssessment => new ReturnCreditAssessment(ReturnCreditAssessment::IMPOSSIBLE, $reason);

        if (! isset(self::DOCUMENT_DIRECTIONS[$return::class])) {
            return $skip('not_return');
        }
        if (! $this->isPostedReturn($return)) {
            return $skip('not_posted');
        }
        $credits = fn (): Builder => DB::table('payment_allocations')
            ->where('source_type', $return->getMorphClass())
            ->where('source_id', $return->getKey())
            ->where('kind', PaymentAllocation::KIND_CREDIT_NOTE);
        if ($credits()->where('status', PaymentAllocation::STATUS_ACTIVE)->exists()) {
            return $skip('already_credited');
        }
        if ($original === null) {
            return $block('original_missing');
        }
        if (! $this->isPayable($original) || $original->getAttribute('return_against_id') !== null) {
            return $block('original_not_payable');
        }

        $open = $this->remaining($original)->minus($planned);
        if (! $open->isPositive()) {
            return new ReturnCreditAssessment(ReturnCreditAssessment::NOTHING);
        }

        // Pembayaran lama yang belum dipindahkan tidak terlihat oleh pemeriksaan riwayat maupun pengembalian dana.
        $plannedRefund = BigDecimal::zero();
        foreach ([$original, $return] as $document) {
            $pending = $this->legacyPaymentsQuery()->where('p.paymentable_type', $document->getMorphClass())->where('p.paymentable_id', $document->getKey())->exists();
            if (! $pending) {
                continue;
            }
            if (! $assumeLegacyMigrated) {
                return $block('legacy_payments_pending');
            }
            $plan = $this->backfillLegacyPayments($document::class, (string) $document->getKey(), dryRun: true);
            if (collect($plan['payments'])->contains(fn (array $payment): bool => $payment['problem'] !== null)) {
                return $block('legacy_payments_pending');
            }
            $currencies = $this->documentCurrencies($document, $document);
            if ($currencies['base'] !== '' && $currencies['invoice'] !== $currencies['base']) {
                return new ReturnCreditAssessment(ReturnCreditAssessment::BLOCKED, 'rejected', message: __('finances/paymentAllocation.errors.settlement_history_mixed', [
                    'payments' => implode(', ', array_map(fn (array $payment): string => (string) ($payment['code'] ?? $payment['id']), $plan['payments'])),
                ]));
            }
            if ($document === $return) {
                $plannedRefund = $this->sum(collect($plan['payments'])->pluck('amount'));
            }
        }

        $column      = $original instanceof SalesInvoice ? 'customer_id' : 'supplier_id';
        $returnOwner = (string) $return->getAttribute($column);
        $owner       = (string) $original->getAttribute($column);
        if ($returnOwner !== '' && $owner !== '' && $returnOwner !== $owner) {
            return $never('party_differs');
        }
        if (! $this->hasSameCurrency($return, $original)) {
            return $never('currency_differs');
        }
        if (! $this->hasSameOwner($return, $original)) {
            return $block('party_missing');
        }

        $credit = $this->remaining($return)->minus($plannedRefund);
        if (! $credit->isPositive()) {
            $refunded = $this->sum(DB::table('payment_allocations as a')
                ->join('payment_entries as p', 'p.id', '=', 'a.payment_entry_id')
                ->where('a.allocatable_type', $return->getMorphClass())
                ->where('a.allocatable_id', $return->getKey())
                ->where('a.status', PaymentAllocation::STATUS_ACTIVE)
                ->where('a.kind', PaymentAllocation::KIND_INVOICE)
                ->whereNull('p.deleted_at')
                ->whereJsonDoesntContain('p.status', FormStatus::CANCELED->value)
                ->pluck('a.allocated_amount'))->plus($plannedRefund);

            // "Tidak mungkin" hanya bila pengembalian dananya terbukti dari alokasi yang masih berlaku.
            return $refunded->plus(self::ROUNDING_TOLERANCE)->isGreaterThanOrEqualTo($this->decimal($return->getAttribute('amount')))
                ? $never('fully_refunded')
                : $block('no_open_credit');
        }

        if (! $restoreReversed && $credits()->where('allocatable_id', $original->getKey())->exists()) {
            return $block('reversed');
        }

        $amount = $open->isLessThan($credit) ? $open : $credit;
        try {
            $currencies = $this->documentCurrencies($original, $return);
            $this->assertHistoryNotMixed(null, $original, $currencies, 'return_against', locking: false);
            $this->assertHistoryNotMixed(null, $return, $currencies, 'return_against', locking: false);
            $realized = BigDecimal::of($this->creditAmounts($return, $original, $amount, $currencies, 'return_against', locking: false)->realizedFx);
            if (! $realized->isZero()) {
                app(AllocationReclassPoster::class)->assertCreditNoteAccount(
                    $realized->isPositive() ? AccountRole::FxGain : AccountRole::FxLoss,
                    $return,
                    $this->latestDate(CarbonImmutable::now(), $original->getAttribute('date')),
                );
            }
        } catch (ValidationException $e) {
            return $this->rejectedAssessment($e);
        }

        return new ReturnCreditAssessment(ReturnCreditAssessment::MOVABLE, amount: (string) $amount->toScale(self::SCALE));
    }

    private function rejectedAssessment(ValidationException $e): ReturnCreditAssessment {
        return new ReturnCreditAssessment(ReturnCreditAssessment::BLOCKED, 'rejected', message: implode(' ', array_merge(...array_values($e->errors()))));
    }

    /**
     * Model dokumen tanpa saringan data contoh dan cabang: perintah konsol bekerja atas seluruh data. Dokumen terhapus
     * tetap tersaring kecuali pemanggil memakai `withTrashed()`.
     *
     * @param  class-string<Model>  $type
     */
    private function unscoped(string $type): EloquentBuilder {
        return $type::query()->withoutGlobalScope('exclude_example_data')->withoutGlobalScope('branch');
    }

    /**
     * Jurnal posting milik sebuah Payment Entry yang masih berlaku (bukan pembalik, bukan reklasifikasi uang muka).
     *
     * @return Collection<int, object{id: string, transaction_date: string}>
     */
    private function ownJournals(string $paymentId): Collection {
        return DB::table('journals')
            ->where('source_type', (new PaymentEntry)->getMorphClass())
            ->where('source_id', $paymentId)
            ->where('status', JournalStatus::Posted->value)
            ->whereNull('reverses_journal_id')
            ->where(fn (Builder $key) => $key->whereNull('posting_key')->orWhere('posting_key', 'not like', '%:' . PaymentAllocation::KIND_ADVANCE_APPLICATION . ':%'))
            ->orderBy('id')
            ->get(['id', 'transaction_date']);
    }

    /**
     * Isi `backfillLegacyPayments()`.
     *
     * @return array{document_code: string|null, paid: string|null, total: string|null, warnings: list<string>, payments: list<array{id: string, code: string|null, amount: string, problem: string|null, warnings: list<string>}>}
     */
    private function processLegacyPayments(string $type, string $id, bool $write): array {
        $document = null;
        if (isset(self::DOCUMENT_DIRECTIONS[$type])) {
            $query    = $type::query()->withoutGlobalScopes()->whereKey($id);
            $document = ($write ? $query->lockForUpdate() : $query)->first();
        }

        $candidates = $this->legacyPaymentsQuery()->where('p.paymentable_type', $type)->where('p.paymentable_id', $id)->orderBy('p.id')->pluck('p.id')->all();
        $query      = PaymentEntry::query()->withoutGlobalScopes()->whereKey($candidates)->orderBy('id');
        $payments   = ($write ? $query->lockForUpdate() : $query)->get();
        if ($write) {
            // Dibaca ulang sesudah kunci: pembatalan atau backfill lain dapat mendahului.
            $still    = $this->legacyPaymentsQuery()->whereIn('p.id', $candidates)->pluck('p.id')->flip();
            $payments = $payments->filter(fn (PaymentEntry $payment): bool => $still->has($payment->getKey()));
        }

        $result = ['document_code' => $document?->getAttribute('code'), 'paid' => null, 'total' => null, 'warnings' => [], 'payments' => []];
        if ($payments->isEmpty()) {
            return $result;
        }

        $exceeds = false;
        if ($document !== null) {
            $existing = $this->sum(DB::table('payment_allocations')
                ->where('allocatable_type', $type)
                ->where('allocatable_id', $id)
                ->where('status', PaymentAllocation::STATUS_ACTIVE)
                ->where('kind', '!=', PaymentAllocation::KIND_CREDIT_NOTE)
                ->pluck('allocated_amount'));
            $total = $payments->reduce(function (BigDecimal $sum, PaymentEntry $payment): BigDecimal {
                $amount = $this->decimal($payment->paid_amount);

                return $amount->isPositive() ? $sum->plus($amount) : $sum;
            }, $existing);
            $paid               = $this->decimal($document->getAttribute('paid_amount'));
            $exceeds            = $total->isGreaterThan($paid);
            $result['warnings'] = $this->legacyDocumentWarnings($document, $paid, $total);
            $result['paid']     = (string) $paid->toScale(self::SCALE);
            $result['total']    = (string) $total->toScale(self::SCALE);
        }

        foreach ($payments as $payment) {
            $amount     = $this->decimal($payment->paid_amount);
            $currencies = $document === null ? null : $this->currencies($payment, $document);
            $problem    = match (true) {
                ! isset(self::DOCUMENT_DIRECTIONS[$type])         => 'document_type',
                $document === null                                => 'document_missing',
                $payment->deleted_at !== null                     => 'payment_deleted',
                ! $amount->isPositive()                           => 'amount_not_positive',
                $currencies['invoice'] !== $currencies['payment'] => 'currency_differs',
                $exceeds                                          => 'exceeds_paid',
                default                                           => null,
            };
            $warnings = $problem === null ? $this->writeLegacyAllocation($payment, $document, $currencies, $amount, $write) : [];

            $result['payments'][] = [
                'id'       => (string) $payment->getKey(),
                'code'     => $payment->code,
                'amount'   => (string) $amount->toScale(self::SCALE),
                'problem'  => $problem,
                'warnings' => $warnings,
            ];
        }

        return $result;
    }

    /**
     * Ketidakkonsistenan dokumen yang dilaporkan tetapi tidak diperbaiki (Requirement 10.3; tanpa restatement).
     *
     * @param  BigDecimal  $total  jumlah alokasi sesudah pemindahan
     * @return list<string>
     */
    private function legacyDocumentWarnings(Model $document, BigDecimal $paid, BigDecimal $total): array {
        $warnings = [];
        if ($paid->isGreaterThan($total)) {
            $warnings[] = 'paid_unexplained';
        }

        $schedules = DB::table('payment_schedules')
            ->where('payment_scheduleable_type', $document->getMorphClass())
            ->where('payment_scheduleable_id', $document->getKey())
            ->whereNull('deleted_at')
            ->get(['payment_amount', 'paid_amount']);
        if ($schedules->isNotEmpty()) {
            $capacity = $this->sum($schedules->pluck('payment_amount'));
            $expected = $paid->isGreaterThan($capacity) ? $capacity : $paid;
            if ($this->sum($schedules->pluck('paid_amount'))->minus($expected)->abs()->isGreaterThan(self::ROUNDING_TOLERANCE)) {
                $warnings[] = 'schedule_mismatch';
            }
        }

        if ($paid->plus($this->decimal($document->getAttribute('credited_amount')))->minus($this->decimal($document->getAttribute('amount')))->isGreaterThan(self::ROUNDING_TOLERANCE)) {
            $warnings[] = 'over_document';
        }
        if ($document->getAttribute('deleted_at') !== null) {
            $warnings[] = 'document_deleted';
        }

        return $warnings;
    }

    /**
     * Satu alokasi historis (Requirement 10.2): `legacy`, tanpa selisih kurs, kurs dari kedua dokumen bila ada (kosong:
     * nilai dasar = jumlah apa adanya, seperti jurnal lamanya). `journal_id` = jurnal pembayaran itu sendiri bila tepat
     * satu; tanggal efektifnya mengikuti jurnal itu (K2), selain itu tanggal pembayaran.
     *
     * @param  array{invoice: string, payment: string, base: string}  $currencies
     * @return list<string> peringatan
     */
    private function writeLegacyAllocation(PaymentEntry $payment, Model $document, array $currencies, BigDecimal $amount, bool $write): array {
        $warnings = [];
        $rateOf   = function (string $currency, mixed $rate) use ($currencies, &$warnings): ?string {
            if ($currency === $currencies['base']) {
                return '1';
            }
            $rounded = Decimal::roundHalfUp(Decimal::normalize($rate ?? 0), 8);
            if (Decimal::compare($rounded, '0') <= 0) {
                $warnings[] = 'rate_missing';

                return null;
            }

            return $rounded;
        };
        $invoiceRate = $rateOf($currencies['invoice'], $document->getAttribute('exchange_rate'));
        $paymentRate = $rateOf($currencies['payment'], $payment->exchange_rate);

        $journals = $this->ownJournals((string) $payment->getKey());
        $journal  = $journals->count() === 1 ? $journals->first() : null;
        if ($journal === null) {
            $warnings[] = $journals->isEmpty() ? 'journal_missing' : 'journal_ambiguous';
        }
        if ($this->ownership->conflictsWithInvoice($payment, $document)) {
            $warnings[] = 'party_differs';
        }

        if ($write) {
            $minorUnit = $this->minorUnit($currencies['base']);
            $atRate    = fn (?string $rate): string => (string) $amount->multipliedBy($rate ?? '1')->toScale($minorUnit, RoundingMode::HalfUp)->toScale(self::SCALE);

            PaymentAllocation::query()->forceCreate([
                'payment_entry_id'     => $payment->getKey(),
                'allocatable_type'     => $document->getMorphClass(),
                'allocatable_id'       => $document->getKey(),
                'kind'                 => PaymentAllocation::KIND_INVOICE,
                'allocated_amount'     => (string) $amount->toScale(self::SCALE),
                'payment_amount'       => (string) $amount->toScale(self::SCALE),
                'invoice_rate'         => $invoiceRate,
                'payment_rate'         => $paymentRate,
                'base_at_invoice_rate' => $atRate($invoiceRate),
                'base_at_payment_rate' => $atRate($paymentRate),
                'realized_fx'          => '0',
                'status'               => PaymentAllocation::STATUS_ACTIVE,
                'allocated_at'         => $this->periods->businessDay(CarbonImmutable::parse($journal?->transaction_date ?? $payment->date ?? CarbonImmutable::now())),
                'legacy'               => true,
                'journal_id'           => $journal?->id,
                'is_example'           => (bool) $payment->getAttribute('is_example'),
            ]);
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Memakai kredit terbuka sebuah retur untuk melunasi faktur lain milik pihak yang sama, tanpa Payment Entry
     * (Requirement 6.2). `AllocationInput::paymentAmount` boleh kosong; bila diisi harus sama dengan jumlahnya, karena
     * retur dan faktur wajib bermata uang sama. Seluruh baris berhasil atau tidak sama sekali.
     *
     * Pemanggil wajib memeriksa izin dan cabang (lihat catatan kelas).
     *
     * @param  list<AllocationInput>  $inputs
     * @return Collection<int, PaymentAllocation>
     *
     * @throws InvalidAllocationException kunci galat `allocations.{indeks}.{field}`, `status`, atau `credit_note`
     * @throws ValidationException peran akun selisih kurs tidak ter-resolve
     */
    public function allocateCredit(Model $creditNote, array $inputs): Collection {
        $requests = $this->parseInputs($inputs);

        return DB::transaction(function () use ($creditNote, $requests): Collection {
            $references = array_values(array_map(fn (array $request): array => [$request['type'], $request['id']], $requests));
            $documents  = $this->lockExisting([...$references, [$creditNote::class, (string) $creditNote->getKey()]]);
            $source     = $documents[$this->documentKey($creditNote::class, $creditNote->getKey())];

            $this->assertSettlementEnabled();
            if ($source === null || ! isset(self::DOCUMENT_DIRECTIONS[$source::class]) || ! $this->isPostedReturn($source)) {
                $this->reject('credit_note', 'credit_source_invalid');
            }

            $allocations = new Collection;
            foreach ($requests as $index => $request) {
                $field    = "allocations.{$index}";
                $document = $documents[$this->documentKey($request['type'], $request['id'])];
                if ($document === null) {
                    $this->reject("{$field}.document", 'document_not_found');
                }
                $this->assertDocumentPayable($document, "{$field}.document");
                if ($document->getAttribute('return_against_id') !== null) {
                    $this->reject("{$field}.document", 'return_document');
                }
                if ($document::class !== $source::class) {
                    $this->reject("{$field}.document", 'credit_document_type');
                }
                if (! $this->hasSameOwner($source, $document)) {
                    $this->reject("{$field}.document", 'credit_party');
                }
                if (! $this->hasSameCurrency($source, $document)) {
                    $this->reject("{$field}.document", 'credit_currency');
                }

                $amount = $request['amount'];
                if ($request['payment_amount'] !== null && ! $request['payment_amount']->isEqualTo($amount)) {
                    $this->reject("{$field}.payment_amount", 'payment_amount_mismatch');
                }
                if ($amount->isGreaterThan($this->remaining($document))) {
                    $this->reject("{$field}.amount", 'exceeds_remaining');
                }
                if ($amount->isGreaterThan($this->remaining($source))) {
                    $this->reject("{$field}.amount", 'exceeds_credit');
                }

                $allocations->push($this->applyCredit($source, $document, $amount, "{$field}.document"));
            }

            return $allocations;
        });
    }

    /**
     * Memakai uang muka sebuah Payment Entry yang sudah `paid` untuk melunasi faktur, dengan jurnal reklasifikasi
     * uang muka ke piutang/utang pada tanggal alokasi (Requirement 5.8). Tanggalnya yang paling akhir di antara hari
     * ini, tanggal pembayaran, dan tanggal faktur.
     *
     * Hanya untuk pembayaran yang dijurnal `payment_settlement`; uang muka dari jurnal Fase 2 tidak berada di akun uang
     * muka dan tidak direklasifikasi. Uang muka yang tersedia dibaca dari buku besar: saldo akun uang muka milik
     * pembayaran itu (selisih kecil `payment_difference` bukan uang muka). Pemakaian terakhir uang muka memakai seluruh
     * saldo dasarnya, dan pelunasan terakhir faktur valas memakai sisa nilai dasar faktur (Requirement 7.9).
     *
     * Pemanggil wajib memeriksa izin dan cabang (lihat catatan kelas).
     *
     * @param  list<AllocationInput>  $inputs
     * @return Collection<int, PaymentAllocation>
     *
     * @throws InvalidAllocationException kunci galat `allocations.{indeks}.{field}` atau `status`
     * @throws ValidationException peran akun tidak ter-resolve atau periode tertutup
     */
    public function applyAdvance(PaymentEntry $payment, array $inputs): Collection {
        $requests = $this->parseInputs($inputs);

        return DB::transaction(function () use ($payment, $requests): Collection {
            $documents = [];
            foreach ($requests as $index => $request) {
                $documents[$index] = $this->lockDocument($request['type'], $request['id'], "allocations.{$index}.document");
            }
            $locked = $this->lockPayment($payment);

            $this->assertSettlementEnabled();
            $this->assertAdvanceSource($locked);

            $allocations = new Collection;
            foreach ($requests as $index => $request) {
                $allocations->push($this->applyAdvanceTo($locked, $documents[$index], $request, "allocations.{$index}"));
            }

            return $allocations;
        });
    }

    /**
     * Membatalkan satu alokasi tanpa uang baru: pemakaian uang muka atau nota kredit (alokasi `invoice` hanya dibalik
     * lewat pembatalan pembayarannya, Requirement 5.7). Jurnal alokasi dibalik dengan jurnal pembalik; total, status,
     * dan jadwal dokumen dikembalikan; alokasi ditandai `reversed`. Alokasi yang sudah dibalik tidak diubah.
     *
     * Pemanggil wajib memeriksa izin dan cabang (lihat catatan kelas).
     *
     * @throws InvalidAllocationException termasuk bila dokumen tujuan atau retur sumbernya hilang atau terhapus
     * @throws ValidationException total menjadi negatif
     */
    public function reverseAllocation(PaymentAllocation $allocation, ?CarbonInterface $effectiveDate = null): void {
        if ($allocation->kind === PaymentAllocation::KIND_INVOICE) {
            $this->reject('status', 'reverse_kind');
        }

        DB::transaction(function () use ($allocation, $effectiveDate): void {
            // Urutan kunci sama dengan penulisnya: dokumen, Payment Entry, baru alokasi.
            $references = [[(string) $allocation->allocatable_type, (string) $allocation->allocatable_id]];
            if ($allocation->source_type !== null) {
                $references[] = [(string) $allocation->source_type, (string) $allocation->source_id];
            }
            $documents = $this->lockExisting($references);
            $payment   = $allocation->payment_entry_id === null
                ? null
                : PaymentEntry::query()->whereKey($allocation->payment_entry_id)->lockForUpdate()->firstOrFail();

            $locked = PaymentAllocation::query()->withoutGlobalScopes()->whereKey($allocation->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status !== PaymentAllocation::STATUS_ACTIVE) {
                return;
            }
            if (\in_array(null, $documents, true)) {
                $this->reject('status', 'reverse_document_missing');
            }

            $date = CarbonImmutable::instance($effectiveDate ?? CarbonImmutable::now());
            if ($locked->journal_id !== null) {
                $journal = Journal::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($locked->journal_id);
                // Pembalik tidak boleh mendahului jurnal yang dibaliknya.
                $date = $this->latestDate($date, $journal->transaction_date);
                // Data lama: jurnalnya sudah dibalik dari halaman Jurnal; buku besar sudah nol, cukup lepas alokasinya.
                if (! \in_array($journal->status, [JournalStatus::Reversed->value, JournalStatus::Voided->value], true)) {
                    app(JournalReversalService::class)->reverse($journal, $date);
                }
            }

            $amount = $this->decimal($locked->allocated_amount);
            $target = $documents[$this->documentKey($locked->allocatable_type, $locked->allocatable_id)];
            if ($locked->kind === PaymentAllocation::KIND_CREDIT_NOTE) {
                $this->releaseCredit($target, $documents[$this->documentKey($locked->source_type, $locked->source_id)], $amount);
            } else {
                if ($payment === null || \in_array(FormStatus::CANCELED, (array) $payment->status, true)) {
                    $this->reject('status', 'advance_not_applied');
                }
                $this->reverseFromDocument($target, $amount->toFloat(), fromAllocations: true);
            }

            $locked->forceFill(['status' => PaymentAllocation::STATUS_REVERSED, 'reversed_at' => $this->periods->businessDay($date)])->save();
        });
    }

    /**
     * Mencatat jurnal pelunasan pada alokasi `invoice` aktif Payment Entry yang belum berjurnal (Requirement 5.1,
     * `journal_id`).
     * Satu-satunya perubahan alokasi aktif yang diterima model; dipanggil di dalam transaksi persetujuan.
     *
     * @throws LogicException bila jurnalnya bukan jurnal Payment Entry ini
     */
    public function attachJournal(PaymentEntry $payment, string $journalId): void {
        DB::transaction(function () use ($payment, $journalId): void {
            $journal = DB::table('journals')->where('id', $journalId)->first(['source_type', 'source_id']);
            if ($journal === null || $journal->source_type !== $payment->getMorphClass() || (string) $journal->source_id !== (string) $payment->getKey()) {
                throw new LogicException("Journal {$journalId} does not belong to payment entry {$payment->getKey()}.");
            }

            PaymentAllocation::query()->withoutGlobalScopes()
                ->where('payment_entry_id', $payment->getKey())
                ->where('kind', PaymentAllocation::KIND_INVOICE)
                ->where('status', PaymentAllocation::STATUS_ACTIVE)
                ->whereNull('journal_id')
                ->get()
                ->each(fn (PaymentAllocation $allocation) => $this->linkJournal($allocation, $journalId));
        });
    }

    /**
     * Pemeriksaan dan nilai satu alokasi alur satu-`paymentable`.
     *
     * @param  bool  $locking  false hanya untuk pratinjau: riwayat alokasi tidak dibaca ulang dengan kunci
     * @return array{0: BigDecimal, 1: SettlementAmounts} jumlah yang dialokasikan dan nilainya
     *
     * @throws InvalidAllocationException
     */
    private function planPaymentable(PaymentEntry $payment, Model $document, bool $settlement, bool $locking = true): array {
        $this->assertDocumentPayable($document, 'paymentable');
        // Retur dikembalikan dananya lewat arah terbalik: retur penjualan `pay`, retur pembelian `receive` (keputusan
        // pemilik produk 4 Desember 2026, R2). Berlaku pada kedua posisi sakelar.
        if (PaymentPartyOwnership::paymentTypeFor($document::class, $document->getAttribute('return_against_id') !== null) !== $payment->payment_type) {
            $this->reject('paymentable', 'direction');
        }
        if ($this->ownership->conflictsWithInvoice($payment, $document)) {
            throw InvalidAllocationException::withMessages(['partyable' => __('finances/paymentEntry.errors.party_not_invoice_owner_approval')]);
        }

        $currencies = $this->currencies($payment, $document);
        if ($currencies['invoice'] !== $currencies['payment']) {
            // Satu isian jumlah tidak cukup: jumlah dalam mata uang invoice tidak dapat diturunkan (Task 10).
            $key = $currencies['payment'] === $currencies['base'] ? 'invoice_amount_unknown' : 'unsupported_currencies';
            $this->reject('currency', $key);
        }

        $paid = $this->decimal($payment->paid_amount);
        if (! $paid->isPositive()) {
            $this->reject('paid_amount', 'amount_not_positive');
        }

        $remaining = $this->remaining($document);
        if (! $remaining->isPositive() || $paid->isGreaterThan($remaining->plus(self::ROUNDING_TOLERANCE))) {
            throw InvalidAllocationException::withMessages(['paid_amount' => __('finances/paymentEntry.errors.paid_amount_exceeds_outstanding')]);
        }

        if ($settlement) {
            $this->assertHistoryNotMixed((string) $payment->getKey(), $document, $currencies, 'paymentable', $locking);
        }

        $allocated = $paid->isGreaterThan($remaining) ? $remaining : $paid;
        $amounts   = $this->settle($payment, $document, $currencies, $allocated, $allocated, 'currency');
        if ($settlement && $allocated->isEqualTo($remaining)) {
            $amounts = $this->absorbRounding((string) $payment->payment_type, $document, $currencies, $allocated, $amounts, 'currency', $locking);
        }

        return [$allocated, $amounts];
    }

    /**
     * Jurnal pelunasan atas invoice mata uang asing yang riwayatnya campuran ditolak (keputusan pemilik produk
     * 4 Desember 2026, Requirement 7.10), parsial maupun terakhir. Jalan keluarnya: pembayaran lama dibatalkan lalu
     * dicatat ulang.
     *
     * Dibaca tanpa kunci (lihat catatan konkurensi kelas); diulang berkunci hanya bila jumlah alokasi yang terlihat
     * tidak sama dengan total terbayar ditambah nota kredit dokumen yang terkunci. Pembayaran lama tanpa baris alokasi
     * membuat keduanya selalu berbeda sampai backfill (Task 9).
     *
     * @param  string|null  $paymentId  Payment Entry yang sedang diposting; null untuk nota kredit
     * @param  array{invoice: string, payment: string, base: string}  $currencies
     *
     * @throws InvalidAllocationException
     */
    private function assertHistoryNotMixed(?string $paymentId, Model $document, array $currencies, string $field, bool $locking = true): void {
        if ($currencies['base'] === '' || $currencies['invoice'] === $currencies['base']) {
            return;
        }

        $history = app(MixedSettlementHistory::class);
        $mixed   = $history->invoices($document, $paymentId);
        $settled = $this->decimal($document->getAttribute('paid_amount'))->plus($this->decimal($document->getAttribute('credited_amount')));
        if ($mixed->isEmpty() && $locking
            && ! $this->sum($this->priorAllocations($document, locked: false)->pluck('allocated_amount'))->isEqualTo($settled)) {
            $mixed = $history->invoices($document, $paymentId, locked: true);
        }

        if ($mixed->isNotEmpty()) {
            $this->reject($field, 'settlement_history_mixed', ['payments' => implode(', ', $mixed->first()['payments'])]);
        }
    }

    /**
     * Pelunasan terakhir invoice mata uang asing (keputusan pemilik produk 4 Desember 2026, Requirement 7.9): nilai pada
     * kurs invoice memakai sisa nilai dasar di buku besar (`remainingBase`) dan selisih pembulatannya masuk selisih kurs
     * terealisasi. Invoice mata uang dasar tidak berubah.
     *
     * @param  string  $direction  `receive` atau `pay`, penentu tanda selisih kurs
     * @param  array{invoice: string, payment: string, base: string}  $currencies
     *
     * @throws InvalidAllocationException
     */
    private function absorbRounding(string $direction, Model $document, array $currencies, BigDecimal $allocated, SettlementAmounts $amounts, string $field, bool $locking = true): SettlementAmounts {
        if ($currencies['base'] === '' || $currencies['invoice'] === $currencies['base']) {
            return $amounts;
        }

        $remainingBase = $this->remainingBase($document, $currencies, $allocated, BigDecimal::of($amounts->baseAtInvoiceRate), $field, $locking);

        return $this->withBases($amounts, $direction, $remainingBase, BigDecimal::of($amounts->baseAtPaymentRate));
    }

    /**
     * Sisa nilai dasar sebuah dokumen valas di buku besar untuk bagian terakhirnya: saldo akun kontrol dokumen dikurangi
     * nilai dasar alokasi sebelumnya. Dipakai faktur yang dilunasi dan retur yang kreditnya habis dipakai.
     *
     * Gagal tertutup: riwayat alokasi harus sama dengan total yang sudah diselesaikan, dan selisih terhadap
     * `jumlah x kurs` (`$expected`) paling banyak satu minor unit per pembulatan yang mungkin (jumlah alokasi
     * sebelumnya + 3). Di luar itu buku besar dokumen tidak cocok (mis. belum diposting atau data lama) dan
     * persetujuan ditolak, bukan dijurnal sebagai selisih kurs.
     *
     * Riwayat dibaca tanpa kunci (lihat catatan konkurensi kelas) dan hanya diulang berkunci bila tidak cocok.
     *
     * @param  array{invoice: string, payment: string, base: string}  $currencies
     *
     * @throws InvalidAllocationException
     */
    private function remainingBase(Model $document, array $currencies, BigDecimal $allocated, BigDecimal $expected, string $field, bool $locking = true): BigDecimal {
        $total    = $this->decimal($document->getAttribute('amount'));
        $complete = fn (Collection $rows): bool => $this->sum($rows->pluck('allocated_amount'))->plus($allocated)->isEqualTo($total);
        $prior    = $this->priorAllocations($document, locked: false);
        if (! $complete($prior) && $locking) {
            $prior = $this->priorAllocations($document, locked: true);
        }
        if (! $complete($prior)) {
            $this->reject($field, 'settlement_history_incomplete');
        }

        // Piutang bersaldo debit dan utang bersaldo kredit; pada retur arahnya terbalik.
        $isReturn      = $document->getAttribute('return_against_id') !== null;
        $sign          = ($document instanceof SalesInvoice) === $isReturn ? -1 : 1;
        $booked        = BigDecimal::of(app(PartyLedgerService::class)->documentBalance($document))->multipliedBy($sign);
        $remainingBase = $booked->minus($this->sum($prior->pluck('base_at_invoice_rate')));
        $bound         = BigDecimal::ofUnscaledValue(1, $this->minorUnit($currencies['base']))->multipliedBy($prior->count() + 3);
        if (! $booked->isPositive() || $remainingBase->minus($expected)->abs()->isGreaterThan($bound)) {
            $this->reject($field, 'invoice_base_mismatch');
        }

        return $remainingBase;
    }

    /** Nilai alokasi dengan nilai dasar pengganti; selisih kursnya dihitung ulang menurut arah. */
    private function withBases(SettlementAmounts $amounts, string $direction, BigDecimal $baseAtInvoice, BigDecimal $baseAtPayment): SettlementAmounts {
        $difference = $baseAtPayment->minus($baseAtInvoice);

        return new SettlementAmounts(
            invoiceRate: $amounts->invoiceRate,
            paymentRate: $amounts->paymentRate,
            baseAtInvoiceRate: (string) $baseAtInvoice->toScale(self::SCALE),
            baseAtPaymentRate: (string) $baseAtPayment->toScale(self::SCALE),
            realizedFx: (string) ($direction === SettlementCalculator::RECEIVE ? $difference : $difference->negated())->toScale(self::SCALE),
        );
    }

    /**
     * Alokasi aktif yang sudah menyelesaikan sebagian sebuah dokumen: yang menunjuk dokumen itu dan, untuk retur, nota
     * kredit yang bersumber darinya. Keduanya mengurangi nilai dasar dokumen sebesar `base_at_invoice_rate` (pada nota
     * kredit selisih kursnya dijurnal atas retur).
     *
     * @return Collection<int, object>
     */
    private function priorAllocations(Model $document, bool $locked): Collection {
        $columns = $document->getAttribute('return_against_id') === null ? ['allocatable'] : ['allocatable', 'source'];
        $rows    = new Collection;
        foreach ($columns as $column) {
            $rows = $rows->concat(DB::table('payment_allocations')
                ->where("{$column}_type", $document->getMorphClass())
                ->where("{$column}_id", $document->getKey())
                ->where('status', PaymentAllocation::STATUS_ACTIVE)
                ->when($locked, fn (Builder $query) => $query->lockForUpdate())
                ->get(['allocated_amount', 'base_at_invoice_rate'])
                ->all());
        }

        return $rows;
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
     * persetujuan): `paymentable` dan dokumen pada alokasi aktifnya (termasuk faktur yang dilunasi uang mukanya).
     * Dokumen soft-deleted ikut dikunci dan dibalik.
     * Harus dipanggil di dalam transaksi.
     *
     * Daftar dokumen dari alokasi dibaca TANPA kunci agar urutan kuncinya dokumen dulu, sama dengan
     * `assertDocumentNotAllocated`; `reverse()` memeriksanya ulang dengan pembacaan berkunci.
     *
     * @return array<string, Model|null> kunci `jenis|id`; null bila dokumennya tidak ditemukan
     */
    public function lockDocuments(PaymentEntry $payment): array {
        $references = $this->activeAllocations($payment)
            ->get(['allocatable_type', 'allocatable_id'])
            ->map(fn (object $row): array => [(string) $row->allocatable_type, (string) $row->allocatable_id])
            ->all();
        if ($payment->paymentable_type !== null) {
            $references[] = [(string) $payment->paymentable_type, (string) $payment->paymentable_id];
        }

        return $this->lockExisting($references, withTrashed: true);
    }

    /**
     * Mengunci sekumpulan dokumen dalam urutan tetap (jenis lalu id). Harus dipanggil di dalam transaksi.
     *
     * @param  array<array{0: string, 1: string}>  $references
     * @return array<string, Model|null> kunci `jenis|id`; null bila dokumennya tidak ditemukan
     */
    private function lockExisting(array $references, bool $withTrashed = false): array {
        sort($references);

        $documents = [];
        foreach ($references as [$type, $id]) {
            $key = $this->documentKey($type, $id);
            if (! \array_key_exists($key, $documents)) {
                $query           = $withTrashed ? $type::withTrashed() : $type::query();
                $documents[$key] = $query->where('id', $id)->lockForUpdate()->first();
            }
        }

        return $documents;
    }

    /**
     * Pembatalan dokumen yang masih punya alokasi aktif ditolak: dokumen batal dengan pembayaran aktif membuat
     * sub-ledger tidak cocok. Batalkan pembayaran, pemakaian uang muka, atau nota kreditnya lebih dulu. Mengunci baris
     * dokumen sehingga persetujuan pembayaran yang bersamaan tidak dapat menyelip. Nota kredit yang bersumber dari
     * dokumen itu (retur) dibalik `reverseReturnCredits()`, yang dipanggil lebih dulu. Harus dipanggil di dalam
     * transaksi pembatalan.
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
     * Membalik semua nota kredit aktif yang bersumber dari sebuah retur sebelum retur itu dibatalkan (keputusan pemilik
     * produk 4 Desember 2026, D1). Retur dan faktur tujuannya dikunci urut jenis lalu id; `credited_amount`, jadwal, dan
     * status faktur tujuan dipulihkan. Jurnal selisih kursnya bersumber retur, sehingga ikut di-void saat retur berstatus
     * `canceled` (D-13) tanpa jurnal pembalik. Retur yang sudah dikembalikan dananya ditolak sebelum apa pun dibalik.
     * Dokumen non-retur tidak diubah. Harus dipanggil di dalam transaksi pembatalan, sebelum status `canceled` disimpan.
     *
     * @throws InvalidAllocationException kunci galat `status`
     * @throws ValidationException total menjadi negatif
     */
    public function reverseReturnCredits(Model $return): void {
        if ($return->getAttribute('return_against_id') === null) {
            return;
        }

        DB::transaction(function () use ($return): void {
            $active = fn () => PaymentAllocation::query()->withoutGlobalScopes()
                ->where('source_type', $return->getMorphClass())
                ->where('source_id', $return->getKey())
                ->where('status', PaymentAllocation::STATUS_ACTIVE);

            // Pembacaan tanpa kunci ini hanya menentukan dokumen yang harus dikunci; alokasinya dibaca ulang berkunci.
            $references = [[$return::class, (string) $return->getKey()]];
            foreach ($active()->get(['allocatable_type', 'allocatable_id']) as $allocation) {
                $references[] = [(string) $allocation->allocatable_type, (string) $allocation->allocatable_id];
            }
            $documents = $this->lockExisting($references);
            $this->assertDocumentNotAllocated($return);

            $source = $documents[$this->documentKey($return::class, $return->getKey())];
            $date   = $this->periods->businessDay(CarbonImmutable::now());
            foreach ($active()->orderBy('id')->lockForUpdate()->get() as $allocation) {
                $key = $this->documentKey($allocation->allocatable_type, $allocation->allocatable_id);
                if (! \array_key_exists($key, $documents)) {
                    $this->reject('status', 'allocations_changed');
                }
                if ($source === null || $documents[$key] === null) {
                    $this->reject('status', 'reverse_document_missing');
                }
                $this->releaseCredit($documents[$key], $source, $this->decimal($allocation->allocated_amount));
                $allocation->forceFill(['status' => PaymentAllocation::STATUS_REVERSED, 'reversed_at' => $date])->save();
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
                'type'            => $input->documentType,
                'id'              => $input->documentId,
                'amount'          => $this->inputAmount($input->amount, "{$field}.amount"),
                'payment_amount'  => $input->paymentAmount === null ? null : $this->inputAmount($input->paymentAmount, "{$field}.payment_amount"),
                'override_reason' => \is_string($input->overrideReason) ? $input->overrideReason : null,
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
     * Sisa dokumen (Requirement 5.6): `amount - alokasi aktif invoice/uang muka - nota kredit`. Selama data lama belum
     * di-backfill, `paid_amount` bisa lebih besar daripada jumlah alokasinya, jadi diambil yang lebih besar. Nota kredit
     * dibaca dari `credited_amount` baris dokumen (pada faktur: kredit yang diterima; pada retur: kredit yang sudah
     * dipakai), sehingga sisa sebuah retur adalah kredit yang masih terbuka. Tidak pernah negatif.
     */
    private function remaining(Model $document): BigDecimal {
        $settled = $this->sum(DB::table('payment_allocations')
            ->where('allocatable_type', $document->getMorphClass())
            ->where('allocatable_id', $document->getKey())
            ->where('status', PaymentAllocation::STATUS_ACTIVE)
            ->where('kind', '!=', PaymentAllocation::KIND_CREDIT_NOTE)
            ->pluck('allocated_amount'));
        $paid = $this->decimal($document->getAttribute('paid_amount'));

        $remaining = $this->decimal($document->getAttribute('amount'))
            ->minus($paid->isGreaterThan($settled) ? $paid : $settled)
            ->minus($this->decimal($document->getAttribute('credited_amount')));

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
     * Pelunasan faktur mata uang asing dengan pembayaran mata uang dasar yang kurs tersiratnya menyimpang dari toleransi.
     *
     * @param  array{invoice: string, payment: string, base: string}  $currencies
     */
    private function impliedRateDeviates(PaymentEntry $payment, Model $document, array $currencies, BigDecimal $amount, ?BigDecimal $paymentAmount): bool {
        if ($paymentAmount === null || $currencies['base'] === '' || $currencies['payment'] !== $currencies['base'] || $currencies['invoice'] === $currencies['base']) {
            return false;
        }

        return $this->impliedRate->deviates($document, $currencies['invoice'], $currencies['base'], $payment->date, $amount, $paymentAmount);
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
                $this->minorUnit($currencies['base']),
            );
        } catch (UnsupportedCurrencyCombinationException) {
            $this->reject($field, 'unsupported_currencies');
        }
    }

    private function minorUnit(string $baseCurrency): int {
        return min(self::SCALE, DocumentTaxSnapshot::minorUnitFor($baseCurrency === '' ? null : $baseCurrency));
    }

    /** Kurs mata uang asing wajib terisi (> 0); default kolom `payment_entries.exchange_rate` adalah 0. */
    private function rate(float|int|string|null $rate, string $field): string {
        $rounded = Decimal::roundHalfUp(Decimal::normalize($rate ?? 0), 8);
        if (Decimal::compare($rounded, '0') <= 0) {
            $this->reject($field, 'exchange_rate_missing');
        }

        return $rounded;
    }

    /**
     * @param  CarbonInterface|null  $date  tanggal efektif; default tanggal Payment Entry (K2)
     */
    private function persist(PaymentEntry $payment, Model $document, BigDecimal $amount, BigDecimal $paymentAmount, SettlementAmounts $amounts, string $kind = PaymentAllocation::KIND_INVOICE, ?CarbonInterface $date = null): PaymentAllocation {
        return $this->createAllocation(['payment_entry_id' => $payment->getKey()], $document, $kind, $amount, $paymentAmount, $amounts, $date ?? $payment->date ?? CarbonImmutable::now());
    }

    /**
     * @param  array<string, mixed>  $origin  `payment_entry_id`, atau `source_type` dan `source_id`
     */
    private function createAllocation(array $origin, Model $document, string $kind, BigDecimal $amount, BigDecimal $paymentAmount, SettlementAmounts $amounts, CarbonInterface $date): PaymentAllocation {
        return PaymentAllocation::query()->forceCreate([
            ...$origin,
            'allocatable_type'     => $document->getMorphClass(),
            'allocatable_id'       => $document->getKey(),
            'kind'                 => $kind,
            'allocated_amount'     => (string) $amount->toScale(self::SCALE),
            'payment_amount'       => (string) $paymentAmount->toScale(self::SCALE),
            'invoice_rate'         => $amounts->invoiceRate,
            'payment_rate'         => $amounts->paymentRate,
            'base_at_invoice_rate' => $amounts->baseAtInvoiceRate,
            'base_at_payment_rate' => $amounts->baseAtPaymentRate,
            'realized_fx'          => $amounts->realizedFx,
            'status'               => PaymentAllocation::STATUS_ACTIVE,
            // Tanggal transaksi jurnal alokasi (K2) dalam zona waktu perusahaan.
            'allocated_at' => $this->periods->businessDay($date),
            'legacy'       => false,
        ]);
    }

    private function linkJournal(PaymentAllocation $allocation, string $journalId): void {
        $allocation->forceFill(['journal_id' => $journalId])->save();
    }

    /** Menambah total terbayar dokumen sebesar yang dialokasikan, lalu mendistribusikannya ke termin. */
    private function applyToDocument(Model $document, BigDecimal $allocated): void {
        $newPaidAmount = $this->decimal($document->getAttribute('paid_amount'))->plus($allocated)->toScale(self::SCALE, RoundingMode::HalfUp);

        $this->allocateToSchedules($document, $newPaidAmount);
        event(new PaymentApplied($document, (string) $newPaidAmount));
    }

    /**
     * Menjalankan langkah persetujuan, lalu memastikan alokasi tidak tersimpan pada Payment Entry yang tidak `paid`.
     *
     * @param  Closure(PaymentEntry, bool): mixed  $approve
     */
    private function completeApproval(PaymentEntry $payment, bool $settlement, Closure $approve): void {
        $approve($payment, $settlement);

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

        $newPaid   = $this->decimal($paymentable->paid_amount)->minus(BigDecimal::of(Decimal::normalize($amount)));
        $credited  = $this->decimal($paymentable->credited_amount);
        $tolerance = BigDecimal::of('0.005');
        if ($newPaid->isLessThan($tolerance->negated())) {
            throw ValidationException::withMessages([
                'status' => __('finances/paymentEntry.errors.cancel_exceeds_paid'),
            ]);
        }
        if ($fromAllocations) {
            $newPaid = BigDecimal::max(BigDecimal::zero(), $newPaid)->toScale(self::SCALE, RoundingMode::HalfUp);
            $target  = PaymentStatusResolver::resolve($newPaid->plus($credited), $paymentable->amount);
        } else {
            $newPaid = $newPaid->isLessThan($tolerance) ? BigDecimal::zero() : $newPaid;
            $settled = $newPaid->plus($credited);
            $target  = match (true) {
                $settled->isLessThanOrEqualTo($tolerance)                                                => FormStatus::UNPAID,
                $settled->plus($tolerance)->isGreaterThanOrEqualTo($this->decimal($paymentable->amount)) => FormStatus::PAID,
                default                                                                                  => FormStatus::PARTIALLY_PAID,
            };
        }

        $this->allocateToSchedules($paymentable, $newPaid);

        $paymentable->paid_amount = $newPaid->toFloat();
        $paymentable->status      = Utils::replaceStatus(
            (array) $paymentable->status,
            [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID, FormStatus::PAID],
            $target,
            forceInsert: true,
        );
        $paymentable->save();
    }

    /**
     * Mengalokasikan total terbayar lalu nota kredit (`credited_amount` dokumen) ke jadwal pembayaran secara berurutan
     * (jatuh tempo, lalu id): setiap jadwal menerima pembayaran paling banyak `payment_amount`-nya, kemudian kredit
     * mengisi ruang yang tersisa, juga dari jadwal tertua. Dihitung dari total, bukan dari delta, sehingga dipakai sama
     * untuk penerapan dan pembatalan dan tidak me-reset jadwal yang sudah lunas. Kelebihan tidak dialokasikan.
     */
    private function allocateToSchedules(Model $paymentable, float|string|BigDecimal $totalPaid): void {
        $zero      = BigDecimal::zero();
        $remaining = BigDecimal::max($zero, $totalPaid instanceof BigDecimal ? $totalPaid : $this->decimal($totalPaid));
        $credit    = BigDecimal::max($zero, $this->decimal($paymentable->credited_amount));

        // Dibaca berkunci (terkini): snapshot transaksi pembatalan dapat lebih tua daripada kunci dokumen.
        $schedules = $paymentable->paymentSchedules()->reorder()->orderBy('due_date')->orderBy('id')->lockForUpdate()->get();
        foreach ($schedules as $schedule) {
            $due       = $this->decimal($schedule->payment_amount);
            $allocated = BigDecimal::min($due, $remaining);
            $credited  = BigDecimal::min(BigDecimal::max($zero, $due->minus($allocated)), $credit)->toScale(self::SCALE, RoundingMode::HalfUp);
            $changes   = [];
            if ($allocated->minus($this->decimal($schedule->paid_amount))->abs()->isGreaterThan(BigDecimal::of('0.000001'))) {
                $changes['paid_amount'] = $allocated->toFloat();
            }
            if ($credited->minus($this->decimal($schedule->credited_amount))->abs()->isGreaterThan(BigDecimal::of('0.000001'))) {
                $changes['credited_amount'] = $credited->toFloat();
            }
            if ($changes !== []) {
                $schedule->update($changes);
            }
            $remaining = $remaining->minus($allocated);
            $credit    = $credit->minus($credited);
        }
    }

    /**
     * Satu faktur dari `applyAdvance`: diperiksa, ditulis, diterapkan, dan dijurnal sebelum faktur berikutnya, sehingga
     * saldo uang muka yang dibaca faktur berikutnya sudah memuatnya.
     *
     * @param  array{type: class-string<Model>, id: string, amount: BigDecimal, payment_amount: BigDecimal|null}  $request
     *
     * @throws InvalidAllocationException
     */
    private function applyAdvanceTo(PaymentEntry $payment, Model $document, array $request, string $field): PaymentAllocation {
        $this->assertDocumentPayable($document, "{$field}.document");
        if ($document->getAttribute('return_against_id') !== null) {
            $this->reject("{$field}.document", 'return_document');
        }
        if (self::DOCUMENT_DIRECTIONS[$request['type']] !== $payment->payment_type) {
            $this->reject("{$field}.document", 'direction');
        }
        if (! $this->ownership->isProvenOwner($payment, $document)) {
            $this->reject("{$field}.document", 'party_not_owner');
        }

        $currencies    = $this->currencies($payment, $document);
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

        $remaining = $this->remaining($document);
        if ($amount->isGreaterThan($remaining)) {
            $this->reject("{$field}.amount", 'exceeds_remaining');
        }
        // Kurs tersirat yang menyimpang dari toleransi: wajib izin dan alasan, dicatat di log audit (keputusan 17 Desember 2026).
        $impliedReason = null;
        if ($this->impliedRateDeviates($payment, $document, $currencies, $amount, $paymentAmount)) {
            $impliedReason = $this->impliedRate->assertAdvanceOverride($payment, $request['override_reason'] ?? null, "{$field}.payment_amount");
        }

        $advance   = $this->advanceBalance($payment);
        $available = $this->decimal($payment->paid_amount)->minus($this->sum($this->activeAllocations($payment)->pluck('payment_amount')));
        if ($advance === null || ! $available->isPositive()) {
            $this->reject('status', 'advance_unavailable');
        }
        if ($paymentAmount->isGreaterThan($available)) {
            $this->reject($currencies['invoice'] === $currencies['payment'] ? "{$field}.amount" : "{$field}.payment_amount", 'exceeds_advance');
        }

        $this->assertHistoryNotMixed((string) $payment->getKey(), $document, $currencies, "{$field}.document");
        $atRate  = $this->settle($payment, $document, $currencies, $amount, $paymentAmount, "{$field}.amount");
        $amounts = $amount->isEqualTo($remaining)
            ? $this->absorbRounding((string) $payment->payment_type, $document, $currencies, $amount, $atRate, "{$field}.amount")
            : $atRate;
        $amounts = $this->consumeAdvance($payment, $amounts, $advance['balance'], $paymentAmount->isEqualTo($available), "{$field}.amount");

        $date       = $this->latestDate(CarbonImmutable::now(), $payment->date, $document->getAttribute('date'));
        $allocation = $this->persist($payment, $document, $amount, $paymentAmount, $amounts, PaymentAllocation::KIND_ADVANCE_APPLICATION, $date);
        $this->applyToDocument($document, $amount);
        if ($impliedReason !== null) {
            $this->impliedRate->recordAdvanceOverride($payment, $impliedReason, ['allocation_id' => (string) $allocation->getKey(), 'document_type' => $document->getMorphClass(), 'document_id' => (string) $document->getKey(), 'allocated_amount' => (string) $amount, 'payment_amount' => (string) $paymentAmount]);
        }

        $this->linkJournal($allocation, app(AllocationReclassPoster::class)->advanceApplication(
            $payment,
            $document,
            $allocation,
            ['account_id' => $advance['account_id'], 'role' => $advance['role']],
            [
                'invoice' => (string) BigDecimal::of($amounts->baseAtInvoiceRate)->minus($atRate->baseAtInvoiceRate),
                'advance' => (string) BigDecimal::of($amounts->baseAtPaymentRate)->minus($atRate->baseAtPaymentRate),
            ],
            [
                'invoice' => $this->foreignAmount($currencies['invoice'], $currencies['base'], $amount, $amounts->invoiceRate, $document->getAttribute('exchange_rate_id')),
                'advance' => $this->foreignAmount($currencies['payment'], $currencies['base'], $paymentAmount, $amounts->paymentRate, $payment->exchange_rate_id),
            ],
            $date,
        ));

        return $allocation;
    }

    /**
     * Nilai satu nota kredit: nilai dasar pada kurs faktur dan kurs retur, penyerapan pembulatan pada sisi yang
     * dihabiskan, dan selisih kursnya.
     *
     * @param  array{invoice: string, payment: string, base: string}  $currencies
     * @param  bool  $returnBooked  false sebelum retur disetujui: jurnalnya belum ada, sehingga kredit yang menghabiskan
     *                              retur belum dapat dihitung pembulatannya dan kedua sisinya memakai `jumlah x kurs`
     * @param  bool  $locking  false hanya untuk penilaian tanpa menulis: riwayat alokasi tidak dibaca ulang dengan kunci
     *
     * @throws InvalidAllocationException
     */
    private function creditAmounts(Model $return, Model $target, BigDecimal $amount, array $currencies, string $field, bool $returnBooked = true, bool $locking = true): SettlementAmounts {
        $direction = self::DOCUMENT_DIRECTIONS[$target::class];
        $isForeign = $currencies['base'] !== '' && $currencies['invoice'] !== $currencies['base'];
        // Pada nota kredit "kurs pembayaran" adalah kurs retur.
        $amounts = $this->calculator->calculate(
            $direction,
            $currencies['invoice'],
            $currencies['payment'],
            $currencies['base'],
            (string) $amount,
            (string) $amount,
            $isForeign ? $this->rate($target->getAttribute('exchange_rate'), $field) : '1',
            $isForeign ? $this->rate($return->getAttribute('exchange_rate'), $field) : '1',
            $this->minorUnit($currencies['base']),
        );
        if ($isForeign) {
            $atInvoice    = BigDecimal::of($amounts->baseAtInvoiceRate);
            $atReturn     = BigDecimal::of($amounts->baseAtPaymentRate);
            $usesUpReturn = $amount->isEqualTo($this->remaining($return));
            $usesUpTarget = $amount->isEqualTo($this->remaining($target)) && ($returnBooked || ! $usesUpReturn);
            $amounts      = $this->withBases(
                $amounts,
                $direction,
                $usesUpTarget ? $this->remainingBase($target, $currencies, $amount, $atInvoice, $field, $locking) : $atInvoice,
                $usesUpReturn && $returnBooked ? $this->remainingBase($return, $currencies, $amount, $atReturn, $field, $locking) : $atReturn,
            );
        }

        return $amounts;
    }

    /**
     * Menulis satu nota kredit dari retur ke sebuah faktur: alokasi, `credited_amount` dan jadwal kedua dokumen, status
     * pembayaran faktur (status retur tidak berubah, Requirement 6.4), dan jurnal selisih kurs bila ada
     * (Requirement 6.3). Kedua dokumen sudah dikunci dan jumlahnya sudah diperiksa pemanggil.
     */
    private function applyCredit(Model $return, Model $target, BigDecimal $amount, string $field): PaymentAllocation {
        $currencies = $this->documentCurrencies($target, $return);
        $this->assertHistoryNotMixed(null, $target, $currencies, $field);
        $this->assertHistoryNotMixed(null, $return, $currencies, $field);
        $amounts = $this->creditAmounts($return, $target, $amount, $currencies, $field);

        $date       = $this->latestDate(CarbonImmutable::now(), $target->getAttribute('date'));
        $allocation = $this->createAllocation(
            ['source_type' => $return->getMorphClass(), 'source_id' => $return->getKey()],
            $target,
            PaymentAllocation::KIND_CREDIT_NOTE,
            $amount,
            $amount,
            $amounts,
            $date,
        );
        $this->changeCredit($target, $amount, updateStatus: true);
        $this->changeCredit($return, $amount, updateStatus: false);

        if (! BigDecimal::of($amounts->realizedFx)->isZero()) {
            $this->linkJournal($allocation, app(AllocationReclassPoster::class)->creditNote($return, $target, $allocation, $date));
        }

        return $allocation;
    }

    /** Mengembalikan nota kredit ke faktur tujuan dan retur sumbernya; keduanya sudah dikunci. */
    private function releaseCredit(Model $target, Model $return, BigDecimal $amount): void {
        $this->changeCredit($target, $amount->negated(), updateStatus: true);
        $this->changeCredit($return, $amount->negated(), updateStatus: false);
    }

    /**
     * Menambah (atau mengurangi) nota kredit sebuah dokumen beserta distribusi jadwalnya.
     *
     * @param  bool  $updateStatus  true untuk faktur yang menerima kredit; retur mempertahankan statusnya (Requirement 6.4)
     *
     * @throws ValidationException bila kreditnya menjadi negatif
     */
    private function changeCredit(Model $document, BigDecimal $delta, bool $updateStatus): void {
        $credited = $this->decimal($document->getAttribute('credited_amount'))->plus($delta);
        if ($credited->isNegative()) {
            throw ValidationException::withMessages(['status' => __('finances/paymentAllocation.errors.credit_negative')]);
        }

        $document->credited_amount = $credited->toFloat();
        $this->allocateToSchedules($document, $this->decimal($document->paid_amount));
        if ($updateStatus) {
            $document->status = Utils::replaceStatus(
                (array) $document->status,
                [FormStatus::UNPAID, FormStatus::PARTIALLY_PAID, FormStatus::PAID],
                PaymentStatusResolver::resolve(PaymentStatusResolver::settled($document->paid_amount, (string) $credited), $document->amount),
                forceInsert: true,
            );
        }
        $document->save();
    }

    /** Retur yang sudah disetujui (`returned`) dan jurnalnya sudah ada di buku besar. */
    private function isPostedReturn(Model $document): bool {
        $status = (array) $document->getAttribute('status');

        return $document->getAttribute('return_against_id') !== null
            && \in_array(FormStatus::RETURNED, $status, true)
            && ! \in_array(FormStatus::CANCELED, $status, true)
            && ! BigDecimal::of(app(PartyLedgerService::class)->documentBalance($document))->isZero();
    }

    private function isPayable(Model $document): bool {
        foreach ((array) $document->getAttribute('status') as $status) {
            if (\in_array($status, self::UNPAYABLE_STATUSES, true)) {
                return false;
            }
        }

        return true;
    }

    /** Pemilik pihak terisi dan sama; nota kredit tidak diberikan tanpa pihak karena jurnalnya wajib berpihak. */
    private function hasSameOwner(Model $return, Model $target): bool {
        $column = $target instanceof SalesInvoice ? 'customer_id' : 'supplier_id';
        $owner  = $return->getAttribute($column);

        return $owner !== null && $owner !== '' && (string) $owner === (string) $target->getAttribute($column);
    }

    private function hasSameCurrency(Model $return, Model $target): bool {
        $currencies = $this->documentCurrencies($target, $return);

        return $currencies['invoice'] === $currencies['payment'];
    }

    /**
     * Mata uang faktur, retur (pada posisi `payment`), dan dasar. Kolom mata uang kosong berarti mata uang dasar.
     *
     * @return array{invoice: string, payment: string, base: string}
     */
    private function documentCurrencies(Model $target, Model $return): array {
        $base = (string) $this->fx->baseCurrency();

        return [
            'invoice' => (string) $target->getAttribute('currency_code') ?: $base,
            'payment' => (string) $return->getAttribute('currency_code') ?: $base,
            'base'    => $base,
        ];
    }

    private function assertSettlementEnabled(): void {
        if (! app(PaymentSettlementSwitch::class)->isEnabled()) {
            $this->reject('status', 'settlement_off');
        }
    }

    /** Pembayaran sumber uang muka: sudah `paid`, `receive`/`pay`, dan berjurnal pelunasan yang masih berlaku. */
    private function assertAdvanceSource(PaymentEntry $payment): void {
        $status = (array) $payment->status;
        if (! \in_array(FormStatus::PAID, $status, true) || \in_array(FormStatus::CANCELED, $status, true)
            || ! \in_array($payment->payment_type, [SettlementCalculator::RECEIVE, SettlementCalculator::PAY], true)) {
            $this->reject('status', 'advance_not_applied');
        }

        $journaled = DB::table('journals')
            ->where('posting_key', "{$payment->getMorphClass()}:{$payment->getKey()}:" . PaymentSettlementRule::PURPOSE)
            ->where('status', JournalStatus::Posted->value)
            ->exists();
        if (! $journaled) {
            $this->reject('status', 'advance_without_settlement');
        }
    }

    /**
     * Uang muka pembayaran yang masih tertinggal di akun uang muka, dari buku besar. Null bila tidak ada.
     *
     * @return array{account_id: string, role: AccountRole, balance: BigDecimal}|null
     *
     * @throws InvalidAllocationException bila saldonya tidak dapat dipastikan dari akun
     */
    private function advanceBalance(PaymentEntry $payment): ?array {
        $isReceive = $payment->payment_type === SettlementCalculator::RECEIVE;
        $role      = $isReceive ? AccountRole::CustomerAdvance : AccountRole::SupplierAdvance;
        $control   = new ControlAccountSet;
        $balances  = app(PartyLedgerService::class)->documentBalancesByAccount($payment, $control->profileAccountIdsFor($role));
        if ($balances === []) {
            return null;
        }

        $accountId = (string) array_key_first($balances);
        // Akun uang muka yang juga dipetakan sebagai piutang/utang tidak dapat dipisahkan saldonya dari buku besar.
        if (\count($balances) > 1 || \in_array($accountId, $control->profileAccountIdsFor(AccountRole::Receivable, AccountRole::Payable), true)) {
            $this->reject('status', 'advance_account_ambiguous');
        }

        // Uang muka pelanggan bersaldo kredit, uang muka pemasok bersaldo debit.
        $balance = BigDecimal::of($balances[$accountId]);
        $balance = $isReceive ? $balance->negated() : $balance;

        return $balance->isPositive() ? ['account_id' => $accountId, 'role' => $role, 'balance' => $balance] : null;
    }

    /**
     * Nilai dasar sisi uang muka. Pemakaian terakhir memakai seluruh saldo dasar yang tersisa di akun uang muka
     * (selisih pembulatannya masuk selisih kurs); pemakaian sebagian tidak boleh melebihi saldo itu.
     *
     * @throws InvalidAllocationException
     */
    private function consumeAdvance(PaymentEntry $payment, SettlementAmounts $amounts, BigDecimal $balance, bool $last, string $field): SettlementAmounts {
        $atRate = BigDecimal::of($amounts->baseAtPaymentRate);
        if (! $last) {
            if ($atRate->isGreaterThan($balance)) {
                $this->reject($field, 'advance_base_mismatch');
            }

            return $amounts;
        }

        $uses  = $this->activeAllocations($payment)->count();
        $bound = BigDecimal::ofUnscaledValue(1, $this->minorUnit((string) $this->fx->baseCurrency()))->multipliedBy($uses + 3);
        if ($balance->minus($atRate)->abs()->isGreaterThan($bound)) {
            $this->reject($field, 'advance_base_mismatch');
        }

        return $this->withBases($amounts, (string) $payment->payment_type, BigDecimal::of($amounts->baseAtInvoiceRate), $balance);
    }

    private function foreignAmount(string $currency, string $baseCurrency, BigDecimal $amount, string $rate, mixed $rateId): ?ForeignAmount {
        if ($baseCurrency === '' || $currency === $baseCurrency) {
            return null;
        }

        return new ForeignAmount($currency, (string) $amount->toScale(self::SCALE), Decimal::normalize($rate), $rateId === null ? null : (string) $rateId);
    }

    /** Yang paling akhir di antara tanggal-tanggal yang terisi, dibandingkan menurut hari bisnis. */
    private function latestDate(mixed ...$dates): CarbonImmutable {
        $latest = null;
        foreach ($dates as $date) {
            if ($date === null) {
                continue;
            }
            $candidate = CarbonImmutable::parse($date);
            if ($latest === null || $this->periods->businessDay($candidate) > $this->periods->businessDay($latest)) {
                $latest = $candidate;
            }
        }

        return $latest ?? CarbonImmutable::now();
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
     * @param  array<string, string>  $replace
     *
     * @throws InvalidAllocationException
     */
    private function reject(string $field, string $error, array $replace = []): never {
        throw InvalidAllocationException::withMessages([$field => __("finances/paymentAllocation.errors.{$error}", $replace)]);
    }
}
