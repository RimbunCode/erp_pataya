<?php

namespace Tests\Feature\Asset;

use App\Enums\FormStatus;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetValueAdjustment;
use App\Services\Asset\AssetValueAdjustmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Status aset menjaga sewa, jual, dan perbaikan (spec asset-rental-migration dan asset-maintenance-repair). */
class AssetAvailabilityGuardTest extends TestCase {
    use RefreshDatabase;

    /** @return array<string, array{FormStatus}> */
    public static function unavailable(): array {
        return [
            'draft'     => [FormStatus::DRAFT],
            'rejected'  => [FormStatus::REJECTED],
            'scrapped'  => [FormStatus::SCRAPPED],
            'rusak'     => [FormStatus::OUT_OF_ORDER],
            'perawatan' => [FormStatus::IN_MAINTENANCE],
        ];
    }

    #[DataProvider('unavailable')]
    public function test_an_unavailable_asset_cannot_be_rented_or_sold(FormStatus $status): void {
        foreach (['addRentedQuantity', 'addSoldQuantity'] as $method) {
            $asset = Asset::factory()->create(['status' => [$status]]);
            try {
                $asset->{$method}(1);
                $this->fail("{$method} harus ditolak.");
            } catch (ValidationException) {
                $this->assertSame(0.0, (float) $asset->fresh()->rental_quantity + (float) $asset->fresh()->sold_quantity);
            }
        }
    }

    /** Aset yang sedang dipegang karyawan tetap boleh (keputusan 31 Desember 2026). */
    public function test_an_issued_asset_can_still_be_rented_or_sold(): void {
        foreach (['addRentedQuantity', 'addSoldQuantity'] as $method) {
            $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE, FormStatus::ISSUED]]);
            $asset->{$method}(1);

            $this->assertSame(0.0, (float) $asset->fresh()->available_quantity);
        }
    }

    public function test_selling_a_fully_rented_asset_is_refused(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $asset->addRentedQuantity(1);

        $this->expectException(ValidationException::class);
        $asset->sell();
    }

    public function test_an_asset_with_rented_units_cannot_be_scrapped(): void {
        $asset = Asset::factory()->create(['allow_bulk_quantity' => true, 'asset_quantity' => 5, 'status' => [FormStatus::ACTIVE]]);
        $asset->addRentedQuantity(2);

        try {
            $asset->scrap();
            $this->fail('Scrap harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('asset', $e->errors());
        }
        $this->assertNotContains(FormStatus::SCRAPPED, $asset->fresh()->status);
    }

    public function test_a_rented_asset_can_be_repaired_without_becoming_available(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $asset->addRentedQuantity(1);

        $asset->setOutOfOrder();
        $this->assertEqualsCanonicalizing([FormStatus::IN_RENT, FormStatus::OUT_OF_ORDER], $asset->status);

        $asset->reactivate();
        $this->assertSame([FormStatus::IN_RENT], array_values($asset->status));
    }

    public function test_an_asset_returned_during_repair_is_not_active_until_the_repair_ends(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $asset->addRentedQuantity(1);
        $asset->setOutOfOrder();

        $asset->removeRentedQuantity(1);
        $this->assertSame([FormStatus::OUT_OF_ORDER], array_values($asset->status));

        $asset->reactivate();
        $this->assertSame([FormStatus::ACTIVE], array_values($asset->status));
    }

    public function test_an_asset_already_out_of_order_cannot_be_put_out_of_order_again(): void {
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $asset->addRentedQuantity(1);
        $asset->setOutOfOrder();

        $this->expectException(LogicException::class);
        $asset->setOutOfOrder();
    }

    public function test_a_scrapped_asset_cannot_be_revalued(): void {
        $asset      = Asset::factory()->create(['status' => [FormStatus::SCRAPPED]]);
        $adjustment = AssetValueAdjustment::factory()->create(['asset_id' => $asset->id, 'status' => [FormStatus::DRAFT]]);

        try {
            app(AssetValueAdjustmentService::class)->submit($adjustment->fresh());
            $this->fail('Pengajuan harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('asset', $e->errors());
        }
    }
}
