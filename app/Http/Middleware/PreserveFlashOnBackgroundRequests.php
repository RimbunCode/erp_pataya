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

        if ($request->hasSession() && $request->expectsJson() && ! $request->header('X-Inertia')) {
            $request->session()->reflash();
        }

        return $response;
    }
}
