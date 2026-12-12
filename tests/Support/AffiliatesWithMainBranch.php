<?php

namespace Tests\Support;

use App\Models\Core\Branch;
use App\Models\User\User;
use App\Services\Core\BranchScopeCache;

/**
 * Tes yang memeriksa perilaku selain batas cabang memakai pengguna tanpa afiliasi cabang. Sejak SEC-10 (12 Desember 2026)
 * pengguna seperti itu tidak dapat membuka rincian dan aksi per dokumen (404, gagal-tertutup), jadi tes tersebut
 * mengafiliasikan penggunanya ke cabang utama, yang tidak dibatasi. Tes batas cabang sendiri ada di `DetailBranchScopeTest`.
 */
trait AffiliatesWithMainBranch {
    protected function affiliateWithMainBranch(User $user): Branch {
        $main = Branch::query()->withoutGlobalScope('country')
            ->whereNull('branchable_type')->where('is_main_branch', true)->first()
            ?? Branch::create(['name' => 'Cabang Utama Uji', 'code' => 'CUU', 'is_main_branch' => true]);

        $user->branches()->syncWithoutDetaching([$main->id]);
        BranchScopeCache::forget();

        return $main;
    }
}
