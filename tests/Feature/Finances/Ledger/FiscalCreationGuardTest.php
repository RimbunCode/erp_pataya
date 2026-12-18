<?php

namespace Tests\Feature\Finances\Ledger;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/**
 * Pembuatan tahun dan periode fiskal yang bersamaan tidak boleh menghasilkan data ganda atau tumpang-tindih
 * (tindak lanjut Minor audit menyeluruh, 18 Desember 2026). Kunci baris tidak berefek di SQLite; yang diuji di sini
 * adalah hasil akhirnya: pelanggaran kunci unik nama dijawab 422 (bukan galat basis data) dan pembuatan tahun
 * yang idempoten tetap berjalan.
 */
class FiscalCreationGuardTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private FiscalPeriodService $service;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([FiscalYear::class, FiscalPeriod::class]);
        $this->service = app(FiscalPeriodService::class);
    }

    private function day(string $date): CarbonImmutable {
        return CarbonImmutable::parse($date)->startOfDay();
    }

    public function test_a_year_with_an_existing_name_and_a_free_range_is_refused_with_422(): void {
        $this->service->createYear('FY-A', $this->day('2026-01-01'), $this->day('2026-12-31'));

        try {
            $this->service->createYear('FY-A', $this->day('2030-01-01'), $this->day('2030-12-31'));
            $this->fail('Nama ganda harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }
        $this->assertSame(1, FiscalYear::query()->count());
    }

    public function test_an_overlapping_year_is_refused_and_nothing_is_created(): void {
        $this->service->createYear('FY-A', $this->day('2026-01-01'), $this->day('2026-12-31'));

        $this->expectException(ValidationException::class);
        try {
            $this->service->createYear('FY-B', $this->day('2026-06-01'), $this->day('2027-05-31'));
        } finally {
            $this->assertSame(1, FiscalYear::query()->count());
        }
    }

    public function test_a_period_with_a_duplicate_name_or_overlap_is_refused(): void {
        $year = $this->service->createYear('FY-A', $this->day('2026-01-01'), $this->day('2026-12-31'));
        $this->service->createPeriod($year, 'P1', $this->day('2026-01-01'), $this->day('2026-01-31'));

        foreach ([['P1', '2026-02-01', '2026-02-28', 'name'], ['P2', '2026-01-15', '2026-02-15', 'start_date']] as [$name, $from, $to, $field]) {
            try {
                $this->service->createPeriod($year, $name, $this->day($from), $this->day($to));
                $this->fail('Harus ditolak.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors());
            }
        }
        $this->assertSame(1, FiscalPeriod::query()->count());
    }

    public function test_generating_a_year_twice_is_idempotent(): void {
        $first  = $this->service->generateYear(2031);
        $second = $this->service->generateYear(2031);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, FiscalYear::query()->where('name', '2031')->count());
        $this->assertSame(12, FiscalPeriod::query()->where('fiscal_year_id', $first->id)->count());
    }
}
