<?php

namespace App\Services\Core;

use App\Models\Core\NumberCard;
use App\Models\Scopes\DataTableScope;
use App\Services\Core\CustomChartSource\CustomChartSourceRegistry;
use App\Services\Core\Lookup\LookupColumns;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Mirror ERPNext `frappe/desk/doctype/number_card/number_card.py` `get_result()` /
 * `get_percentage_difference()` — delta persentase lewat cutoff `created_at`
 * (bukan diff antar-bucket time-series, beda dari `ChartService`).
 */
class NumberCardService {
    /**
     * Optimasi dashboard: redam query agregat berulang lintas-request/user —
     * TTL pendek (bukan lama seperti DataTableConfigCache) krn nilainya data
     * transaksional yang wajar berubah, bukan metadata statis.
     */
    protected int $cacheDuration = 120;

    public function __construct(private CustomChartSourceRegistry $customSources) {}

    /**
     * @param  array<string,mixed>  $filters  filter tree (FilterEvaluator)
     * @param  string  $viewerScope  penanda konteks pemirsa untuk kunci cache (`WidgetSourceAccess::cacheScope()`)
     * @param  string|null  $creatorId  batasi pada data buatan pengguna ini (`WidgetSourceAccess::creatorScope()`)
     */
    public function getValue(NumberCard $card, array $filters = [], string $viewerScope = '', ?string $creatorId = null): float {
        if ($card->source_type === 'custom') {
            $result = $this->customSources->resolve($card->method, $filters);

            return (float) ($result['value'] ?? 0);
        }

        return $this->computeResult($card, $filters, $viewerScope, $creatorId)['value'];
    }

    /**
     * IF pembanding hasilnya 0, THEN null (bukan pembagian oleh nol) — Requirement 2.3.
     */
    public function getPercentageDifference(NumberCard $card, array $filters, float $result, string $viewerScope = '', ?string $creatorId = null): ?float {
        if (! $card->show_percentage_stats) {
            return null;
        }

        $previous = $this->computeResult($card, $filters, $viewerScope, $creatorId)['previous'];

        if ($previous === null || $previous == 0.0) {
            return null;
        }

        if ($result == $previous) {
            return 0.0;
        }

        return (($result / $previous) - 1) * 100.0;
    }

    /** Pembanding yang ditampilkan: kartu berfilter periode relatif mengikuti periode filternya, selain itu `stats_time_interval`. */
    public function comparisonInterval(NumberCard $card, array $filters): ?string {
        if (! $card->show_percentage_stats) {
            return null;
        }

        return $this->previousPeriodFilters($filters)[1] ?? $card->stats_time_interval;
    }

    /**
     * Periode relatif ("hari ini", "bulan ini") digeser satu periode ke belakang menjadi tanggal tetap.
     *
     * @param  array<array-key,mixed>  $tree
     * @return array{0: array<array-key,mixed>, 1: ?string} filter periode sebelumnya, dan satuannya (null bila tidak ada periode relatif)
     */
    private function previousPeriodFilters(array $tree): array {
        $unit = null;
        if (isset($tree['period'], $tree['relative'])) {
            $today = now(app(FiscalPeriodService::class)->companyTimezone());
            $start = match ($tree['relative']) {
                'today'      => $today->copy()->subDay(),
                'this_month' => $today->copy()->startOfMonth()->subMonthNoOverflow(),
                default      => null,
            };
            if ($start !== null) {
                $unit = $tree['relative'] === 'today' ? 'daily' : 'monthly';
                $end  = $unit === 'daily' ? $start : $start->copy()->endOfMonth();
                unset($tree['relative']);

                return [['startDate' => $start->toDateString(), 'endDate' => $end->toDateString()] + $tree, $unit];
            }
        }
        foreach ($tree as $key => $node) {
            if (\is_array($node)) {
                [$tree[$key], $found] = $this->previousPeriodFilters($node);
                $unit ??= $found;
            }
        }

        return [$tree, $unit];
    }

