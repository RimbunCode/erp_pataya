<?php

namespace App\Traits;

use App\Models\Core\Branch;
use App\Services\Core\BranchAccess;
use App\Services\Core\BranchScopeCache;
use App\Services\Core\Lookup\LookupGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * @mixin Model
 */
trait HasBranch {
    protected static string $branchColumn = 'branch_id';

    public static function bootHasBranch() {
        static::addGlobalScope('branch', function (Builder $builder) {
            // Opt-in kotak "Faktur" form Payment Entry: cabang yang dapat dijangkau diterapkan oleh `LimitsFinanceBranch`.
            if (LookupGuard::acrossBranchesFor($builder->getModel()::class)) {
                return;
            }

            $user = Auth::user();
            if ($user) {
                // BranchScopeCache (statis per proses, bukan static property
                // trait ini) -- scope jalan ULANG di SETIAP query model
                // ber-HasBranch (route-model-binding halaman Show, tiap
                // relasi ber-HasBranch yang di-eager-load, tiap partial
                // reload Inertia::defer dari DataTable::showDetail()). Tanpa
                // cache, `user->branches()->exists()` ikut terulang puluhan
                // kali per request Show (ditemukan user via Clockwork).
                if (BranchAccess::isMainBranchUser($user)) {
                    return;
                }
            }

            // Gagal-tertutup (SEC-10, 12 Desember 2026): pengguna login bukan cabang utama yang cabang aktifnya tidak sah
            // (kosong, bukan miliknya, atau nonaktif) tidak mendapat baris apa pun, juga di jalur di luar penjaga
            // controller (mis. otorisasi berkas PDF). Hanya berlaku bila sesi memang memuat kunci cabang aktif (diisi
            // `AppMiddleware` untuk setiap request web); proses tanpa pengguna login tidak berubah.
            if ($user && session()->exists('currentBranch') && ! BranchAccess::usableActive($user, session('currentBranch'))) {
                $builder->whereRaw('1 = 0');

                return;
            }

            if (! session()->has('currentBranch')) {
                return;
            }

            $sessionBranchId = session('currentBranch');
            $branchId        = BranchScopeCache::branchId($sessionBranchId, function () use ($sessionBranchId) {
                // select+withoutGlobalScope('country'): global scope ini cuma
                // butuh id, tapi Branch::find() biasa memicu 2 query Country
                // tambahan (billingCountry+shippingCountry via $with Branch)
                // SETIAP query model ber-HasBranch (Asset listing eager-load
                // assetLocation nested berkali-kali) — N+1 nyata.
                return Branch::query()
                    ->withoutGlobalScope('country')
                    ->select(['id'])
                    ->find($sessionBranchId)?->id;
            });
            if (! $branchId) {
                return;
            }

            $column = $builder->getModel()->getTable() . '.' . static::getBranchColumn();
            $builder->where($column, $branchId);
        });
    }

    public static function getBranchColumn(): string {
        return static::$branchColumn;
    }

    public function scopeWithoutBranch(Builder $query): Builder {
        return $query->withoutGlobalScope('branch');
    }
}
