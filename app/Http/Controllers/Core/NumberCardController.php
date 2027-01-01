<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\NumberCardRequest;
use App\Models\Core\NumberCard;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\NumberCardService;
use App\Services\Core\PrintTemplate\HTMLSanitizerService;
use App\Services\Core\WidgetSource\FilterAccess;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use App\Traits\GuardsWidgetSourceRoutes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class NumberCardController extends Controller {
    use GuardsWidgetSourceRoutes;

    public function __construct(Request $request) {
        parent::__construct($request, NumberCard::class);
    }

    /** Data widget cukup izin baca model sumber dan visibilitas widget (`assertUsable`), tanpa izin atas entitasnya (GAPA-2). */
    protected function exceptPermission(string $method) {
        return $method === 'getValue';
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        $this->scopeVisible(NumberCard::query(), $request)->dataTable($request);

        return Inertia::render('Settings/NumberCard/Index');
    }

    public function create() {
        $this->setBreadcrumbs();

        return Inertia::render('Settings/NumberCard/Show');
    }

    public function store(NumberCardRequest $request) {
        $data = $this->prepareData($request);
        $card = DB::transaction(function () use ($data, $request) {
            $card = NumberCard::create($data);
            $this->syncAssignables($card, $request->input('assignables', []));

            return $card;
        });

        return redirect()->back()->with('id', $card->id);
    }

    public function show(Request $request, NumberCard $numberCard) {
        $this->assertSourceReadable($numberCard, $request);
        $this->setBreadcrumbs($numberCard);
        $numberCard->showDetail();

        return Inertia::render('Settings/NumberCard/Show', [
            'numberCard' => function () use ($numberCard) {
                $numberCard->loadRelations();

                return $numberCard;
            },
        ]);
    }

    public function edit(NumberCard $numberCard) {
        //
    }

    public function update(NumberCardRequest $request, NumberCard $numberCard) {
        $this->assertSourceReadable($numberCard, $request);
        $data = $this->prepareData($request);
        DB::transaction(function () use ($numberCard, $data, $request): void {
            $numberCard->fillForUpdate($data);
            $this->syncAssignables($numberCard, $request->input('assignables', []));
        });

        return redirect()->back();
    }

    private function prepareData(NumberCardRequest $request): array {
        $data = $request->validated();
        if ($request->input('source_type') === 'document_type') {
            // Nama kelas selalu dari baris izin yang dipilih (sudah dicocokkan dan diperiksa di NumberCardRequest).
            $data['model_id']    = $data['model']['id'];
            $data['model_class'] = $request->sourceModelClass();
            if ($data['model_class'] !== null && ! empty($data['filters'])) {
                $sanitized = FilterAccess::sanitize($data['model_class'], $data['filters'], $request);
                if ($sanitized['denied']) {
                    throw ValidationException::withMessages(['filters' => __('validation.exists', ['attribute' => 'filters'])]);
                }
                $data['filters'] = $sanitized['tree'];
            }
            if (($data['function'] ?? null) === 'count') {
                $data['aggregate_function_based_on'] = null;
            }
        } else {
            // Ganti ke sumber custom: sisa konfigurasi model lama dikosongkan.
            $data = [...$data, 'model_id' => null, 'model_class' => null, 'filters' => null, 'function' => null, 'aggregate_function_based_on' => null, 'show_percentage_stats' => false, 'stats_time_interval' => null];
        }
        $data['created_by_id'] = $request->user()->id;
        unset($data['model'], $data['assignables']);

        // Sanitasi HTML SEBELUM disimpan — sanitasi client tidak cukup,
        // pola sama dgn DeskController::sanitizeRowHtml() (description
        // Link Card/Quick List/Section, bentuk {json, html}).
        if (! empty($data['description']['html'] ?? null)) {
            $sanitizer                   = new HTMLSanitizerService(extraAllowedTags: ['blockquote', 'pre', 'code', 's', 'u', 'hr']);
            $data['description']['html'] = $sanitizer->sanitize($data['description']['html'])->sanitizedHTML;
        }

        return $data;
    }

    private function syncAssignables(NumberCard $card, array $assignables): void {
        $card->assignables()->delete();
        foreach ($assignables as $row) {
            $card->assignables()->create([
                'assignable_id'   => $row['assignable']['id'],
                'assignable_type' => $row['assignable']['type'],
            ]);
        }
    }

    /**
     * Kartu terlihat bila model sumbernya boleh dibaca pengguna, atau bila dibagikan kepadanya. Kartu atas model
     * sumber yang tidak boleh dibaca pengguna tidak ditampilkan, walau dibagikan (SEC-18).
     */
    private function scopeVisible(Builder $query, Request $request): Builder {
        $user    = $request->user();
        $roleIds = $user->activeRoles()->pluck('roles.id')->all();

        $permittedClasses = [];
        $deniedClasses    = [];
        foreach (NumberCard::query()->whereNotNull('model_class')->distinct()->pluck('model_class') as $class) {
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
     * Re-cek gate PER REQUEST (Requirement 8.4): konfigurasi kartu yang sudah tersimpan tidak dipercaya begitu saja,
     * izin pengguna bisa berubah sejak kartu dibuat atau ditempel di Desk. Kartu dengan model sumber hanya bisa dipakai
     * pengguna yang boleh membaca model itu, termasuk kartu yang dibagikan. Kartu tanpa model sumber (custom, atau
     * kelas yang sudah tidak ada) cukup dibagikan kepadanya.
     *
     * @return class-string|null nama kelas kanonik model sumber
     */
    private function assertUsable(NumberCard $card, Request $request): ?string {
        $class = WidgetSourceAccess::canonical($card->model_class);
        if ($class !== null) {
            abort_unless(WidgetSourceAccess::canUse($request, $class), 403);

            return $class;
        }

        abort_unless(
            $card->isSharedWith($request->user(), $request->user()->activeRoles()->pluck('roles.id')->all())
                || WidgetSourceAccess::onVisibleDesk($request, 'number_card_id', $card->id),
            403,
        );

        return null;
    }

    /** Detail dan perubahan kartu atas model sumber yang tidak boleh dibaca pengguna ditolak. */
    private function assertSourceReadable(NumberCard $card, Request $request): void {
        $class = WidgetSourceAccess::canonical($card->model_class);
        abort_unless($class === null || WidgetSourceAccess::canUse($request, $class), 403);
    }

    public function getValue(Request $request, NumberCard $numberCard, NumberCardService $service) {
        $request->validate(['filters' => ['nullable', 'array']]);
        $class = $this->assertUsable($numberCard, $request);

        // Endpoint ini menghitung model sumber: model terjaga (buku besar, baris laporan) mengikuti izin dan cabang
        // aktif pengguna, juga bila terjangkau lewat relasi pada filter.
        LookupGuard::activate($request);

        $filters   = $request->input('filters') ?? [];
        $scope     = '';
        $creatorId = null;
        if ($class !== null) {
            abort_unless(WidgetSourceAccess::fieldsVisible($request, $class, [$numberCard->aggregate_function_based_on]), 403);
            ['tree' => $filters, 'relational' => $relational, 'denied' => $denied] = FilterAccess::sanitize($class, $filters, $request);
            abort_if($denied, 403);
            $scope     = WidgetSourceAccess::cacheScope($request, $class, $relational);
            $creatorId = WidgetSourceAccess::creatorScope($request, $class);
        }

        $value = $service->getValue($numberCard, $filters, $scope, $creatorId);

        return response()->json([
            'value'      => $value,
            'percentage' => $service->getPercentageDifference($numberCard, $filters, $value, $scope, $creatorId),
            'interval'   => $service->comparisonInterval($numberCard, $filters),
        ]);
    }
}
