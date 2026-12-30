<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permintaan latar (polling notifikasi, lookup JSON) bukan navigasi halaman. Tanpa ini, permintaan latar yang menyelip
 * antara redirect `POST` dan `GET` tujuannya menghabiskan flash session (errors validasi, pesan), sehingga antarmuka
 * menampilkan "Berhasil" padahal data tidak tersimpan (V-20). Flash dipertahankan sampai navigasi Inertia berikutnya.
 *
 * GET lanjutan redirect dari permintaan ubah data ber-`only`/`reset` mewarisi header parsialnya, padahal ia navigasi yang
 * menampilkan flash itu. Ia ditandai di session supaya flash-nya habis di situ, tidak muncul lagi di halaman berikutnya.
 */
class PreserveFlashOnBackgroundRequests {
    private const REDIRECTED_PARTIAL = 'inertia_redirected_partial';

    public function handle(Request $request, Closure $next): Response {
        $response = $next($request);

        if (! $request->hasSession()) {
            return $response;
        }

        $partial = $request->header('X-Inertia') ? $request->header('X-Inertia-Partial-Data') : null;

        if (! $request->isMethod('GET')) {
            if ($partial !== null && $response->isRedirect()) {
                $request->session()->put(self::REDIRECTED_PARTIAL, $partial);
            }
        } elseif ($request->header('X-Inertia')) {
            // GET Inertia apa pun menghabiskan penanda, supaya sisa dari GET lanjutan yang batal tidak terpakai belakangan.
            $redirected = $request->session()->pull(self::REDIRECTED_PARTIAL);
            if ($partial !== null && $redirected === $partial) {
                return $response;
            }
        }

        if ($this->isBackground($request)) {
            $request->session()->reflash();
        }

        return $response;
    }

    /** JSON biasa (polling, lookup) atau GET Inertia yang bukan navigasi: prefetch, deferred, dan reload parsial. */
    private function isBackground(Request $request): bool {
        if (! $request->header('X-Inertia')) {
            return $request->expectsJson();
        }

        return $request->isMethod('GET') && ($request->header('Purpose') === 'prefetch'
            || $request->hasHeader('X-Inertia-Partial-Data') || $request->hasHeader('X-Inertia-Partial-Except'));
    }
}
