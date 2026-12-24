<?php

namespace Tests\Feature\Finances\Currency;

use App\Enums\RateType;
use App\Models\Core\CoreSetting;
use App\Models\Finances\ExchangeRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/** V-17: `GET /exchangeRates/lookup` mengisi kurs form dokumen dari tabel kurs perusahaan. */
class ExchangeRateLookupTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->setUpFinanceFixtures([ExchangeRate::class]);
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
    }

    private function lookup(string $query) {
        return $this->actingAs($this->user)->withCredentials()->withCookie('lang', 'en')->getJson('/exchangeRates/lookup?' . $query);
    }

    public function test_kurs_transaction_menurut_tanggal_dokumen(): void {
        $this->makeRate('USD', 'IDR', '16000', '2026-01-02');
        $this->makeRate('USD', 'IDR', '16500', '2026-01-05');

        $this->lookup('currency=USD&date=2026-01-03')->assertOk()->assertJson(['base' => 'IDR', 'source' => 'company', 'date' => '2026-01-03']);
        $this->assertEquals(16000, $this->lookup('currency=USD&date=2026-01-03')->json('rate'));
        $this->assertEquals(16500, $this->lookup('currency=usd&date=2026-01-05')->json('rate'));
    }

    public function test_baris_kebalikan_dibalik(): void {
        $this->makeRate('IDR', 'USD', '0.00008', '2026-01-02');

        $this->assertEquals(12500, $this->lookup('currency=USD&date=2026-01-02')->assertOk()->json('rate'));
    }

    public function test_tanpa_kurs_transaction_rate_null_walau_ada_spot(): void {
        $this->makeRate('USD', 'IDR', '16000', '2026-01-02', RateType::Spot);

        $this->lookup('currency=USD&date=2026-01-02')->assertOk()->assertExactJson(['rate' => null]);
    }

    public function test_mata_uang_dasar(): void {
        $this->lookup('currency=IDR')->assertOk()->assertJson(['rate' => '1', 'source' => 'identity']);
    }

    public function test_tamu_ditolak(): void {
        Auth::logout();
        $this->withCredentials()->withCookie('lang', 'en')->getJson('/exchangeRates/lookup?currency=USD')->assertUnauthorized();
    }
}
