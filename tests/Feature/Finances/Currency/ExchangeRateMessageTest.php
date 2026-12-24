<?php

namespace Tests\Feature\Finances\Currency;

use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** V-23 / T-USD-3: galat kurs terlokalkan. */
class ExchangeRateMessageTest extends TestCase {
    use RefreshDatabase;

    public function test_kurs_wajib_memakai_bahasa_aplikasi(): void {
        app()->setLocale('id');

        try {
            app(DocumentExchangeRateResolver::class)->resolve('USD', '2026-01-02', null);
            $this->fail('Harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertSame(['Kurs wajib diisi untuk mata uang selain mata uang dasar.'], $e->errors()['exchange_rate']);
        }
    }
}
