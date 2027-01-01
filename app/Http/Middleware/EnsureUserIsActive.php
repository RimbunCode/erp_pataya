<?php

namespace App\Http\Middleware;

use App\Enums\FormStatus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pengguna nonaktif dikeluarkan pada permintaan berikutnya (spec `invite-user`, 1 Januari 2027). `UserSessionService` sudah
 * menghapus sesinya; ini menutup sesi yang tertulis tepat saat penonaktifan dan driver sesi selain database.
 */
class EnsureUserIsActive {
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response {
        if ($request->user()?->status !== FormStatus::INACTIVE) {
            return $next($request);
        }

        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            abort(401, trans('auth.disabled'));
        }

        return redirect()->route('login')->withErrors(['status' => trans('auth.disabled')]);
    }
}
