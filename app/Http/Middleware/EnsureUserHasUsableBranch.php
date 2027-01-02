<?php

namespace App\Http\Middleware;

use App\Models\User\User;
use App\Services\Core\BranchAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga untuk route data yang tidak lewat `AppMiddleware` (lookup dan data model): pengguna yang semua cabangnya
 * nonaktif atau terhapus ditolak penuh (keputusan pemilik produk 13 Desember 2026, sisa SEC-19).
 */
class EnsureUserHasUsableBranch {
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response {
        // Sama dengan `AppMiddleware`: cabang aktif diisi lebih dulu. Sesi baru (mis. dari "ingat saya") belum memuatnya, dan
        // `HasBranch` hanya menyaring bila sesi punya kunci cabang aktif.
        $user = $request->user();
        if ($user instanceof User) {
            BranchAccess::activate($request->session(), $user, $request->session()->get('currentBranch'));
        }
        BranchAccess::rejectWhenNoUsableBranch($request, dataEndpoint: true);

        return $next($request);
    }
}
