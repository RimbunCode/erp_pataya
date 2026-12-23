<?php

namespace App\Http\Controllers\Finances;

use App\Enums\RateType;
use App\Exceptions\Finances\NoExchangeRateException;
use App\Http\Controllers\Controller;
use App\Services\Finances\Currency\FxEngine;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Kurs Transaction dari tabel kurs perusahaan untuk mengisi form dokumen valas (keputusan pemilik produk 21 Desember
 * 2026: sumber utama tabel kurs perusahaan, Frankfurter hanya cadangan; V-17, V-23). Hanya baca; kurs yang dipakai
 * dokumen tetap diputuskan server saat simpan (`DocumentExchangeRateResolver`).
 */
class ExchangeRateLookupController extends Controller {
    public function __invoke(Request $request, FxEngine $fx, FiscalPeriodService $periods): JsonResponse {
        $data = $request->validate([
            'currency' => ['required', 'string', 'max:10'],
            'date'     => ['nullable', 'date'],
        ]);

        $base = $fx->baseCurrency();
        if ($base === null) {
            return response()->json(['rate' => null]);
        }
        if (strtoupper($data['currency']) === strtoupper($base)) {
            return response()->json(['rate' => '1', 'base' => $base, 'date' => null, 'source' => 'identity']);
        }

        $day = Carbon::parse($periods->documentDay($data['date'] ?? null))->startOfDay();
        try {
            $conversion = $fx->convert('1', strtoupper($data['currency']), $base, $day, RateType::Transaction);
        } catch (NoExchangeRateException) {
            return response()->json(['rate' => null]);
        }

        return response()->json(['rate' => $conversion->rate, 'base' => $base, 'date' => $day->toDateString(), 'source' => 'company']);
    }
}
