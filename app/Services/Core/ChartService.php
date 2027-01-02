<?php

namespace App\Services\Core;

use App\Enums\Permission;
use App\Models\Core\Chart;
use App\Models\Scopes\DataTableScope;
use App\Services\Core\CustomChartSource\CustomChartSourceRegistry;
use App\Services\Core\Lookup\LookupColumns;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;

/**
 * Dispatcher 3 jalur TERPISAH TOTAL (mirror ERPNext `dashboard_chart.py::get()`):
 * time-series (count/sum/average + timeseries=true), group_by (kategorikal,
 * BUKAN per waktu — fix bug lama `WidgetController::getChartData()` yang
 * selalu jatuh ke count-by-time), heatmap. Ketiganya tidak saling memanggil.
 */
class ChartService {
    /**
     * Optimasi dashboard: redam query agregat berulang lintas-request/user.
     * group_by IKUT di-cache (Requirement G) — satu-satunya bagian output
     * yang bergantung identitas user (resolveGroupLabels: label relasi
     * di-resolve HANYA kalau user punya Select ke model relasinya) direduksi
     * jadi SATU boolean di cache key (lihat getGroupByChartConfig()), bukan
     * checker/user id utuh — aman di-share lintas user dengan izin yang sama.
     */
    protected int $cacheDuration = 120;

    public function __construct(private CustomChartSourceRegistry $customSources) {}

    /**
     * @param  array<string,mixed>  $filters  filter tree (FilterEvaluator)
     * @param  string  $viewerScope  penanda konteks pemirsa untuk kunci cache (`WidgetSourceAccess::cacheScope()`)
     * @param  string|null  $creatorId  batasi pada data buatan pengguna ini (`WidgetSourceAccess::creatorScope()`)
     * @param  Request|null  $request  pengguna yang membuka chart; menentukan label relasi pada chart pengelompokan
     */
    public function getData(Chart $chart, array $filters, PermissionChecker $checker, array $config = [], string $viewerScope = '', ?string $creatorId = null, ?Request $request = null): array {
        if ($chart->chart_source_type === 'custom') {
            return $this->customSources->resolve($chart->method, $filters);
        }

        if ($chart->chart_source_type === 'group_by') {
            return $this->getGroupByChartConfig($chart, $filters, $checker, $viewerScope, $creatorId, $request);
        }

        if ($chart->visual_type === 'heatmap') {
            return $this->getHeatmapChartConfig($chart, $filters, $config['heatmap_year'] ?? null, $viewerScope, $creatorId);
        }

        return $this->getTimeSeriesChartConfig($chart, $filters, $config, $viewerScope, $creatorId);
    }

