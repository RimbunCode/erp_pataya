<?php

namespace Tests\Unit\Report;

use App\Services\Report\ReportFilterStore;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** REP-A3: tanggal yang tidak ada di kalender atau terbalik ditolak dan tidak tersimpan. */
class ReportFilterStoreTest extends TestCase {
    /** @return array<string, array{0: string, 1: string}> */
    public static function badRanges(): array {
        return [
            'tanggal tidak ada' => ['2026-13-45', '2026-12-31'],
            'bukan Y-m-d'       => ['01-01-2026', '2026-12-31'],
            'terbalik'          => ['2026-12-31', '2026-01-01'],
        ];
    }

    #[DataProvider('badRanges')]
    public function test_a_bad_range_is_refused(string $from, string $to): void {
        $request = Request::create('/', 'GET', ['date_from' => $from, 'date_to' => $to]);
        $request->setLaravelSession(app('session.store'));

        $this->expectException(ValidationException::class);
        app(ReportFilterStore::class)->resolve($request, 'uji', ['date_from', 'date_to']);
    }
}
