<?php

namespace Tests\Feature\Core\PrintTemplate;

use App\Models\Asset\Asset;
use App\Models\Finances\PaymentEntry;
use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use App\Services\Core\PrintTemplate\RelationTrackerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Nilai pilihan dicetak sebagai labelnya, bukan kunci penyimpanan. */
class PrintEnumValueTranslationTest extends TestCase {
    use RefreshDatabase;

    public function test_payment_party_and_depreciation_method_values_are_translated(): void {
        app()->setLocale('id');
        $format = new \ReflectionMethod(PrintTemplateRenderService::class, 'formatData');

        foreach ([
            [PaymentEntry::class, ['payment_type' => 'receive', 'party_type' => 'customer'], ['payment_type' => 'Terima', 'party_type' => 'Pelanggan']],
            [Asset::class, ['depreciation_method' => 'straight_line'], ['depreciation_method' => 'Garis Lurus']],
            [PaymentEntry::class, ['party_type' => null], ['party_type' => null]],
            [Asset::class, ['depreciation_method' => ''], ['depreciation_method' => '']],
        ] as [$model, $data, $expected]) {
            $columns = collect(app(RelationTrackerService::class)->validateRelations($model, [], true)['modelColumns'])->toArray();

            $this->assertSame($expected, $format->invoke(app(PrintTemplateRenderService::class), $data, $columns, ['model' => $model, 'lang' => 'id']));
        }
    }
}
