<?php

namespace App\Http\Controllers\Core;

use App\Http\Controllers\Controller;
use App\Http\Requests\Core\EmailTemplateRequest;
use App\Jobs\SendEmailNotificationJob;
use App\Models\Core\EmailTemplate;
use App\Models\User\Permission;
use App\Notifications\EmailTemplateTestNotification;
use App\Services\Core\DataTable\Template\DataTableColumnPresenter;
use App\Services\Core\EmailTemplate\EmailHtmlSanitizer;
use App\Services\Core\EmailTemplate\EmailTemplateRenderService;
use App\Services\Core\PrintTemplate\OwnImageInliner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Throwable;

class EmailTemplateController extends Controller {
    public function __construct(
        Request $request,
        protected EmailTemplateRenderService $renderService,
    ) {
        parent::__construct($request, EmailTemplate::class);
    }

    protected function enforcePermission($method) {
        if ($method == 'fields' || $method == 'testSend') {
            return ['write', 'create'];
        }
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request) {
        $this->setBreadcrumbs();
        EmailTemplate::dataTable($request);

        return Inertia::render('Core/EmailTemplate/Index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create() {
        $this->setBreadcrumbs();

        return Inertia::render('Core/EmailTemplate/Show');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(EmailTemplateRequest $request) {
        $data = $request->validated();
        DB::beginTransaction();
        $data = [...$data, ...$this->documentAttributes($data['permission']['model'])];

        $emailTemplate = EmailTemplate::create($data);
        DB::commit();

        return redirect()->route('emailTemplates.show', $emailTemplate)->with('id', $emailTemplate->id);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, EmailTemplate $emailTemplate) {
        $this->setBreadcrumbs($emailTemplate);
        $emailTemplate->showDetail();

        return Inertia::render('Core/EmailTemplate/Show', [
            'emailTemplate' => function () use ($emailTemplate) {
                $emailTemplate->loadRelations();

                return $emailTemplate;
            },
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(EmailTemplateRequest $request, EmailTemplate $emailTemplate) {
        $data = $request->validated();
        DB::beginTransaction();
        $data = [...$data, ...$this->documentAttributes($data['permission']['model'])];

        $emailTemplate->fillForUpdate($data);
        DB::commit();

        return redirect()->back();
    }

    /**
     * Id dan nama modul diambil dari tabel `permissions`, bukan dari kiriman.
     *
     * @return array{permission_id: ?string, model: string, name_model: ?string}
     */
    private function documentAttributes(string $model): array {
        $permission = Permission::query()->where('model', $model)->first();

        return ['permission_id' => $permission?->id, 'model' => $model, 'name_model' => $permission?->name];
    }

    /**
     * Daftar field yang tersedia untuk merge-tag, berdasarkan Model target.
     */
    public function fields(Request $request): JsonResponse {
        $request->validate([
            'model' => ['required', 'string'],
        ]);

        $modelClass = $request->input('model');

        // Hanya izinkan FQCN yang terdaftar sebagai Permission::model — mencegah
        // pemanggilan ::getColumns() statis pada class sembarang yang kebetulan exist.
        if (! class_exists($modelClass) || ! Permission::where('model', $modelClass)->exists()) {
            return response()->json([]);
        }

        return response()->json($this->mergeFields(DataTableColumnPresenter::forFrontend($modelClass::getColumns(2))));
    }

    /** Tanpa kunci utama dan kolom internal aplikasi, juga di dalam relasi. */
    private function mergeFields(array $columns): array {
        $fields = [];
        foreach ($columns as $column) {
            $name = $column['name'] ?? null;
            if ($name === ($column['primaryKey'] ?? null) || in_array($name, DataTableColumnPresenter::INTERNAL_COLUMNS, true)) {
                continue;
            }
            if (! empty($column['columns'])) {
                $column['columns'] = $this->mergeFields($column['columns']);
            }
            $fields[] = $column;
        }

        return $fields;
    }

    /**
     * Kirim email uji coba menggunakan data contoh ke alamat user yang sedang login.
     */
    public function testSend(EmailTemplate $emailTemplate) {
        $modelClass = $emailTemplate->model;
        // Baris lama bisa menyimpan nama yang bukan model.
        if (! $modelClass || ! is_subclass_of($modelClass, Model::class)) {
            return back()->with('alert', [
                'message' => __('core/emailTemplate.testSend.noModel'),
            ]);
        }

        $doc = $modelClass::exampleData()->first();

        if (! $doc) {
            return back()->with('alert', [
                'message' => __('core/emailTemplate.testSend.noExampleData'),
            ]);
        }

        $rendered = $this->renderService->render($emailTemplate, $doc);

        $owners          = [[EmailTemplate::class, $emailTemplate->id], [$doc::class, $doc->getKey()]];
        [$body, $embeds] = (new OwnImageInliner(auth()->user(), session('currentBranch'), $owners))->embedInMail(EmailHtmlSanitizer::clean($rendered['body']));

        try {
            SendEmailNotificationJob::dispatch(
                auth()->user(),
                new EmailTemplateTestNotification($rendered['subject'], $body, $embeds),
            );
        } catch (Throwable $e) {
            return back()->with('alert', [
                'message' => __('core/emailTemplate.testSend.failed'),
            ]);
        }

        return back()->with('success', __('core/emailTemplate.testSend.success'));
    }
}
