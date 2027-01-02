<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\PreviewFilterTemplateRequest;
use App\Http\Requests\Core\StoreFilterTemplateRequest;
use App\Http\Requests\Core\UpdateFilterTemplateRequest;
use App\Models\Core\SavedFilter;
use App\Models\Scopes\DataTableScope;
use App\Services\Core\ColumnVisibility;
use App\Services\Core\DataTable\Template\DataTableColumnPresenter;
use App\Services\Core\FilterEvaluator;
use App\Services\Core\Lookup\LookupColumns;
use App\Services\Core\Lookup\LookupFilterGate;
use App\Services\Core\Lookup\LookupGuard;
use App\Services\Core\PermissionChecker;
use App\Services\Core\WidgetSource\FilterAccess;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

class FilterTemplateController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, SavedFilter::class);
    }

    /**
     * Method custom (bukan salah satu key match() bawaan di Controller.php)
     * di-map manual ke permission key standar. preview/models = baca data
     * (setara 'read'); setDefault = mutasi (setara 'write').
     */
    protected function enforcePermission($method) {
        return match ($method) {
            'preview'    => 'read',
            'setDefault' => 'write',
            default      => null,
        };
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        SavedFilter::sharedListing($request->model)->dataTable($request);

        return Inertia::render('Core/FilterTemplate/Index');
    }

    public function create() {
        $this->setBreadcrumbs();

        return Inertia::render('Core/FilterTemplate/Show');
    }

    public function store(StoreFilterTemplateRequest $request) {
        $data = $request->validated();

        $savedFilter = SavedFilter::create([
            'user_id'   => $request->user()->id,
            'model'     => $data['model'],
            'filter'    => $data['filter'],
            'name'      => $data['name'],
            'sort'      => $data['sort'] ?? null,
            'group'     => $data['group'] ?? null,
            'is_saved'  => true,
            'is_shared' => true,
        ]);

        return redirect()->route('filterTemplates.show', $savedFilter)->with('id', $savedFilter->id);
    }

    public function show(SavedFilter $filterTemplate) {
        $this->assertShared($filterTemplate);
        $this->setBreadcrumbs($filterTemplate);

        return Inertia::render('Core/FilterTemplate/Show', [
            'filterTemplate' => function () use ($filterTemplate) {
                $filterTemplate->loadRelations();

                return $filterTemplate;
            },
        ]);
    }

    public function update(UpdateFilterTemplateRequest $request, SavedFilter $filterTemplate) {
        $this->assertShared($filterTemplate);
        $data       = $request->validated();
        $attributes = [];
        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $attributes['name'] = $data['name'];
        }
        if (array_key_exists('filter', $data) && $data['filter'] !== null) {
            $attributes['filter'] = $data['filter'];
        }
        if (array_key_exists('sort', $data)) {
            $attributes['sort'] = $data['sort'];
        }
        if (array_key_exists('group', $data)) {
            $attributes['group'] = $data['group'];
        }

        if ($attributes !== []) {
            $filterTemplate->fillForUpdate($attributes);
        }

        return redirect()->back();
    }

    /** Halaman ini hanya mengelola filter bersama; filter pribadi hanya milik pemiliknya. */
    private function assertShared(Model $filter): void {
        abort_unless((bool) $filter->getAttribute('is_shared'), 404);
    }

    /** Dipanggil `destroy()` dan hapus massal. */
    protected function beforeDestroy(Model $data): void {
        $this->assertShared($data);
    }

    /**
     * Tandai shared filter sebagai default untuk model-nya. Transaksi: lepas
     * default lama (model sama) sebelum set yang baru — memastikan maksimal
     * satu default aktif per model (Correctness Property P1).
     */
    public function setDefault(SavedFilter $filterTemplate): JsonResponse {
        abort_unless($filterTemplate->is_shared, 422, 'Hanya shared filter yang bisa dijadikan default.');

        DB::transaction(function () use ($filterTemplate) {
            SavedFilter::defaultFor($filterTemplate->model)
                ->where('id', '!=', $filterTemplate->id)
                ->update(['is_default' => false]);

            $filterTemplate->update(['is_default' => true]);
        });

        return response()->json(['id' => $filterTemplate->id, 'is_default' => true]);
    }

    /**
     * Preview data nyata (maks 5 row) dari filter+sort yang sedang disusun —
     * BOLEH draft/belum tersimpan. Murni read, tidak menyimpan/mengubah apa pun.
     */
    public function preview(PreviewFilterTemplateRequest $request): JsonResponse {
        // Preview membaca baris model sasaran: pengelola filter wajib punya izin `select` atas model itu (aturan yang
        // sama dengan sumber widget, termasuk model terjaga), dan izin hanya atas data buatan sendiri membatasi barisnya.
        // Izin model terjaga dan cabang berlaku seperti endpoint lookup.
        LookupGuard::activate($request);
        /** @var class-string $model */
        $model = (new \ReflectionClass($request->input('model')))->getName();
        abort_unless(WidgetSourceAccess::canUse($request, $model), 403);
        $columns = $model::getColumns(1);

        $query = $model::query();
        DataTableScope::applyBranchFilter($query);
        WidgetSourceAccess::constrainToViewer($query, WidgetSourceAccess::creatorScope($request, $model));
        // Filter yang menjangkau model lain lewat relasi: model itu wajib boleh dibaca penuh (aturan yang sama dengan
        // Number Card dan Chart); bila tidak, preview ditolak.
        ['tree' => $tree, 'denied' => $denied] = FilterAccess::sanitize($model, $request->input('filter') ?? ['root' => ['k' => 'and', 'c' => []]], $request);
        abort_if($denied, 403);
        (new FilterEvaluator($columns))->apply($query, $tree);
        // Draft milik pengguna lain tidak ikut, sama dengan daftar.
        if ($query->getModel()->isSubmitable()) {
            $query->where(fn (Builder $drafts) => $drafts->whereNotNull('submitted_at')->orWhere('created_by_id', $request->user()->id));
        }

        if ($sort = $request->input('sort')) {
            $desc   = str_starts_with($sort, '-');
            $column = $desc ? substr($sort, 1) : $sort;
            // Urutan mengungkap isi kolom: kolom yang tidak boleh dilihat tidak dipakai.
            if (LookupColumns::match($model, $column) !== null && LookupFilterGate::allowsName($model, $column)) {
                $query->orderBy($column, $desc ? 'desc' : 'asc');
            }
        }

        // Hanya kolom tabel yang memang tampil di daftar model itu; relasi dan kolom hitungan tidak dimuat di preview.
        $table   = Schema::getColumnListing((new $model)->getTable());
        $visible = collect($columns)->filter(fn (array $column) => ($column['show'] ?? false) && in_array($column['name'], $table, true))->values();
        $names   = $visible->pluck('name')->push('id')->unique()->values()->all();
        $checker = PermissionChecker::forUser($request);
        $rows    = $query->limit(5)->get()
            ->map(fn (Model $row) => ColumnVisibility::redactArray($model, $row->only($names), $checker));

        return response()->json([
            'columns' => DataTableColumnPresenter::forFrontend($visible->all()),
            'data'    => $rows,
        ]);
    }
}
