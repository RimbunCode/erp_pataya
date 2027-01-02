<?php

namespace App\Http\Controllers;

use App\Enums\FormStatus;
use App\Events\Core\AuditableModelSaved;
use App\Http\Controllers\Core\PrintTemplateController;
use App\Http\Requests\Core\AssigneeRequest;
use App\Http\Requests\Core\CommentRequest;
use App\Http\Requests\Core\EmailTemplateSendRequest;
use App\Http\Requests\Core\PrintPdfRequest;
use App\Http\Requests\Core\TagRequest;
use App\Jobs\Core\SendEmailWithPdfJob;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\EmailTemplate;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\Log;
use App\Models\Core\PrintTemplate;
use App\Models\Core\Tag;
use App\Models\Core\Taggable;
use App\Models\Core\Todo;
use App\Models\Finances\JournalVoucher;
use App\Models\Finances\PaymentEntry;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\SalesInvoice;
use App\Models\Inventory\StockEntry;
use App\Models\Service\WorkOrder;
use App\Models\User\Permission;
use App\Models\User\User;
use App\Rules\UsableWarehouse;
use App\Services\Asset\MovedAssetNames;
use App\Services\Core\Approval\SignatureResolverService;
use App\Services\Core\BranchAccess;
use App\Services\Core\DataTable\Template\DataTableColumnPresenter;
use App\Services\Core\EmailTemplate\EmailTemplateRenderService;
use App\Services\Core\FileAccess;
use App\Services\Core\HaveTransactionsSyncService;
use App\Services\Core\Lookup\LookupValue;
use App\Services\Core\Mention\MentionService;
use App\Services\Core\PermissionChecker;
use App\Services\Core\PrintTemplate\CommentHtmlSanitizer;
use App\Services\Core\PrintTemplate\PdfAttachmentService;
use App\Services\Core\PrintTemplate\PdfExportService;
use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use App\Services\Core\PrintTemplate\RelationTrackerService;
use App\Services\Core\SourceDocumentGuard;
use App\Services\Core\TodoService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Traits\Submitable;
use App\Utils;
use Carbon\Exceptions\InvalidFormatException;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log as LogFacade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class Controller {
    protected string $model;
    protected $service;
    protected $permissions;
    protected $modelPermissions;
    protected $onlyCreator = false;
    protected string $lang;
    protected bool $ignorePermission = false;

    /**
     * Summary of setBreadcrumbs
     *
     * @param  (Model|string)[]  $models
     * @return void
     */
    protected function setBreadcrumbs(Model|string ...$models) {
        $instanceModel = new $this->model;
        if (empty($models)) {
            $breadcrumbs = [['name' => ($instanceModel->translateKey ?? '') . '.title']];
        } else {
            $breadcrumbs = [];
            /**
             * @var Model $model
             */
            foreach ($models as $key => $model) {
                if (\gettype(value: $model) == 'string') {
                    if ($key == 0) {
                        $breadcrumbs[] = ['name' => ($instanceModel->translateKey ?? '') . '.title', 'link' => route("{$instanceModel->route}.index")];
                    }
                    $breadcrumbs[] = ['name' => $model];
                    break;
                }
                if ($key == 0) {
                    $breadcrumbs[] = ['name' => ($instanceModel->translateKey ?? '') . '.title', 'link' => route("{$model->route}.index")];
                    $name          = $model->templateLink ? Utils::convertTemplateLink($model, keepAngles: true) : Arr::get($model->toArray(), $model->keyBreadcrumb ?? '', $model->name);
                    $breadcrumbs[] = ($key == (count($models) - 1)) ?
                        ['name' => $name] :
                        ['name' => $name, 'link' => route("{$model->route}.show", $model->id)];

                    continue;
                }
                preg_match('/([^\\\\]+)$/', \get_class($model), $className);
                $alias         = $model->aliasBreadcrumb ?? $className[1];
                $value         = Arr::get($model->toArray(), $model->keyBreadcrumb ?? '', $model->name);
                $breadcrumbs[] = ($key == (count($models) - 1)) ?
                    ['name' => "{$alias}: {$value}"] :
                    ['name' => "{$alias}: {$value}", 'link' => route("{$model->route}.show", $model->id)];
            }
        }
        Inertia::share([
            'breadcrumbs' => $breadcrumbs,
        ]);
    }

    protected function guard(array|string $action, int $level = 0) {
        return $this->model::_checkPermission($action, $level);
    }

    /**
     * Summary of exceptPermission
     *
     * @return null|bool
     */
    protected function exceptPermission(string $method) {
        return null;
    }

    /**
     * Summary of enforcePermission
     *
     * @return null|string|string[]|bool
     */
    protected function enforcePermission(string $method) {
        return null;
    }

    /**
     * Tautan dokumen bertanda tangan sah bila tanda tangannya valid, punya masa berlaku (tautan lama
     * tanpa `expires` tidak diterima), milik pengguna yang sedang masuk, dan hanya untuk method aman pada rute `*.show`
     * (keputusan pemilik produk 18 Desember 2026, I-2).
     */
    public static function isValidDocumentLink(Request $request): bool {
        // Hanya untuk membaca rincian: method aman dan rute `*.show`. Aksi lain dengan tautan ini tetap lewat izin biasa.
        $routeName = $request->route()?->getName();

        return $request->isMethodSafe()
            && \is_string($routeName) && str_ends_with($routeName, '.show')
            && $request->hasValidSignature()
            && $request->query('expires') !== null
            && $request->user()?->id == ($request->u ?? '');
    }

    public function __construct(Request $request, ?string $model = null) {
        if (! $model) {
            return;
        }
        $this->lang  = $request->cookie('lang') ?? 'en';
        $this->model = $model;
        if (! $model) {
            return;
        }

        Inertia::share([
            'model'        => $model,
            'translateKey' => (new $model)->translateKey ?? null,
            'bulkDestroy'  => fn (): bool => $this->supportsBulkDestroy(),
        ]);

        $ignorePermission = $this->ignorePermission
            || (method_exists($this->model, 'ignoresPermission') && $this->model::ignoresPermission());

        if (! $ignorePermission && ! $request->attributes->get('isApprovalCallback')) {
            $currentRoute = Route::getCurrentRoute();
            $method       = $currentRoute->getActionMethod();

            $customPermission = $this->exceptPermission($method) || $method == 'createPrintTemplate';
            if (! static::isValidDocumentLink($request)) {
                if ($customPermission != true) {
                    $this->permissions      = $request->session()->get('permissions');
                    $this->modelPermissions = $this->permissions[$this->model] ?? null;
                    if ($this->modelPermissions === null) {
                        abort(403);
                    }
                    $keyPermission = match ($method) {
                        'index'                  => 'select',
                        'create'                 => 'create',
                        'store'                  => 'create',
                        'show'                   => 'read',
                        'update'                 => 'write',
                        'destroy', 'destroyMany' => 'delete',
                        'import'                 => 'import',
                        'export'                 => 'export',
                        'share'                  => 'share',
                        'submit'                 => 'submit',
                        'cancel'                 => 'cancel',
                        'print'                  => 'print',
                        'printPdf'               => 'print',
                        'emailPreview'           => 'print',
                        'sendEmail'              => 'print',
                        'amend'                  => 'amend',
                        'addComment',
                        'editComment',
                        'addTag',
                        'addFile',
                        'removeComment',
                        'addAssignee' => 'read',
                        // Melepas lampiran, tag, dan penugasan mengubah dokumen: wajib izin ubah (pengetatan akses, 17 Desember 2026).
                        'removeFile',
                        'removeTag',
                        'removeAssignee' => 'write',
                        default          => $this->enforcePermission($method),
                    };
                    if ($keyPermission) {
                        $this->onlyCreator = $this->guard($keyPermission, 0);
                        $this->confirmDocumentBranchOnce($request);
                        $request->merge(['onlyCreator' => $this->onlyCreator ?? false]);

                        foreach ($currentRoute->parameters() as $value) {
                            if (\is_object($value) && \get_class($value) === $this->model) {
                                $data = $value;
                                break;
                            }
                            if (\is_string($value) && \class_exists($this->model)) {
                                $data = $this->model::find($value);
                                if ($data) {
                                    break;
                                }
                            }
                        }
                        if (isset($data)) {
                            $allowed = $this->onlyCreator ? $data?->created_by_id == $request->user()->id : true;
                            if (! $allowed) {
                                abort(403);
                            }
                        }
                    } else {
                        abort(403);
                    }
                }
            }
        }

        $this->confirmDocumentBranchOnce($request);
        $this->guardFinanceBranch($request);
        $this->grantLinkedAttachments($request);
    }

    /** Dicatat setelah penjaga cabang lolos (keputusan pemilik produk 28 Desember 2026). */
    private function grantLinkedAttachments(Request $request): void {
        $id = static::isValidDocumentLink($request) ? Route::getCurrentRoute()?->parameter(Str::camel(class_basename($this->model))) : null;
        $id = $id instanceof Model ? $id->getKey() : $id;
        if (\is_string($id) && $request->user() instanceof User) {
            FileAccess::grantByLink($request->user(), $this->model, $id, (int) $request->query('expires'));
        }
    }

    /**
     * Penjaga status dokumen final, satu titik untuk semua dokumen submitable (temuan QA akar A dan B): ubah dan ajukan
     * hanya untuk draft, revisi hanya dari dokumen batal atau ditolak. Baris dokumen dikunci dan statusnya dibaca ulang di
     * dalam transaksi yang membungkus seluruh aksi, jadi pengajuan kedua yang bersamaan menunggu lalu ditolak.
     *
     * @param  string  $method
     * @param  array<string, mixed>  $parameters
     */
    public function callAction($method, $parameters): mixed {
        // Sebelum transaksi penjaga status: pembacaan biasa di dalamnya membuat snapshot sebelum dokumen sumber terkunci.
        if ($method === 'submit') {
            $this->assertSubmittedWarehouses();
        }

        $run = function () use ($method, $parameters): mixed {
            // Di dalam `run` supaya dokumen submitable diperiksa di bawah kunci barisnya.
            if ($method === 'update') {
                // Controller berizin sendiri (GuardsRecordChanges) baru memeriksanya di dalam `update`: periksa dulu, supaya
                // pengguna tanpa hak mendapat 403, bukan 409.
                $record = isset($this->model) ? request()->route(Str::camel(class_basename($this->model))) : null;
                if ($record instanceof Model && method_exists($this, 'authorizeRecordChange')) {
                    $this->authorizeRecordChange($record);
                }
                $this->assertRecordNotStale();
            }

            return $this->{$method}(...array_values($parameters));
        };
        $document = $this->guardsDocumentStatus($method) ? request()->route(Str::camel(class_basename($this->model))) : null;
        $level    = DB::transactionLevel();
        if ($document === null) {
            try {
                return $run();
            } catch (\Throwable $e) {
                // Transaksi yang dibuka aksi tetapi belum ditutup: tanpa ini catatan galat dan sesi di database ikut hilang.
                if (DB::transactionLevel() > $level) {
                    DB::rollBack($level);
                }

                throw $e;
            }
        }

        $id = $document instanceof Model ? $document->getKey() : $document;
        DB::beginTransaction();
        try {
            $locked = $this->model::query()->withoutGlobalScopes()->setEagerLoads([])->whereKey($id)->lockForUpdate()->first();
            if ($locked !== null) {
                $this->assertStatusAllows($method, (array) $locked->status);
                // Diulang di bawah kunci: baris bisa berubah sesudah pemeriksaan di atas.
                if ($method === 'submit') {
                    UsableWarehouse::assertDocument($locked, locked: true);
                }
                // Model hasil route binding dibaca sebelum kunci didapat. Disalin dari baris terkunci, bukan `refresh()`:
                // pembacaan biasa di sini membuat snapshot MariaDB sebelum dokumen sumber terkunci.
                if ($document instanceof Model) {
                    $document->setRawAttributes($locked->getAttributes(), true)->unsetRelations();
                }
            }

            $response = $run();
            // `Submitable::checkApproval` dapat sudah meng-commit tingkat ini.
            while (DB::transactionLevel() > $level) {
                DB::commit();
            }

            return $response;
        } catch (\Throwable $e) {
            // `rollBack($level)` juga menutup transaksi service/controller yang belum ditutup.
            DB::rollBack($level);

            throw $e;
        }
    }

    /**
     * Data basi: form mengirim balik `updated_at` yang dimuatnya. Bila barisnya sudah berubah, simpan ditolak (409) supaya
     * tidak menimpa perubahan tab atau pengguna lain (QA GAPB-4). Klien yang tidak mengirim `updated_at` tidak diperiksa.
     * Work Order `start`/`complate` adalah aksi, bukan simpan form.
     */
    private function assertRecordNotStale(): void {
        $sent = request()->input('updated_at');
        if (! \is_string($sent) || $sent === '' || ! isset($this->model) || \in_array(request()->route('level'), ['start', 'complate'], true)) {
            return;
        }
        $record = request()->route(Str::camel(class_basename($this->model)));
        $id     = $record instanceof Model ? $record->getKey() : $record;
        // `id` lain di payload berarti `updated_at` itu milik baris lain.
        if (! \is_string($id) && ! \is_int($id) || (request()->has('id') && (string) request()->input('id') !== (string) $id)) {
            return;
        }
        $model  = new $this->model;
        $column = $model->getUpdatedAtColumn();
        if (! $model->usesTimestamps() || $column === null) {
            return;
        }
        $current = $model->newQueryWithoutScopes()->whereKey($id)->value($column);
        try {
            $sentAt = Carbon::parse($sent);
        } catch (InvalidFormatException) {
            return;
        }
        if ($current === null || Carbon::parse($current)->getTimestamp() === $sentAt->getTimestamp()) {
            return;
        }

        throw new HttpResponseException(response()->json(['message' => __('core/errors.record_stale')], 409));
    }

    /** Dijalankan sebelum transaksi penjaga status; diulang di bawah kunci oleh `callAction`. */
    private function assertSubmittedWarehouses(): void {
        $document = isset($this->model) ? request()->route(Str::camel(class_basename($this->model))) : null;
        if (\is_string($document)) {
            $document = $this->model::query()->withoutGlobalScopes()->setEagerLoads([])->whereKey($document)->first();
        }
        // Bukan draft dibiarkan: penjaga status yang menjawab pengajuan ulang.
        if ($document instanceof Model && \in_array(FormStatus::DRAFT, (array) $document->status, true)) {
            UsableWarehouse::assertDocument($document);
        }
    }

    /**
     * Modul Asset tidak dijaga di sini. Sales Invoice, Purchase Invoice, dan Payment Entry memeriksa draft di service-nya
     * sendiri; Journal Voucher memeriksa semuanya sendiri.
     */
    private function guardsDocumentStatus(string $method): bool {
        if (! \in_array($method, ['update', 'submit', 'amend'], true) || ! isset($this->model)
            || str_starts_with($this->model, 'App\\Models\\Asset\\') || $this->model === JournalVoucher::class
            || ! \in_array(Submitable::class, class_uses_recursive($this->model), true)) {
            return false;
        }

        if ($method === 'amend') {
            return true;
        }

        // `update` dengan level `start`/`complate` (Work Order) adalah aksi atas dokumen yang sudah diajukan.
        return ! \in_array($this->model, [SalesInvoice::class, PurchaseInvoice::class, PaymentEntry::class], true)
            && ! ($this->model === WorkOrder::class && \in_array(request()->route('level'), ['start', 'complate'], true));
    }

    /**
     * @param  array<int, FormStatus>  $statuses
     */
    /**
     * Dipanggil `BaseFormRequest` sebelum validasi isian, supaya dokumen yang sudah diajukan dijawab galat `status`.
     * Tanpa kunci; `callAction` memeriksa ulang di bawah kunci.
     */
    public function assertDocumentStatusBeforeValidation(string $method): void {
        $document = $this->guardsDocumentStatus($method) ? request()->route(Str::camel(class_basename($this->model))) : null;
        // Aksi tanpa type-hint model menerima id; izin dan cabang sudah diperiksa constructor.
        if (\is_string($document)) {
            $document = $this->model::query()->withoutGlobalScopes()->setEagerLoads([])->whereKey($document)->first();
        }
        if ($document instanceof Model) {
            $this->assertStatusAllows($method, (array) $document->status);
        }
    }

    private function assertStatusAllows(string $method, array $statuses): void {
        $allowed = $method === 'amend'
            ? \in_array(FormStatus::CANCELED, $statuses, true) || \in_array(FormStatus::REJECTED, $statuses, true)
            : \in_array(FormStatus::DRAFT, $statuses, true);
        if ($allowed) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => __('core/errors.' . ['update' => 'update_not_draft', 'submit' => 'submit_not_draft', 'amend' => 'amend_not_allowed'][$method]),
        ]);
    }

    private bool $documentBranchFollowed = false;

    /**
     * Rincian lewat tautan (GET/HEAD): bila cabang dokumen berbeda dari cabang aktif, halaman konfirmasi pindah cabang (aturan cabang, SEC-10), SETELAH izin dasar
     * model lolos (pengguna tanpa izin tidak melihat nama cabang) dan SEBELUM `onlyCreator`/penjaga cabang dinilai.
     * Konstruktor ini dijalankan lebih awal oleh `AppMiddleware`, sebelum route-model binding.
     */
    private function confirmDocumentBranchOnce(Request $request): void {
        if ($this->documentBranchFollowed) {
            return;
        }
        $this->documentBranchFollowed = true;
        if ($request->user() instanceof User) {
            BranchAccess::confirmDocumentBranch($request, $request->user(), $this->model, (bool) $this->onlyCreator);
        }
    }

    /**
     * Rincian dan aksi per dokumen ber-cabang (SEMUA model berkolom cabang, termasuk finance; keputusan pemilik produk
     * 12 Desember 2026, SEC-10): setiap route yang menunjuk satu dokumen (rincian, ubah, hapus, ajukan, batalkan, revisi,
     * cetak, surel, komentar, tag, berkas, penerima tugas) dan hapus massal diperiksa di sini, sebelum validasi request
     * dan sebelum apa pun dibaca dari dokumen. Aturan ada di `BranchAccess::assertDocumentsAccessible`; halaman
     * konfirmasi pindah cabang untuk GET dikirim lebih awal oleh `AppMiddleware` (`BranchAccess::confirmDocumentBranch`).
     */
    private function guardFinanceBranch(Request $request): void {
        $route = Route::getCurrentRoute();
        $model = $this->model;
        if ($route === null || ! \is_string($model)) {
            return;
        }

        $user      = $request->user();
        $user      = $user instanceof User ? $user : null;
        $parameter = Str::camel(class_basename($model));
        // Aksi ubah data dokumen finance dinilai lebih dulu agar pemilik cabang tanpa cabang aktif sah mendapat pesan "pilih cabang".
        // Pengguna cabang utama dilewati (Aturan Cabang butir 3); penjaga umum di bawahnya berlaku tambahan.
        $finance = ! $request->isMethodSafe() && method_exists($model, 'financeBranchLimited') && $model::financeBranchLimited() ? app(FinanceBranchAccess::class) : null;
        if ($route->hasParameter($parameter)) {
            $value = $route->parameter($parameter);
            $id    = $value instanceof Model ? $value->getKey() : $value;
            $finance?->assertDocumentAccessible($model, is_scalar($id) ? (string) $id : null);
            BranchAccess::assertDocumentsAccessible($user, $model, [$id]);
        }

        if ($route->getActionMethod() === 'destroyMany' && \is_array($request->input('ids'))) {
            $finance?->assertDocumentsAccessible($model, $request->input('ids'));
            BranchAccess::assertDocumentsAccessible($user, $model, $request->input('ids'));
        }
    }

    protected function isInertiaRequest(Request $request) {
        if (! $request->ajax()) {
            return true;
        }

        return $request->header('X-Inertia') == 'true' || $request->header('X-Inertia-Partial') == 'true';
    }

    public function addComment(CommentRequest $request, $param, CommentHtmlSanitizer $sanitizer, MentionService $mentions) {
        $request->validated();

        $mentionedIds = $mentions->mentionedUserIds($request->comment_json, $request->comment);
        $document     = $this->model::findOrFail($param);

        Log::create([
            'user_id'       => $request->user()->id,
            'loggable_id'   => $param,
            'loggable_type' => $this->model,
            'type'          => 'comment',
            'activity'      => $sanitizer->sanitize($request->comment)->sanitizedHTML,
            'comment_json'  => $request->comment_json,
        ]);

        $mentions->notify($document, $request->user(), $mentionedIds);

        return back();
    }

    public function editComment(CommentRequest $request, $param, Log $id, CommentHtmlSanitizer $sanitizer, MentionService $mentions) {
        $this->assertCommentOfDocument($id, $param);
        if ($id->user_id != $request->user()->id || $id->type != 'comment') {
            return back()->with('alert', [
                'message' => __('core/errors.comment_edit_failed'),
            ]);
        }

        // Mention lama dibaca SEBELUM update() menimpa comment_json; yang dinotifikasi
        // hanya selisihnya supaya mengedit tidak mengirim ulang ke yang sudah disebut.
        $previousIds = $mentions->mentionedUserIds($id->comment_json);
        $newIds      = array_values(array_diff(
            $mentions->mentionedUserIds($request->comment_json, $request->comment),
            $previousIds,
        ));

        $id->update([
            'activity'     => $sanitizer->sanitize($request->comment)->sanitizedHTML,
            'comment_json' => $request->comment_json,
        ]);

        $mentions->notify($this->model::find($param), $request->user(), $newIds);

        return back();
    }

    protected function renderShow($formPathname, $name, $title, $data, $props = [], $settings = []) {
        $isCreate = $data instanceof Model ? ! $data->exists : false;

        return Inertia::render('ShowGeneral', array_merge([
            'isCreate'     => $isCreate,
            'name'         => $name,
            'title'        => $title,
            'formPathname' => $formPathname ?? (new $this->model)->formComponent ?? '',
            $name          => $data,
        ], [...$props, 'settings' => $settings]));
    }

    public function removeComment(Request $request, $param, Log $id) {
        $this->assertCommentOfDocument($id, $param);
        if ($id->user_id != $request->user()->id || $id->type != 'comment') {
            return back()->with('alert', [
                'message' => __('core/errors.comment_remove_failed'),
            ]);
        }
        // Log lain tidak boleh dihapus; komentar milik sendiri boleh.
        $id->canDelete = true;
        $id->delete();

        return back();
    }

    /** Alamat dokumen lain tidak boleh dipakai untuk mengubah komentar: penjaga izin dan cabang menilai dokumen di alamat. */
    private function assertCommentOfDocument(Log $comment, mixed $param): void {
        abort_unless($comment->loggable_type === $this->model && (string) $comment->loggable_id === (string) $param, 404);
    }

    public function addTag(TagRequest $request, $param) {
        $request->validated();
        $this->model::findOrFail($param);

        if ($request->boolean('isNew') || $request->boolean('new')) {
            // Nama yang sama (tanpa membedakan huruf besar/kecil) memakai tag yang sudah ada.
            $tag = Tag::whereRaw('LOWER(name) = ?', [mb_strtolower($request->name)])->first();
            if ($tag === null) {
                $tag = Tag::create(['name' => $request->name]);
                $tag->logs()->create([
                    'user_id'  => $request->user()->id,
                    'activity' => [
                        'en' => ':user created this',
                        'id' => ':user telah membuat ini',
                    ],
                ]);
            }
        } else {
            $tag = Tag::findOrFail($request->id);
        }

        Taggable::firstOrCreate([
            'taggable_id'   => $param,
            'taggable_type' => $this->model,
            'tag_id'        => $tag->id,
        ]);

        return back();
    }

    public function removeTag(Request $request, $param, Tag $id) {
        DB::transaction(function () use ($param, $id): void {
            if (Taggable::where('taggable_id', $param)->where('taggable_type', $this->model)->where('tag_id', $id->id)->delete()) {
                Log::recordRemoval($this->model, $param, ':user removed the tag', ':user melepas tag', (string) $id->name);
            }
        });

        return back();
    }

    public function addFile(Request $request, $param) {
        preg_match('/[^\\\\]+$/', $this->model, $folderName);
        $this->model::findOrFail($param);

        // transaction(): validasi unggahan yang gagal harus rollback, kalau tidak flash error ikut hilang.
        DB::transaction(function () use ($request, $param, $folderName): void {
            File::uploadFile($request, $folderName[0], function ($file) use ($param) {
                Fileable::create([
                    'fileable_id'   => $param,
                    'fileable_type' => $this->model,
                    'file_id'       => $file->id,
                ]);
            });
        });

        return back();
    }

    public function removeFile(Request $request, $param, File $id) {
        DB::transaction(function () use ($param, $id): void {
            if (Fileable::where('fileable_id', $param)->where('fileable_type', $this->model)->where('file_id', $id->id)->delete()) {
                Log::recordRemoval($this->model, $param, ':user removed the attachment', ':user melepas lampiran', (string) $id->name);
            }
        });

        return back();
    }

    public function addAssignee(AssigneeRequest $request, $param) {
        $data = $request->validated();
        $this->model::findOrFail($param);
        $data['reference_id']   = $param;
        $data['reference_type'] = $this->model;

        app(TodoService::class)->createForReference($data);

        return back();
    }

    public function removeAssignee(Request $request, $param, Todo $id) {
        if ($id->reference_id !== $param || $id->reference_type !== $this->model) {
            abort(404);
        }

        $id->delete();

        return back();
    }

    public function print(Request $request, mixed $id, ?PrintTemplate $printTemplate = null) {
        $data = $this->model::findOrFail($id);
        $this->setBreadcrumbs($data, __('core/form.print_preview'));

        // Resolve the print template first so we can use its used_relations
        $printTemplate ??= PrintTemplate::where('model', $this->model)
            ->where('is_default', true)
            ->first();
        abort_if($printTemplate !== null && $printTemplate->model !== $this->model, 404);
        if ($printTemplate === null) {
            return redirect()->route("{$data->route}.show", $data->getKey())->with('alert', [
                'message' => __('core/errors.print_template_missing'),
            ]);
        }

        // Use template's used_relations for optimized eager loading when available
        $usedRelations = $printTemplate?->getUsedRelations() ?? [];

        $relationTracker                                             = app(RelationTrackerService::class);
        ['relations' => $validRelations, 'modelColumns' => $columns] = $relationTracker->validateRelations($this->model, $usedRelations, true);
        $data->load($validRelations);
        if ($data instanceof StockEntry) {
            $data->reloadTargetWarehouses();
        }
        MovedAssetNames::apply($data);
        MovedAssetNames::fillAssetLineItems($data);
        $this->hideRestrictedColumns($data);

        $printTemplate->loadRelations();

        $docInfo = [
            'doc_name' => $data->translateKey . '.name',
        ];

        return Inertia::render('Core/Print', [
            'doc'     => $data,
            'docInfo' => $docInfo,
            'columns' => $columns,
            // Tanda tangan diresolusi di SERVER, bukan di helper Handlebars
            // sisi klien: berkasnya tidak publik dan harus dibaca dari
            // storage sebagai data URI. Mengirim hasil resolusi yang sama
            // dengan yang dipakai render PDF adalah yang membuat pratinjau
            // dan PDF tidak bisa menyimpang (FR8).
            // Resolver sendiri sudah mengembalikan null untuk dokumen tanpa
            // approval, jadi tidak perlu dijaga lagi di sini.
            'approvalSignature' => app(SignatureResolverService::class)->resolveFinalSignature($data),
            // Slot "Dibuat oleh" (role="creator"): resolver yang sama dengan
            // render PDF server, supaya pratinjau dan PDF tidak menyimpang.
            'creatorSignature' => app(SignatureResolverService::class)->resolveCreatorSignature($data),
            'printTemplate'    => $printTemplate->toArray(),
        ]);
    }

    /** Buang kolom yang tidak boleh dilihat pengguna ini sebelum dokumen dikirim ke rincian, cetak, atau PDF. */
    protected function hideRestrictedColumns(Model $data): void {}

    /** Isi PDF selalu dibuat server dari template dan data; permintaan hanya boleh mengatur tampilannya. */
    public function printPdf(PrintPdfRequest $request, mixed $id, PrintTemplate $printTemplate) {
        abort_if($printTemplate->model !== $this->model, 404);
        $data = $this->model::findOrFail($id);
        $request->applyTo($printTemplate);

        $docInfo = [
            'doc_name' => $data->translateKey . '.name',
        ];

        $html     = app(PrintTemplateRenderService::class)->renderDocument($data, $printTemplate, $this->hideRestrictedColumns(...));
        $pdf      = app(PdfExportService::class)->generate($html, $printTemplate, $request->user(), session('currentBranch'), $data);
        $filename = Str::slug(Utils::documentName($data->translateKey) . '-' . $data->id);

        try {
            // PDF yang sebagian kolomnya disembunyikan tidak disimpan: lampiran ini dipakai surel sebagai PDF resmi dokumen.
            if (PdfAttachmentService::visibleTo(PermissionChecker::forUser($request), $this->model)) {
                app(PdfAttachmentService::class)->attach($pdf, $data);
            }
        } catch (Exception $e) {
            // Attaching is a side effect of a successful manual download —
            // a failure here must not prevent the user from receiving the
            // PDF they just generated.
            LogFacade::error('PDF manual-download attach failed', [
                'model'   => $this->model,
                'id'      => $id,
                'message' => $e->getMessage(),
            ]);
        }

        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}.pdf\"",
        ]);
    }

    public function emailPreview(Request $request, mixed $id, ?EmailTemplate $emailTemplate = null) {
        abort_if($emailTemplate !== null && $emailTemplate->model !== $this->model, 404);
        // PDF dokumen memuat semua kolom: tidak ditawarkan kepada yang tidak boleh melihatnya (`sendEmail` menolaknya).
        $mayAttachPdf = PdfAttachmentService::visibleTo(PermissionChecker::forUser($request), $this->model);
        $data         = $this->model::findOrFail($id);
        $this->hideRestrictedColumns($data);

        // Tanpa pilihan: template bawaan model ini, atau satu-satunya template yang ada (spec email-template-trigger 2.2 dan 2.3).
        if ($emailTemplate === null) {
            $templates     = EmailTemplate::where('model', $this->model)->orderByDesc('is_default')->limit(2)->get();
            $emailTemplate = $templates->count() === 1 || $templates->first()?->is_default ? $templates->first() : null;
        }

        $compiled = $emailTemplate
            ? app(EmailTemplateRenderService::class)->render($emailTemplate, $data)
            : ['subject' => '', 'body' => ''];

        // `recipient_path` buatan pengguna: hanya atribut/relasi yang boleh dibaca, dan hasilnya harus teks.
        $recipient = $emailTemplate?->recipient_path
            ? LookupValue::read($data, explode('.', $emailTemplate->recipient_path))
            : null;
        $recipient = is_string($recipient) ? $recipient : null;

        $attachableFiles = Fileable::where('fileable_id', $data->id)
            ->where('fileable_type', $this->model)
            ->when(! $mayAttachPdf, fn ($query) => $query->where('is_generated_pdf', false))
            ->with('file')
            ->get()
            ->map(fn ($f) => [
                'id'             => $f->file->id,
                'name'           => $f->file->fullname,
                'isGeneratedPdf' => $f->is_generated_pdf,
            ]);

        $hasGeneratedPdf = $attachableFiles->contains('isGeneratedPdf', true);

        // Nilai aktual (bukan nama field) untuk mention di dialog trigger —
        // beda dari emailTemplates.fields (spec 1) yang hanya kirim nama field
        // tanpa nilai, karena spec 1 untuk authoring template (belum ada dokumen nyata).
        // Hanya kolom non-relasi (tanpa nameOfFunction) yang
        // diproses — kolom relasi (hasMany/belongsTo dst) butuh eager-load
        // tersendiri untuk aman diakses, di luar scope mention field sederhana.
        // Kedalaman 1: `getColumns(0)` menelusuri seluruh pohon relasi dan menghabiskan memori pada dokumen (QA W5D-10).
        $resolvedFields = collect($this->model::getColumns(1))
            ->reject(fn ($col) => isset($col['nameOfFunction']) || in_array($col['name'], [...$data->getHidden(), ...DataTableColumnPresenter::INTERNAL_COLUMNS], true))
            ->reject(fn ($col) => is_array(data_get($data, $col['name'])) || is_object(data_get($data, $col['name'])))
            ->map(fn ($col) => [
                'id'    => "doc.{$col['name']}",
                'label' => $col['titleTrans'] ?? Str::headline($col['name']),
                'value' => (string) (data_get($data, $col['name']) ?? ''),
            ])->filter(fn ($f) => $f['value'] !== '')->values();

        return response()->json([
            'subject'         => $compiled['subject'],
            'body'            => $compiled['body'],
            'recipient'       => $recipient,
            'fromAddress'     => config('mail.from.address'),
            'fromName'        => auth()->user()->name,
            'files'           => $attachableFiles,
            'hasGeneratedPdf' => $hasGeneratedPdf,
            // Syarat checkbox "Sertakan PDF" bisa ditampilkan sama sekali —
            // tanpa PrintTemplate default, tidak ada dasar untuk merender nanti.
            'canOfferPdf'    => $mayAttachPdf && ($hasGeneratedPdf || PrintTemplate::where('model', $this->model)->where('is_default', true)->exists()),
            'resolvedFields' => $resolvedFields,
        ]);
    }

    public function sendEmail(EmailTemplateSendRequest $request, mixed $id) {
        $data = $request->validated();
        if (! PdfAttachmentService::visibleTo(PermissionChecker::forUser($request), $this->model)) {
            abort_if(! empty($data['include_pdf']) || Fileable::query()->where('fileable_type', $this->model)->where('fileable_id', $id)
                ->where('is_generated_pdf', true)->whereIn('file_id', $data['fileIds'] ?? [])->exists(), 403);
        }

        // Ditolak saat diterima (bukan hanya dibuang diam-diam oleh job): berkas di luar lampiran dokumen atau unggahan sendiri.
        $fileIds = $data['fileIds'] ?? [];
        if (array_diff($fileIds, SendEmailWithPdfJob::allowedFileIds($this->model, $id, $fileIds, $request->user()->id)) !== []) {
            throw ValidationException::withMessages(['fileIds' => __('core/emailTemplate.send.file_not_allowed')]);
        }

        SendEmailWithPdfJob::dispatch(
            $this->model,
            $id,
            $data['to'],
            $data['cc'] ?? [],
            $data['bcc'] ?? [],
            $data['subject'],
            $data['body'],
            $data['fileIds'] ?? [],
            (bool) ($data['include_pdf'] ?? false),
            $data['from_name'] ?? null,
        );

        return back()->with('success', __('core/emailTemplate.send.queued'));
    }

    public function createPrintTemplate() {
        abort_unless(PermissionChecker::forUser(request())->can(PrintTemplate::class, \App\Enums\Permission::Create), 403);
        $model         = Permission::where('model', $this->model)->first();
        $printTemplate = PrintTemplate::create([
            'model'      => $this->model,
            'name'       => "{$model->name}-" . Utils::generateRandom(5),
            'name_model' => $model->name,
        ]);
        request()->session()->push(PrintTemplateController::CREATED_SESSION_KEY, $printTemplate->id);

        return redirect()->route('printTemplates.show', $printTemplate);
    }

    public function amend(string $id) {
        $data    = $this->model::findOrFail($id);
        $newData = $data->amend();

        $route = Str::before(Route::getCurrentRoute()->getAction()['as'], '.') . '.show';

        return redirect()->route($route, $newData->id);
    }

    public function cancel(string $id) {
        $data = $this->model::findOrFail($id);
        // Dari halaman (Inertia) penolakan tampil sebagai galat validasi, bukan jendela galat mentah.
        $refuse = fn (string $message) => request()->hasHeader('X-Inertia')
            ? throw ValidationException::withMessages(['status' => $message])
            : abort(422, $message);
        if ($this->service === null) {
            $refuse(__('core/errors.cancel_not_allowed'));
        }
        // Dibangun sebelum transaksi: lihat `AssetServiceService::cancelLockQuery()`.
        $relatedLock = method_exists($this->service, 'cancelLockQuery') ? $this->service->cancelLockQuery($data) : null;

        DB::beginTransaction();
        try {
            // Urutan kunci sama dengan persetujuan (instance, lalu dokumen); status dibaca sesudah terkunci.
            ApprovalInstance::lockForDocument($data);
            foreach (Arr::wrap($relatedLock) as $query) {
                $query->lockForUpdate()->get();
            }
            $data = $this->model::query()->lockForUpdate()->findOrFail($id);
            // Sebelum `canCancel`: pesannya menyebut dokumen yang harus dibatalkan lebih dulu.
            $blocked = SourceDocumentGuard::dependentsMessage($data);
            if ($blocked !== null) {
                $refuse($blocked);
            }
            if (! ($data->canCancel ?? false)) {
                $refuse(__('core/errors.cancel_not_allowed'));
            }

            $this->service->cancel($data);
            event(new AuditableModelSaved($data, 'cancelled'));
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return back();
    }

    /**
     * Hook validasi sebelum penghapusan. Controller meng-override untuk
     * guard tambahan (mis. BranchController menolak hapus branch utama).
     * Lempar exception / abort() untuk membatalkan.
     */
    protected function beforeDestroy(Model $data): void {}

    protected function indexRouteName(): string {
        return Str::before(Route::getCurrentRoute()->getAction()['as'], '.') . '.index';
    }

    /**
     * Apakah penghapusan memerlukan konfirmasi password user.
     * Controller meng-override bila hapus harus dikonfirmasi password.
     */
    protected function destroyRequiresPassword(): bool {
        return false;
    }

    /**
     * Validasi password user saat penghapusan memerlukannya.
     */
    protected function validateDestroyPassword(): void {
        if ($this->destroyRequiresPassword()) {
            request()->validate(['password' => ['required', 'current_password']]);
        }
    }

    /**
     * Menghapus satu record beserta hook guard dan audit log.
     * Dipakai bersama oleh destroy() dan destroyMany(); wajib dipanggil
     * di dalam transaksi oleh pemanggil.
     */
    protected function destroyRecord(Model $data): void {
        $this->beforeDestroy($data);
        app(HaveTransactionsSyncService::class)->refreshFlag($data);
        $data->delete();
        event(new AuditableModelSaved($data, 'deleted'));
    }

    /**
     * Apakah controller ini mendukung hapus massal (route destroyMany ada
     * dan penghapusan tidak dinonaktifkan/dikustomisasi tanpa destroyRecord).
     */
    protected function supportsBulkDestroy(): bool {
        if (! isset($this->model) || ! is_subclass_of($this->model, Model::class)) {
            return false;
        }
        $routeName = Str::before(Route::currentRouteName() ?? '', '.') . '.destroyMany';
        if (! Route::has($routeName)) {
            return false;
        }
        $destroyOwner = (new \ReflectionMethod($this, 'destroy'))->getDeclaringClass()->getName();
        $recordOwner  = (new \ReflectionMethod($this, 'destroyRecord'))->getDeclaringClass()->getName();

        return $destroyOwner === self::class || $recordOwner !== self::class;
    }

    /**
     * Label record untuk pesan error hapus massal.
     */
    protected function recordLabel(Model $record): string {
        if (method_exists($record, 'templateLink') && $record::templateLink()) {
            $label = Utils::convertTemplateLink($record);
            if (\is_string($label) && trim($label) !== '') {
                return $label;
            }
        }

        return (string) ($record->code ?? $record->name ?? $record->getKey());
    }

    /**
     * Pesan kegagalan hapus dari ValidationException atau abort() (HttpException).
     */
    protected function destroyFailureMessage(\Throwable $e): string {
        $message = $e instanceof ValidationException
            ? collect($e->errors())->flatten()->first()
            : $e->getMessage();

        return (string) (filled($message) ? $message : __('core/datatable.delete_not_allowed'));
    }

    public function destroy(mixed $id) {
        $data = $this->model::findOrFail($id);
        $this->validateDestroyPassword();
        // Dikunci seperti `destroyMany()`: data baru tidak bisa merujuk record ini di antara pemeriksaan dan penghapusan.
        DB::transaction(fn () => $this->destroyRecord($this->model::lockForUpdate()->findOrFail($data->getKey())));

        return redirect()->route($this->indexRouteName());
    }

    /**
     * Hapus massal dalam satu transaksi; gagal satu record = rollback semua.
     */
    public function destroyMany(Request $request) {
        abort_unless($this->supportsBulkDestroy(), 405);
        $validated = $request->validate([
            'ids'   => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'string', 'distinct'],
        ]);
        $this->validateDestroyPassword();

        $deletedCount = DB::transaction(function () use ($validated, $request): int {
            $records = $this->model::whereKey($validated['ids'])->orderBy((new $this->model)->getKeyName())->lockForUpdate()->get();
            abort_if($records->count() !== \count($validated['ids']), 404);

            if ($this->onlyCreator) {
                $userId = $request->user()->id;
                abort_if($records->contains(fn (Model $record) => $record->created_by_id != $userId), 403);
            }

            foreach ($records as $record) {
                try {
                    $this->destroyRecord($record);
                } catch (ValidationException|HttpExceptionInterface|\LogicException $e) {
                    throw ValidationException::withMessages([
                        'delete' => $this->recordLabel($record) . ': ' . $this->destroyFailureMessage($e),
                    ]);
                }
            }

            return $records->count();
        });

        return redirect()->route($this->indexRouteName())
            ->with('success', __('core/datatable.deleted_count', ['count' => $deletedCount]));
    }
}