    /**
     * Requirement 5: agregat per NILAI DISTINCT `group_by_based_on`
     * (BUKAN per periode waktu), urut desc, limit `number_of_groups`.
     */
    private function getGroupByChartConfig(Chart $chart, array $filters, PermissionChecker $checker, string $viewerScope, ?string $creatorId, ?Request $request): array {
        $modelClass = WidgetSourceAccess::canonical($chart->model_class);
        if ($modelClass === null) {
            return ['labels' => [], 'datasets' => []];
        }

        // `group_by_based_on` bisa berupa nama RELASI (mis. 'dashboard', bukan
        // 'dashboard_id') — kolom SQL utk GROUP BY adalah FK fisiknya. Nama
        // kolom hanya diterima bila kolom sah milik model sumber:
        // hanya kolom model yang diterima (`WidgetSourceAccess::groupByColumn`).
        $group = WidgetSourceAccess::groupByColumn($modelClass, $chart->group_by_based_on);
        if ($group === null) {
            return ['labels' => [], 'datasets' => []];
        }
        $sqlColumn     = $group['column'];
        $meta          = $group['meta'];
        $columns       = collect($modelClass::getColumns(1))->keyBy('name')->all();
        $aggregateless = ($chart->group_by_type ?? 'count') === 'count';
        if (! $aggregateless && LookupColumns::match($modelClass, $chart->aggregate_function_based_on) === null) {
            return ['labels' => [], 'datasets' => []];
        }

        // Requirement G: resolveGroupLabels() cuma bergantung PADA SATU
        // boolean identitas user — izin Select ke model relasi kolom
        // group-by-nya (kalau memang kolomnya tipe relasi; formStatus &
        // kolom biasa TIDAK pernah bergantung permission sama sekali).
        // Cache key ikut boolean ini (BUKAN checker/user id) — aman
        // di-share ke user LAIN dengan hasil `can()` yang sama, tanpa perlu
        // "identitas" checker yang bisa dibangun manual lepas dari session.
        $relatedClass     = ($meta['type'] ?? null) === 'relation' ? ($meta['related'] ?? null) : null;
        $canSelectRelated = $this->canReadRelated($relatedClass, $checker, $request);

        $cacheKey = 'chart_group_by:' . $chart->id . ':' . $chart->updated_at?->timestamp
            . ':' . (int) $canSelectRelated . ':' . md5(json_encode($filters)) . ':' . $viewerScope;

        return Cache::remember($cacheKey, $this->cacheDuration, function () use ($chart, $modelClass, $filters, $columns, $sqlColumn, $meta, $canSelectRelated, $creatorId) {
            $query = $modelClass::query();
            DataTableScope::applyBranchFilter($query);
            WidgetSourceAccess::constrainToViewer($query, $creatorId);
            (new FilterEvaluator($columns))->apply($query, $filters);

            $grammar  = $query->getQuery()->getGrammar();
            $aggFunc  = $chart->group_by_type ?? 'count';
            $aggField = $aggFunc === 'count' ? '*' : $grammar->wrap($chart->aggregate_function_based_on);
            $alias    = 'agg_value';

            $selectRaw = match ($aggFunc) {
                'sum'     => "SUM({$aggField}) as {$alias}",
                'average' => "AVG({$aggField}) as {$alias}",
                default   => "COUNT(*) as {$alias}",
            };

            // Beberapa isi `status` (array JSON) berlabel sama: digabung dulu, baru dibatasi jumlah grupnya.
            $isStatus = in_array($meta['type'] ?? null, ['formStatus', 'formStatuses'], true);

            $rows = $query
                ->selectRaw($grammar->wrap($sqlColumn) . " as group_key, COUNT(*) as group_size, {$selectRaw}")
                ->groupBy($sqlColumn)
                ->orderByDesc($alias)
                ->when($chart->number_of_groups && ! $isStatus, fn ($q) => $q->limit($chart->number_of_groups))
                ->get();

            $labels = $this->resolveGroupLabels($rows->pluck('group_key')->all(), $meta, $canSelectRelated);
            $values = $rows->pluck($alias)->map(fn ($v) => (float) $v)->all();

            if ($isStatus) {
                $groups = collect($labels)->zip($values, $rows->pluck('group_size'))
                    ->groupBy(fn ($row) => $row[0])
                    ->map(fn ($same) => $aggFunc === 'average'
                        ? $same->sum(fn ($row) => $row[1] * $row[2]) / $same->sum(fn ($row) => $row[2])
                        : (float) $same->sum(fn ($row) => $row[1]))
                    ->sortDesc()
                    ->when($chart->number_of_groups, fn ($all) => $all->take($chart->number_of_groups));
                $labels = $groups->keys()->all();
                $values = $groups->values()->all();
            }

            return [
                'labels'   => $labels,
                'datasets' => [['name' => $chart->chart_name, 'values' => $values]],
            ];
        });
    }

    /**
     * Label relasi hanya untuk pengguna yang boleh membaca penuh model relasinya (aturan yang sama dengan model
     * sumber: model terbatas wajib izin baca penuh, `only_creator` tidak cukup). Tanpa request (proses sistem) hanya
     * model biasa yang diizinkan lewat `$checker`.
     */
    private function canReadRelated(mixed $related, PermissionChecker $checker, ?Request $request): bool {
        $canonical = WidgetSourceAccess::canonical($related);
        if ($canonical === null) {
            return false;
        }
        if ($request !== null) {
            return WidgetSourceAccess::canReadFully($request, $canonical);
        }

        return ! WidgetSourceAccess::isRestricted($canonical) && $checker->can($canonical, Permission::Select);
    }

    /**
     * Kunci gaya frontend (`helpdesk.ticket.status...`) menunjuk berkas di subfolder `lang/`, yang di PHP ditulis
     * `helpdesk/ticket...`; tanpa ini labelnya tampil sebagai kunci mentah (T-LANG-1).
     */
    private function translateValue(string $key): string {
        return __(Lang::has($key) ? $key : preg_replace('/\./', '/', $key, 1));
    }

