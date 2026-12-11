<?php

namespace App\Services\Finances;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Core\DocumentSubmitted;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Model;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Accounting\PaymentEntryLedgerPoster;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Settlement\AllocationAccess;
use App\Services\Finances\Settlement\AllocationInput;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentPartyOwnership;
use App\Services\Finances\Settlement\PaymentRateOverride;
use App\Services\Finances\Settlement\PaymentSettlementSwitch;
use App\Traits\HasDefaultDelete;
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
        // pada create dan update draft sampai engine mencatatnya (Task 12.1).
        $data['account_paid_to_id']   = null;
        $data['account_paid_from_id'] = null;
        $data['exchange_rate']        = $data['exchange_rate'] ?? 1;
        // Alasan hanya disimpan bila kursnya memang menimpa master (Task 10).
        $reason                                = trim((string) ($data['exchange_rate_override_reason'] ?? ''));
        $data['exchange_rate_override_reason'] = $data['exchange_rate_source'] === DocumentExchangeRateResolver::SOURCE_MANUAL_INPUT && $reason !== '' ? $reason : null;
        $data['allocation_lines']              = $this->allocationLines($data);
        unset($data['allocations']);
        // Pelaku kurs ketikan ditentukan server; nilai dari input selalu ditimpa (keputusan 5 Desember 2026, P1). Dinilai
        // sesudah pihak, dokumen, dan baris alokasi terbentuk karena persetujuan melekat pada transaksinya (N-1).
        $data['exchange_rate_override_by_id'] = app(PaymentRateOverride::class)->recordedActor($existing, $data);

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
     * @return list<array{document_type: string, document_id: string, amount: string, payment_amount: string|null}>|null
     *
     * @throws ValidationException
     */
    private function allocationLines(array $data): ?array {
        $rows = array_values($data['allocations'] ?? []);
        if ($rows === [] || $data['payment_type'] === 'internal_transfer') {
            return null;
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
            'status' => [FormStatus::DRAFT],
        ]);
        $plan = app(PaymentAllocationService::class)->previewAllocations($draft, $inputs);

        return array_map(fn (int $index, object $row): array => [
            'document_type'  => $row->allocatable_type,
            'document_id'    => $row->allocatable_id,
            'amount'         => $row->allocated_amount,
            'payment_amount' => $inputs[$index]->paymentAmount === null ? null : $row->payment_amount,
        ], array_keys($plan), array_values($plan));
    }

    /** Jenis dokumen yang dapat menerima alokasi menurut arah pembayaran. */
    private function allocationClass(mixed $paymentType): string {
        return $paymentType === 'pay' ? PurchaseInvoice::class : SalesInvoice::class;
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
     * Dokumen yang ditunjuk input create/update. Diperiksa sebelum apa pun dibaca dari dokumen itu (termasuk pengisian
     * pihak otomatis, K-2).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{0: string, 1: class-string, 2: mixed}>
     */
    private function inputDocuments(array $data): array {
        if (($data['payment_type'] ?? null) === 'internal_transfer') {
            return [];
        }

        $documents     = [];
        $paymentableId = $data['paymentable']['id'] ?? null;
        if (PaymentPartyOwnership::isFilled($paymentableId)) {
            $class       = app(PaymentPartyOwnership::class)->invoiceClass($data['payment_type'] ?? null, $paymentableId, $data['party_type'] ?? null);
            $documents[] = ['paymentable', $class, $paymentableId];
        }
        foreach (array_values($data['allocations'] ?? []) as $index => $row) {
            $documents[] = ["allocations.{$index}.document", $this->allocationClass($data['payment_type'] ?? null), data_get($row, 'id')];
        }

        return $documents;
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
        $this->assertBranchAccess([$data['branch_id'] ?? null], $this->inputDocuments($data));
        $this->assertPartyRules($data);

        return DB::transaction(function () use ($data): Model {
            $data['code'] = FormatingSeries::generate(PaymentEntry::class, $data, true);

            return PaymentEntry::create($this->fillRelations($data));
        });
    }

    public function update(Model $paymentEntry, array $data, ?string $derivedBranch = null): Model {
        return DB::transaction(function () use ($paymentEntry, $data, $derivedBranch) {
            // Kunci baris dan baca ulang status: update draft yang bersamaan dengan submit/onApproved tidak boleh
            // menimpa paid_amount atau akun Payment Entry yang baru diterapkan.
            $locked = PaymentEntry::whereKey($paymentEntry->getKey())->lockForUpdate()->firstOrFail();

            if (! \in_array(FormStatus::DRAFT, (array) $locked->status, true)) {
                throw ValidationException::withMessages([
                    'status' => __('finances/paymentEntry.errors.update_not_draft'),
                ]);
            }

            // Cabang tersimpan dan yang diminta: pembayaran yang menunjuk cabang lain tidak boleh diubah maupun dialihkan.
            $this->assertBranchAccess([$locked->branch_id, \array_key_exists('branch_id', $data) ? $data['branch_id'] : ($derivedBranch ?? $locked->branch_id)], []);
            // Cabang pembayaran tetap sejak dibuat: nilai yang disisipkan dari cabang sesi tidak memindahkannya (P3).
            unset($data['branch_id'], $data['branch']);
            $this->assertStoredLinesVisible($locked);
            $this->assertStoredBranchAccess($locked);
            $this->assertBranchAccess([], $this->inputDocuments($data));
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

            // Ditolak di sini juga agar pada skema persetujuan dokumen tidak menunggu persetujuan yang pasti gagal.
            $this->assertCanBeApplied($locked);
            $this->assertStoredBranchAccess($locked);
            if (app(PaymentSettlementSwitch::class)->isEnabled()) {
                app(PaymentRateOverride::class)->assertRecorded($locked);
            }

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
     * Transfer internal (pemindahan dana antar rekening) belum punya aturan jurnal (T-4), jadi tidak dapat diajukan
     * maupun disetujui (keputusan pemilik produk 3 Desember 2026, R2-1). Draft tetap boleh disimpan dan dihapus;
     * penolakan approver dan pembatalan tidak lewat sini.
     *
     * @throws ValidationException
     */
    private function assertCanBeApplied(Model $paymentEntry): void {
        if ($paymentEntry->payment_type === 'internal_transfer') {
            throw ValidationException::withMessages([
                'payment_type' => __('finances/paymentEntry.errors.internal_transfer_unsupported'),
            ]);
        }
    }

    public function onApproved(Model $paymentEntry): mixed {
        // Sebelum dokumen yang dibayar disentuh: transfer internal tidak punya dokumen itu.
        $this->assertCanBeApplied($paymentEntry);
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

    public function amend(Model $model): mixed {
        return $model;
    }
}
