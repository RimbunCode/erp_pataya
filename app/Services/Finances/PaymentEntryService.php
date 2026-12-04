<?php

namespace App\Services\Finances;

use App\Contracts\SubmitableService;
use App\Enums\FormStatus;
use App\Events\Core\DocumentSubmitted;
use App\Exceptions\Finances\DuplicatePostingException;
use App\Exceptions\Finances\UnresolvedAccountRoleException;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\CoreSetting;
use App\Models\Core\FormatingSeries;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Model;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Accounting\PaymentEntryPostingContextFactory;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Posting\PostingGateway;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Finances\Settlement\PaymentPartyOwnership;
use App\Traits\HasDefaultDelete;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentEntryService implements SubmitableService {
    use HasDefaultDelete;

    private function fillRelations(array $data) {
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

        if ($data['payment_type'] === 'internal_transfer') {
            unset($data['partyable'], $data['paymentable']);
        }

        return $data;
    }

    /**
     * Kolom pihak dan dokumen yang dibayar. `internal_transfer` tidak punya keduanya (keputusan 3 Desember 2026, R-2):
     * kolomnya dikosongkan, juga saat draft jenis lain diubah menjadi transfer internal. Pihak yang tidak diisi diambil
     * dari pemilik invoice (keputusan 4 Desember 2026, K-2); invoice tanpa pemilik tetap tanpa pihak.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string|null>
     */
    private function partyColumns(array $data): array {
        if ($data['payment_type'] === 'internal_transfer') {
            return ['party_type' => null, 'partyable_id' => null, 'partyable_type' => null, 'paymentable_id' => null, 'paymentable_type' => null];
        }

        $isPay   = $data['payment_type'] == 'pay';
        $columns = [
            'partyable_id'     => $data['partyable']['id'] ?? null,
            'partyable_type'   => $isPay ? Supplier::class : Customer::class,
            'paymentable_id'   => $data['paymentable']['id'],
            'paymentable_type' => $isPay ? PurchaseInvoice::class : SalesInvoice::class,
        ];

        if (PaymentPartyOwnership::isFilled($columns['partyable_id'])) {
            return $columns;
        }

        $owner = app(PaymentPartyOwnership::class)->ownerFor($data['payment_type'], $columns['paymentable_id'], $data['party_type'] ?? null);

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

        if (app(PaymentPartyOwnership::class)->conflicts($data['payment_type'] ?? null, $data['paymentable']['id'] ?? null, $data['partyable']['id'] ?? null)) {
            throw ValidationException::withMessages([
                'partyable' => __('finances/paymentEntry.errors.party_not_invoice_owner'),
            ]);
        }
    }

    public function create(array $data): Model {
        $this->assertPartyRules($data);

        DB::beginTransaction();
        $data['code'] = FormatingSeries::generate(PaymentEntry::class, $data, true);
        $paymentEntry = PaymentEntry::create($this->fillRelations($data));
        DB::commit();

        return $paymentEntry;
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

            $this->assertPartyRules($data);
            $locked->fillForUpdate($this->fillRelations($data));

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
            if ($locked->paymentable_type !== $paymentableClass || (string) $locked->paymentable_id !== (string) $paymentableId) {
                throw ValidationException::withMessages([
                    'paymentable' => __('finances/paymentEntry.errors.paymentable_changed'),
                ]);
            }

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
            app(PaymentAllocationService::class)->allocatePaymentable($locked, function () use ($locked): void {
                $locked->update([
                    'status' => [
                        FormStatus::PAID,
                    ],
                ]);

                $this->postLedger($locked);
            });

            return $locked;
        });

        $paymentEntry->refresh();

        return $result;
    }

    private function isApplicable(PaymentEntry $paymentEntry): bool {
        $status = (array) $paymentEntry->status;

        return \in_array(FormStatus::DRAFT, $status, true) || \in_array(FormStatus::NEED_APPROVAL, $status, true);
    }

    /**
     * Jurnal pembayaran: debit akun penerima, kredit akun pembayar, sebesar jumlah Payment Entry ini. Akun datang dari
     * metode pembayaran (master) dan peran profil lewat engine. Nilai tidak dikonversi ke mata uang dasar (F-11, Fase 4).
     */
    private function postLedger(PaymentEntry $paymentEntry): void {
        // Gateway Posting Engine (Finance Fase 2, Task 7.2; closure legacy dihapus Task 14.1). `UnresolvedAccountRoleException` dan sejenisnya
        // menggulung seluruh approve.
        try {
            $outcome = app(PostingGateway::class)->postDeferred(
                app(PaymentEntryPostingContextFactory::class)->forGuard($paymentEntry),
                fn () => app(PaymentEntryPostingContextFactory::class)->forApproval($paymentEntry),
            );
        } catch (UnresolvedAccountRoleException $e) {
            // Requirement 13.7: galat validasi (bukan 500) yang menggulung transaksi approve.
            throw $e->toValidationException();
        }

        // Penerapan pembayaran (jadwal, `PaymentApplied`) sudah berjalan dalam transaksi yang sama sebelum posting,
        // jadi jurnal yang ternyata sudah ada adalah inkonsistensi yang menggulung seluruh approve, bukan keadaan yang
        // dilewati; guard status (`isApplicable`) mencegah approve ganda (Q-P2-12b).
        if ($outcome->isAlreadyPosted()) {
            $existing = $outcome->journals[0];

            throw new DuplicatePostingException((string) $existing->getKey(), (string) $existing->posting_key);
        }
    }

    public function onRejected(Model $paymentEntry): mixed {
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