    /**
     * Requirement 5.3: label relasi HANYA di-resolve kalau user punya
     * Select ke model relasinya — kalau tidak, nilai mentah (FK id) apa
     * adanya, TIDAK ada lookup ke model relasi sama sekali.
     *
     * Kolom `formStatus`/`formStatuses` (mis. `status`, JSON-array cast dari
     * enum FormStatus) ditangani TERPISAH: `GROUP BY` di getGroupByChartConfig()
     * mengelompokkan berdasar representasi JSON MENTAH per baris (mis.
     * `["draft"]`), bukan nilai status bersih — tanpa ini, label chart tampil
     * sebagai JSON mentah alih-alih "Draft". Dipetakan lewat `valueTrans`
     * milik kolom (metadata SAMA yang dipakai FE utk translate value biasa,
     * lihat getColumns() — utk `status` selalu `valueTrans: "status"`,
     * cocok dgn `FormStatus::label()`: `__("status.{value}")`).
     */
    private function resolveGroupLabels(array $rawKeys, ?array $columnMeta, bool $canReadRelated): array {
        if (in_array($columnMeta['type'] ?? null, ['formStatus', 'formStatuses'], true) && ! empty($columnMeta['valueTrans'])) {
            return array_map(function ($k) use ($columnMeta) {
                if ($k === null) {
                    return 'Not Specified';
                }
                $decoded = json_decode((string) $k, true);
                $value   = is_array($decoded) ? ($decoded[0] ?? null) : $k;

                return $value !== null ? $this->translateValue("{$columnMeta['valueTrans']}.{$value}") : $k;
            }, $rawKeys);
        }

        if (($columnMeta['type'] ?? null) !== 'relation' || empty($columnMeta['related'])) {
            return array_map(fn ($k) => $k ?? 'Not Specified', $rawKeys);
        }

        $related = $columnMeta['related'];
        if (! $canReadRelated) {
            return array_map(fn ($k) => $k ?? 'Not Specified', $rawKeys);
        }

        if (! class_exists($related)) {
            return array_map(fn ($k) => $k ?? 'Not Specified', $rawKeys);
        }

        // Heuristik title field: templateLink() model relasi berbentuk ':field'
        // sederhana (mis. ':title', ':label') -> field itu dipakai sbg label.
        // Template majemuk (mis. Widget lama '<title>:name (:type)...') tidak
        // cocok pola ini, fallback ke id mentah (degradasi wajar, bukan bug).
        $template   = method_exists($related, 'templateLink') ? $related::templateLink() : null;
        $titleField = (is_string($template) && preg_match('/^:(\w+)$/', $template, $m)) ? $m[1] : null;

        if (! $titleField) {
            return array_map(fn ($k) => $k ?? 'Not Specified', $rawKeys);
        }

        $rows = $related::query()->whereIn((new $related)->getKeyName(), array_filter($rawKeys))->pluck($titleField, (new $related)->getKeyName());

        return array_map(fn ($k) => $k === null ? 'Not Specified' : ($rows[$k] ?? $k), $rawKeys);
    }

