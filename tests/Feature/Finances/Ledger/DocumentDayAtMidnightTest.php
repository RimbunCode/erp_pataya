<?php

namespace Tests\Feature\Finances\Ledger;

use App\Exceptions\Finances\StaleTaxRuleVersionException;
use App\Models\Core\CoreSetting;
use App\Models\Finances\Tax;
use App\Services\Finances\Currency\DocumentExchangeRateResolver;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Tax\DocumentTaxRules;
use App\Services\Finances\Tax\TaxRuleVersionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use stdClass;
use Tests\Feature\Finances\Currency\CreatesExchangeRates;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Keputusan pemilik produk 6 Desember 2026: hari jurnal, periode, kurs, versi aturan pajak, dan masa pajak membaca hari
 * dokumen yang sama, yaitu hari dalam zona waktu perusahaan. Dokumen pukul 00.30 WIB tanggal 1 (= 17.30 UTC tanggal
 * sebelumnya) memakai kurs dan versi pajak tanggal 1, bukan tanggal UTC-nya.
 */
class DocumentDayAtMidnightTest extends TestCase {
    use BuildsFinanceFixtures, CreatesExchangeRates, RefreshDatabase;

    private FiscalPeriodService $periods;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures();
        $this->seedCurrencies();
        CoreSetting::current()->forceFill(['default_currency_id' => 'IDR'])->save();
        $this->periods = app(FiscalPeriodService::class);
        $this->assertSame('Asia/Jakarta', $this->periods->companyTimezone());
    }

    /** 00.30 WIB tanggal 1 Oktober 2026 = 17.30 UTC tanggal 30 September 2026. */
    private function justAfterMidnightWib(): CarbonImmutable {
        return CarbonImmutable::parse('2026-09-30 17:30:00', 'UTC');
    }

    public function test_document_day_reads_the_company_timezone_for_instants_and_keeps_plain_dates(): void {
        $this->assertSame('2026-10-01', $this->periods->documentDay($this->justAfterMidnightWib()));
        $this->assertSame('2026-10-01', $this->periods->documentDay('2026-09-30T17:30:00Z'));
        $this->assertSame('2026-10-01', $this->periods->documentDay(new \DateTimeImmutable('2026-09-30 17:30:00', new \DateTimeZone('UTC'))));
        $this->assertSame('2026-09-30', $this->periods->documentDay('2026-09-30'), 'Tanggal saja dipakai apa adanya.');
        $this->assertSame($this->periods->businessDay(now()), $this->periods->documentDay(null));

        $booking = $this->periods->bookingDate('2026-09-30T17:30:00Z');
        $this->assertSame('2026-10-01', $this->periods->businessDay($booking), 'Hari jurnal sama dengan hari dokumen.');
    }

    public function test_exchange_rate_uses_the_document_day_in_the_company_timezone(): void {
        $this->makeRate('USD', 'IDR', '15400', '2026-09-30');
        $this->makeRate('USD', 'IDR', '15500', '2026-10-01');
        $resolver = app(DocumentExchangeRateResolver::class);

        foreach ([$this->justAfterMidnightWib(), '2026-09-30T17:30:00Z', '2026-10-01'] as $date) {
            $result = $resolver->resolve('USD', $date, null);

            $this->assertSame('15500.00000000', $result['exchange_rate'], is_string($date) ? $date : 'Carbon');
            $this->assertSame('2026-10-01', $result['exchange_rate_date']);
        }

        $this->assertSame('15400.00000000', $resolver->resolve('USD', '2026-09-30', null)['exchange_rate'], 'Tanggal 30 September tetap memakai kurs 30 September.');
    }

    public function test_tax_rule_version_uses_the_document_day_in_the_company_timezone(): void {
        $tax      = Tax::query()->create(['name' => 'PPN', 'rate' => 11]);
        $versions = app(TaxRuleVersionService::class);
        $old      = $versions->activate($versions->createDraft($tax, ['effective_from' => '2026-01-01', 'effective_to' => '2026-09-30', 'rate' => 11, 'dpp_numerator' => 11, 'dpp_denominator' => 12]));
        $new      = $versions->activate($versions->createDraft($tax, ['effective_from' => '2026-10-01', 'rate' => 12, 'dpp_numerator' => 11, 'dpp_denominator' => 12]));
        $rules    = app(DocumentTaxRules::class);
        $rows     = [['taxes' => [['id' => $tax->getKey()]]]];

        foreach ([$this->justAfterMidnightWib(), '2026-09-30T17:30:00Z'] as $date) {
            $resolved = $rules->resolveForRows($rows, [$tax->getKey() => $tax], $date);
            $this->assertSame($new->getKey(), $resolved[$tax->getKey()]->getKey(), 'Versi 1 Oktober untuk dokumen 00.30 WIB tanggal 1.');
            $this->assertSame($new->getKey(), $rules->resolveForRowsLeniently($rows, [$tax->getKey() => $tax], $date)[$tax->getKey()]->getKey());
        }
        $this->assertSame($old->getKey(), $rules->resolveForRows($rows, [$tax->getKey() => $tax], '2026-09-30')[$tax->getKey()]->getKey());

        // Approve: versi tersimpan (1 Oktober) masih berlaku untuk dokumen bertanggal 00.30 WIB tanggal 1.
        $item                      = new stdClass;
        $item->tax_id              = $tax->getKey();
        $item->tax_rule_version_id = $new->getKey();
        $rules->assertStoredVersionsCurrent([$item], $this->justAfterMidnightWib());

        // Dokumen bertanggal 30 September (sebelum tengah malam WIB) dengan versi 1 Oktober tersimpan: basi.
        $this->expectException(StaleTaxRuleVersionException::class);
        $rules->assertStoredVersionsCurrent([$item], CarbonImmutable::parse('2026-09-30 09:00:00', 'UTC'));
    }
}
