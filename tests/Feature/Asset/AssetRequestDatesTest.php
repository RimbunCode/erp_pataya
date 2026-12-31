<?php

namespace Tests\Feature\Asset;

use App\Http\Requests\Asset\AssetRequest;
use App\Models\Asset\AssetCategory;
use App\Models\Asset\AssetLocation;
use Database\Factories\Inventory\ItemFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Form Asset: tanggal wajar dan urutannya. */
class AssetRequestDatesTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        DB::table('preferences')->insert(['key' => 'timezone', 'value' => json_encode('UTC'), 'is_example' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<string> */
    private function errorKeys(array $dates): array {
        $request = AssetRequest::create('/assets', 'POST', [
            'asset_name'     => 'Mesin',
            'asset_category' => ['id' => AssetCategory::factory()->create()->id],
            'asset_location' => ['id' => AssetLocation::factory()->create()->id],
            'item_id'        => ItemFactory::new()->create(['is_fixed_asset' => true])->id,
            ...$dates,
        ]);
        $validator = Validator::make($request->all(), $request->rules());
        $request->withValidator($validator);

        return array_keys($validator->errors()->toArray());
    }

    public static function dateCases(): array {
        return [
            'tahun 0001'                => [['purchase_date' => '0001-01-01'], ['purchase_date']],
            'tahun 9999'                => [['next_depreciation_date' => '9999-12-31'], ['next_depreciation_date']],
            'siap pakai sebelum beli'   => [['purchase_date' => '2026-05-02', 'available_for_use_date' => '2026-05-01'], ['available_for_use_date']],
            'asuransi berakhir duluan'  => [['insurance_start_date' => '2026-05-02', 'insurance_end_date' => '2026-05-01'], ['insurance_end_date']],
            'hari sama, jam lebih awal' => [['purchase_date' => '2026-05-02T15:00:00Z', 'available_for_use_date' => '2026-05-02T01:00:00Z'], []],
            'hanya salah satu diisi'    => [['available_for_use_date' => '2026-05-01', 'insurance_end_date' => '2026-05-01'], []],
        ];
    }

    #[DataProvider('dateCases')]
    public function test_dates(array $dates, array $expected): void {
        $this->assertSame($expected, $this->errorKeys($dates));
    }

    /** Nilai perolehan 0 = belum diketahui: nilai sisa baru dibandingkan sesudah nilainya ada. */
    public function test_salvage_is_compared_only_with_a_known_cost(): void {
        $input = ['calculate_depreciation' => true, 'expected_value_after_useful_life' => 100];

        $this->assertNotContains('expected_value_after_useful_life', $this->errorKeys([...$input, 'gross_purchase_amount' => 0]));
        $this->assertContains('expected_value_after_useful_life', $this->errorKeys([...$input, 'gross_purchase_amount' => 50]));
    }
}
