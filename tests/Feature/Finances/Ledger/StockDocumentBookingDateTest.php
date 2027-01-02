<?php

namespace Tests\Feature\Finances\Ledger;

use App\Enums\FormStatus;
use App\Events\Inventory\DeliveryNoteGeneralLedgerPostingRequested;
use App\Events\Sales\Order\DocumentDeliveryStatusRecalculationRequested;
use App\Http\Controllers\Core\GlPostingStatusController;
use App\Models\Core\ApprovalScheme;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Account;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingProfile;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\Stock;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\User\Permission;
use App\Models\User\Role;
use App\Models\User\User;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Inventory\DeliveryNoteService;
use App\Services\Inventory\StockEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsFinanceFixtures;
use Tests\Support\EnablesEnginePosting;
use Tests\Support\GrantsFiscalPeriodPermissions;
use Tests\TestCase;

/**
 * Finance Fase 6, Task 11.1 (12 Desember 2026, disetujui pemilik produk): tanggal pembukuan Delivery Note dan Stock Entry
 * adalah tanggal dokumen (`FiscalPeriodService::bookingDate()`), bukan saat approve; dokumen bertanggal pada periode
 * tertutup ditolak saat approve (hanya bila `finance_enforce_fiscal_period` aktif), sebelum efek apa pun. Purchase Receipt
 * dicakup di `PurchaseReceiptApprovalWritebackTest`.
 */
class StockDocumentBookingDateTest extends TestCase {
    use BuildsFinanceFixtures, EnablesEnginePosting, GrantsFiscalPeriodPermissions, RefreshDatabase;

    private Account $stock;
    private Account $cogs;
    private Account $difference;
    private FiscalPeriodService $periods;

    protected function setUp(): void {
        parent::setUp();

        $this->setUpFinanceFixtures([PostingProfile::class, DeliveryNote::class, StockEntry::class, GlPostingStatus::class, StockLedgerEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, FiscalYear::class, FiscalPeriod::class]);
        $this->stock      = $this->makeAccount('1300', 'Persediaan', 'asset', 'debit', 'stock');
        $this->cogs       = $this->makeAccount('5100', 'HPP', 'income', 'debit', 'cost_of_goods_sold');
        $this->difference = $this->makeAccount('5900', 'Selisih Stok', 'expense', 'debit', 'stock_adjustment');
        $this->enableEnginePosting(['cost_of_goods_sold' => $this->cogs, 'stock' => $this->stock, 'stock_adjustment' => $this->difference]);

        $this->periods = app(FiscalPeriodService::class);
        foreach (array_unique([2026, now()->subDays(40)->year, now()->year]) as $year) {
            $this->periods->generateYear($year);
        }
    }

    private function pastDate(int $daysAgo = 35): string {
        return now()->subDays($daysAgo)->toDateString();
    }

    private function periodOf(string $date): FiscalPeriod {
        return $this->periods->resolve($this->periods->bookingDate($date)) ?? $this->fail("Tidak ada periode untuk {$date}");
    }

    /**
     * @return array{variant: ItemVariant, warehouse: Warehouse, itemUnit: mixed}
     */
    private function stockedVariant(float $rate = 100, float $quantity = 10): array {
        $fixture = $this->makeInventoryFixture('BK-' . Str::random(4));
        Stock::create([
            'item_variant_id'   => $fixture['variant']->id,
            'warehouse_id'      => $fixture['warehouse']->id,
            'conversion_factor' => 1,
            'item_unit_id'      => $fixture['itemUnit']->id,
            'quantity'          => $quantity,
            'stock_queue'       => [['rate' => $rate, 'quantity' => $quantity, 'is_valuated' => true, 'sle_id' => null]],
        ]);

        return $fixture;
    }