    /**
     * Requirement F (optimasi query): `value` (agregat penuh) & `previous`
     * (agregat as-of-cutoff, dipakai delta persentase) dihitung DALAM SATU
     * QUERY via conditional aggregation (`CASE WHEN ... THEN col END`) —
     * bukan 2 query terpisah seperti sebelumnya. `getValue()` &
     * `getPercentageDifference()` satu-satunya caller nyata
     * (`NumberCardController::getValue()`) SELALU dipanggil berpasangan
     * dengan filters yang sama — hasil di-cache SEBAGAI SATU ENTRI supaya
     * panggilan kedua baca dari cache yang baru ditulis panggilan pertama
     * dalam request yang sama, bukan query ulang.
     *
     * `previous` tetap dihitung (bukan null) walau model tidak punya kolom
     * `created_at` — cutoff jatuh ke `1=1` (previous == value, mirror
     * perilaku lama `aggregate()` yang diam-diam skip WHERE cutoff-nya).
     *
     * Kartu berfilter periode relatif tidak memakai cutoff `created_at`: pembandingnya query kedua dengan periode yang
     * digeser (keputusan pemilik produk 1 Januari 2027).
     *
     * @param  array<string,mixed>  $filters
     * @return array{value: float, previous: ?float}
     */
    private function computeResult(NumberCard $card, array $filters, string $viewerScope, ?string $creatorId): array {
        $modelClass = WidgetSourceAccess::canonical($card->model_class);
        if ($modelClass === null) {
            return ['value' => 0.0, 'previous' => null];
        }

        $cacheKey = 'number_card_result:' . $card->id . ':' . $card->updated_at?->timestamp
            . ':' . md5(json_encode($filters)) . ':' . $viewerScope;

        return Cache::remember($cacheKey, $this->cacheDuration, function () use ($card, $modelClass, $filters, $creatorId) {
            $table   = (new $modelClass)->getTable();
            $columns = collect($modelClass::getColumns(1))->keyBy('name')->all();
            $build   = function (array $tree) use ($modelClass, $creatorId, $columns): Builder {
                $query = $modelClass::query();
                // Sama dengan daftar: cabang aktif, juga bagi pengguna cabang utama.
                DataTableScope::applyBranchFilter($query);
                WidgetSourceAccess::constrainToViewer($query, $creatorId);
                (new FilterEvaluator($columns))->apply($query, $tree);

                return $query;
            };
            $query = $build($filters);

            // Hanya kolom sah milik model sumber yang diterima; nama kolom selalu dikutip lewat grammar database.
            $column = $card->function === 'count' ? '*' : LookupColumns::match($modelClass, $card->aggregate_function_based_on);
            if ($column === null) {
                return ['value' => 0.0, 'previous' => null];
            }

            if (! $card->show_percentage_stats) {
                return ['value' => $this->runAggregate($query, $card->function, $column), 'previous' => null];
            }

            [$previousFilters, $relativeUnit] = $this->previousPeriodFilters($filters);
            if ($relativeUnit !== null) {
                return [
                    'value'    => $this->runAggregate($query, $card->function, $column),
                    'previous' => $this->runAggregate($build($previousFilters), $card->function, $column),
                ];
            }

            $hasCreatedAt = Schema::hasColumn($table, 'created_at');
            $cutoffSql    = $hasCreatedAt ? 'created_at <= ?' : '1=1';
            $bindings     = $hasCreatedAt
                ? [$this->resolveAsOfDate($card->stats_time_interval)->toDateTimeString()]
                : [];

            $expr = $this->conditionalAggregateExpression($card->function, $query->getQuery()->getGrammar()->wrap($column));
            $row  = $query
                ->selectRaw(
                    \sprintf($expr, '1=1') . ' as value, ' . \sprintf($expr, $cutoffSql) . ' as previous',
                    $bindings,
                )
                ->first();

            return [
                'value'    => (float) ($row->value ?? 0),
                'previous' => (float) ($row->previous ?? 0),
            ];
        });
    }

    private function runAggregate(Builder $query, string $function, string $column): float {
        $value = match ($function) {
            'sum'     => $query->sum($column),
            'average' => $query->average($column),
            'minimum' => $query->min($column),
            'maximum' => $query->max($column),
            default   => $query->count(),
        };

        return (float) ($value ?? 0);
    }

    /**
     * `%s` diisi kondisi CASE WHEN (`1=1` utk "value" tanpa cutoff,
     * `created_at <= ?` utk "previous"). NULL dari cabang ELSE implisit
     * dikecualikan otomatis oleh SUM/AVG/MIN/MAX/COUNT SQL — semantik SAMA
     * dgn menjalankan query WHERE terpisah per kondisi.
     */
    private function conditionalAggregateExpression(string $function, string $column): string {
        $inner = $function === 'count' ? '1' : $column;
        $agg   = match ($function) {
            'sum'     => 'SUM',
            'average' => 'AVG',
            'minimum' => 'MIN',
            'maximum' => 'MAX',
            default   => 'COUNT',
        };

        return "{$agg}(CASE WHEN %s THEN {$inner} END)";
    }

    private function resolveAsOfDate(?string $interval): Carbon {
        // Mundur menurut kalender zona perusahaan, lalu kembali ke zona penyimpanan (dibandingkan dengan `created_at`).
        $now = now(app(FiscalPeriodService::class)->companyTimezone());

        return (match ($interval) {
            'weekly'  => $now->copy()->subWeek(),
            'monthly' => $now->copy()->subMonthNoOverflow(),
            'yearly'  => $now->copy()->subYear(),
            default   => $now->copy()->subDay(), // daily
        })->setTimezone((string) config('app.timezone'));
    }
}
