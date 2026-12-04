<?php

namespace App\Services\Finances\Settlement;

use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Batas cabang pelunasan (Finance Fase 4, Task 10; keputusan pemilik produk 4 Desember 2026, UI-1): pengguna hanya
 * melihat, membayar, dan mengalokasikan faktur dari cabang yang boleh ia akses; cabang utama mengakses semua cabang.
 *
 * Model finance tidak memakai trait `HasBranch` (global scope-nya akan ikut menyaring pembacaan berkunci di service),
 * jadi batas ini diterapkan eksplisit. Dua mekanisme yang sudah ada berbeda arti: `HasBranch`/`UserHasBranchAccess`
 * melihat cabang MILIK pengguna (`user_branch`), sedangkan `DataTableScope::applyBranchFilter` melihat cabang yang
 * sedang DIPILIH (`currentBranch`). Yang dipakai irisan keduanya (paling ketat):
 *
 * - cabang terpilih kosong atau cabang utama: pengguna cabang utama mengakses semua, pengguna lain hanya cabang miliknya;
 * - cabang terpilih bukan cabang utama: hanya cabang itu, dan hanya bila miliknya atau ia pengguna cabang utama.
 *
 * Pilihan cabang di sesi saja tidak dipercaya (`BranchController::switch` menerima id apa pun). Cabang utama = cabang
 * perusahaan (`is_main_branch` tanpa `branchable`), bukan cabang utama pelanggan/pemasok. Dokumen tanpa cabang hanya
 * dapat diakses saat tidak ada pembatasan. Tanpa pengguna login (queue, perintah server) tidak ada pembatasan.
 */
final class FinanceBranchAccess {
    /**
     * @return list<string>|null null = semua cabang; array kosong = tidak ada cabang
     */
    public function allowedBranchIds(): ?array {
        $user = Auth::user();
        if ($user === null) {
            return null;
        }

        $owned = DB::table('user_branch')
            ->join('branches', 'branches.id', '=', 'user_branch.branch_id')
            ->where('user_branch.user_id', $user->getAuthIdentifier())
            ->whereNull('branches.deleted_at')
            ->get(['branches.id', 'branches.is_main_branch', 'branches.branchable_type']);

        $isMainUser = $owned->contains(fn (object $branch): bool => (bool) $branch->is_main_branch && $branch->branchable_type === null);
        $ownedIds   = $owned->pluck('id')->map(fn (mixed $id): string => (string) $id)->values()->all();
        $selected   = session('currentBranch');
        $selected   = \is_string($selected) && $selected !== '' ? $selected : null;

        if ($selected === null || $this->isMainBranch($selected)) {
            return $isMainUser ? null : $ownedIds;
        }

        return $isMainUser || \in_array($selected, $ownedIds, true) ? [$selected] : [];
    }

    public function canAccess(mixed $branchId): bool {
        $allowed = $this->allowedBranchIds();

        return $allowed === null || (\is_string($branchId) && \in_array($branchId, $allowed, true));
    }

    /**
     * Cabang dokumen tersimpan. Argumen boleh berasal dari input pengguna; saat dibatasi, id yang tidak ditemukan sama
     * dengan tidak boleh diakses (pesan galat tidak membedakan keduanya).
     *
     * @param  class-string<Model>  $class
     */
    public function canAccessDocument(string $class, mixed $id): bool {
        $allowed = $this->allowedBranchIds();
        if ($allowed === null) {
            return true;
        }
        if (! \is_string($id) || $id === '') {
            return false;
        }

        $branchId = DB::table((new $class)->getTable())->where('id', $id)->value('branch_id');

        return $branchId !== null && \in_array((string) $branchId, $allowed, true);
    }

    /** Menyaring query menurut cabang yang boleh diakses. */
    public function scope(BuilderContract|Builder|EloquentBuilder $query, string $column = 'branch_id'): void {
        $allowed = $this->allowedBranchIds();
        if ($allowed !== null) {
            $query->whereIn($column, $allowed);
        }
    }

    /**
     * Saringan daftar alokasi (M-5): mengikuti cabang Payment Entry, atau cabang dokumen sumber bila alokasinya tanpa
     * Payment Entry (nota kredit). Faktur tujuan juga harus boleh diakses, karena baris alokasi memuat nilainya (UI-1).
     */
    public function scopeAllocations(EloquentBuilder $query): void {
        $allowed = $this->allowedBranchIds();
        if ($allowed === null) {
            return;
        }

        $table = $query->getModel()->getTable();
        $query->where(function (EloquentBuilder $origin) use ($table, $allowed): void {
            $origin->where(fn (EloquentBuilder $paid) => $paid
                ->whereNotNull("{$table}.payment_entry_id")
                ->whereExists(fn (Builder $entry) => $entry->selectRaw('1')
                    ->from('payment_entries')
                    ->whereColumn('payment_entries.id', "{$table}.payment_entry_id")
                    ->whereIn('payment_entries.branch_id', $allowed)))
                ->orWhere(fn (EloquentBuilder $credit) => $credit
                    ->whereNull("{$table}.payment_entry_id")
                    ->where(fn (EloquentBuilder $source) => $this->whereDocumentIn($source, $table, 'source', $allowed)));
        })->where(fn (EloquentBuilder $target) => $this->whereDocumentIn($target, $table, 'allocatable', $allowed));
    }

    /**
     * @param  list<string>  $allowed
     */
    private function whereDocumentIn(EloquentBuilder $query, string $table, string $morph, array $allowed): void {
        foreach ([new SalesInvoice, new PurchaseInvoice] as $invoice) {
            $documents = $invoice->getTable();
            $query->orWhere(fn (EloquentBuilder $match) => $match
                ->where("{$table}.{$morph}_type", $invoice->getMorphClass())
                ->whereExists(fn (Builder $document) => $document->selectRaw('1')
                    ->from($documents)
                    ->whereColumn("{$documents}.id", "{$table}.{$morph}_id")
                    ->whereIn("{$documents}.branch_id", $allowed)));
        }
    }

    private function isMainBranch(string $branchId): bool {
        return DB::table('branches')
            ->where('id', $branchId)
            ->where('is_main_branch', true)
            ->whereNull('branchable_type')
            ->whereNull('deleted_at')
            ->exists();
    }
}
