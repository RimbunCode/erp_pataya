<?php

namespace Tests\Feature\Inventory;

use App\Jobs\Core\SendEmailWithPdfJob;
use App\Models\Core\Chart;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\Log;
use App\Models\Core\NumberCard;
use App\Models\Core\PrintTemplate;
use App\Models\Core\SavedFilter;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\Inventory\StockEntry;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Inventory\Unit;
use App\Models\Inventory\Warehouse;
use App\Models\User\Permission;
use App\Services\Core\PermissionChecker;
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
        $this->setUpFinanceFixtures([StockEntry::class, Chart::class, NumberCard::class, Log::class, Unit::class, Warehouse::class, Item::class, ItemVariant::class, StockLedgerEntry::class]);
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
    private function acting(array $flags, array $alsoOn = []): static {
        $permissions = [];
        foreach ([StockEntry::class, ...$alsoOn] as $model) {
            $permissions[$model] = [0 => [['model' => $model, 'level' => 0, 'only_creator' => false, 'permissions' => $flags]]];
        }

        return $this->withSession([
            'permissions'         => $permissions,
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

        $open(self::READER)->assertNotFound();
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

    public function test_requested_relations_do_not_carry_rates(): void {
        $data = fn (array $flags) => (string) \json_encode($this->acting($flags)->get(route('stockEntries.index', ['with' => ['items', 'additionalCosts']]))->assertOk()->inertiaProps('data.data'));

        $this->assertStringContainsString('"quantity":5', $data(self::READER));
        $this->assertFalse($this->leaks($data(self::READER)), $data(self::READER));
        $this->assertTrue($this->leaks($data(self::EDITOR)));
    }

    public function test_readers_cannot_filter_by_a_child_rate(): void {
        $filter = SavedFilter::create([
            'name'   => 'Uji', 'model' => StockEntry::class, 'user_id' => $this->user->id,
            'filter' => ['root' => ['k' => 'and', 'c' => ['a' => ['k' => 'items.basic_rate', 'o' => '>', 'v' => 999999]]]],
        ]);
        $count = fn (array $flags) => \count($this->acting($flags)->get(route('stockEntries.index', ['fid' => $filter->id]))->assertOk()->inertiaProps('data.data'));

        $this->assertSame(0, $count(self::EDITOR));
        $this->assertSame(1, $count(self::READER), 'Filter atas harga pokok harus diabaikan.');
    }

    public function test_activity_log_snapshots_hide_rates_from_readers(): void {
        $log = Log::create([
            'user_id'    => $this->user->id, 'loggable_type' => StockEntry::class, 'loggable_id' => $this->entry->id, 'action' => 'updated',
            'activity'   => ['en' => 'x', 'id' => 'x'],
            'data_after' => ['reference_type' => StockEntry::class, 'reference' => ['total_incoming_value' => 43882], 'total_incoming_value' => 43882, 'items' => [['basic_rate' => 7149, 'quantity' => 5]], 'additional_costs' => [['amount' => 8137]]],
        ]);
        $read = function (array $flags) use ($log): string {
            $this->app->instance(PermissionChecker::class, new PermissionChecker([StockEntry::class => [0 => [['only_creator' => false, 'permissions' => $flags]]]]));
            request()->setUserResolver(fn () => $this->user);
            $fresh = Log::findOrFail($log->id);

            return (string) \json_encode([$fresh->toArray()['data_after'], $fresh->data_after]);
        };

        $this->assertFalse($this->leaks($read(self::READER)), $read(self::READER));
        $this->assertStringContainsString('"quantity":5', $read(self::READER));
        $this->assertTrue($this->leaks($read(self::EDITOR)));
    }

    public function test_print_template_cannot_read_rates_through_the_document_object(): void {
        $this->template->update(['html' => '{{document.code}} t={{document.total_incoming_value}} {{#each document.items}}{{this.basic_rate}} {{this.amount}}{{/each}}']);

        $html = $this->downloadedHtml(self::READER);
        $this->assertStringContainsString($this->entry->code, $html);
        $this->assertFalse($this->leaks($html), $html);
        $this->assertTrue($this->leaks($this->downloadedHtml(self::EDITOR)));
    }

    public function test_print_template_cannot_reach_rates_through_back_references_or_the_document_ref(): void {
        $this->template->update([
            'used_relations' => ['items', 'items.stockEntry'],
            'html'           => '{{doc.code}} a={{documentRef.model.total_incoming_value}} {{#each doc.items}}b={{this.stock_entry.total_incoming_value}}{{/each}} {{#each document.items}}c={{this.stock_entry.total_incoming_value}}{{/each}}',
        ]);

        $html = $this->downloadedHtml(self::READER);
        $this->assertStringContainsString($this->entry->code, $html);
        $this->assertFalse($this->leaks($html), $html);
        $this->assertTrue($this->leaks($this->downloadedHtml(self::EDITOR)));
    }

    public function test_charts_over_rates_are_refused_to_readers_even_after_a_permitted_user_cached_them(): void {
        $chart = Chart::create([
            'chart_name'    => 'HPP', 'model_class' => StockEntry::class, 'chart_source_type' => 'group_by', 'group_by_based_on' => 'type',
            'group_by_type' => 'sum', 'aggregate_function_based_on' => 'total_incoming_value', 'visual_type' => 'bar',
        ]);
        $data = fn (array $flags) => $this->acting($flags, [Chart::class])->postJson(route('charts.getData', $chart));

        $this->assertTrue($this->leaks((string) $data(self::EDITOR)->assertOk()->getContent()));
        $data(self::READER)->assertForbidden();
    }

    public function test_chart_form_refuses_a_restricted_group_column(): void {
        // Izin membuat chart sama; yang berbeda hanya izin atas Stock Entry.
        $save = fn (array $flags, string $column) => $this->acting($flags, [Chart::class])->withSession(['permissions' => [
            StockEntry::class => [0 => [['model' => StockEntry::class, 'level' => 0, 'only_creator' => false, 'permissions' => $flags]]],
            Chart::class      => [0 => [['model' => Chart::class, 'level' => 0, 'only_creator' => false, 'permissions' => self::EDITOR]]],
        ]])->postJson(route('charts.store'), [
            'chart_name'        => 'Grup ' . $column, 'model' => ['id' => Permission::where('model', StockEntry::class)->value('id'), 'model' => StockEntry::class],
            'chart_source_type' => 'group_by', 'group_by_based_on' => $column, 'group_by_type' => 'count', 'visual_type' => 'bar',
        ]);

        foreach (['total_incoming_value', 'TOTAL_INCOMING_VALUE', 'additionalCosts'] as $column) {
            $save(self::READER, $column)->assertUnprocessable()->assertJsonValidationErrors('group_by_based_on');
        }
        $save(self::READER, 'type')->assertRedirect();
        $save(self::EDITOR, 'total_incoming_value')->assertRedirect();
    }

    public function test_widgets_over_rates_are_refused_to_readers_even_after_a_permitted_user_cached_them(): void {
        $card = NumberCard::create([
            'label' => 'HPP', 'model_class' => StockEntry::class, 'function' => 'sum', 'aggregate_function_based_on' => 'total_incoming_value',
        ]);
        $value = fn (array $flags) => $this->acting($flags, [NumberCard::class])->postJson(route('numberCards.getValue', $card));

        $this->assertSame(43882, (int) $value(self::EDITOR)->assertOk()->json('value'));
        $value(self::READER)->assertForbidden();

        $list = fn (array $flags) => (string) $this->acting($flags)->postJson(route('dashboard.quickList'), [
            'model'   => StockEntry::class, 'columns' => ['code', 'total_incoming_value'],
            'filters' => [['total_incoming_value', '>', 1]], 'sort_by' => 'total_incoming_value',
        ])->assertOk()->getContent();
        $this->assertFalse($this->leaks($list(self::READER)));
        $this->assertTrue($this->leaks($list(self::EDITOR)));
    }
}
