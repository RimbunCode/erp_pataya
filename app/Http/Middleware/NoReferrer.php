<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Untuk halaman yang URL-nya sendiri bersifat rahasia, mis. tautan undangan bertanda tangan (SEC-12). */
class NoReferrer {
    public function handle(Request $request, Closure $next): Response {
        $response = $next($request);
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
