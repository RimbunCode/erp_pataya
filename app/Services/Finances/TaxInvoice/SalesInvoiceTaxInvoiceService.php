<?php

namespace App\Services\Finances\TaxInvoice;

use App\Events\Core\AuditableModelSaved;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceTaxInvoice;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Finances\Tax\TaxPeriodLockService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mencatat hasil Faktur Pajak Keluaran dari Coretax pada Sales Invoice (spek finance-tax-invoice-issue, Requirement 1, 2, 3, 4):
 * catat Faktur Pajak normal, tandai dibatalkan, dan catat pengganti. ERP tidak membuat nomor (U-FP-2) dan tidak menghubungi
 * Coretax; nomor dan tanggal diketik dari Coretax.
 *
 * Setiap aksi berjalan dalam satu transaksi yang mengunci baris faktur (`lockForUpdate`, urut id bila lebih dari satu) lalu
 * memeriksa ulang semua syarat pada baris terkunci. Penulisan kolom `tax_invoice_*` faktur memakai query builder, bukan model:
 * hook `saving` `Submitable` mengisi `submitted_at` pada dokumen non-draft yang belum punya. Hook `saved` `LinkModel`
 * (`HaveTransactionsSyncService` dan `CommandSearchIndexService`) tidak perlu dipanggil manual: yang pertama hanya mengikuti
 * foreign key, yang kedua memakai `templateLink` (`:code`); keduanya tidak membaca kolom Faktur Pajak.
 *
 * Aksi ini tidak menulis jurnal, `general_ledgers`, maupun `account_balances`, dan tidak memakai `TaxInvoiceSerialAllocator`.
 */
class SalesInvoiceTaxInvoiceService {
    /**
     * Catat Faktur Pajak normal pada faktur yang belum punya Faktur Pajak aktif.
     *
     * @param  string  $day  tanggal Faktur Pajak `Y-m-d` (zona waktu perusahaan)
     */
    public function record(SalesInvoice $invoice, string $transactionCode, string $serialNumber, string $day): SalesInvoice {
        TaxInvoiceRules::assertTransactionCode($transactionCode);
        $serial = TaxInvoiceRules::normalizeSerial($serialNumber);

        return $this->transaction(function () use ($invoice, $transactionCode, $serial, $day): SalesInvoice {
            $locked = $this->lockOne($invoice);
            $this->assertBranch($locked);
            $this->assertRecordable($locked);
            app(TaxPeriodLockService::class)->assertTaxInvoiceDateOpen($day);
            if ($this->activeEntry($locked) !== null || $this->hasColumnSerial($locked)) {
                throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.already_recorded')]);
            }

            $entry = $this->createEntry($locked, SalesInvoiceTaxInvoice::KIND_NORMAL, $transactionCode, $serial, $day, null, null);
            $this->writeColumns($locked, $entry);

            event(new AuditableModelSaved($locked, 'tax_invoice_recorded', $this->columnsOf($locked), $this->columnsOf($entry, $locked)));

            return $invoice->refresh();
        });
    }