    /**
     * Requirement 6: count per hari dalam `heatmap_year`.
     */
    private function getHeatmapChartConfig(Chart $chart, array $filters, ?int $year, string $viewerScope, ?string $creatorId): array {
        $modelClass = WidgetSourceAccess::canonical($chart->model_class);
        if ($modelClass === null) {
            return [];
        }

        // Zona perusahaan hanya dibaca bila perlu: cache hit dengan tahun tetap tidak menambah query.
        $year      = $year ?? $chart->heatmap_year ?? (int) now(app(FiscalPeriodService::class)->companyTimezone())->format('Y');
        $dateField = $chart->based_on ?: 'created_at';
        if (LookupColumns::match($modelClass, $dateField) === null) {
            return [];
        }

        $cacheKey = 'chart_heatmap:' . $chart->id . ':' . $chart->updated_at?->timestamp
            . ':' . $year . ':' . md5(json_encode($filters)) . ':' . $viewerScope;

        return Cache::remember($cacheKey, $this->cacheDuration, function () use ($modelClass, $filters, $dateField, $year, $creatorId) {
            $query = $modelClass::query();
            DataTableScope::applyBranchFilter($query);
            WidgetSourceAccess::constrainToViewer($query, $creatorId);
            $columns = collect($modelClass::getColumns(1))->keyBy('name')->all();
            (new FilterEvaluator($columns))->apply($query, $filters);

            $column = $query->getQuery()->getGrammar()->wrap($dateField);
            if (($columns[$dateField]['type'] ?? null) === 'date') {
                $rows = $query
                    ->whereBetween($dateField, ["{$year}-01-01 00:00:00", "{$year}-12-31 23:59:59"])
                    ->selectRaw("DATE({$column}) as day, COUNT(*) as total")
                    ->groupBy('day')
                    ->pluck('total', 'day');
            } else {
                // Kolom instan: tahun dan hari menurut zona waktu perusahaan.
                $periods = app(FiscalPeriodService::class);
                $rows    = $query
                    ->where($dateField, '>=', $periods->storageDayStart("{$year}-01-01"))
                    ->where($dateField, '<', $periods->storageDayStart(($year + 1) . '-01-01'))
                    ->selectRaw($periods->instantBucket($column) . ' as instant, COUNT(*) as total')
                    ->groupBy('instant')
                    ->toBase()
                    ->get()
                    ->groupBy(fn ($row) => $periods->companyTime((string) $row->instant)->toDateString())
                    ->map(fn ($group) => $group->sum('total'));
            }

            return $rows->mapWithKeys(fn ($total, $day) => [strtotime($day) => (int) $total])->all();
        });
    }

