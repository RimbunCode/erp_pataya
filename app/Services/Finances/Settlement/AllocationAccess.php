<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PaymentAllocation;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use Illuminate\Database\Eloquent\Model;

/**
 * Izin dan cabang untuk antarmuka alokasi (Finance Fase 4, Task 10; Requirement 11.4). Satu titik yang dipakai
 * controller (menolak) dan panel (menampilkan aksi). `PaymentAllocation` hanya punya izin `select`/`read`, jadi aksinya
 * juga menuntut izin dokumen pemiliknya:
 *
 * - pakai uang muka: `submit` pada Payment Entry (aksi ini memposting jurnal);
 * - pakai kredit retur: `submit` pada jenis invoice returnya;
 * - balik alokasi: `cancel` pada Payment Entry (uang muka) atau pada jenis invoice retur sumbernya (nota kredit);
 * - faktur tujuan: `read` pada jenisnya.
 */
final class AllocationAccess {
    public function __construct(private readonly FinanceBranchAccess $branches) {}

    public function canViewAllocations(): bool {
        return FinancePermission::allows(PaymentAllocation::class, 'select');
    }

    /**
     * Baris alokasi tersimpan pada draft boleh dilihat (dan karenanya ditulis ulang) pengguna ini: izin melihat alokasi
     * serta izin dan cabang fakturnya. Posisi sakelar diperiksa pemanggil.
     *
     * @param  array<string, mixed>  $line
     */
    public function canSeeDraftLine(array $line): bool {
        $class = $line['document_type'] ?? null;

        return \in_array($class, [SalesInvoice::class, PurchaseInvoice::class], true)
            && $this->canViewAllocations()
            && $this->canSelectDocument($class, (string) ($line['document_id'] ?? ''));
    }

    /**
     * Punya salah satu izin kerja pada Payment Entry.
     *
     * @param  list<string>  $actions
     */
    public function canWorkOnPayments(array $actions): bool {
        foreach ($actions as $action) {
            if (FinancePermission::onlyCreator(PaymentEntry::class, $action) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Faktur dari input pengguna boleh dilihat: cabangnya boleh diakses dan jenisnya boleh di-`select` (termasuk izin
     * "hanya milik sendiri"). Id yang tidak ditemukan lolos hanya saat tidak ada pembatasan cabang.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    public function canSelectDocument(string $class, string $id): bool {
        return $this->canTouch($class, $id, 'select');
    }

    /**
     * Faktur pada pratinjau form Payment Entry boleh dilihat: cabangnya dapat DIJANGKAU pengguna (aturan simpan Payment
     * Entry, keputusan pemilik produk 11 Desember 2026), bukan hanya cabang aktif, dan jenisnya boleh di-`select` (termasuk
     * izin "hanya milik sendiri"). Faktur di luar jangkauan dan id yang tidak ada dijawab sama bagi pengguna berbatas; faktur di cabang miliknya yang dinonaktifkan lolos ke pratinjau agar penentu cabang memberi pesan "cabang nonaktif" (sama dengan simpan).
     * Khusus pratinjau; aksi uang muka dan kredit tetap memakai `canUseTarget` (cabang aktif).
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    public function canPreviewDocument(string $class, string $id): bool {
        if (FinancePermission::onlyCreator($class, 'select') === null || ! $this->branches->ownsOrUnrestrictedDocument($class, $id)) {
            return false;
        }
        $document = $class::query()->withoutGlobalScope('branch')->find($id);

        return $document === null || FinancePermission::allows($class, 'select', $document);
    }

    public function canApplyAdvance(PaymentEntry $payment): bool {
        return $this->canAct(PaymentEntry::class, 'submit', $payment);
    }

    public function canAllocateCredit(Model $return): bool {
        return ($return instanceof SalesInvoice || $return instanceof PurchaseInvoice)
            && $return->getAttribute('return_against_id') !== null
            && $this->canAct($return::class, 'submit', $return);
    }

    /**
     * Alokasi `invoice` hanya dibalik lewat pembatalan pembayarannya (Requirement 5.7).
     *
     * @param  Model|null  $owner  pemilik jurnalnya (Payment Entry atau retur) bila pemanggil sudah memuatnya
     * @param  Model|null  $target  faktur tujuannya bila pemanggil sudah memuatnya
     */
    public function canReverse(PaymentAllocation $allocation, ?Model $owner = null, ?Model $target = null): bool {
        if ($allocation->status !== PaymentAllocation::STATUS_ACTIVE || $allocation->kind === PaymentAllocation::KIND_INVOICE) {
            return false;
        }

        [$class, $id] = $allocation->kind === PaymentAllocation::KIND_CREDIT_NOTE
            ? [$allocation->source_type, $allocation->source_id]
            : [PaymentEntry::class, $allocation->payment_entry_id];
        if (! \in_array($class, [PaymentEntry::class, SalesInvoice::class, PurchaseInvoice::class], true)) {
            return false;
        }
        $owner ??= $class::query()->withoutGlobalScope('branch')->find($id);

        return $owner !== null && $this->canAct($class, 'cancel', $owner)
            && ($this->branches->isUnrestricted() || $target !== null
                ? $this->reaches($target?->getAttribute('branch_id'))
                : $this->branches->canAccessDocument((string) $allocation->allocatable_type, (string) $allocation->allocatable_id));
    }

    /**
     * Faktur tujuan dari input pengguna: cabangnya boleh diakses dan boleh dibaca. Id yang tidak ditemukan lolos hanya
     * saat tidak ada pembatasan cabang; service yang menolaknya.
     *
     * @param  class-string<SalesInvoice|PurchaseInvoice>  $class
     */
    public function canUseTarget(string $class, string $id): bool {
        return $this->canTouch($class, $id, 'read');
    }

    private function canTouch(string $class, string $id, string $action): bool {
        if (FinancePermission::onlyCreator($class, $action) === null || ! ($this->branches->isUnrestricted() || $this->branches->canAccessDocument($class, $id))) {
            return false;
        }
        $document = $class::query()->withoutGlobalScope('branch')->find($id);

        return $document === null || FinancePermission::allows($class, $action, $document);
    }

    private function canAct(string $model, string $action, Model $record): bool {
        return FinancePermission::allows(PaymentAllocation::class, 'read')
            && FinancePermission::allows($model, $action, $record)
            && $this->reaches($record->getAttribute('branch_id'));
    }

    /** Pengguna cabang utama boleh mengubah dokumen cabang lain tanpa berpindah cabang (Aturan Cabang butir 3). */
    private function reaches(mixed $branchId): bool {
        return $this->branches->isUnrestricted() || $this->branches->canAccess($branchId);
    }
}
