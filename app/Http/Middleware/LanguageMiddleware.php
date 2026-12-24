<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class LanguageMiddleware {
    /** Bahasa yang tersedia; yang pertama dipakai bila bahasa browser tidak cocok. */
    public const array LOCALES = ['en', 'id'];

    /**
     * Bahasa dari cookie `lang`. Tanpa cookie (atau isinya tidak dikenal) dipakai bahasa browser, jadi tamu langsung
     * melihat halaman login dan menggantinya lewat tombol bahasa (keputusan pemilik produk 24 Desember 2026, T-AUTH-9).
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response {
        $locale = $request->cookie('lang');
        if (! \in_array($locale, self::LOCALES, true)) {
            $locale = $request->getPreferredLanguage(self::LOCALES);
            // Kode lain dalam permintaan ini membaca bahasa langsung dari cookie.
            $request->cookies->set('lang', $locale);
        }

        App::setLocale($locale);
        Carbon::setLocale($locale);

        $response = $next($request);
        $response->headers->setCookie(cookie('lang', $locale, 60 * 24 * 30));

        return $response;
    }
}