    /**
     * Requirement 4: pindah apa adanya dari `WidgetController::getChartData()`
     * lama — bucket per `time_interval` dalam rentang `timespan`.
     */
    private function getTimeSeriesChartConfig(Chart $chart, array $filters, array $config, string $viewerScope, ?string $creatorId): array {
        $modelClass = WidgetSourceAccess::canonical($chart->model_class);
        if ($modelClass === null) {
            return [];
        }
        if (LookupColumns::match($modelClass, $chart->based_on) === null
            || (\in_array($chart->chart_source_type, ['sum', 'average'], true) && LookupColumns::match($modelClass, $chart->value_based_on) === null)) {
            return [];
        }

        // Rentang dari permintaan, kalau tidak ada dari pengaturan grafik; ikut kunci cache karena bergeser tiap hari.
        [$startDate, $endDate] = isset($config['dateRange']['from'], $config['dateRange']['to'])
            ? [$config['dateRange']['from'], $config['dateRange']['to']]
            : $this->timespanRange($chart);

        $cacheKey = 'chart_timeseries:' . $chart->id . ':' . $chart->updated_at?->timestamp
            . ':' . md5(json_encode([$filters, $config, $startDate, $endDate])) . ':' . $viewerScope;

        return Cache::remember($cacheKey, $this->cacheDuration, function () use ($chart, $modelClass, $filters, $config, $creatorId, $startDate, $endDate) {
            $interval = match ($chart->time_interval) {
                'daily', 'day'         => 'day',
                'weekly', 'week'       => 'week',
                'monthly', 'month'     => 'month',
                'quarterly', 'quarter' => 'quarter',
                'yearly', 'year'       => 'year',
                default                => 'month',
            };
            $locale = $config['locale'] ?? app()->getLocale();
            $query  = $modelClass::query();
            DataTableScope::applyBranchFilter($query);
            WidgetSourceAccess::constrainToViewer($query, $creatorId);
            $grammar     = $query->getQuery()->getGrammar();
            $timeBasedOn = $grammar->wrap($chart->based_on);

            $periodExpression = match ($interval) {
                'day'     => "DATE_FORMAT($timeBasedOn, '%Y-%m-%d')",
                'week'    => "DATE_FORMAT($timeBasedOn, '%x-%v')",
                'month'   => "DATE_FORMAT($timeBasedOn, '%Y-%m')",
                'quarter' => "CONCAT(DATE_FORMAT($timeBasedOn, '%Y'), '-Q', QUARTER($timeBasedOn))",
                'year'    => "DATE_FORMAT($timeBasedOn, '%Y')",
                default   => "DATE_FORMAT($timeBasedOn, '%Y-%m')",
            };
            $valueBasedOn = \in_array($chart->chart_source_type, ['sum', 'average'], true) ? $grammar->wrap($chart->value_based_on) : null;
            $columns      = collect($modelClass::getColumns(1))->keyBy('name')->all();
            (new FilterEvaluator($columns))->apply($query, $filters);

            // Kolom instan dikelompokkan per instan di SQL, lalu per periode zona perusahaan di PHP (tanpa `CONVERT_TZ`).
            $isInstant   = ($columns[$chart->based_on]['type'] ?? null) !== 'date';
            $metricAlias = $chart->chart_source_type === 'average' ? 'average' : 'total';
            switch ($isInstant ? null : $chart->chart_source_type) {
                case 'count':
                    $query->selectRaw("{$periodExpression} as period, COUNT(*) as total");
                    break;
                case 'sum':
                    $query->selectRaw("{$periodExpression} as period, SUM($valueBasedOn) as total");
                    break;
                case 'average':
                    $query->selectRaw("{$periodExpression} as period, AVG($valueBasedOn) as average");
                    break;
            }

            if ($isInstant) {
                $periods = app(FiscalPeriodService::class);
                if ($startDate && $endDate) {
                    $query->where($chart->based_on, '>=', $periods->storageDayStart(Carbon::parse($startDate)->toDateString()))
                        ->where($chart->based_on, '<', $periods->storageDayStart(Carbon::parse($endDate)->toDateString(), 1));
                }
                $measure = $valueBasedOn ?? '1';
                $data    = $query
                    ->selectRaw($periods->instantBucket($timeBasedOn) . " as instant, SUM({$measure}) as total, COUNT({$measure}) as counted")
                    ->groupBy('instant')
                    ->toBase()
                    ->get()
                    ->groupBy(fn ($row) => $row->instant === null ? '' : $this->resolvePeriodKey($periods->companyTime((string) $row->instant), $interval))
                    ->sortKeys()
                    ->map(fn ($group, $period) => (object) [
                        'period'     => (string) $period,
                        $metricAlias => $metricAlias === 'average'
                            ? ($group->sum('counted') > 0 ? $group->sum('total') / $group->sum('counted') : null)
                            : $group->sum('total'),
                    ])
                    ->values();
            } else {
                if ($startDate && $endDate) {
                    $query->whereBetween($chart->based_on, [$startDate, $endDate]);
                }
                $data = $query->groupBy('period')->orderBy('period')->get();
            }

            $shouldFillEmptyPeriods = in_array((string) $chart->visual_type, ['bar', 'line'], true);
            $periodKeys             = $shouldFillEmptyPeriods
                ? $this->buildPeriodKeys($startDate, $endDate, $interval)
                : [];

            if ($periodKeys !== []) {
                $rowsByPeriod = $data->keyBy('period');
                $data         = collect($periodKeys)->map(function (string $periodKey) use ($rowsByPeriod, $interval, $locale, $metricAlias, $chart) {
                    $row = $rowsByPeriod->get($periodKey);

                    return [
                        'period'     => $this->formatPeriod($periodKey, $interval, $locale),
                        $metricAlias => $this->resolveMetricValue($row, $metricAlias, (string) $chart->chart_source_type),
                    ];
                });
            } else {
                $data = $data->map(function ($row) use ($interval, $locale, $metricAlias, $chart) {
                    return [
                        'period'     => $this->formatPeriod((string) $row->period, $interval, $locale),
                        $metricAlias => $this->resolveMetricValue($row, $metricAlias, (string) $chart->chart_source_type),
                    ];
                });
            }

            return $data->all();
        });
    }

