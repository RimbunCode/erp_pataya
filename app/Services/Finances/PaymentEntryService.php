<?php

namespace App\Services\Finances;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Enums\JournalStatus;
use App\Events\Core\DocumentSubmitted;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\Journal;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Model;
use App\Services\Core\Setting\SettingsService;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Finances\Accounting\InternalTransferAccounts;
use App\Services\Finances\Accounting\PaymentEntryLedgerPoster;
use App\Services\Finances\Currency\Decimal;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\AllocationAccess;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\DerivedDocumentBranch;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentPartyOwnership;
use App\Services\Finances\Settlement\PaymentRateOverride;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Traits\HasDefaultDelete;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentEntryService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data, ?PaymentEntry $existing = null) {
        $data['default_account_id'] = $data['default_account']['id'] ?? null;
        $defaultCurrency            = app(SettingsService::class)->get(CoreSetting::class)->default_currency_id;
        $data['currency_code']      = $data['currency']['code'] ?? $defaultCurrency;
        $data['base_currency_code'] = $defaultCurrency;

        // Kurs dan jejak kurs dari FxEngine (tipe `transaction`, tanggal pembayaran; Finance Fase 4, Requirement 3.2/3.5).
        // Selalu menimpa kolom jejak dari input; mata uang dasar: kurs 1 dan jejak null. Kurs 0 (default tabel) dianggap kosong.
        $data                      = [...$data, ...app(DocumentExchangeRateResolver::class)->resolve($data['currency_code'], $data['date'] ?? null, $data['exchange_rate'] ?? null)];
        $data                      = [...$data, ...$this->partyColumns($data)];
        $data['payment_method_id'] = $data['payment_method']['id'] ?? null;
        // Akun tidak diterima dari input (Q-P2-23, 2026-11-22): engine yang menentukan akun, kolom dokumen dikosongkan
        // pada create dan update draft sampai engine mencatatnya (Task 12.1). Satu-satunya pengecualian adalah
        // `internal_transfer` (keputusan pemilik produk 13 Desember 2026, T-4): kedua akunnya dipilih pengguna dan tidak
        // ada peran akun untuk dipetakan, jadi diterima dari input dan diperiksa `InternalTransferAccounts`.
        $isTransfer                   = $data['payment_type'] === 'internal_transfer';
        $data['account_paid_to_id']   = $isTransfer ? ($data['account_paid_to']['id'] ?? null) : null;
        $data['account_paid_from_id'] = $isTransfer ? ($data['account_paid_from']['id'] ?? null) : null;
        unset($data['account_paid_to'], $data['account_paid_from']);
        $transferAccounts = app(InternalTransferAccounts::class);
        // Jumlah diterima hanya berarti untuk transfer lintas mata uang (T-4a, 13 Desember 2026); selain itu selalu null.
        $data[InternalTransferAccounts::RECEIVED_FIELD] = $isTransfer && $transferAccounts->isCrossCurrency($data['account_paid_to_id'], $data['currency_code']) ? ($data[InternalTransferAccounts::RECEIVED_FIELD] ?? null) : null;
        if ($isTransfer) {
            $transferAccounts->assert($data['account_paid_from_id'], $data['account_paid_to_id'], $data['currency_code'], $data[InternalTransferAccounts::RECEIVED_FIELD], $data['date'] ?? null);
        }
        $data['exchange_rate'] = $data['exchange_rate'] ?? 1;
        // Alasan hanya disimpan bila kursnya memang menimpa master (Task 10) atau kurs tersirat alokasinya menyimpang dari
        // toleransi (keputusan 17 Desember 2026).
        $reason                                       = trim((string) ($data['exchange_rate_override_reason'] ?? ''));
        $allocationInput                              = $data['allocations'] ?? [];
        [$data['allocation_lines'], $impliedDeviates] = $this->allocationLines($data, $reason, $existing);
        $data['exchange_rate_override_reason']        = ($data['exchange_rate_source'] === DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT || $impliedDeviates) && $reason !== '' ? $reason : null;
        unset($data['allocations']);
        // Pelaku kurs ketikan ditentukan server; nilai dari input selalu ditimpa (keputusan 5 Desember 2026, P1). Dinilai
        // sesudah pihak, dokumen, dan baris alokasi terbentuk karena persetujuan melekat pada transaksinya (N-1).
        $data['exchange_rate_override_by_id'] = app(PaymentRateOverride::class)->recordedActor($existing, $data)
            ?? ($impliedDeviates ? app(PaymentRateOverride::class)->recordedImpliedActor($existing, (string) $data['exchange_rate_override_reason'], $data, $this->sameAllocationRows($existing, $allocationInput)) : null);

        if ($data['payment_type'] === 'internal_transfer') {
            unset($data['partyable'], $data['paymentable']);
        }

        return $data;
    }

    /**
     * Baris alokasi draft pembayaran tanpa `paymentable` (Finance Fase 4, Task 10). Hanya id dokumen dan jumlah yang
     * dibaca dari input; jenis dokumen diturunkan dari arah pembayaran. Diperiksa dengan aturan yang sama dengan
     * persetujuan (`previewAllocations`), tetapi baris alokasi sungguhan baru dibuat saat disetujui. Kolomnya selalu
     * ditimpa dari hasil ini.
     *
     * @param  array<string, mixed>  $data  atribut yang akan disimpan, ditambah `allocations` dari input
     * @return array{0: list<array{document_type: string, document_id: string, amount: string, payment_amount: string|null}>|null, 1: bool}
     *                                                                                                                                      baris tersimpan dan apakah ada baris yang kurs tersiratnya menyimpang dari toleransi
     *
     * @throws ValidationException
     */
    private function allocationLines(array $data, string $reason = '', ?PaymentEntry $existing = null): array {
        $rows = array_values($data['allocations'] ?? []);
        if ($rows === [] || $data['payment_type'] === 'internal_transfer') {
            return [null, false];
        }
        if (($data['paymentable_id'] ?? null) !== null) {
            throw ValidationException::withMessages(['allocations' => __('finances/paymentEntry.errors.allocations_with_paymentable')]);
        }

        $class  = $this->allocationClass($data['payment_type']);
        $inputs = array_map(fn (mixed $row): AllocationInput => new AllocationInput(
            $class,
            data_get($row, 'id'),
            data_get($row, 'amount'),
            PaymentPartyOwnership::isFilled(data_get($row, 'payment_amount')) ? data_get($row, 'payment_amount') : null,
        ), $rows);

        $draft = (new PaymentEntry)->forceFill([
            ...array_intersect_key($data, array_flip(['payment_type', 'date', 'paid_amount', 'currency_code', 'exchange_rate', 'exchange_rate_id', 'party_type', 'partyable_type', 'partyable_id'])),
            'status'                        => [FormStatus::DRAFT],
            'exchange_rate_override_reason' => $reason === '' ? null : $reason,
            // Pelaku tersimpan hanya berlaku bila baris alokasinya tidak berubah (persetujuan melekat pada transaksinya).
            'exchange_rate_override_by_id' => $existing !== null && app(PaymentRateOverride::class)->keepsImpliedActor($existing, $data, $this->sameAllocationRows($existing, $rows)) ? $existing->exchange_rate_override_by_id : null,
        ]);
        $plan = app(PaymentAllocationService::class)->previewAllocations($draft, $inputs);

        $lines = array_map(fn (int $index, object $row): array => [
            'document_type'  => $row->allocatable_type,
            'document_id'    => $row->allocatable_id,
            'amount'         => $row->allocated_amount,
            'payment_amount' => $inputs[$index]->paymentAmount === null ? null : $row->payment_amount,
        ], array_keys($plan), array_values($plan));

        return [$lines, collect($plan)->contains(fn (object $row): bool => $row->implied_rate_deviates)];
    }

    /**
     * Apakah baris alokasi input sama dengan baris draft tersimpan (dokumen, jumlah, dan jumlah pembayaran).
     *
     * @param  array<int, mixed>  $rows  baris input `allocations`
     */
    private function sameAllocationRows(?PaymentEntry $existing, array $rows): bool {
        $stored = array_values((array) ($existing?->allocation_lines ?? []));
        $rows   = array_values($rows);
        if ($existing === null || $stored === [] || \count($stored) !== \count($rows)) {
            return false;
        }

        $key = function (mixed $id, mixed $amount, mixed $paymentAmount): string {
            // Nilai bukan angka tidak pernah sama dengan yang tersimpan (validasi sebenarnya ada di pratinjau alokasi).
            $normalize = function (mixed $value): string {
                try {
                    return \is_scalar($value) && $value !== '' ? Decimal::normalize($value) : '';
                } catch (\InvalidArgumentException) {
                    return '?';
                }
            };

            return (string) $id . '|' . $normalize($amount) . '|' . $normalize($paymentAmount);
        };
        $left  = array_map(fn (mixed $line): string => $key(data_get($line, 'document_id'), data_get($line, 'amount'), data_get($line, 'payment_amount')), $stored);
        $right = array_map(fn (mixed $row): string => $key(data_get($row, 'id'), data_get($row, 'amount'), data_get($row, 'payment_amount')), $rows);
        sort($left);
        sort($right);

        return $left === $right;
    }

    /** Jenis dokumen yang dapat menerima alokasi menurut arah pembayaran. */
    private function allocationClass(mixed $paymentType): string {
        return $paymentType === 'pay' ? PurchaseInvoice::class : SalesInvoice::class;
    }

    /**
     * Cabang Payment Entry baru: cabang faktur yang dibayar (satu cabang, dapat dijangkau pengguna, tidak nonaktif; galat
     * seragam seperti `exists`), atau tanpa faktur cabang aktif yang boleh diakses (keputusan pemilik produk 11 Desember
     * 2026, mengubah aturan cabang aktif P3 untuk pembuatan dari faktur).
     *
     * Dengan faktur, cabang dari faktur menimpa nilai apa pun di `$data` (cabang tidak pernah dari input).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveCreatableBranch(array $data): array {
        $derived = app(DerivedDocumentBranch::class)->forPaymentEntry($data);
        if ($derived === null) {
            $this->assertBranchAccess([$data['branch_id'] ?? null], []);

            return $data;
        }

        return [...$data, 'branch_id' => $derived];
    }

    /**
     * Batas cabang (Finance Fase 4, Task 10; keputusan pemilik produk 4 Desember 2026, UI-1): cabang Payment Entry dan
     * seluruh dokumen yang dibayar atau dialokasikan harus boleh diakses pengguna yang bertindak. Galat cabang
     * pembayaran selalu pada `payment_type`, isian yang tampil untuk semua jenis pembayaran.
     *
     * @param  list<mixed>  $paymentBranches  id cabang Payment Entry
     * @param  list<array{0: string, 1: class-string, 2: mixed}>  $documents  [field galat, jenis, id]
     *
     * @throws ValidationException
     */
    private function assertBranchAccess(array $paymentBranches, array $documents): void {
        $access = app(FinanceBranchAccess::class);
        if ($access->isUnrestricted()) {
            return;
        }

        foreach ($paymentBranches as $branchId) {
            if (! $access->canAccess($branchId)) {
                throw ValidationException::withMessages(['payment_type' => __('finances/paymentEntry.errors.branch_forbidden')]);
            }
        }
        foreach ($documents as [$field, $class, $id]) {
            if (! $access->canAccessDocument($class, $id)) {
                throw ValidationException::withMessages([$field => __('finances/paymentEntry.errors.document_branch_forbidden')]);
            }
        }
    }

    /**
     * Menyimpan draft menulis ulang baris alokasinya dari isian form. Bila penyunting tidak dapat melihat salah satu
     * baris tersimpan (sakelar pelunasan mati, tanpa izin, atau faktur di luar jangkauannya), penyimpanan ditolak agar
     * barisnya tidak hilang diam-diam (Finance Fase 4, Task 10).
     *
     * @throws ValidationException
     */
    private function assertStoredLinesVisible(Model $paymentEntry): void {
        $lines = $paymentEntry->allocation_lines ?? [];
        if ($lines === []) {
            return;
        }

        $access  = app(AllocationAccess::class);
        $problem = match (true) {
            ! app(PaymentSettlementSwitch::class)->isEnabled()                                     => 'allocation_lines_switch_off',
            collect($lines)->contains(fn (array $line): bool => ! $access->canSeeDraftLine($line)) => 'allocation_lines_hidden',
            default                                                                                => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages(['allocations' => __("finances/paymentEntry.errors.{$problem}")]);
        }
    }

    /**
     * Dokumen yang ditunjuk Payment Entry tersimpan: `paymentable` dan baris alokasi draftnya.
     *
     * @return list<array{0: string, 1: class-string, 2: mixed}>
     */
    private function storedDocuments(Model $paymentEntry, string $field): array {
        $documents = [];
        if ($paymentEntry->paymentable_type !== null && $paymentEntry->paymentable_id !== null) {
            $documents[] = [$field, $paymentEntry->paymentable_type, $paymentEntry->paymentable_id];
        }
        foreach ($paymentEntry->allocation_lines ?? [] as $line) {
            $documents[] = [$field, $line['document_type'], $line['document_id']];
        }

        return $documents;
    }

    private function assertStoredBranchAccess(Model $paymentEntry, string $field = 'status'): void {
        $this->assertBranchAccess([$paymentEntry->branch_id], $this->storedDocuments($paymentEntry, $field));
    }

    /**
     * Kolom pihak dan dokumen yang dibayar. `internal_transfer` tidak punya keduanya (keputusan 3 Desember 2026, R-2):
     * kolomnya dikosongkan, juga saat draft jenis lain diubah menjadi transfer internal. Jenis pihak dan jenis dokumen
     * mengikuti `party_type`, bukan arah uang: pada pengembalian dana retur keduanya berlawanan (keputusan 4 Desember
     * 2026, R2). Pihak yang tidak diisi diambil dari pemilik invoice (K-2); invoice tanpa pemilik tetap tanpa pihak.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private function partyColumns(array $data): array {
        if ($data['payment_type'] === 'internal_transfer') {
            return ['party_type' => null, 'partyable_id' => null, 'partyable_type' => null, 'paymentable_id' => null, 'paymentable_type' => null];
        }

        $ownership     = app(PaymentPartyOwnership::class);
        $paymentableId = $data['paymentable']['id'] ?? null;
        $invoiceClass  = $ownership->invoiceClass($data['payment_type'], $paymentableId, $data['party_type'] ?? null);
        $columns       = [
            'partyable_id'   => $data['partyable']['id'] ?? null,
            'partyable_type' => PaymentPartyOwnership::partyClassFor($invoiceClass),
            'paymentable_id' => $paymentableId,
            // Pembayaran tanpa dokumen (uang muka dan/atau baris alokasi; Task 10): jenis pihaknya tetap dari `party_type`.
            'paymentable_type' => $paymentableId === null ? null : $invoiceClass,
        ];

        if (PaymentPartyOwnership::isFilled($columns['partyable_id'])) {
            return $columns;
        }

        $owner = $ownership->ownerFor($data['payment_type'], $columns['paymentable_id'], $data['party_type'] ?? null);

        return [...$columns, ...($owner ?? ['partyable_id' => null, 'partyable_type' => null])];
    }

    /**
     * Jaring pengaman aturan `PaymentEntryRequest` (Finance Fase 4, keputusan 3 Desember 2026): pihak harus pemilik
     * invoice yang dibayar, dan `internal_transfer` tidak membawa pihak maupun dokumen (R-2). Diperiksa sebelum
     * penulisan apa pun.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertPartyRules(array $data): void {
        if (($data['payment_type'] ?? null) === 'internal_transfer') {
            $filled = array_filter(PaymentPartyOwnership::INTERNAL_TRANSFER_FIELDS, fn (string $field): bool => PaymentPartyOwnership::isFilled($data[$field] ?? null));
            if ($filled !== []) {
                throw ValidationException::withMessages(array_fill_keys($filled, __('finances/paymentEntry.errors.internal_transfer_party')));
            }
        }

        if (app(PaymentPartyOwnership::class)->conflicts($data['payment_type'] ?? null, $data['paymentable']['id'] ?? null, $data['partyable']['id'] ?? null, $data['party_type'] ?? null)) {
            throw ValidationException::withMessages([
                'partyable' => __('finances/paymentEntry.errors.party_not_invoice_owner'),
            ]);
        }
    }

    public function create(array $data): Model {
        $data = $this->resolveCreatableBranch($data);
        $this->assertPartyRules($data);

        return DB::transaction(function () use ($data): Model {
            $data['code'] = FormatingSeries::generate(PaymentEntry::class, $data, true);

            return PaymentEntry::create($this->fillRelations($data));
        });
    }

    public function update(Model $paymentEntry, array $data): Model {
        return DB::transaction(function () use ($paymentEntry, $data) {
            // Kunci baris dan baca ulang status: update draft yang bersamaan dengan submit/onApproved tidak boleh
            // menimpa paid_amount atau akun Payment Entry yang baru diterapkan.
            $locked = PaymentEntry::whereKey($paymentEntry->getKey())->lockForUpdate()->firstOrFail();

            if (! \in_array(FormStatus::DRAFT, (array) $locked->status, true)) {
                throw ValidationException::withMessages([
                    'status' => __('finances/paymentEntry.errors.update_not_draft'),
                ]);
            }

            // Cabang tersimpan dan yang diminta: pembayaran yang menunjuk cabang lain tidak boleh diubah maupun dialihkan.
            $this->assertBranchAccess([$locked->branch_id], []);
            // Cabang tidak pernah dari input: nilai yang disisipkan dari cabang sesi dibuang. Faktur yang dibayar menentukan
            // cabangnya lagi (keputusan pemilik produk 11 Desember 2026); faktur yang tidak dapat dijangkau, lintas cabang,
            // atau milik cabang nonaktif ditolak di sini juga.
            unset($data['branch_id'], $data['branch']);
            $derivedBranch = app(DerivedDocumentBranch::class)->forPaymentEntry($data);
            $this->assertStoredLinesVisible($locked);
            $this->assertStoredBranchAccess($locked);
            $this->assertPartyRules($data);
            $attributes = $this->fillRelations($data, $locked);
            // Satu-satunya jalur ganti cabang draft: cabang faktur yang dibayar (11 Desember 2026), bukan input klien.
            if ($derivedBranch !== null) {
                $attributes['branch_id'] = $derivedBranch;
            }
            $locked->fillForUpdate($attributes);

            return $locked;
        });
    }

    public function submit(Model $paymentEntry): mixed {
        return DB::transaction(function () use ($paymentEntry) {
            // Faktur dikunci dan tidak boleh sudah batal: pembayaran yang menunggu persetujuan menahan pembatalannya.
            // Sebelum baris Payment Entry, urutan yang sama dengan `onApproved` dan alokasi.
            $sources = $this->storedDocuments($paymentEntry, 'status');
            collect($sources)
                ->groupBy(fn (array $document): string => (new $document[1])->getTable())->sortKeys()
                ->each(fn ($documents, string $table) => SourceDocumentGuard::assertNotVoided($table, $documents->pluck(2)));

            // Kunci baris dan baca ulang status (sama dengan `update`): submit ganda yang bersamaan, atau submit
            // atas PE yang sudah diterapkan/dibatalkan, tidak boleh mengganti kode, mengirim ulang
            // DocumentSubmitted, atau memicu approval lagi. Kunci tertahan sampai `checkApproval` (yang memanggil
            // `onApproved` pada jalur tanpa skema) selesai.
            $locked = PaymentEntry::whereKey($paymentEntry->getKey())->lockForUpdate()->firstOrFail();

            if (! \in_array(FormStatus::DRAFT, (array) $locked->status, true)) {
                throw ValidationException::withMessages([
                    'status' => __('finances/paymentEntry.errors.submit_not_draft'),
                ]);
            }
            // Faktur di atas dibaca sebelum baris terkunci: draft yang diubah sementara itu ditolak.
            if ($this->storedDocuments($locked, 'status') !== $sources) {
                abort(409, __('core/errors.record_stale'));
            }

            // Ditolak di sini juga agar pada skema persetujuan dokumen tidak menunggu persetujuan yang pasti gagal.
            $this->assertTransferCanBeApplied($locked);
            $this->assertCurrencyCanBePosted($locked);
            $this->assertStoredBranchAccess($locked);
            if (app(PaymentSettlementSwitch::class)->isEnabled()) {
                app(PaymentRateOverride::class)->assertRecorded($locked);
            }

            // Periode tertutup ditolak sebagai galat `date` sebelum nomor dibuat (CLS-5).
            $periods = app(FiscalPeriodService::class);
            $periods->assertDocumentDateCanBeSubmitted($periods->bookingDate($locked->date ?? now()), Auth::user(), $locked);

            $paymentEntry->refresh();
            $paymentEntry->update([
                'code' => FormatingSeries::generate(PaymentEntry::class, $paymentEntry),
            ]);
            event(new DocumentSubmitted($paymentEntry, $paymentEntry->paymentable));
            // `checkApproval` melakukan commit sebenarnya di akhirnya (lihat `Submitable::checkApproval`): jangan menaruh
            // kode sesudah baris ini, karena akan berjalan di luar transaksi dan kunci baris.
            $paymentEntry->checkApproval();

            return $paymentEntry;
        });
    }

    /**
     * Transfer internal (pemindahan dana antar rekening; keputusan pemilik produk 13 Desember 2026, T-4) hanya dapat
     * diajukan dan disetujui bila kedua akunnya sah dan dokumennya tidak membawa sisa pihak, dokumen yang dibayar, atau
     * baris alokasi (draft lama sebelum R-2 yang menunggu persetujuan ditolak saat disetujui, tidak dipindahkan otomatis).
     * Jenis lain tidak diperiksa di sini. Mengganti penolakan sementara R2-1 (3 Desember 2026).
     *
     * @throws ValidationException
     */
    private function assertTransferCanBeApplied(Model $paymentEntry): void {
        if ($paymentEntry->payment_type !== 'internal_transfer') {
            return;
        }

        $carriesLeftovers = filled($paymentEntry->paymentable_type) || filled($paymentEntry->paymentable_id)
            || filled($paymentEntry->partyable_type) || filled($paymentEntry->partyable_id)
            || ! empty($paymentEntry->allocation_lines);
        if ($carriesLeftovers) {
            throw ValidationException::withMessages(['payment_type' => __('finances/paymentEntry.errors.internal_transfer_party')]);
        }

        app(InternalTransferAccounts::class)->assert($paymentEntry->account_paid_from_id, $paymentEntry->account_paid_to_id, $paymentEntry->currency_code, $paymentEntry->transfer_received_amount, $paymentEntry->date);
    }

    /**
     * Draft valas ditolak saat diajukan dan disetujui selagi sakelar pelunasan mati (keputusan pemilik produk
     * 26 Desember 2026, no. 1); mencakup draft lama dan sakelar yang dimatikan selagi draft menunggu.
     *
     * @throws ValidationException
     */
    protected function assertCurrencyCanBePosted(PaymentEntry $paymentEntry): void {
        if (app(PaymentSettlementSwitch::class)->blocksForeignPayment($paymentEntry->payment_type, $paymentEntry->currency_code, $paymentEntry->paymentable?->currency_code)) {
            throw ValidationException::withMessages(['currency' => __('finances/paymentEntry.errors.foreign_currency_switch_off')]);
        }
    }

    /**
     * Persetujuan transfer internal: tanpa dokumen yang dibayar dan tanpa alokasi, sehingga hanya status dan jurnal
     * (debit akun tujuan, kredit akun asal) yang berubah. Baris dikunci, status dan jenis dibaca ulang, cabang dan
     * kedua akun diperiksa ulang di bawah kunci; kegagalan apa pun (termasuk periode tertutup) menggulung seluruhnya.
     *
     * @throws ValidationException
     */
    private function approveInternalTransfer(Model $paymentEntry): mixed {
        $result = DB::transaction(function () use ($paymentEntry) {
            $locked = PaymentEntry::whereKey($paymentEntry->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->isApplicable($locked)) {
                return $locked;
            }
            // Draft yang diubah jenisnya selagi menunggu: bukan lagi transfer internal, jangan diterapkan sebagai transfer.
            if ($locked->payment_type !== 'internal_transfer') {
                throw ValidationException::withMessages(['payment_type' => __('finances/paymentEntry.errors.transfer_changed')]);
            }
            $this->assertStoredBranchAccess($locked);
            $this->assertTransferCanBeApplied($locked);
            $this->markPaidAndPost($locked, app(PaymentSettlementSwitch::class)->isEnabled());

            return $locked;
        });

        $paymentEntry->refresh();

        return $result;
    }

    public function onApproved(Model $paymentEntry): mixed {
        // Transfer internal tidak punya dokumen yang dibayar maupun alokasi: jalurnya sendiri (T-4, 13 Desember 2026).
        if ($paymentEntry->payment_type === 'internal_transfer') {
            return $this->approveInternalTransfer($paymentEntry);
        }
        if ($paymentEntry->paymentable_type === null || $paymentEntry->paymentable_id === null) {
            return $this->approveWithoutDocument($paymentEntry);
        }

        $result = DB::transaction(function () use ($paymentEntry) {
            // Urutan kunci: paymentable lebih dulu, lalu Payment Entry (sama dengan cancel).
            $paymentableClass = $paymentEntry->paymentable_type;
            $paymentableId    = $paymentEntry->paymentable_id;
            $paymentable      = $paymentableClass::where('id', $paymentableId)
                ->lockForUpdate()
                ->firstOrFail();

            $locked = PaymentEntry::whereKey($paymentEntry->getKey())->lockForUpdate()->firstOrFail();

            // Hanya draft (tanpa skema approval) dan need_approval (jalur approver) yang diterapkan; Payment Entry
            // yang sudah paid, canceled, atau rejected tidak diterapkan ulang (submit ulang, pembatalan di sela approver).
            if (! $this->isApplicable($locked)) {
                return $locked;
            }

            // Paymentable yang dikunci di atas dibaca dari model yang dioper (bisa basi). Bila `update` draft yang
            // bersamaan sempat mengganti paymentable sebelum kunci PE didapat, batalkan transaksi: menerapkan
            // pembayaran ke dokumen lama sementara PE menunjuk dokumen baru tidak dapat dibalik oleh cancel.
            $this->assertPaymentableUnchanged($locked, $paymentableClass, $paymentableId);
            // Penyetuju juga dibatasi cabang (Task 10, UI-1).
            $this->assertStoredBranchAccess($locked);
            $this->assertCurrencyCanBePosted($locked);

            // Draft lama tanpa pihak mengambilnya dari pemilik invoice (keputusan 4 Desember 2026, K-2), sebelum diperiksa
            // dan diposting, sehingga baris jurnalnya membawa pihak. Tergulung bersama transaksi bila persetujuan ditolak.
            $owner = app(PaymentPartyOwnership::class)->ownerForEntry($locked, $paymentable);
            if ($owner !== null) {
                $locked->update($owner);
            }

            // Pihak harus tetap pemilik invoice saat diterapkan (keputusan 3 Desember 2026, R-1): draft lama, hasil amend,
            // atau invoice yang pemiliknya berubah. Keduanya sudah dikunci dan belum ada yang ditulis.
            if (app(PaymentPartyOwnership::class)->conflictsWithInvoice($locked, $paymentable)) {
                throw ValidationException::withMessages([
                    'partyable' => __('finances/paymentEntry.errors.party_not_invoice_owner_approval'),
                ]);
            }

            // Alur satu-`paymentable` (Finance Fase 4, Requirement 5.4): satu alokasi otomatis, lalu distribusi termin dan
            // `PaymentApplied` seperti sebelumnya. Pembayaran melebihi sisa, dokumen yang bukan tagihan, arah yang salah,
            // dan pasangan mata uang yang tidak didukung ditolak di sini sebelum apa pun ditulis (Requirement 5.3).
            // Jurnal: rule Fase 2, atau `payment_settlement` bila sakelar nyala (Requirement 7.1, 12.1).
            app(PaymentAllocationService::class)->allocatePaymentable($locked, fn (PaymentEntry $payment, bool $settlement) => $this->markPaidAndPost($locked, $settlement));

            return $locked;
        });

        $paymentEntry->refresh();

        return $result;
    }

    /**
     * Pembayaran tanpa dokumen: baris alokasi draftnya (Task 10) diterapkan lewat alokasi eksplisit, dan sisanya uang
     * muka; tanpa baris menjadi uang muka murni (keputusan pemilik produk 4 Desember 2026). Selagi sakelar pelunasan
     * mati ditolak `allocate()` (D2). Sama dengan alur berdokumen, Payment Entry yang tidak lagi draft atau menunggu
     * persetujuan tidak diterapkan ulang.
     *
     * @throws ValidationException sakelar mati, baris alokasi tidak sah lagi, cabang tidak boleh diakses, pihak uang
     *                             muka kosong atau tidak serasi, akun tidak ter-resolve, atau dokumennya berubah selagi
     *                             disetujui
     */
    private function approveWithoutDocument(Model $paymentEntry): mixed {
        $lines = $paymentEntry->allocation_lines ?? [];

        $result = DB::transaction(function () use ($paymentEntry, $lines) {
            $allocationService = app(PaymentAllocationService::class);
            $inputs            = AllocationInput::fromStored($lines);
            // Urutan kunci: dokumen dulu, baru Payment Entry (sama dengan alur berdokumen dan cancel).
            $allocationService->lockInputDocuments($inputs);

            $locked = PaymentEntry::whereKey($paymentEntry->getKey())->lockForUpdate()->firstOrFail();
            if (! $this->isApplicable($locked)) {
                return $locked;
            }
            $this->assertPaymentableUnchanged($locked, $paymentEntry->paymentable_type, $paymentEntry->paymentable_id);
            if (($locked->allocation_lines ?? []) != $lines) {
                throw ValidationException::withMessages(['allocations' => __('finances/paymentEntry.errors.paymentable_changed')]);
            }
            $this->assertStoredBranchAccess($locked);

            $allocationService->allocate($locked, $inputs, fn (PaymentEntry $payment, bool $settlement) => $this->markPaidAndPost($locked, $settlement));

            return $locked;
        });

        $paymentEntry->refresh();

        return $result;
    }

    /**
     * @throws ValidationException
     */
    private function assertPaymentableUnchanged(PaymentEntry $locked, ?string $type, mixed $id): void {
        if ($locked->paymentable_type !== $type || (string) $locked->paymentable_id !== (string) $id) {
            throw ValidationException::withMessages([
                'paymentable' => __('finances/paymentEntry.errors.paymentable_changed'),
            ]);
        }
    }

    /**
     * Langkah persetujuan yang diserahkan ke `PaymentAllocationService`: Payment Entry menjadi `paid`, lalu dijurnal.
     * Semua jalur persetujuan lewat sini; `$settlement` adalah posisi sakelar yang sama dengan yang dipakai posting.
     * Selagi nyala, kurs ketikan tanpa pelaku berizin menggulung seluruh persetujuan (keputusan 5 Desember 2026, P1).
     */
    private function markPaidAndPost(PaymentEntry $paymentEntry, bool $settlement): void {
        // Penyetuju menentukan boleh tidaknya periode soft closed; galatnya 422, bukan 500 dari jurnal (CLS-5).
        $periods = app(FiscalPeriodService::class);
        $periods->assertDocumentDateCanBePosted($periods->bookingDate($paymentEntry->date ?? now()), Auth::user());

        if ($settlement) {
            app(PaymentRateOverride::class)->assertRecorded($paymentEntry);
        }
        $paymentEntry->update([
            'status' => [
                FormStatus::PAID,
            ],
        ]);

        app(PaymentEntryLedgerPoster::class)->post($paymentEntry, $settlement);
    }

    private function isApplicable(PaymentEntry $paymentEntry): bool {
        $status = (array) $paymentEntry->status;

        return \in_array(FormStatus::DRAFT, $status, true) || \in_array(FormStatus::NEED_APPROVAL, $status, true);
    }

    public function onRejected(Model $paymentEntry): mixed {
        // Penolakan lewat endpoint persetujuan tidak melewati controller dokumen: cabang diperiksa di sini (P3).
        app(FinanceBranchAccess::class)->assertCanActOn($paymentEntry, 'status', __('finances/paymentEntry.errors.branch_forbidden'));
        DB::beginTransaction();
        $paymentEntry->update([
            'status' => [
                FormStatus::REJECTED,
            ],
        ]);

        DB::commit();

        return $paymentEntry;
    }

    public function cancel(Model $paymentEntry): mixed {
        $result = DB::transaction(function () use ($paymentEntry) {
            ApprovalInstance::lockForDocument($paymentEntry);
            // Urutan kunci sama dengan onApproved: dokumen yang tersentuh dulu (`paymentable` atau dokumen pada alokasi,
            // termasuk yang soft-deleted), lalu Payment Entry.
            $allocationService = app(PaymentAllocationService::class);
            $documents         = $allocationService->lockDocuments($paymentEntry);

            $locked = PaymentEntry::whereKey($paymentEntry->getKey())->lockForUpdate()->firstOrFail();

            if (\in_array(FormStatus::CANCELED, (array) $locked->status, true)) {
                return $locked;
            }
            // Pembatalan membalik pelunasan: cabang pembayaran dan setiap dokumen yang tersentuh harus boleh diakses.
            $this->assertBranchAccess([$locked->branch_id], [
                ...$this->storedDocuments($locked, 'status'),
                ...array_map(fn (Model $document): array => ['status', $document::class, (string) $document->getKey()], array_values(array_filter($documents))),
            ]);

            // Jurnal di periode yang ditutup keras tidak boleh dihapus (keputusan pemilik produk 13 Desember 2026); berlaku untuk
            // semua jenis Payment Entry dan diperiksa sebelum efek apa pun.
            $this->assertJournalPeriodsNotHardClosed($locked);

            // Membalik total terbayar, jadwal, dan status dokumen serta menandai alokasi `reversed` (Requirement 5.5).
            // Payment Entry yang tidak pernah diterapkan tidak mengubah apa pun. GL di-soft-delete hook `Submitable`.
            $allocationService->reverse($locked, documents: $documents);

            $locked->update([
                'status' => [
                    FormStatus::CANCELED,
                ],
            ]);

            return $locked;
        });

        $paymentEntry->refresh();

        return $result;
    }

    /**
     * Pembatalan menghapus jurnal sumber (D-13), sehingga ditolak bila salah satu jurnalnya jatuh di periode fiskal yang
     * ditutup keras (`hard_closed`). Periode terbuka dan `soft_closed` tidak dihalangi di sini; periode yang tidak
     * terdefinisi juga tidak (pembatalan tidak memposting apa pun).
     *
     * @throws ValidationException pada field `status`
     */
    private function assertJournalPeriodsNotHardClosed(PaymentEntry $paymentEntry): void {
        $dates = Journal::query()->withoutGlobalScopes()
            ->where('source_type', $paymentEntry->getMorphClass())
            ->where('source_id', (string) $paymentEntry->getKey())
            ->whereIn('status', [JournalStatus::Posted->value, JournalStatus::Reversed->value])
            ->pluck('transaction_date');

        $periods = app(FiscalPeriodService::class);
        foreach ($dates as $date) {
            $moment = Carbon::parse($date);
            $period = $periods->resolve($moment);
            if ($period !== null && $period->isHardClosed()) {
                throw ValidationException::withMessages(['status' => __('finances/paymentEntry.errors.cancel_period_hard_closed', ['period' => $period->name, 'date' => $periods->businessDay($moment)])]);
            }
        }
    }

    public function amend(Model $model): mixed {
        return $model;
    }
}
