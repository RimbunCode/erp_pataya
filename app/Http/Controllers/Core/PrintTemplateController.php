<?php

namespace App\Http\Controllers\Core;

use App\Enums\Permission as DocumentPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Core\PrintTemplateRequest;
use App\Models\Core\PrintTemplate;
use App\Models\User\Permission;
use App\Services\Core\PermissionChecker;
use App\Services\Core\PrintTemplate\ExampleDataService;
use App\Services\Core\PrintTemplate\PrintTemplateGuard;
use App\Services\Core\PrintTemplate\PrintTemplateProjectBuilder;
use App\Services\Core\PrintTemplate\RelationTrackerService;
use App\Services\Core\PrintTemplate\ResourceAddress;
use App\Services\Core\PrintTemplate\TemplateParserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PrintTemplateController extends Controller {
    public const string CREATED_SESSION_KEY = 'createdPrintTemplates';

    public function __construct(
        Request $request,
        protected TemplateParserService $templateParser,
        protected RelationTrackerService $relationTracker,
        protected ExampleDataService $exampleDataService,
        protected PrintTemplateProjectBuilder $projectBuilder,
    ) {
        parent::__construct($request, PrintTemplate::class);
    }

    /** `store` melayani dialog buat DAN simpan isi dari editor, jadi izinnya diperiksa di dalam method. */
    protected function exceptPermission(string $method) {
        return $method === 'store';
    }

    protected function enforcePermission($method) {
        if ($method == 'editor' || $method == 'preview' || $method == 'generateExampleData') {
            return ['write', 'create'];
        }
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        PrintTemplate::dataTable($request);

        return Inertia::render('Core/PrintTemplate/Index');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function create() {
        // Form hanya berupa dialog di daftar; `create=1` membukanya (DataTable2).
        return redirect()->route('printTemplates.index', ['create' => 1]);
    }

    public function store(PrintTemplateRequest $request) {
        if (! $this->isInertiaRequest($request)) {
            // Izin lebih dulu, supaya jawaban tidak membedakan id yang ada dan yang tidak.
            $this->authorizeContentSave($request, $request->input('id'));
            $printTemplate = PrintTemplate::findOrFail($request->input('id'));

            // Extract relations from the template data and HTML
            $templateData = $request->data;
            $html         = $request->pagesHtml[0]['html'] ?? '';
            $this->assertSafeTemplate($html, $request->pagesHtml[0]['css'] ?? '', $templateData);
            $usedRelations = $this->templateParser->extractRelations(
                is_array($templateData) ? $templateData : ['html' => $html],
            );

            // Also extract from HTML directly for comprehensive coverage
            $htmlRelations = $this->relationTracker->extractRelationsFromHTML($html);
            $usedRelations = $this->relationTracker->normalizeRelations(
                array_merge($usedRelations, $htmlRelations),
            );

            $printTemplate->update([
                'template'       => \is_array($templateData) ? $this->templateGuard()->withoutExternalAssets($templateData) : $templateData,
                'html'           => $html,
                'css'            => $request->pagesHtml[0]['css'],
                'used_relations' => $usedRelations,
            ]);

            return response()->json([
                'id'             => $printTemplate->id,
                'used_relations' => $printTemplate->used_relations,
                'updated_at'     => $printTemplate->updated_at,
            ]);
        }
        abort_unless(PermissionChecker::forUser($request)->canAction(PrintTemplate::class, 'create'), 403);
        $data = $request->validated();
        DB::beginTransaction();
        $data = [...$data, ...$this->documentAttributes($data['permission']['model'] ?? null)];

        $data['letter_head_id'] = $data['letter_head']['id'] ?? null;

        $printTemplate = PrintTemplate::create($data);
        DB::commit();
        $request->session()->push(self::CREATED_SESSION_KEY, $printTemplate->id);

        return redirect()->route('printTemplates.show', $printTemplate)->with('id', $printTemplate->id);
    }

    /**
     * Menimpa isi templat butuh izin `write`. Pemegang `create` saja hanya boleh mengisi templat yang ia buat sendiri.
     *
     * shortcut: tabel templat tidak punya kolom pembuat, jadi "buatan sendiri" dikenali per sesi; tambah `created_by_id`
     * bila pemegang `create` saja harus bisa menyunting lagi sesudah keluar.
     */
    private function authorizeContentSave(Request $request, mixed $templateId): void {
        $permissions = PermissionChecker::forUser($request);
        $mayWrite    = $permissions->canAction(PrintTemplate::class, 'write')
            && ! $permissions->isOnlyCreator(PrintTemplate::class, DocumentPermission::Write);
        $mayFillOwn = $permissions->canAction(PrintTemplate::class, 'create')
            && \in_array($templateId, (array) $request->session()->get(self::CREATED_SESSION_KEY, []), true);

        abort_unless($mayWrite || $mayFillOwn, 403);
    }

    /**
     * Id dan nama modul diambil dari tabel `permissions` (satu baris per model), bukan dari kiriman.
     *
     * @return array{permission_id: ?string, model: ?string, name_model: ?string}
     */
    private function documentAttributes(?string $model): array {
        $permission = $model === null ? null : Permission::query()->where('model', $model)->first();

        return ['permission_id' => $permission?->id, 'model' => $model, 'name_model' => $permission?->name];
    }

    private function templateGuard(): PrintTemplateGuard {
        return new PrintTemplateGuard(ResourceAddress::appHost());
    }

    /** Skrip, handler event, URL aktif, dan sumber daya luar ditolak sebelum disimpan. */
    private function assertSafeTemplate(mixed $html, mixed $css, mixed $project): void {
        $found = $this->templateGuard()->violations(\is_string($html) ? $html : '', \is_string($css) ? $css : '', $project);
        if ($found !== []) {
            throw ValidationException::withMessages([
                'html' => __('core/printTemplate.unsafe_content', ['items' => implode(', ', $found)]),
            ]);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, PrintTemplate $printTemplate) {
        if (! $this->isInertiaRequest($request)) {
            $project = $printTemplate->template;
            if (empty($project) && filled($printTemplate->html)) {
                $project = $this->projectBuilder->build($printTemplate->html, $printTemplate->css);
            }

            return response()->json($project);
        }
        $this->setBreadcrumbs($printTemplate);
        $printTemplate->showDetail();

        return Inertia::render('Core/PrintTemplate/Show', [
            'printTemplate' => function () use ($printTemplate) {
                $printTemplate->loadRelations();

                return $printTemplate;
            },
        ]);
    }

    public function editor(Request $request, PrintTemplate $printTemplate) {
        $this->setBreadcrumbs($printTemplate, __('core/form.editor'));
        $printTemplate->loadRelations();
        $usedRelations                                               = $printTemplate?->getUsedRelations() ?? [];
        ['relations' => $validRelations, 'modelColumns' => $columns] = $this->relationTracker->validateRelations($printTemplate->model, $usedRelations, true);

        return Inertia::render('Core/PrintTemplate/Editor', [
            'printTemplate'    => $printTemplate,
            'csrfToken'        => csrf_token(),
            'columns'          => $columns ?? [],
            'dataTableColumns' => $printTemplate->columns,
        ]);
    }

    /**
     * Preview template with example data.
     *
     * Accepts template HTML/CSS in the request body, extracts relations,
     * loads example data with those relations, and returns the rendered
     * data for frontend Handlebar compilation.
     */
    public function preview(
        Request $request,
        PrintTemplate $printTemplate,
    ) {
        $request->validate([
            'template' => ['required', 'array'],
        ]);

        $template = $request->input('template');
        $warnings = [];

        // Extract relations from the submitted template
        $relations = $this->relationTracker->extractRelations($template);

        // Validate relations against the model
        $modelClass = $printTemplate->model;

        if ($modelClass && class_exists($modelClass)) {
            ['relations' => $validRelations, 'modelColumns' => $columns] = $this->relationTracker->validateRelations($modelClass, $relations, true);

            // Warn about invalid relations
            $invalidRelations = array_diff($relations, $validRelations);
            foreach ($invalidRelations as $invalidRelation) {
                $warnings[] = "Relation '{$invalidRelation}' does not exist on model.";
            }
        } else {
            $warnings[] = 'No model configured for this template.';
        }

        // Get example data with the extracted relations
        $exampleData = null;
        if ($modelClass) {
            $exampleData = $this->exampleDataService->getExampleDataWithRelations($modelClass, $validRelations ?? []);

            if (! $exampleData) {
                $warnings[] = 'No example data available for this model. Preview will show placeholder values.';
            }
        }

        // Get HTML and CSS from the template data
        $html = $template['html'] ?? $printTemplate->html ?? '';
        $css  = $template['css'] ?? $printTemplate->css ?? '';

        return response()->json([
            'html'              => $html,
            'css'               => $css,
            'exampleData'       => $exampleData,
            'usedRelations'     => $validRelations ?? [],
            'columns'           => $columns ?? [],
            'approvalSignature' => null,
            'creatorSignature'  => null,
            'warnings'          => $warnings,
        ]);
    }

    /**
     * Generate example data for the template model.
     */
    public function generateExampleData(
        PrintTemplate $printTemplate,
    ) {
        $modelClass = $printTemplate->model;

        if (! $modelClass || ! class_exists($modelClass)) {
            return response()->json([
                'message' => 'Model template tidak valid untuk generate example data.',
            ], 422);
        }

        if ($this->exampleDataService->hasExampleData($modelClass)) {
            return response()->json([
                'message' => 'Example data sudah tersedia.',
            ]);
        }

        $generated = $this->exampleDataService->generateExampleData($modelClass, 1);

        if ($generated->isEmpty()) {
            return response()->json([
                'message' => 'Gagal membuat example data. Pastikan factory model tersedia.',
            ], 422);
        }

        return response()->json([
            'message' => 'Example data berhasil dibuat.',
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(PrintTemplateRequest $request, PrintTemplate $printTemplate) {
        $data = $request->validated();
        DB::beginTransaction();
        $data = [...$data, ...$this->documentAttributes($data['permission']['model'] ?? null)];

        $data['letter_head_id'] = $data['letter_head']['id'] ?? null;

        $isLetterHead = $data['is_letter_head'] ?? $printTemplate->is_letter_head;
        $printTemplate->fillForUpdate($isLetterHead ? [
            'is_letter_head' => $isLetterHead,
            'name'           => $data['name'],
            'is_default'     => $data['is_default'] ?? $printTemplate->is_default,
        ] : $data);

        // Re-extract used_relations if model changed and template has content
        if ($printTemplate->isDirty('model') && $printTemplate->template) {
            $printTemplate->setUsedRelationsFromTemplate();
        }

        DB::commit();

        return redirect()->back();
    }
}