    /**
     * Tandai Faktur Pajak aktif dibatalkan (pembatalan dilakukan di Coretax). Boleh pada faktur yang sudah dibatalkan.
     */
    public function markCanceled(SalesInvoice $invoice, string $reason): SalesInvoice {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('validation.required', ['attribute' => 'reason'])]);
        }

        return $this->transaction(function () use ($invoice, $reason): SalesInvoice {
            $locked = $this->lockOne($invoice);
            $this->assertBranch($locked);
            $entry = $this->requireActiveEntry($locked);
            app(TaxPeriodLockService::class)->assertTaxInvoiceDateOpen($entry->tax_invoice_date->toDateString());

            $before = $this->columnsOf($locked);
            $this->changeStatus($entry, SalesInvoiceTaxInvoice::STATUS_CANCELED, $reason);
            $this->clearColumns($locked);

            event(new AuditableModelSaved($locked, 'tax_invoice_canceled', $before, [...$this->emptyColumns(), 'canceled_serial_number' => $entry->serial_number, 'reason' => $reason]));

            return $invoice->refresh();
        });
    }

    /**
     * Catat Faktur Pajak pengganti hasil "Ganti/Amend" di Coretax. Yang diganti: Faktur Pajak aktif faktur ini, atau bila
     * faktur ini hasil amend tanpa Faktur Pajak aktif, Faktur Pajak aktif pada faktur asal revisi.
     *
     * @param  string  $day  tanggal pembuatan pengganti di Coretax `Y-m-d` (zona waktu perusahaan): tidak sebelum tanggal Faktur
     *                       Pajak yang diganti dan tidak sesudah hari ini (U-FP-18)
     */
    public function recordReplacement(SalesInvoice $invoice, string $transactionCode, string $serialNumber, string $day, ?string $reason = null): SalesInvoice {
        TaxInvoiceRules::assertTransactionCode($transactionCode);
        $serial = TaxInvoiceRules::normalizeSerial($serialNumber);
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);

        return $this->transaction(function () use ($invoice, $transactionCode, $serial, $day, $reason): SalesInvoice {
            $family = $this->lockFamily($invoice);
            $locked = $family->get((string) $invoice->getKey()) ?? throw (new ModelNotFoundException)->setModel(SalesInvoice::class, [$invoice->getKey()]);
            $this->assertBranch($locked);
            $this->assertRecordable($locked);

            [$target, $old] = $this->resolveTarget($locked, $family);
            // Pengganti baru dan Faktur Pajak yang diganti sama-sama tidak boleh berada pada masa terkunci.
            app(TaxPeriodLockService::class)->assertTaxInvoiceDateOpen($day);
            app(TaxPeriodLockService::class)->assertTaxInvoiceDateOpen($old->tax_invoice_date->toDateString());
            if ($target->getKey() !== $locked->getKey()) {
                $this->assertBranch($target);
                $this->assertTargetOwnership($target);
            }

            $selfBefore   = $this->columnsOf($locked);
            $targetBefore = $this->columnsOf($target);

            $entry = $this->createEntry($locked, SalesInvoiceTaxInvoice::KIND_REPLACEMENT, $transactionCode, $serial, $day, $old->getKey(), $reason, $old->tax_invoice_date->toDateString());
            $this->changeStatus($old, SalesInvoiceTaxInvoice::STATUS_REPLACED, $reason);
            if ($target->getKey() !== $locked->getKey()) {
                $this->clearColumns($target);
            }
            $this->writeColumns($locked, $entry);

            $extra = ['replaces_serial_number' => $old->serial_number, 'reason' => $reason];
            event(new AuditableModelSaved($locked, 'tax_invoice_replaced', $selfBefore, $this->columnsOf($entry, $locked) + $extra));
            if ($target->getKey() !== $locked->getKey()) {
                event(new AuditableModelSaved($target, 'tax_invoice_replaced', $targetBefore, $this->emptyColumns() + ['replaced_serial_number' => $old->serial_number, 'replaced_on_invoice' => (string) $locked->getKey(), 'reason' => $reason]));
            }

            return $invoice->refresh();
        });
    }

    /**
     * Faktur yang boleh diberi Faktur Pajak: sudah disetujui, belum dibatalkan, bukan retur (U-FP-4, U-FP-5).
     */
    public function isRecordable(SalesInvoice $invoice): bool {
        return TaxInvoiceRules::isPostApproval((array) $invoice->status) && $invoice->return_against_id === null;
    }

    /**
     * Baris Faktur Pajak aktif faktur ini (tanpa kunci; dipakai tampilan). Null bila tidak ada.
     */
    public function activeEntryOf(SalesInvoice $invoice): ?SalesInvoiceTaxInvoice {
        return $this->activeEntry($invoice);
    }

    /**
     * Faktur Pajak aktif yang akan diganti bila pengganti dicatat pada faktur ini, tanpa kunci (dipakai tampilan).
     *
     * @return array{entry: ?SalesInvoiceTaxInvoice, invoice: ?SalesInvoice, ambiguous: bool}
     */
    public function replacementTarget(SalesInvoice $invoice): array {
        $own = $this->activeEntry($invoice);
        if ($own !== null) {
            return ['entry' => $own, 'invoice' => $invoice, 'ambiguous' => false];
        }
        if ($this->hasColumnSerial($invoice) || $invoice->amended_from_id === null) {
            return ['entry' => null, 'invoice' => null, 'ambiguous' => false];
        }

        $candidates = $this->earlierFamilyIds($invoice);
        $found      = [];
        foreach (SalesInvoice::query()->withoutGlobalScopes()->whereIn('id', $candidates)->orderBy('id')->get() as $row) {
            $entry = $this->activeEntry($row);
            if ($entry !== null) {
                $found[] = [$entry, $row];
            }
        }

        if (\count($found) === 1) {
            return ['entry' => $found[0][0], 'invoice' => $found[0][1], 'ambiguous' => false];
        }

        return ['entry' => null, 'invoice' => null, 'ambiguous' => \count($found) > 1];
    }

    /**
     * Jalankan dalam transaksi; pelanggaran indeks unik (dua pengguna mencatat nomor sama bersamaan) menjadi pesan 422 yang
     * sama dengan pemeriksaan keunikan. Penangkapan di luar transaksi agar penarikan kembali terjadi lebih dulu.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function transaction(\Closure $callback): mixed {
        try {
            return DB::transaction($callback);
        } catch (UniqueConstraintViolationException) {
            throw TaxInvoiceRules::duplicateSerial();
        }
    }

    private function lockOne(SalesInvoice $invoice): SalesInvoice {
        return SalesInvoice::query()->whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Kunci faktur ini dan faktur asal revisi sebelumnya (urut id agar tidak deadlock). `amended_from_id` selalu menunjuk
     * akar rantai amend, jadi keluarganya adalah akar dan revisi lain yang lebih awal dari faktur ini.
     *
     * @return Collection<string, SalesInvoice>
     */
    private function lockFamily(SalesInvoice $invoice): Collection {
        // Daftar keluarga dibaca sebelum dikunci, tetapi aman: sasaran penggantian ditentukan ulang (`resolveTarget`) dari baris
        // yang sudah terkunci, dan revisi yang muncul sesudah pembacaan ini ber-id lebih besar sehingga bukan sasaran.
        $ids = [(string) $invoice->getKey(), ...$this->earlierFamilyIds($invoice)];
        sort($ids);

        return SalesInvoice::query()->withoutGlobalScopes()->whereIn('id', array_values(array_unique($ids)))->orderBy('id')->lockForUpdate()->get()->keyBy(fn (SalesInvoice $row) => (string) $row->getKey());
    }

    /**
     * Id akar rantai amend dan revisi lain yang lebih awal dari faktur ini (kosong bila faktur ini bukan hasil amend).
     *
     * @return list<string>
     */
    private function earlierFamilyIds(SalesInvoice $invoice): array {
        $rootId = $invoice->amended_from_id;
        if ($rootId === null) {
            return [];
        }

        $ids = DB::table('sales_invoices')
            ->where('amended_from_id', $rootId)
            ->where('id', '<', (string) $invoice->getKey())
            ->whereNull('deleted_at')
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $ids[] = (string) $rootId;

        return array_values(array_unique($ids));
    }

    /**
     * Sasaran yang diganti dan baris riwayatnya, dibaca pada baris terkunci.
     *
     * @param  Collection<string, SalesInvoice>  $family
     * @return array{0: SalesInvoice, 1: SalesInvoiceTaxInvoice}
     */
    private function resolveTarget(SalesInvoice $locked, Collection $family): array {
        $own = $this->activeEntry($locked);
        if ($own !== null) {
            return [$locked, $own];
        }
        if ($this->hasColumnSerial($locked)) {
            throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.no_history')]);
        }

        $found = [];
        foreach ($family as $row) {
            if ($row->getKey() === $locked->getKey()) {
                continue;
            }
            $entry = $this->activeEntry($row);
            if ($entry !== null) {
                $found[] = [$row, $entry];
            }
        }

        if (\count($found) > 1) {
            throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.ambiguous_target')]);
        }
        if ($found === []) {
            throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.no_replace_target')]);
        }

        return $found[0];
    }

    private function assertBranch(SalesInvoice $invoice): void {
        app(FinanceBranchAccess::class)->assertCanActOn($invoice, 'tax_invoice', __('finances/salesInvoice.validation.branch_forbidden'));
    }

    /**
     * Izin `issue_tax_invoice` "hanya milik sendiri" juga berlaku untuk faktur sasaran lintas amend: Faktur Pajaknya ikut
     * ditandai diganti dan kolomnya dikosongkan, jadi faktur itu harus dibuat pengguna ini.
     * Izin dibaca dari session (`FinancePermission`); tanpa session pemeriksaan ini menolak (gagal aman).
     */
    private function assertTargetOwnership(SalesInvoice $target): void {
        if (! FinancePermission::allows(SalesInvoice::class, 'issue_tax_invoice', $target)) {
            throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.replace_target_not_own')]);
        }
    }

    private function assertRecordable(SalesInvoice $invoice): void {
        if ($invoice->return_against_id !== null) {
            throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.is_return')]);
        }
        if (! TaxInvoiceRules::isPostApproval((array) $invoice->status)) {
            throw ValidationException::withMessages(['tax_invoice' => __('finances/taxInvoice.errors.status_not_allowed')]);
        }
    }

    private function activeEntry(SalesInvoice $invoice): ?SalesInvoiceTaxInvoice {
        return SalesInvoiceTaxInvoice::query()
            ->where('sales_invoice_id', $invoice->getKey())
            ->where('status', SalesInvoiceTaxInvoice::STATUS_ACTIVE)
            ->first();
    }

    /**
     * Data lama: nomor tercatat di kolom faktur tanpa baris riwayat (mis. lewat jalur lama `assignTaxInvoice`, yang sudah dihapus).
     */
    private function hasColumnSerial(SalesInvoice $invoice): bool {
        return ! empty($invoice->getRawOriginal('tax_invoice_serial_number'));
    }

    private function requireActiveEntry(SalesInvoice $invoice): SalesInvoiceTaxInvoice {
        $entry = $this->activeEntry($invoice);
        if ($entry !== null) {
            return $entry;
        }

        throw ValidationException::withMessages(['tax_invoice' => __($this->hasColumnSerial($invoice) ? 'finances/taxInvoice.errors.no_history' : 'finances/taxInvoice.errors.no_active')]);
    }

    /**
     * Periksa tanggal, keunikan nomor, dan PPN, lalu buat baris riwayat `active` untuk faktur terkunci.
     */
    private function createEntry(SalesInvoice $locked, string $kind, string $transactionCode, string $serial, string $day, ?string $replacesId, ?string $reason, ?string $replacedDay = null): SalesInvoiceTaxInvoice {
        if ($replacedDay !== null) {
            TaxInvoiceRules::assertReplacementDateWithinBounds($day, $replacedDay);
        } else {
            TaxInvoiceRules::assertDateWithinBounds($day, $locked->date);
        }
        if ($this->serialExists($serial)) {
            throw TaxInvoiceRules::duplicateSerial();
        }
        $amounts = TaxInvoiceRules::amounts($locked);
        TaxInvoiceRules::assertPpnPresent($amounts['ppn'], $transactionCode);

        /** @var SalesInvoiceTaxInvoice */
        return SalesInvoiceTaxInvoice::query()->forceCreate([
            'sales_invoice_id' => $locked->getKey(),
            'serial_number'    => $serial,
            'transaction_code' => $transactionCode,
            'tax_invoice_date' => $day,
            'kind'             => $kind,
            'status'           => SalesInvoiceTaxInvoice::STATUS_ACTIVE,
            'replaces_id'      => $replacesId,
            'dpp_amount'       => $amounts['dpp'],
            'ppn_amount'       => $amounts['ppn'],
            'reason'           => $reason,
            'recorded_by_id'   => Auth::id(),
            'recorded_at'      => now(),
        ]);
    }

    /**
     * Nomor pernah dicatat: di riwayat (semua status) atau di kolom faktur, termasuk faktur soft-delete (data lama).
     */
    private function serialExists(string $serial): bool {
        return DB::table('sales_invoice_tax_invoices')->tap(fn ($query) => TaxInvoiceRules::whereSerialIs($query, 'serial_number', $serial))->exists()
            || DB::table('sales_invoices')->tap(fn ($query) => TaxInvoiceRules::whereSerialIs($query, 'tax_invoice_serial_number', $serial))->exists();
    }

    private function changeStatus(SalesInvoiceTaxInvoice $entry, string $status, ?string $reason): void {
        $attributes = [
            'status'               => $status,
            'status_changed_by_id' => Auth::id(),
            'status_changed_at'    => now(),
        ];
        if ($status === SalesInvoiceTaxInvoice::STATUS_CANCELED) {
            $attributes['reason'] = $reason;
        }

        $entry->forceFill($attributes)->save();
    }

    /**
     * Salin baris `active` ke kolom faktur lewat query builder (tanpa hook model; `submitted_at` tidak bergeser).
     */
    private function writeColumns(SalesInvoice $invoice, SalesInvoiceTaxInvoice $entry): void {
        DB::table('sales_invoices')->where('id', $invoice->getKey())->update([
            'tax_invoice_transaction_code' => $entry->transaction_code,
            'tax_invoice_serial_number'    => $entry->serial_number,
            'tax_invoice_date'             => TaxInvoiceRules::storedDate($entry->tax_invoice_date->toDateString()),
            'tax_invoice_dpp_amount'       => $entry->dpp_amount,
            'tax_invoice_ppn_amount'       => $entry->ppn_amount,
            'tax_invoice_ppnbm_amount'     => 0,
            'updated_at'                   => now(),
        ]);
    }

    private function clearColumns(SalesInvoice $invoice): void {
        DB::table('sales_invoices')->where('id', $invoice->getKey())->update([...$this->emptyColumns(), 'updated_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyColumns(): array {
        return TaxInvoiceRules::emptyColumns();
    }

    /**
     * Isi kolom Faktur Pajak untuk audit: dari faktur (nilai tersimpan) atau dari baris riwayat yang akan disalin.
     *
     * @return array<string, mixed>
     */
    private function columnsOf(SalesInvoice|SalesInvoiceTaxInvoice $source, ?SalesInvoice $invoice = null): array {
        if ($source instanceof SalesInvoiceTaxInvoice) {
            return [
                'tax_invoice_transaction_code' => $source->transaction_code,
                'tax_invoice_serial_number'    => $source->serial_number,
                'tax_invoice_date'             => $source->tax_invoice_date->toDateString(),
                'tax_invoice_dpp_amount'       => $source->dpp_amount,
                'tax_invoice_ppn_amount'       => $source->ppn_amount,
                'tax_invoice_ppnbm_amount'     => 0,
            ];
        }

        return [
            'tax_invoice_transaction_code' => $source->getRawOriginal('tax_invoice_transaction_code'),
            'tax_invoice_serial_number'    => $source->getRawOriginal('tax_invoice_serial_number'),
            'tax_invoice_date'             => $source->getRawOriginal('tax_invoice_date'),
            'tax_invoice_dpp_amount'       => (float) $source->getRawOriginal('tax_invoice_dpp_amount'),
            'tax_invoice_ppn_amount'       => (float) $source->getRawOriginal('tax_invoice_ppn_amount'),
            'tax_invoice_ppnbm_amount'     => (float) $source->getRawOriginal('tax_invoice_ppnbm_amount'),
        ];
    }
}
