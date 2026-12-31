<?php

namespace App\Http\Controllers\Core;

use App\Enums\Permission;
use App\Enums\TodoType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Core\TodoRequest;
use App\Models\Core\Todo;
use App\Services\Core\BranchAccess;
use App\Services\Core\CommandBranchScope;
use App\Services\Core\FileAccess;
use App\Services\Core\PermissionChecker;
use App\Services\Core\TodoService;
use App\Traits\GuardsRecordChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;

class TodoController extends Controller {
    use GuardsRecordChanges;

    public function __construct(Request $request, TodoService $service) {
        $this->service = $service;
        parent::__construct($request, Todo::class);
        $this->guardReferenceBranch($request);
    }

    private function authorizeOwnTodoOrPermission(Todo $todo, Permission $action): void {
        $user = request()->user();

        $isOwn = $todo->allocatedUsers()->contains('id', $user->id)
            || $todo->assigned_by_id === $user->id;

        if ($isOwn) {
            return;
        }

        if (PermissionChecker::forUser(request())->can(Todo::class, $action)) {
            return;
        }

        abort(403);
    }

    /**
     * ToDo pada dokumen mengikuti cabang dokumennya untuk semua route per ToDo (rincian, ubah, hapus, komentar, tag, berkas),
     * sama dengan penjaga dokumen di `Controller`: rincian dokumen cabang lain meminta konfirmasi pindah, selain itu 404.
     */
    private function guardReferenceBranch(Request $request): void {
        $todo = $request->route('todo');
        $todo = \is_string($todo) ? Todo::withTrashed()->find($todo) : $todo;
        if (! $todo instanceof Todo || $request->user() === null) {
            return;
        }
        BranchAccess::confirmLoggedDocumentBranch($request, $request->user(), $todo->reference_type, $todo->reference_id);
        $this->assertReferenceAccessible($todo->reference_type, $todo->reference_id);
    }

    /** ToDo tanpa dokumen, atau pada dokumen tanpa cabang, tidak dibatasi. */
    private function assertReferenceAccessible(?string $class, ?string $id): void {
        if (\is_string($class) && \is_string($id) && \class_exists($class)) {
            BranchAccess::assertDocumentsAccessible(request()->user(), $class, [$id]);
        }
    }

    /** Menautkan ToDo ke dokumen mensyaratkan izin `read` atas dokumennya (spec `todo-feature` 6.2). */
    private function assertReferenceReadable(?string $class, ?string $id): void {
        if ($class !== null && $id !== null) {
            abort_unless(FileAccess::canReadDocument(request()->user(), $class, $id, session('currentBranch')), 403);
        }
    }

    protected function authorizeRecordChange(Model $record): void {
        \assert($record instanceof Todo);
        $this->authorizeOwnTodoOrPermission($record, Permission::Write);
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();

        $query = PermissionChecker::forUser($request)->can(Todo::class, Permission::Select)
            ? Todo::query()
            : Todo::assignedToMe($request->user());

        // Aturan daftar: ToDo pada dokumen cabang lain tidak tampil, sama dengan log aktivitas.
        app(CommandBranchScope::class)->constrainMorphed($query, 'reference_type', 'reference_id');
        $query->dataTable($request);

        return Inertia::render('Core/Todos/Index');
    }

    public function create(Request $request) {
        $this->setBreadcrumbs();

        return Inertia::render('Core/Todos/Show', [
            'defaultData' => [
                'allocated_to' => [
                    'id'   => $request->user()->id,
                    'type' => 'user',
                    'name' => $request->user()->name,
                ],
                'type'               => TodoType::TASK->value,
                'reminder_lead_days' => [],
            ],
        ]);
    }

    public function store(TodoRequest $request) {
        $this->assertReferenceAccessible($request->validated('reference_type'), $request->validated('reference_id'));
        $this->assertReferenceReadable($request->validated('reference_type'), $request->validated('reference_id'));
        DB::beginTransaction();
        $todo = $this->service->create($request->validated());
        DB::commit();

        return redirect()->route('todos.show', $todo)->with('id', $todo->id);
    }

    public function show(Todo $todo) {
        $this->setBreadcrumbs($todo);
        $todo->showDetail();

        return Inertia::render('Core/Todos/Show', [
            'todo' => function () use ($todo) {
                $todo->loadRelations([], withTrashed: true);

                return $todo;
            },
            'referenceLabel' => $todo->reference?->code ?? $todo->reference?->name,
            'referenceRoute' => $todo->reference
                ? Str::plural($todo->reference->getNameClass()) . '.show'
                : null,
        ]);
    }

    public function update(TodoRequest $request, Todo $todo) {
        $this->authorizeRecordChange($todo);
        $type = $request->validated('reference_type');
        $id   = $request->validated('reference_id');
        $this->assertReferenceAccessible($type, $id);
        // Rujukan yang tidak berubah tidak dinilai ulang: penerima tugas tetap bisa menutup ToDo-nya.
        if ($type !== $todo->reference_type || $id !== $todo->reference_id) {
            $this->assertReferenceReadable($type, $id);
        }

        DB::beginTransaction();
        try {
            $this->service->update($todo, $request->validated());
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
        DB::commit();

        return back();
    }

    protected function beforeDestroy(Model $data): void {
        \assert($data instanceof Todo);
        $this->assertReferenceAccessible($data->reference_type, $data->reference_id);
        $this->authorizeOwnTodoOrPermission($data, Permission::Delete);
    }
}
