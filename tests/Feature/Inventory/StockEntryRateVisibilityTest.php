<?php

namespace Tests\Feature\Inventory;

use App\Jobs\Core\SendEmailWithPdfJob;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\PrintTemplate;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Services\Core\PrintTemplate\PdfAttachmentService;
use App\Services\Core\PrintTemplate\PdfExportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsFinanceFixtures;
use Tests\TestCase;

/** Harga pokok Stock Entry hanya untuk pemegang izin buat atau ubah, di semua jalan keluarnya. */
class StockEntryRateVisibilityTest extends TestCase {
    use BuildsFinanceFixtures, RefreshDatabase;

    private const array READER = ['select' => true, 'read' => true, 'print' => true];
    private const array EDITOR = self::READER + ['write' => true, 'create' => true];

    private StockEntry $entry;
    private PrintTemplate $template;

    protected function setUp(): void {
        parent::setUp();
        $this->setUpFinanceFixtures([StockEntry::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
        $this->withoutVite();
        Storage::fake();
        // `File::initPermissions()` bentrok nama indeks SQLite dengan `Account`, jadi kolom pohonnya ditambahkan di sini.
        Schema::table('files', function (Blueprint $table): void {
            foreach (['created_by_id', 'parent_id', 'lft', 'rgt', 'depth'] as $column) {
                if (! Schema::hasColumn('files', $column)) {
                    \str_ends_with($column, '_id') ? $table->ulid($column)->nullable() : $table->unsignedBigInteger($column)->nullable();
                }
            }
        });

        $inventory = $this->makeInventoryFixture();
        $this->acting(self::EDITOR)->post(route('stockEntries.store'), [
            'date'  => now()->toDateString(), 'type' => 'item_receipt',
            'items' => [[
                'id'               => 'baris-1', 'item' => ['id' => $inventory['variant']->id], 'quantity' => 5, 'unit' => ['id' => $inventory['itemUnit']->id],
                'target_warehouse' => ['id' => $inventory['warehouse']->id], 'basic_rate' => 7149, 'conversion_factor' => 1,
            ]],
            'additional_costs' => [['id' => 'biaya-1', 'purpose' => 'Angkut', 'amount' => 8137]],
        ])->assertSessionHasNoErrors();
        // Total dokumen baru terisi saat disetujui.
        StockEntry::query()->update(['total_incoming_value' => 43882]);
        $this->entry    = StockEntry::firstOrFail();
        $this->template = PrintTemplate::create([
            'name' => 'Uji', 'name_model' => 'StockEntries', 'model' => StockEntry::class, 'is_default' => true, 'orientation' => 'portrait',
            'unit' => 'cm', 'width' => 21, 'height' => 29.7, 'used_relations' => ['items'],
            'html' => '<b>{{doc.code}}</b>{{#each doc.items}}<i>qty {{this.quantity}} nilai {{this.basic_rate}} {{this.amount}}</i>{{/each}} total {{doc.total_incoming_value}}',
        ]);
    }

    /** @param  array<string, bool>  $flags */
    private function acting(array $flags): static {
        return $this->withSession([
            'permissions'         => [StockEntry::class => [0 => [['model' => StockEntry::class, 'level' => 0, 'only_creator' => false, 'permissions' => $flags]]]],
            'permissions_version' => '0|0|0|0', 'currentBranch' => $this->branch->id,
        ])->withCookie('lang', 'en')->actingAs($this->user);
    }

    /** Angka uji (7149, 8137, dan turunannya) yang tampil di respons, dengan pemisah ribuan diabaikan. */
    private function leaks(string $content): bool {
        return \preg_match('/7149|8137|35745|43882/', \str_replace([',', '.'], '', $content)) === 1;
    }

    public function test_detail_and_print_page_hide_rates_from_readers(): void {
        foreach (['stockEntries.show' => 'stockEntry', 'stockEntries.print' => 'doc'] as $route => $prop) {
            $reader = $this->acting(self::READER)->get(route($route, $this->entry))->assertOk();
            $this->assertFalse($this->leaks((string) \json_encode($reader->inertiaProps($prop))), $route);

            $editor = $this->acting(self::EDITOR)->get(route($route, $this->entry))->assertOk();
            $this->assertTrue($this->leaks((string) \json_encode($editor->inertiaProps($prop))), $route);
        }
        $this->acting(self::READER)->get(route('stockEntries.show', $this->entry))->assertInertia(fn ($page) => $page->where('canSeeRates', false));
        $this->acting(self::EDITOR)->get(route('stockEntries.show', $this->entry))->assertInertia(fn ($page) => $page->where('canSeeRates', true));
    }

    public function test_index_does_not_offer_or_sort_by_rates(): void {
        $names = fn (array $flags) => \array_column($this->acting($flags)->get(route('stockEntries.index'))->assertOk()->inertiaProps('dataTableColumns'), 'name');

        $this->assertNotContains('total_incoming_value', $names(self::READER));
        $this->assertContains('total_incoming_value', $names(self::EDITOR));
        $this->assertFalse($this->leaks((string) \json_encode($this->acting(self::READER)->get(route('stockEntries.index', ['sort' => 'total_incoming_value']))->inertiaProps('data'))));
    }

    /** @param  array<string, bool>  $flags */
    private function downloadedHtml(array $flags): string {
        $html = '';
        $this->mock(PdfExportService::class, function ($mock) use (&$html): void {
            $mock->shouldReceive('generate')->once()->andReturnUsing(function (string $rendered) use (&$html): string {
                $html = $rendered;

                return '%PDF-uji';
            });
        });
        $this->acting($flags)->postJson(route('stockEntries.print.pdf', ['stockEntry' => $this->entry->id, 'printTemplate' => $this->template->id]))->assertOk();

        return $html;
    }

    public function test_pdf_hides_rates_from_readers_and_is_not_kept_as_the_document_pdf(): void {
        $html = $this->downloadedHtml(self::READER);
        $this->assertStringContainsString($this->entry->code, $html);
        $this->assertStringContainsString('qty 5', $html);
        $this->assertFalse($this->leaks($html), $html);
        $this->assertSame(0, Fileable::count());

        $this->assertTrue($this->leaks($this->downloadedHtml(self::EDITOR)));
        $this->assertSame(1, Fileable::where('is_generated_pdf', true)->count());
    }

    public function test_stored_pdf_with_rates_cannot_be_opened_or_mailed_by_readers(): void {
        Queue::fake();
        $file = app(PdfAttachmentService::class)->attach('%PDF-uji', $this->entry);
        $open = fn (array $flags): TestResponse => $this->acting($flags)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(route('files.preview', $file));
        $mail = fn (array $flags, array $body): TestResponse => $this->acting($flags)->from('/')->post(route('stockEntries.email.send', $this->entry), [
            'to' => 'uji@example.test', 'subject' => 'Uji', 'body' => 'Uji', ...$body,
        ]);

        $open(self::READER)->assertForbidden();
        $open(self::EDITOR)->assertOk();
        $mail(self::READER, ['include_pdf' => true])->assertForbidden();
        $mail(self::READER, ['fileIds' => [$file->id]])->assertForbidden();
        Queue::assertNothingPushed();
        $mail(self::READER, [])->assertRedirect();
        $mail(self::EDITOR, ['include_pdf' => true])->assertRedirect();
        Queue::assertPushed(SendEmailWithPdfJob::class, 2);
        $this->assertSame(1, File::count());
    }

    public function test_email_dialog_does_not_send_rates_to_readers(): void {
        $preview = fn (array $flags) => (string) $this->acting($flags)->getJson(route('stockEntries.email.preview', $this->entry))->assertOk()->getContent();

        $this->assertFalse($this->leaks($preview(self::READER)));
        $this->assertTrue($this->leaks($preview(self::EDITOR)));
    }
}
