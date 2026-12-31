<?php

namespace Tests\Feature\Report;

use App\Models\Report\SalesReportRow;
use App\Services\Report\ReportDefinition;
use App\Services\Report\ReportFilter;
use App\Services\Report\ReportKpi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Ekspor memakai urutan tabel di layar (spec modul-laporan). */
class ReportExportTableOrderTest extends TestCase {
    use RefreshDatabase;

    public function test_the_table_filter_summary_has_its_texts(): void {
        app()->setLocale('id');
        $this->assertSame('Filter Tabel', __('report.export.table_filter'));
        $this->assertSame('diterapkan', __('report.export.table_filter_applied'));
        app()->setLocale('en');
        $this->assertSame('Table Filter', __('report.export.table_filter'));
        $this->assertSame('applied', __('report.export.table_filter_applied'));
    }

    public function test_the_export_rows_follow_the_table_sort(): void {
        $definition = new ReportDefinition(
            key: 'sales',
            title: 'Sales',
            permissionModel: SalesReportRow::class,
            rowModel: SalesReportRow::class,
            filterKeys: [],
            makeFilter: fn () => null,
            kpi: fn () => new ReportKpi([], 0),
            recount: fn () => [],
            kpiLabels: [],
            columns: [],
        );
        $filter = new class extends ReportFilter
        {
            public function applyTo(Builder $query): Builder {
                return $query;
            }

            public function toSummary(): array {
                return [];
            }
        };
        DB::enableQueryLog();

        $definition->rows($filter, Request::create('/', 'GET', ['sort' => 'code']));

        $this->assertMatchesRegularExpression('/order by .code. asc/', collect(DB::getQueryLog())->last()['query']);
    }
}
