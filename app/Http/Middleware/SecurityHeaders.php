<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan dasar untuk semua respons web (T-AUTH-3): cegah MIME sniffing dan pembingkaian oleh situs lain,
 * batasi Referer, dan sembunyikan versi PHP. CSP sengaja belum dipasang: Inertia/Vite memakai skrip dan gaya inline,
 * jadi kebijakannya perlu disusun dan diuji terpisah.
 */
class SecurityHeaders {
    public function handle(Request $request, Closure $next): Response {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        // Halaman berisi data pengguna tidak disimpan browser, agar Back sesudah logout tidak menampilkannya (T-AUTH-6).
        if ($request->user() && ($response->headers->has('X-Inertia') || str_starts_with((string) $response->headers->get('Content-Type'), 'text/html'))) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }
        $response->headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        return $response;
    }
}
