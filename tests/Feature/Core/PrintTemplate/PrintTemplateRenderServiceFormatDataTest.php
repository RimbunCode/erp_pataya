<?php

namespace Tests\Feature\Core\PrintTemplate;

use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use App\Utils;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PrintTemplateRenderServiceFormatDataTest extends TestCase {
    protected PrintTemplateRenderService $service;

    protected function setUp(): void {
        parent::setUp();

        if (! Schema::hasTable('currencies')) {
            Schema::create('currencies', function (Blueprint $table): void {
                $table->string('code', 10)->primary();
                $table->string('name');
                $table->string('symbol')->nullable();
                $table->string('number_format')->nullable();
                $table->boolean('is_example')->default(false);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('preferences')) {
            Schema::create('preferences', function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->text('value');
                $table->boolean('is_example')->default(false);
                $table->timestamps();
            });
        }

        DB::table('currencies')->insert([
            'code'       => 'IDR',
            'name'       => 'Indonesian Rupiah',
            'symbol'     => 'Rp',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->service = app(PrintTemplateRenderService::class);
    }

    protected function formatData(array $data, array $columns, array $opts = []): array {
        $method = new \ReflectionMethod($this->service, 'formatData');

        return $method->invoke($this->service, $data, $columns, $opts);
    }

    public function test_formats_date_column(): void {
        $result = $this->formatData(
            ['due_date' => '2026-01-15T00:00:00Z'],
            ['SalesOrder' => ['due_date' => ['type' => 'date']]],
            ['model' => 'SalesOrder', 'lang' => 'en'],
        );

        $this->assertSame('15 January 2026', $result['due_date']);
    }

    public function test_formats_boolean_column_as_checkbox_input(): void {
        $result = $this->formatData(
            ['is_paid' => true],
            ['SalesOrder' => ['is_paid' => ['type' => 'boolean']]],
            ['model' => 'SalesOrder'],
        );

        $this->assertSame("<input type='checkbox' checked>", $result['is_paid']);
    }

    public function test_formats_currency_column_with_symbol(): void {
        $result = $this->formatData(
            ['amount' => 50000, 'currency' => 'IDR'],
            ['SalesOrder' => [
                'amount'   => ['type' => 'currency', 'decimalScale' => 0],
                'currency' => ['type' => 'string'],
            ]],
            ['model' => 'SalesOrder', 'currencySymbols' => ['IDR' => 'Rp']],
        );

        $this->assertSame('Rp 50.000', $result['amount']);
    }

    public function test_formats_currency_column_with_row_currency_code(): void {
        $result = $this->formatData(
            ['amount' => 50000, 'currency_code' => 'IDR'],
            ['SalesOrder' => [
                'amount'        => ['type' => 'currency', 'decimalScale' => 0],
                'currency_code' => ['hidden' => true],
            ]],
            ['model' => 'SalesOrder', 'currencySymbols' => ['IDR' => 'Rp']],
        );

        $this->assertSame('Rp 50.000', $result['amount']);
        $this->assertSame('IDR', $result['currency_code']);
    }

    public function test_separators_follow_the_template_language(): void {
        $columns = ['SalesOrder' => ['quantity' => ['type' => 'number'], 'amount' => ['type' => 'currency', 'decimalScale' => 2, 'currencyCode' => 'USD']]];
        $opts    = ['model' => 'SalesOrder', 'currencySymbols' => ['USD' => '$']];

        $english = $this->formatData(['quantity' => 1234.5, 'amount' => 10000.33], $columns, [...$opts, 'lang' => 'en']);
        $this->assertSame(['1,234.5', '$ 10,000.33'], [$english['quantity'], $english['amount']]);

        $indonesian = $this->formatData(['quantity' => 1234.5, 'amount' => 10000.33], $columns, [...$opts, 'lang' => 'id']);
        $this->assertSame(['1.234,5', '$ 10.000,33'], [$indonesian['quantity'], $indonesian['amount']]);
    }

    public function test_formats_number_column_without_symbol(): void {
        $result = $this->formatData(
            ['quantity' => 1234.5],
            ['SalesOrder' => ['quantity' => ['type' => 'number', 'decimalScale' => 1]]],
            ['model' => 'SalesOrder'],
        );

        $this->assertSame('1.234,5', $result['quantity']);
    }

    public function test_keeps_the_value_decimals_when_the_column_sets_none(): void {
        $result = $this->formatData(
            ['quantity' => '2.500000', 'price' => '10000.33', 'total' => 1000],
            ['SalesOrder' => [
                'quantity' => ['type' => 'number'],
                'price'    => ['type' => 'currency'],
                'total'    => ['type' => 'currency'],
            ]],
            ['model' => 'SalesOrder', 'defaultCurrencyCode' => 'IDR', 'currencySymbols' => ['IDR' => 'Rp']],
        );

        $this->assertSame(['quantity' => '2,5', 'price' => 'Rp 10.000,33', 'total' => 'Rp 1.000'], $result);
    }

    /** Kolom desimal dari database bertipe `numeric`; hanya kuantitas yang diformat, tahun dan angka lain tetap. */
    public function test_formats_decimal_quantity_and_leaves_zero_and_other_numbers(): void {
        $result = $this->formatData(
            ['quantity' => 2.5, 'returned_quantity' => 0, 'year' => 2026],
            ['SalesOrder' => ['quantity' => ['type' => 'numeric'], 'returned_quantity' => ['type' => 'numeric'], 'year' => ['type' => 'numeric']]],
            ['model' => 'SalesOrder'],
        );

        $this->assertSame(['quantity' => '2,5', 'returned_quantity' => 0, 'year' => 2026], $result);
    }

    public function test_applies_absolute_number_when_requested(): void {
        $result = $this->formatData(
            ['amount' => -500],
            ['SalesOrder' => ['amount' => ['type' => 'number', 'decimalScale' => 0]]],
            ['model' => 'SalesOrder', 'absoluteNumber' => true],
        );

        $this->assertSame('500', $result['amount']);
    }

    public function test_formats_string_column_with_parse_map(): void {
        $result = $this->formatData(
            ['status' => 'a'],
            ['SalesOrder' => ['status' => ['type' => 'string', 'parse' => ['a' => 'Active', 'b' => 'Blocked']]]],
            ['model' => 'SalesOrder'],
        );

        $this->assertSame('Active', $result['status']);
    }

    public function test_injects_1_based_idx_onto_relations_items(): void {
        $result = $this->formatData(
            ['items' => [['name' => 'A'], ['name' => 'B']]],
            [
                'SalesOrder' => ['items' => ['type' => 'relations', 'related' => 'Item']],
                'Item'       => ['name' => ['type' => 'string']],
            ],
            ['model' => 'SalesOrder'],
        );

        $this->assertSame(1, $result['items'][0]['idx']);
        $this->assertSame(2, $result['items'][1]['idx']);
    }

    public function test_returns_data_unchanged_when_model_has_no_columns_configured(): void {
        $data = ['foo' => 'bar'];

        $result = $this->formatData($data, [], ['model' => 'Unknown']);

        $this->assertSame($data, $result);
    }

    public function test_keeps_compound_values_and_empty_relations_as_they_are(): void {
        $data    = ['rent_date' => ['from' => '2026-12-01', 'to' => '2026-12-31'], 'branch' => null, 'note' => ['a']];
        $columns = ['SalesOrder' => [
            'rent_date' => ['type' => 'datetime'],
            'branch'    => ['type' => 'relation', 'related' => 'Branch'],
            'note'      => ['type' => 'string', 'valueTrans' => 'x'],
        ]];

        $this->assertSame($data, $this->formatData($data, $columns, ['model' => 'SalesOrder']));
    }

    public function test_translates_values_from_nested_language_files(): void {
        app()->setLocale('id');

        $result = $this->formatData(
            ['purpose' => 'transfer', 'other' => 'x'],
            ['Movement' => [
                'purpose' => ['type' => 'string', 'valueTrans' => 'asset.movement.purpose'],
                'other'   => ['type' => 'string', 'valueTrans' => 'tidak.ada'],
            ]],
            ['model' => 'Movement'],
        );

        $this->assertSame(__('asset/movement.purpose.transfer'), $result['purpose']);
        $this->assertNotSame('asset/movement.purpose.transfer', $result['purpose']);
        $this->assertSame('tidak.ada.x', $result['other']);
        // Kunci bertitik di dalam array berkas bahasa, dan awalan yang sudah benar.
        $this->assertSame('Aset Existing', Utils::translate('asset.asset.columns.asset_type.options.existing_asset'));
        $this->assertSame(__('status.draft'), Utils::translate('status.draft'));

        // Bahasa aktif punya berkasnya tetapi tidak kuncinya: ambil bahasa cadangan.
        app('translator')->addLines(['cadangan.ada' => 'x'], 'id');
        app('translator')->addLines(['cadangan.daftar' => ['a.options' => ['b' => 'Fallback']]], 'en');
        app()->setFallbackLocale('en');
        $this->assertSame('Fallback', Utils::translate('cadangan.daftar.a.options.b', 'id'));
    }
}
