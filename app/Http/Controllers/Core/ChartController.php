<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\ChartRequest;
use App\Models\Core\Chart;
use App\Services\Core\ChartService;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use App\Services\Core\PrintTemplate\HTMLSanitizerService;
use App\Services\Core\WidgetSource\FilterAccess;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use App\Traits\GuardsWidgetSourceRoutes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ChartController extends Controller {
    use GuardsWidgetSourceRoutes;

    public function __construct(Request $request) {
        parent::__construct($request, Chart::class);
    }

    /** Data widget cukup izin baca model sumber dan visibilitas widget (`assertUsable`), tanpa izin atas entitasnya (GAPA-2). */
    protected function exceptPermission(string $method) {
        return $method === 'getData';
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        $this->scopeVisible(Chart::query(), $request)->dataTable($request);

        return Inertia::render('Settings/Chart/Index');
    }

    public function create() {
        $this->setBreadcrumbs();

        return Inertia::render('Settings/Chart/Show');
    }

    public function store(ChartRequest $request) {
        $data  = $this->prepareData($request);
        $chart = DB::transaction(function () use ($data, $request) {
            $chart = Chart::create($data);
            $this->syncAssignables($chart, $request->input('assignables', []));

            return $chart;
        });

        return redirect()->back()->with('id', $chart->id);
    }

    public function show(Request $request, Chart $chart) {
        $this->assertSourceReadable($chart, $request);
        $this->setBreadcrumbs($chart);
        $chart->showDetail();

        return Inertia::render('Settings/Chart/Show', [
            'chart' => function () use ($chart) {
                $chart->loadRelations();

                return $chart;
            },
        ]);
    }

    public function edit(Chart $chart) {
        //
    }

    public function update(ChartRequest $request, Chart $chart) {
        $this->assertSourceReadable($chart, $request);
        $data = $this->prepareData($request);
        DB::transaction(function () use ($chart, $data, $request): void {
            $chart->fillForUpdate($data);
            $this->syncAssignables($chart, $request->input('assignables', []));
        });

        return redirect()->back();
    }

    private function prepareData(ChartRequest $request): array {
        $data = $request->validated();
        if ($request->input('chart_source_type') !== 'custom') {
            // Nama kelas selalu dari baris izin yang dipilih (sudah dicocokkan dan diperiksa di ChartRequest).
            $data['model_id']    = $data['model']['id'];
            $data['model_class'] = $request->sourceModelClass();
            if ($data['model_class'] !== null && ! empty($data['filters'])) {
                $sanitized = FilterAccess::sanitize($data['model_class'], $data['filters'], $request);
                if ($sanitized['denied']) {
                    throw ValidationException::withMessages(['filters' => __('validation.exists', ['attribute' => 'filters'])]);
                }
                $data['filters'] = $sanitized['tree'];
            }
            $data = [...$data, ...$this->unusedColumnsCleared($request->input('chart_source_type'))];
        } else {
            // Ganti ke sumber custom: sisa konfigurasi model lama dikosongkan.
            $data = [
                ...$data,
                'model_id'    => null,
                'model_class' => null,
                'filters'     => null,
                ...$this->unusedColumnsCleared('custom'),
            ];
        }
        $data['created_by_id'] = $request->user()->id;
        unset($data['model'], $data['assignables']);

        // Sanitasi HTML SEBELUM disimpan — pola sama dgn
        // NumberCardController::prepareData()/DeskController::sanitizeRowHtml().
        if (! empty($data['description']['html'] ?? null)) {
            $sanitizer                   = new HTMLSanitizerService(extraAllowedTags: ['blockquote', 'pre', 'code', 's', 'u', 'hr']);
            $data['description']['html'] = $sanitizer->sanitize($data['description']['html'])->sanitizedHTML;
        }

        return $data;
    }

    /**
     * Kolom yang tidak dipakai jenis chart-nya dikosongkan, supaya isian sisa dari form (mis. setelah ganti jenis)
     * tidak tersimpan dan tidak perlu diperiksa lagi.
     *
     * @return array<string, null>
     */
    private function unusedColumnsCleared(?string $sourceType): array {
        $groupColumns = ['group_by_based_on', 'group_by_type', 'aggregate_function_based_on', 'number_of_groups'];
        $timeColumns  = ['based_on', 'value_based_on', 'time_interval', 'timespan', 'from_date', 'to_date', 'heatmap_year'];

        return array_fill_keys(match ($sourceType) {
            'group_by'       => $timeColumns,
            'count'          => [...$groupColumns, 'value_based_on'],
            'sum', 'average' => $groupColumns,
            default          => [...$groupColumns, ...$timeColumns],
        }, null);
    }

    private function syncAssignables(Chart $chart, array $assignables): void {
        $chart->assignables()->delete();
        foreach ($assignables as $row) {
            $chart->assignables()->create([
                'assignable_id'   => $row['assignable']['id'],
                'assignable_type' => $row['assignable']['type'],
            ]);
        }
    }

    /** Sama pola NumberCardController::scopeVisible() (SEC-18). */
    private function scopeVisible(Builder $query, Request $request): Builder {
        $user    = $request->user();
        $roleIds = $user->activeRoles()->pluck('roles.id')->all();

        $permittedClasses = [];
        $deniedClasses    = [];
        foreach (Chart::query()->whereNotNull('model_class')->distinct()->pluck('model_class') as $class) {
            $canonical = WidgetSourceAccess::canonical($class);
            if ($canonical === null) {
                continue;
            }
            if (WidgetSourceAccess::canUse($request, $canonical)) {
                $permittedClasses[] = $class;
            } else {
                $deniedClasses[] = $class;
            }
        }

        return $query
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->whereIn('model_class', $permittedClasses))
                ->orWhere(fn (Builder $q) => $q->visibleByShare($user, $roleIds)))
            ->where(fn (Builder $q) => $q->whereNull('model_class')->orWhereNotIn('model_class', $deniedClasses));
    }

    /**
     * Sama pola NumberCardController::assertUsable() (Requirement 8.4, SEC-18).
     *
     * @return class-string|null nama kelas kanonik model sumber
     */
    private function assertUsable(Chart $chart, Request $request): ?string {
        $class = WidgetSourceAccess::canonical($chart->model_class);
        if ($class !== null) {
            abort_unless(WidgetSourceAccess::canUse($request, $class), 403);

            return $class;
        }

        abort_unless(
            $chart->isSharedWith($request->user(), $request->user()->activeRoles()->pluck('roles.id')->all())
                || WidgetSourceAccess::onVisibleDesk($request, 'chart_id', $chart->id),
            403,
        );

        return null;
    }

    /** Detail dan perubahan chart atas model sumber yang tidak boleh dibaca pengguna ditolak. */
    private function assertSourceReadable(Chart $chart, Request $request): void {
        $class = WidgetSourceAccess::canonical($chart->model_class);
        abort_unless($class === null || WidgetSourceAccess::canUse($request, $class), 403);
    }

    public function getData(Request $request, Chart $chart, ChartService $service) {
        $request->validate([
            'filters'               => ['nullable', 'array'],
            'config'                => ['nullable', 'array'],
            'config.heatmap_year'   => ['nullable', 'integer', 'between:1900,2200'],
            'config.dateRange'      => ['nullable', 'array'],
            'config.dateRange.from' => ['nullable', 'date'],
            'config.dateRange.to'   => ['nullable', 'date'],
            'config.locale'         => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z_-]+$/'],
        ]);
        $class = $this->assertUsable($chart, $request);

        // Lihat NumberCardController::getValue(): model terjaga mengikuti izin dan cabang aktif pengguna.
        LookupGuard::activate($request);

        $filters   = $request->input('filters') ?? [];
        $config    = $request->input('config') ?? [];
        $scope     = '';
        $creatorId = null;
        if ($class !== null) {
            abort_unless(WidgetSourceAccess::fieldsVisible($request, $class, [
                $chart->aggregate_function_based_on, $chart->group_by_based_on, $chart->value_based_on, $chart->based_on,
            ]), 403);
            ['tree' => $filters, 'relational' => $relational, 'denied' => $denied] = FilterAccess::sanitize($class, $filters, $request);
            abort_if($denied, 403);
            $scope     = WidgetSourceAccess::cacheScope($request, $class, $relational);
            $creatorId = WidgetSourceAccess::creatorScope($request, $class);
        }

        $checker = PermissionChecker::forUser($request);
        $data    = $service->getData($chart, $filters, $checker, $config, $scope, $creatorId, $request);

        return response()->json($data);
    }
}