    /**
     * Rentang menurut `timespan` grafik, berakhir hari ini (zona perusahaan).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function timespanRange(Chart $chart): array {
        if ($chart->timespan === 'custom') {
            return $chart->from_date && $chart->to_date
                ? [Carbon::parse($chart->from_date)->toDateString(), Carbon::parse($chart->to_date)->toDateString()]
                : [null, null];
        }
        $months = ['last_month' => 1, 'last_quarter' => 3, 'last_year' => 12][$chart->timespan] ?? null;
        if ($months === null && $chart->timespan !== 'last_week') {
            return [null, null];
        }
        $today = app(FiscalPeriodService::class)->businessDay(now());
        $start = $months === null ? Carbon::parse($today)->subWeek() : Carbon::parse($today)->subMonthsNoOverflow($months);

        return [$start->toDateString(), $today];
    }

    private function buildPeriodKeys(?string $startDate, ?string $endDate, string $interval): array {
        if (empty($startDate) || empty($endDate)) {
            return [];
        }

        try {
            $start = Carbon::parse($startDate);
            $end   = Carbon::parse($endDate);
        } catch (\Throwable) {
            return [];
        }

        if ($start->greaterThan($end)) {
            [$start, $end] = [$end, $start];
        }

        [$cursor, $rangeEnd] = match ($interval) {
            'day'     => [$start->copy()->startOfDay(), $end->copy()->endOfDay()],
            'week'    => [$start->copy()->startOfWeek(Carbon::MONDAY), $end->copy()->endOfWeek(Carbon::SUNDAY)],
            'month'   => [$start->copy()->startOfMonth(), $end->copy()->endOfMonth()],
            'quarter' => [$start->copy()->startOfQuarter(), $end->copy()->endOfQuarter()],
            'year'    => [$start->copy()->startOfYear(), $end->copy()->endOfYear()],
            default   => [$start->copy()->startOfMonth(), $end->copy()->endOfMonth()],
        };

        $periodKeys = [];

        while ($cursor->lessThanOrEqualTo($rangeEnd)) {
            $periodKeys[] = $this->resolvePeriodKey($cursor, $interval);
            $cursor       = match ($interval) {
                'day'     => $cursor->copy()->addDay(),
                'week'    => $cursor->copy()->addWeek(),
                'month'   => $cursor->copy()->addMonthNoOverflow(),
                'quarter' => $cursor->copy()->addQuarterNoOverflow(),
                'year'    => $cursor->copy()->addYear(),
                default   => $cursor->copy()->addMonthNoOverflow(),
            };
        }

        return array_values(array_unique($periodKeys));
    }

    private function resolvePeriodKey(Carbon $date, string $interval): string {
        return match ($interval) {
            'day'     => $date->format('Y-m-d'),
            'week'    => $date->format('o-W'),
            'month'   => $date->format('Y-m'),
            'quarter' => "{$date->format('Y')}-Q{$date->quarter}",
            'year'    => $date->format('Y'),
            default   => $date->format('Y-m'),
        };
    }

    private function resolveMetricValue(?object $row, string $metricAlias, string $chartSourceType): int|float {
        if ($row === null) {
            return 0;
        }

        $metricValue = $row->{$metricAlias} ?? null;

        if (! is_numeric($metricValue)) {
            return 0;
        }

        if ($chartSourceType === 'count') {
            return (int) $metricValue;
        }

        return (float) $metricValue;
    }

    private function formatPeriod(string $period, string $interval, string $locale): string {
        try {
            return match ($interval) {
                'day'     => Carbon::createFromFormat('Y-m-d', $period)->locale($locale)->translatedFormat('d M Y'),
                'week'    => $this->formatWeekPeriod($period, $locale),
                'month'   => Carbon::createFromFormat('Y-m', $period)->locale($locale)->translatedFormat('M Y'),
                'quarter' => $this->formatQuarterPeriod($period, $locale),
                'year'    => Carbon::createFromFormat('Y', $period)->locale($locale)->translatedFormat('Y'),
                default   => $period,
            };
        } catch (\Throwable) {
            return $period;
        }
    }

    private function formatWeekPeriod(string $period, string $locale): string {
        [$year, $week] = array_pad(explode('-', $period), 2, null);

        if ($year === null || $week === null) {
            return $period;
        }

        $startOfWeek = Carbon::now()->setISODate((int) $year, (int) $week)->locale($locale)->startOfWeek();
        $endOfWeek   = (clone $startOfWeek)->endOfWeek();

        return "{$startOfWeek->translatedFormat('d M')} - {$endOfWeek->translatedFormat('d M Y')}";
    }

    private function formatQuarterPeriod(string $period, string $locale): string {
        if (! str_contains($period, '-Q')) {
            return $period;
        }

        [$year, $quarter] = explode('-Q', $period);
        $quarter          = (int) $quarter;

        if ($quarter < 1 || $quarter > 4) {
            return $period;
        }

        return "Q{$quarter} {$year}";
    }
}
