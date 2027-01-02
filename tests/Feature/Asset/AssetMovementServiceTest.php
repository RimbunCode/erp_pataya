<?php

namespace Tests\Feature\Asset;

use App\Enums\AssetMovementPurpose;
use App\Enums\FormStatus;
use App\Events\Asset\AssetMovementApproved;
use App\Http\Requests\Asset\AssetMovementRequest;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetLocation;
use App\Models\Asset\AssetMovement;
use App\Models\Asset\AssetMovementItem;
use App\Models\User\User;
use App\Services\Asset\AssetMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AssetMovementServiceTest extends TestCase {
    use RefreshDatabase;

    #[Test]
    public function a_movement_recorded_from_a_delivery_note_cannot_be_canceled(): void {
        foreach ([AssetMovementPurpose::RENT_OUT, AssetMovementPurpose::RETURN_FROM_RENT, AssetMovementPurpose::SELL] as $purpose) {
            $movement = AssetMovement::factory()->create(['purpose' => $purpose, 'status' => [FormStatus::APPROVED]]);
            $this->assertFalse($movement->canCancel);

            try {
                (new AssetMovementService)->cancel($movement);
                $this->fail("Pembatalan {$purpose->value} harus ditolak.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('status', $e->errors());
            }
            $this->assertSame([FormStatus::APPROVED], $movement->fresh()->status);
        }
    }

    #[Test]
    public function submit_rejects_when_source_location_mismatches_asset_current_location(): void {
        $actualLocation = AssetLocation::factory()->create();
        $wrongLocation  = AssetLocation::factory()->create();
        $asset          = Asset::factory()->create([
            'status'            => [FormStatus::ACTIVE],
            'asset_location_id' => $actualLocation->id,
        ]);
        $movement = AssetMovement::factory()->create(['purpose' => AssetMovementPurpose::TRANSFER]);
        AssetMovementItem::factory()->create([
            'asset_movement_id'  => $movement->id,
            'asset_id'           => $asset->id,
            'source_location_id' => $wrongLocation->id,
            'target_location_id' => AssetLocation::factory()->create()->id,
        ]);

        $this->expectException(ValidationException::class);
        (new AssetMovementService)->submit($movement->fresh(['items']));
    }

    #[Test]
    public function submit_rejects_when_asset_not_active(): void {
        $asset    = Asset::factory()->create(['status' => [FormStatus::DRAFT]]);
        $movement = AssetMovement::factory()->create(['purpose' => AssetMovementPurpose::TRANSFER]);
        AssetMovementItem::factory()->create([
            'asset_movement_id'  => $movement->id,
            'asset_id'           => $asset->id,
            'source_location_id' => $asset->asset_location_id,
            'target_location_id' => AssetLocation::factory()->create()->id,
        ]);

        $this->expectException(ValidationException::class);
        (new AssetMovementService)->submit($movement->fresh(['items']));
    }

    #[Test]
    public function submit_rejects_transfer_without_both_locations(): void {
        $asset    = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $movement = AssetMovement::factory()->create(['purpose' => AssetMovementPurpose::TRANSFER]);
        AssetMovementItem::factory()->create([
            'asset_movement_id'  => $movement->id,
            'asset_id'           => $asset->id,
            'source_location_id' => $asset->asset_location_id,
            'target_location_id' => null,
        ]);

        $this->expectException(ValidationException::class);
        (new AssetMovementService)->submit($movement->fresh(['items']));
    }

    #[Test]
    public function submit_rejects_issue_without_target_location(): void {
        $asset    = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $movement = AssetMovement::factory()->create(['purpose' => AssetMovementPurpose::ISSUE]);
        AssetMovementItem::factory()->create([
            'asset_movement_id'  => $movement->id,
            'asset_id'           => $asset->id,
            'target_location_id' => null,
        ]);

        $this->expectException(ValidationException::class);
        (new AssetMovementService)->submit($movement->fresh(['items']));
    }

    #[Test]
    public function submit_rejects_receipt_without_source_location(): void {
        $asset    = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $movement = AssetMovement::factory()->create(['purpose' => AssetMovementPurpose::RECEIPT]);
        AssetMovementItem::factory()->create([
            'asset_movement_id'  => $movement->id,
            'asset_id'           => $asset->id,
            'source_location_id' => null,
        ]);

        $this->expectException(ValidationException::class);
        (new AssetMovementService)->submit($movement->fresh(['items']));
    }

    #[Test]
    public function on_approved_dispatches_event(): void {
        Event::fake([AssetMovementApproved::class]);

        $movement = AssetMovement::factory()->create(['status' => [FormStatus::SUBMITTED]]);

        (new AssetMovementService)->onApproved($movement);

        Event::assertDispatched(AssetMovementApproved::class, fn ($e) => $e->movement->is($movement));
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function approved(Asset $asset, AssetMovementPurpose $purpose, array $item): AssetMovement {
        $movement = AssetMovement::factory()->create(['purpose' => $purpose, 'status' => [FormStatus::SUBMITTED]]);
        AssetMovementItem::factory()->create(['asset_movement_id' => $movement->id, 'asset_id' => $asset->id, 'source_location_id' => null, 'target_location_id' => null, 'from_custodian_id' => null, 'to_custodian_id' => null, ...$item]);
        (new AssetMovementService)->onApproved($movement->fresh());

        return $movement->fresh();
    }

    /** Keputusan pemilik produk 26 Desember 2026, no. 10 dan 41. */
    #[Test]
    public function cancel_restores_location_custodian_and_issued_status_in_reverse_order_only(): void {
        [$home, $site]     = AssetLocation::factory()->count(2)->create()->all();
        [$keeper, $worker] = User::factory()->count(2)->create()->all();
        $asset             = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => $home->id, 'custodian_id' => $keeper->id]);
        $start             = $asset->fresh()->movementState();

        $issue  = $this->approved($asset, AssetMovementPurpose::ISSUE, ['target_location_id' => $site->id, 'to_custodian_id' => $worker->id]);
        $issued = $asset->fresh()->movementState();
        $this->assertSame(['location_id' => $site->id, 'custodian_id' => $worker->id, 'issued' => true], $issued);

        $receipt = $this->approved($asset, AssetMovementPurpose::RECEIPT, ['source_location_id' => $site->id, 'target_location_id' => $home->id]);
        $this->assertSame(['location_id' => $home->id, 'custodian_id' => null, 'issued' => false], $asset->fresh()->movementState(), 'Pengembalian mengosongkan pemegang.');

        try {
            (new AssetMovementService)->cancel($issue);
            $this->fail('Perpindahan lama tidak boleh dibatalkan selagi yang lebih baru berlaku.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertNotContains(FormStatus::CANCELED, $issue->fresh()->status);

        (new AssetMovementService)->cancel($receipt);
        $this->assertSame($issued, $asset->fresh()->movementState());
        (new AssetMovementService)->cancel($issue->fresh());
        $this->assertSame($start, $asset->fresh()->movementState());
        $this->assertSame([FormStatus::ACTIVE], $asset->fresh()->status);

        (new AssetMovementService)->cancel($receipt->fresh());
        $this->assertSame($start, $asset->fresh()->movementState(), 'Pembatalan ulang tidak berefek.');
    }

    /** A-B-A: keadaan aset kembali sama, tetapi perpindahan pertama sudah bukan yang terakhir. */
    #[Test]
    public function cancel_rejects_a_movement_followed_by_others_that_restore_the_same_state_and_amend_drops_applied_state(): void {
        [$home, $site] = AssetLocation::factory()->count(2)->create()->all();
        $asset         = Asset::factory()->create(['status' => [FormStatus::ACTIVE], 'asset_location_id' => $home->id]);

        $first  = $this->approved($asset, AssetMovementPurpose::TRANSFER, ['target_location_id' => $site->id]);
        $second = $this->approved($asset, AssetMovementPurpose::TRANSFER, ['target_location_id' => $home->id]);
        $third  = $this->approved($asset, AssetMovementPurpose::TRANSFER, ['target_location_id' => $site->id]);

        try {
            (new AssetMovementService)->cancel($first);
            $this->fail('Perpindahan pertama tidak boleh dibatalkan.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        foreach ([$third, $second, $first] as $movement) {
            (new AssetMovementService)->cancel($movement->fresh());
        }
        $this->assertSame($home->id, $asset->fresh()->asset_location_id);

        $again = $this->approved($asset, AssetMovementPurpose::TRANSFER, ['target_location_id' => $site->id]);
        $this->assertNotNull($again->items()->sole()->applied_state);
        $again->forceFill(['status' => [FormStatus::CANCELED]])->saveQuietly();
        $copy = $again->load('items')->amend();
        $this->assertNull($copy->items()->sole()->applied_state);
    }

    /** Keputusan pemilik produk 26 Desember 2026 (temuan review I-5). */
    #[Test]
    public function cancel_is_rejected_once_the_asset_is_no_longer_active_or_issued(): void {
        $site  = AssetLocation::factory()->create()->id;
        $asset = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $move  = $this->approved($asset, AssetMovementPurpose::TRANSFER, ['target_location_id' => $site]);

        foreach ([[FormStatus::SCRAPPED], [FormStatus::SOLD], [FormStatus::IN_RENT], [FormStatus::IN_MAINTENANCE]] as $statuses) {
            $asset->fresh()->forceFill(['status' => $statuses])->saveQuietly();
            try {
                (new AssetMovementService)->cancel($move->fresh());
                $this->fail('Harus ditolak: ' . $statuses[0]->value);
            } catch (ValidationException $exception) {
                $this->assertSame([__('asset/movement.cancel_blocked_by_asset_status', ['code' => $asset->fresh()->code])], $exception->errors()['status']);
            }
        }
        $this->assertSame($site, $asset->fresh()->asset_location_id);
    }

    /** Keputusan pemilik produk 26 Desember 2026, no. 26. */
    #[Test]
    public function submit_rejects_a_repeated_asset_and_a_target_equal_to_the_source(): void {
        $asset  = Asset::factory()->create(['status' => [FormStatus::ACTIVE]]);
        $target = AssetLocation::factory()->create()->id;
        $cases  = ['duplicate_asset' => [$target, $target], 'same_source_and_target' => [$asset->asset_location_id]];

        foreach ($cases as $message => $targets) {
            $movement = AssetMovement::factory()->create(['purpose' => AssetMovementPurpose::TRANSFER]);
            foreach ($targets as $location) {
                AssetMovementItem::factory()->create(['asset_movement_id' => $movement->id, 'asset_id' => $asset->id, 'source_location_id' => $asset->asset_location_id, 'target_location_id' => $location]);
            }
            try {
                (new AssetMovementService)->submit($movement->fresh(['items']));
                $this->fail("Harus ditolak: {$message}.");
            } catch (ValidationException $exception) {
                $this->assertSame(__("asset/movement.{$message}", ['code' => $asset->fresh()->code]), $exception->getMessage());
            }
        }

        $row    = ['asset' => ['id' => $asset->id], 'source_location' => ['id' => $target], 'target_location' => ['id' => $target]];
        $errors = Validator::make(['purpose' => 'transfer', 'transaction_date' => '2026-12-26', 'items' => [$row, $row]], ($request = new AssetMovementRequest)->rules(), $request->messages())->errors();
        $this->assertSame([__('asset/movement.duplicate_asset')], $errors->get('items.0.asset.id'));
        $this->assertSame([__('asset/movement.same_location')], $errors->get('items.0.target_location.id'));
    }
}