    private function deliveryNote(string $date, float $quantity = 2): DeliveryNote {
        $fixture      = $this->stockedVariant();
        $warehouseId  = $fixture['warehouse']->id;
        $permissionId = (string) Str::ulid();
        DB::table('permissions')->insert([
            'id'         => $permissionId, 'module' => 'inventory', 'name' => 'delivery_note_bk_' . Str::random(6), 'model' => DeliveryNote::class,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $id = (string) Str::ulid();
        DB::table('delivery_notes')->insert([
            'id'                 => $id,
            'code'               => 'DN-BK-' . Str::random(4),
            'created_by_id'      => $this->user->id,
            'delivery_date'      => $date,
            'reference_to_id'    => $permissionId,
            'referenceable_type' => Warehouse::class,
            'referenceable_id'   => $warehouseId,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
        DB::table('delivery_note_items')->insert([
            'id'                  => (string) Str::ulid(),
            'delivery_note_id'    => $id,
            'item_id'             => $fixture['variant']->id,
            'item_unit_id'        => $fixture['itemUnit']->id,
            'source_warehouse_id' => $warehouseId,
            'quantity'            => $quantity,
            'conversion_factor'   => 1,
            'valuation_rates'     => json_encode([]),
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        return DeliveryNote::withoutEvents(fn () => DeliveryNote::findOrFail($id));
    }

    private function stockEntry(string $date, FormStatus $status = FormStatus::SUBMITTED): StockEntry {
        $fixture = $this->makeInventoryFixture('SE-' . Str::random(4));
        $entry   = StockEntry::create([
            'code'                  => 'SE-BK-' . Str::random(4),
            'date'                  => $date,
            'type'                  => 'item_receipt',
            'status'                => [$status],
            'branch_id'             => $this->branch->id,
            'difference_account_id' => $this->difference->id,
        ]);
        $entry->items()->create([
            'item_id'             => $fixture['variant']->id,
            'item_unit_id'        => $fixture['itemUnit']->id,
            'conversion_factor'   => 1,
            'quantity'            => 5,
            'basic_rate'          => 2000,
            'target_warehouse_id' => $fixture['warehouse']->id,
        ]);

        return $entry->fresh();
    }

    private function journalOf(object $document): Journal {
        return Journal::query()->where('source_type', $document::class)->where('source_id', $document->getKey())->firstOrFail();
    }

    /** Mencegah event status pengiriman (butuh Sales Order sungguhan) berjalan; listener posting GL tetap berjalan. */
    private function fakeStatusEvents(): void {
        Event::fake([DocumentDeliveryStatusRecalculationRequested::class]);
    }

    public function test_delivery_note_is_booked_on_its_delivery_date_and_period(): void {
        $this->fakeStatusEvents();
        $date = $this->pastDate();
        $note = $this->deliveryNote($date);

        (new DeliveryNoteService)->onApproved($note);

        $journal = $this->journalOf($note);
        $this->assertSame($date, $this->periods->businessDay($journal->transaction_date));
        $this->assertSame($this->periodOf($date)->id, $journal->fiscal_period_id, 'Jurnal masuk periode tanggal dokumen, bukan periode saat approve.');
        $this->assertNotSame($this->periodOf(now()->toDateString())->id, $journal->fiscal_period_id);
        $this->assertPostingStatus($note, 'posted');
    }

    public function test_delivery_notes_around_a_month_boundary_are_booked_on_their_own_days_and_periods(): void {
        $this->fakeStatusEvents();
        $first  = $this->deliveryNote('2026-11-30');
        $second = $this->deliveryNote('2026-12-01');

        (new DeliveryNoteService)->onApproved($first);
        (new DeliveryNoteService)->onApproved($second);

        $this->assertSame('2026-11-30', $this->periods->businessDay($this->journalOf($first)->transaction_date));
        $this->assertSame('2026-12-01', $this->periods->businessDay($this->journalOf($second)->transaction_date));
        $this->assertNotSame($this->journalOf($first)->fiscal_period_id, $this->journalOf($second)->fiscal_period_id);
    }

    public function test_delivery_note_event_carries_the_approver_and_the_booking_date(): void {
        Event::fake([DocumentDeliveryStatusRecalculationRequested::class, DeliveryNoteGeneralLedgerPostingRequested::class]);
        $date = $this->pastDate();
        $note = $this->deliveryNote($date);

        (new DeliveryNoteService)->onApproved($note);

        Event::assertDispatched(DeliveryNoteGeneralLedgerPostingRequested::class, fn (DeliveryNoteGeneralLedgerPostingRequested $event) => $event->approvedById === (string) $this->user->id
            && $this->periods->businessDay($event->transactionDate) === $date);
    }

    public function test_hard_closed_period_rejects_delivery_note_approval_before_any_effect(): void {
        $this->fakeStatusEvents();
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $note     = $this->deliveryNote($date);
        $stockQty = (float) Stock::query()->sum('quantity');
        $sleCount = StockLedgerEntry::query()->count();

        try {
            (new DeliveryNoteService)->onApproved($note);
            $this->fail('Delivery Note pada periode hard close harus ditolak saat approve.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($this->periodOf($date)->name, $e->errors()['date'][0]);
            $this->assertStringContainsString('hard closed', $e->errors()['date'][0]);
        }

        $this->assertSame($stockQty, (float) Stock::query()->sum('quantity'), 'Stok tidak boleh berubah.');
        $this->assertSame($sleCount, StockLedgerEntry::query()->count());
        $this->assertSame(0, GlPostingStatus::query()->count());
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_soft_closed_period_needs_the_post_in_soft_closed_permission_for_a_delivery_note(): void {
        $this->fakeStatusEvents();
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $note = $this->deliveryNote($date);

        try {
            (new DeliveryNoteService)->onApproved($note);
            $this->fail('Pengguna tanpa izin tidak boleh menyetujui dokumen pada periode soft close.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('soft closed', $e->errors()['date'][0]);
        }
        $this->assertSame(0, Journal::query()->count());

        $this->grantFiscalPeriodPermissions($this->user, ['post_in_soft_closed']);
        (new DeliveryNoteService)->onApproved($note);

        $this->assertTrue($this->journalOf($note)->posted_in_soft_closed);
    }

    public function test_closed_period_does_not_block_a_delivery_note_when_enforcement_is_off(): void {
        $this->fakeStatusEvents();
        $date = $this->pastDate();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $note = $this->deliveryNote($date);

        (new DeliveryNoteService)->onApproved($note);

        $this->assertSame($date, $this->periods->businessDay($this->journalOf($note)->transaction_date));
    }

    public function test_status_posting_retry_rebuilds_the_delivery_note_event_on_the_document_date(): void {
        $date = $this->pastDate();
        $note = $this->deliveryNote($date);

        $controller = (new \ReflectionClass(GlPostingStatusController::class))->newInstanceWithoutConstructor();
        $method     = new \ReflectionMethod($controller, 'resolveRetryEvent');
        $status     = GlPostingStatus::create(['referenceable_type' => DeliveryNote::class, 'referenceable_id' => $note->id, 'status' => FormStatus::FAILED, 'retry_count' => 1]);

        $event = $method->invoke($controller, $status->load('referenceable'));

        $this->assertInstanceOf(DeliveryNoteGeneralLedgerPostingRequested::class, $event);
        $this->assertSame($date, $this->periods->businessDay($event->transactionDate));
        $this->assertSame((string) $this->user->id, $event->approvedById);
    }

    public function test_stock_entry_issue_submitted_in_a_hard_closed_period_leaves_no_reservation_or_code(): void {
        $date    = $this->pastDate();
        $fixture = $this->stockedVariant(100, 10);
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $entry = StockEntry::create([
            'code'      => 'TMP-SE',
            'date'      => $date,
            'type'      => 'item_issue',
            'status'    => [FormStatus::DRAFT],
            'branch_id' => $this->branch->id,
        ]);
        $entry->items()->create([
            'item_id'             => $fixture['variant']->id,
            'item_unit_id'        => $fixture['itemUnit']->id,
            'conversion_factor'   => 1,
            'quantity'            => 3,
            'basic_rate'          => 100,
            'source_warehouse_id' => $fixture['warehouse']->id,
        ]);
        $reserved = (float) Stock::query()->sum('reserved_quantity');

        try {
            app(StockEntryService::class)->submit($entry->fresh());
            $this->fail('Submit pada periode hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('hard closed', $e->errors()['date'][0]);
        }

        $this->assertSame($reserved, (float) Stock::query()->sum('reserved_quantity'), 'Stok tidak boleh tercadang.');
        $this->assertSame('TMP-SE', $entry->fresh()->code, 'Kode tidak boleh terbit.');
    }

    public function test_delivery_note_submitted_in_a_hard_closed_period_does_not_cancel_other_drafts_or_take_a_code(): void {
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $note = $this->deliveryNote($date);
        DB::table('delivery_notes')->where('id', $note->id)->update(['code' => 'TMP-DN']);
        $other = $this->deliveryNote($date);
        DB::table('delivery_notes')->where('id', $other->id)->update([
            'status'           => json_encode(['draft']), 'created_by_id' => User::factory()->create()->id,
            'referenceable_id' => $note->referenceable_id, 'referenceable_type' => $note->referenceable_type,
        ]);

        try {
            app(DeliveryNoteService::class)->submit($note->fresh());
            $this->fail('Submit pada periode hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('hard closed', $e->errors()['date'][0]);
        }

        $this->assertSame('TMP-DN', DB::table('delivery_notes')->where('id', $note->id)->value('code'));
        $this->assertStringNotContainsString('canceled', (string) DB::table('delivery_notes')->where('id', $other->id)->value('status'));
    }

    /**
     * Penjaga pembatalan (17 Desember 2026): membatalkan Stock Entry yang jurnalnya di periode hard close ditolak,
     * dan penolakan itu membatalkan seluruh transaksi (stok, SLE, dan status tidak berubah).
     */
    public function test_cancelling_a_stock_entry_with_a_journal_in_a_hard_closed_period_is_rejected_without_side_effects(): void {
        $date  = $this->pastDate();
        $entry = $this->stockEntry($date);
        app(StockEntryService::class)->onApproved($entry);
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $this->switchPeriodEnforcement();
        $quantity = (string) Stock::query()->sum('quantity');
        $ledger   = StockLedgerEntry::query()->count();

        try {
            app(StockEntryService::class)->cancel($entry->fresh());
            $this->fail('Pembatalan pada periode hard close harus ditolak.');
        } catch (ValidationException $e) {
            // Kunci `status` dan pesan hard close milik JournalVoidGuard (Stock Entry tidak punya penjaga periode saat batal sendiri).
            $this->assertArrayHasKey('status', $e->errors());
            $this->assertStringContainsString('hard closed', $e->errors()['status'][0]);
        }

        $this->assertSame(1, DB::transactionLevel(), 'Tidak boleh meninggalkan transaksi terbuka.');
        $this->assertSame($quantity, (string) Stock::query()->sum('quantity'));
        $this->assertSame($ledger, StockLedgerEntry::query()->count());
        $this->assertStringNotContainsString('canceled', (string) DB::table('stock_entries')->where('id', $entry->id)->value('status'));
        $this->assertSame('posted', (string) DB::table('journals')->where('id', $this->journalOf($entry)->id)->value('status'));
    }

    /** Keputusan pemilik produk 26 Desember 2026, no. 4 (tanggal kartu stok) dan no. 8 (transfer tanpa jurnal). */
    public function test_a_transfer_is_dated_on_its_document_date_and_cannot_be_canceled_in_a_hard_closed_period(): void {
        $date    = $this->pastDate();
        $fixture = $this->stockedVariant(100, 10);
        $target  = Warehouse::query()->create(['name' => 'Gudang Tujuan', 'code' => 'GT-' . Str::random(4), 'branch_id' => $this->branch->id]);
        $entry   = StockEntry::create(['code' => 'SE-TRF', 'date' => $date, 'type' => 'item_transfer', 'status' => [FormStatus::SUBMITTED], 'branch_id' => $this->branch->id]);
        $entry->items()->create([
            'item_id'             => $fixture['variant']->id,
            'item_unit_id'        => $fixture['itemUnit']->id,
            'conversion_factor'   => 1,
            'quantity'            => 3,
            'basic_rate'          => 100,
            'source_warehouse_id' => $fixture['warehouse']->id,
            'target_warehouse_id' => $target->id,
        ]);
        app(StockEntryService::class)->onApproved($entry->fresh());

        $rows = StockLedgerEntry::query()->where('referenceable_id', $entry->id)->get();
        $this->assertCount(2, $rows);
        $this->assertSame([$date], $rows->map(fn ($row) => $row->transaction_date->toDateString())->unique()->values()->all());
        $this->assertSame(0, Journal::query()->where('source_id', $entry->id)->count());

        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        try {
            app(StockEntryService::class)->cancel($entry->fresh());
            $this->fail('Pembatalan transfer pada periode hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('hard closed', $e->errors()['status'][0]);
        }
        $this->assertCount(2, StockLedgerEntry::query()->where('referenceable_id', $entry->id)->get());

        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $stale = $entry->fresh();
        app(StockEntryService::class)->cancel($entry->fresh());
        $this->assertContains(FormStatus::CANCELED, $entry->fresh()->status);

        // Salinan yang dimuat sebelum pembatalan tidak membalik cadangan stok dua kali.
        $reserved = fn () => (float) Stock::query()->where('item_variant_id', $fixture['variant']->id)->where('warehouse_id', $fixture['warehouse']->id)->value('reserved_quantity');
        $once     = $reserved();
        app(StockEntryService::class)->cancel($stale);
        $this->assertSame($once, $reserved());
    }

    public function test_cancelling_a_delivery_note_with_a_journal_in_a_hard_closed_period_is_rejected_without_side_effects(): void {
        $this->fakeStatusEvents();
        $date = $this->pastDate();
        $note = $this->deliveryNote($date);
        (new DeliveryNoteService)->onApproved($note);
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $this->switchPeriodEnforcement();
        $quantity = (string) Stock::query()->sum('quantity');
        $ledger   = StockLedgerEntry::query()->count();

        try {
            app(DeliveryNoteService::class)->cancel($note->fresh());
            $this->fail('Pembatalan pada periode hard close harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
            $this->assertStringContainsString('hard closed', $e->errors()['status'][0]);
        }

        $this->assertSame($quantity, (string) Stock::query()->sum('quantity'));
        $this->assertSame($ledger, StockLedgerEntry::query()->count());
        $this->assertStringNotContainsString('canceled', (string) DB::table('delivery_notes')->where('id', $note->id)->value('status'));
    }

    /**
     * @param  list<array{type: string, id: string}>  $approvers  langkah berurutan; kosong bila $withStep true memakai satu pengguna acak
     */
    private function approvalScheme(string $model, bool $withStep, array $approvers = []): void {
        $scheme = ApprovalScheme::create([
            'name'          => 'Skema ' . class_basename($model),
            'permission_id' => Permission::query()->where('model', $model)->firstOrFail()->id,
            'name_model'    => class_basename($model),
            'model'         => $model,
            'is_active'     => true,
            'trigger_on'    => 'submit',
        ]);
        if ($withStep && $approvers === []) {
            $approvers = [['type' => 'user', 'id' => User::factory()->create()->id]];
        }
        foreach ($approvers as $sequence => $approver) {
            $scheme->steps()->create([
                'sequence'          => $sequence, 'approver_type' => $approver['type'],
                'approverable_type' => $approver['type'] === 'role' ? Role::class : User::class, 'approverable_id' => $approver['id'],
            ]);
        }
    }

    public function test_submit_check_rejects_hard_closed_and_missing_periods_even_with_an_approval_scheme(): void {
        $this->switchPeriodEnforcement();
        $this->approvalScheme(DeliveryNote::class, true);
        $this->periodOf($this->pastDate())->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();

        $note = $this->deliveryNote($this->pastDate());
        foreach ([$this->pastDate(), '2001-05-05'] as $date) {
            try {
                $this->periods->assertDocumentDateCanBeSubmitted($this->periods->bookingDate($date), $this->user, $note);
                $this->fail("Submit pada {$date} harus ditolak.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('date', $e->errors());
            }
        }
    }

    public function test_submit_check_defers_soft_closed_periods_to_the_approver_when_an_approval_scheme_exists(): void {
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $this->approvalScheme(DeliveryNote::class, true);
        $note = $this->deliveryNote($date);

        // Staf tanpa izin: submit lolos (approver yang memposting dan diperiksa izinnya di onApproved).
        $this->periods->assertDocumentDateCanBeSubmitted($this->periods->bookingDate($date), $this->user, $note);
        $this->addToAssertionCount(1);

        // Tanpa skema aktif (auto-approve oleh pengirim), pengirim tanpa izin ditolak.
        $this->approvalScheme(StockEntry::class, false);
        $entry = $this->stockEntry($date);
        $this->expectException(ValidationException::class);
        $this->periods->assertDocumentDateCanBeSubmitted($this->periods->bookingDate($date), $this->user, $entry);
    }

    public function test_submit_is_rejected_before_any_effect_when_the_requester_is_the_last_approver_in_a_soft_closed_period(): void {
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $role = Role::create(['name' => 'kepala-gudang-' . Str::random(4)]);
        $this->user->roles()->attach($role->id);
        $this->actingAs($this->user);

        // Pemohon cocok dengan langkah terakhir (sebagai pengguna, lalu sebagai peran): auto-approve oleh pemohon.
        foreach ([['type' => 'user', 'id' => $this->user->id], ['type' => 'role', 'id' => $role->id]] as $approver) {
            ApprovalScheme::query()->delete();
            $this->approvalScheme(StockEntry::class, true, [['type' => 'user', 'id' => User::factory()->create()->id], $approver]);
            $entry  = $this->stockEntry($date, FormStatus::DRAFT);
            $before = DB::table('stock_entries')->where('id', $entry->id)->value('code');

            try {
                app(StockEntryService::class)->submit($entry);
                $this->fail('Submit oleh pemohon yang juga approver terakhir harus ditolak.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('soft closed', $e->errors()['date'][0]);
            }
            $this->assertSame($before, DB::table('stock_entries')->where('id', $entry->id)->value('code'));
            $this->assertSame(0, DB::table('journals')->where('source_id', $entry->id)->count());
        }
    }

    public function test_submit_is_deferred_to_the_approver_when_the_requester_only_matches_a_non_final_step(): void {
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $this->approvalScheme(StockEntry::class, true, [['type' => 'user', 'id' => $this->user->id], ['type' => 'user', 'id' => User::factory()->create()->id]]);
        $this->actingAs($this->user);

        $this->periods->assertDocumentDateCanBeSubmitted($this->periods->bookingDate($date), $this->user, $this->stockEntry($date));
        $this->addToAssertionCount(1);
    }

    public function test_stock_entry_submitted_by_staff_in_a_soft_closed_period_is_approved_by_a_permitted_approver(): void {
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_SOFT_CLOSED])->save();
        $this->approvalScheme(StockEntry::class, true);
        $entry = $this->stockEntry($date, FormStatus::DRAFT);

        app(StockEntryService::class)->submit($entry);
        $this->assertContains(FormStatus::NEED_APPROVAL, $entry->fresh()->status);

        // Approver tanpa izin ditolak oleh onApproved; approver berizin berhasil.
        try {
            app(StockEntryService::class)->onApproved($entry->fresh());
            $this->fail('Approver tanpa izin tidak boleh memposting ke periode soft close.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('soft closed', $e->errors()['date'][0]);
        }

        $approver = User::factory()->create();
        $this->grantFiscalPeriodPermissions($approver, ['post_in_soft_closed']);
        $this->actingAs($approver);
        app(StockEntryService::class)->onApproved($entry->fresh());

        $this->assertTrue($this->journalOf($entry)->posted_in_soft_closed);
    }

    public function test_stock_entry_is_booked_on_its_document_date_and_period(): void {
        $date  = $this->pastDate();
        $entry = $this->stockEntry($date);

        app(StockEntryService::class)->onApproved($entry);

        $journal = $this->journalOf($entry);
        $this->assertSame($date, $this->periods->businessDay($journal->transaction_date));
        $this->assertSame($this->periodOf($date)->id, $journal->fiscal_period_id);
    }

    public function test_hard_closed_period_rejects_stock_entry_approval_before_any_effect(): void {
        $date = $this->pastDate();
        $this->switchPeriodEnforcement();
        $this->periodOf($date)->forceFill(['status' => FiscalPeriod::STATUS_HARD_CLOSED])->save();
        $entry = $this->stockEntry($date);

        try {
            app(StockEntryService::class)->onApproved($entry);
            $this->fail('Stock Entry pada periode hard close harus ditolak saat approve.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('hard closed', $e->errors()['date'][0]);
        }

        $this->assertContains(FormStatus::SUBMITTED, $entry->fresh()->status, 'Status dokumen tidak boleh berubah.');
        $this->assertSame(0, StockLedgerEntry::query()->count());
        $this->assertSame(0, Journal::query()->count());
    }

    public function test_stock_entry_dated_outside_every_period_is_rejected_when_enforcement_is_on(): void {
        $this->switchPeriodEnforcement();
        $entry = $this->stockEntry('2001-05-05');

        try {
            app(StockEntryService::class)->onApproved($entry);
            $this->fail('Tanggal dokumen tanpa periode harus ditolak.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2001-05-05', $e->errors()['date'][0]);
        }
        $this->assertSame(0, Journal::query()->count());
    }
}
