<?php

namespace App\Services\Report\Export;

use Illuminate\Http\ResponseTrait;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Unduhan berkas dari disk. `ResponseTrait` diperlukan karena `LanguageMiddleware` memanggil `withCookie()` pada setiap
 * respons, yang tidak dimiliki `BinaryFileResponse` bawaan.
 */
final class ExportFileResponse extends BinaryFileResponse {
    use ResponseTrait;
}
