<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permintaan latar (polling notifikasi, lookup JSON) bukan navigasi halaman. Tanpa ini, permintaan latar yang menyelip
 * antara redirect `POST` dan `GET` tujuannya menghabiskan flash session (errors validasi, pesan), sehingga antarmuka
 * menampilkan "Berhasil" padahal data tidak tersimpan (V-20). Flash dipertahankan sampai navigasi Inertia berikutnya.
 */
class PreserveFlashOnBackgroundRequests {
    public function handle(Request $request, Closure $next): Response {
        $response = $next($request);

        if ($request->hasSession() && $this->isBackground($request)) {
            $request->session()->reflash();
        }

        return $response;
    }

    /**
     * JSON biasa (polling, lookup) atau GET Inertia yang bukan navigasi: prefetch, deferred, dan reload parsial.
     * Keterbatasan: redirect sesudah POST ber-`only` juga GET parsial, sehingga errornya bertahan satu navigasi lagi. Aplikasi
     * ini hanya memakai `only` pada `router.reload` (GET).
     */
    private function isBackground(Request $request): bool {
        if (! $request->header('X-Inertia')) {
            return $request->expectsJson();
        }

        return $request->isMethod('GET') && ($request->header('Purpose') === 'prefetch'
            || $request->hasHeader('X-Inertia-Partial-Data') || $request->hasHeader('X-Inertia-Partial-Except'));
    }
}
