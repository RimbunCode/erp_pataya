<?php

namespace App\Services\Report\Finance;

use App\Models\Core\Branch;
use App\Services\Core\BranchScopeCache;
use Illuminate\Support\Facades\Auth;

/**
 * Cabang efektif laporan keuangan (Finance Fase 5, Requirement 1.5 dan 11.2; Q-P5-2, pemilik produk 4 Desember 2026:
 * akses laporan mengikuti izin dan cabang pengguna, cabang utama dapat mengakses semua cabang). Untuk query agregat
 * yang tidak lewat `DataTableScope::applyBranchFilter`.
 *
 * Aturan sama dengan `applyBranchFilter` (cabang aktif utama = bebas memilih; cabang aktif lain = hanya cabang itu),
 * tetapi lebih ketat pada keadaan yang tidak wajar: cabang aktif harus milik pengguna (kecuali pengguna cabang utama),
 * karena penggantian cabang di sesi tidak memeriksa keanggotaan; dan pengguna tanpa cabang aktif yang sah ditolak.
 */
final class FinanceBranchScope {
    /**
     * @param  string|null  $requested  cabang yang diminta filter; null = semua
     * @return string|null cabang yang harus dipakai query; null = semua cabang
     */
    public function resolve(?string $requested): ?string {
        $user = Auth::user();
        if ($user === null) {
            return $requested; // Proses sistem (CLI, jadwal); rute laporan selalu di belakang autentikasi.
        }

        $isMainBranchUser = BranchScopeCache::userIsMainBranch(
            $user->getKey(),
            fn () => $user->branches()->where('is_main_branch', true)->exists(),
        );

        $current = session('currentBranch');
        $branch  = $current === null ? null : Branch::query()->withoutGlobalScope('country')->select(['id', 'is_main_branch'])->find($current);

        if ($branch === null) {
            abort_unless($isMainBranchUser, 403);

            return $requested;
        }

        abort_unless($isMainBranchUser || $user->branches()->whereKey($branch->id)->exists(), 403);

        return $branch->is_main_branch ? $requested : $branch->id;
    }
}
