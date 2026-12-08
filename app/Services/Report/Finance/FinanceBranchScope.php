<?php

namespace App\Services\Report\Finance;

use App\Models\Core\Branch;
use App\Services\Core\BranchAccess;
use Illuminate\Support\Facades\Auth;

/**
 * Cabang efektif laporan keuangan (Finance Fase 5, Requirement 1.5 dan 11.2; Q-P5-2, pemilik produk 4 Desember 2026,
 * dan U-5-2, 5 Desember 2026: laporan dibatasi ke cabang yang dipilih, cabang utama dapat semua, akun tanpa cabang
 * ditolak). Untuk query agregat yang tidak lewat `DataTableScope::applyBranchFilter`.
 *
 * Aturan sama dengan `applyBranchFilter` (cabang aktif utama = bebas memilih; cabang aktif lain = hanya cabang itu),
 * tetapi lebih ketat pada keadaan yang tidak wajar: cabang aktif harus milik pengguna (kecuali pengguna cabang utama),
 * karena nilai di sesi bisa basi (SEC-9, SEC-10); dan pengguna tanpa cabang aktif yang sah ditolak. "Cabang utama"
 * hanya cabang perusahaan (SEC-11, lihat `BranchAccess`).
 *
 * Batasan: hanya berlaku untuk permintaan dengan pengguna login. Tanpa pengguna (antrean, jadwal, CLI) selalu ditolak,
 * supaya pekerjaan latar tidak diam-diam membaca semua cabang. Pekerjaan semacam itu (Task 4+) harus menentukan
 * cabangnya sendiri saat dibuat (dalam konteks pengguna) lalu memberikannya langsung ke `BalanceReader`, atau
 * menjalankan filter sebagai pengguna pemintanya, termasuk cabang aktifnya.
 */
final class FinanceBranchScope {
    /**
     * @param  string|null  $requested  cabang yang diminta filter; null = semua
     * @return string|null cabang yang harus dipakai query; null = semua cabang
     */
    public function resolve(?string $requested): ?string {
        $user = Auth::user();
        abort_if($user === null, 403);

        $isMainBranchUser = BranchAccess::isMainBranchUser($user);

        // Cadangan otomatis SEC-9 bukan pilihan pengguna (U-5-2): pengguna bukan cabang utama dianggap belum memilih.
        $current = BranchAccess::chosenBranch($user);
        $branch  = $current === null ? null : Branch::query()->withoutGlobalScope('country')
            ->select(['id', 'is_main_branch', 'is_disabled', 'branchable_type', 'branchable_id'])->find($current);

        if ($branch === null) {
            abort_unless($isMainBranchUser, 403);

            return $requested;
        }

        // Cabang nonaktif tidak bisa menjadi cabang aktif (SEC-19): gagal-tertutup, sama dengan `FinanceBranchAccess`.
        abort_if($branch->is_disabled, 403);
        abort_unless($isMainBranchUser || BranchAccess::owns($user, $branch->id), 403);

        return $branch->isCompanyMainBranch() ? $requested : $branch->id;
    }
}
