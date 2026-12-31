<?php

namespace App\Services\Core;

use App\Enums\Permission;
use App\Http\Middleware\AppMiddleware;
use App\Models\Asset\AssetService;
use App\Models\Asset\AssetServiceActivity;
use App\Models\Core\Chart;
use App\Models\Core\CoreSetting;
use App\Models\Core\Dashboard;
use App\Models\Core\EmailTemplate;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\NumberCard;
use App\Models\Core\PrintTemplate;
use App\Models\Core\Todo;
use App\Models\CRM\Quotation;
use App\Models\CRM\QuotationSectionTemplate;
use App\Models\DashboardWidget;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\User\User;
use App\Services\Core\Approval\ApprovalAccessService;
use App\Services\Core\Desk\DeskResolverService;
use App\Services\Core\PrintTemplate\PdfAttachmentService;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Siapa yang boleh membuka isi/metadata sebuah berkas (keputusan pemilik produk 28 Desember 2026). Urutan: berkas publik
 * dan logo perusahaan; tanda tangan (aturan `user.signature.show`); PDF hasil generate (hanya lewat dokumennya); avatar
 * dan gambar item/varian; lampiran dokumen (izin `read`, hanya-pembuat, dan cabang; atau pembaca isian, khusus gambar);
 * berkas tanpa lampiran hanya pengunggahnya. Seluruhnya syarat SQL atas `files`, jadi satu berkas (`allows`) dan daftar
 * (`constrain`, log) memakai aturan yang sama dan jumlah query tidak naik seiring jumlah berkas. Cabang tidak dibaca
 * dari sesi supaya job antrean memakai aturan yang sama.
 */
final class FileAccess {
    private const LINK_GRANTS = 'documentLinkGrants';

    /** Tautan dokumen bertanda tangan yang sah membuka lampiran dokumen itu di sesi ini sampai tautannya kedaluwarsa. */
    public static function grantByLink(User $user, string $class, string $id, int $expires): void {
        $grants = array_filter((array) session(self::LINK_GRANTS, []), fn (int $until): bool => $until > now()->timestamp);

        session([self::LINK_GRANTS => [...$grants, "{$user->id}|{$class}|{$id}" => $expires]]);
    }

    /** @return list<string> id dokumen `$class` yang lampirannya dihibahkan tautan */
    private static function grantedByLink(User $user, string $class): array {
        $prefix = "{$user->id}|{$class}|";
        $grants = array_filter((array) session(self::LINK_GRANTS, []), fn (int $until, string $key): bool => $until > now()->timestamp && str_starts_with($key, $prefix), ARRAY_FILTER_USE_BOTH);

        return array_map(fn (string $key): string => substr($key, \strlen($prefix)), array_keys($grants));
    }

    /** `$viaLink` hanya untuk membuka berkas: hibah tautan tidak boleh dipakai melampirkan ulang. */
    public static function allows(File $file, ?User $user, ?string $branchId, bool $viaLink = false): bool {
        if ($file->is_public) {
            return true;
        }
        $query = File::withTrashed()->withoutGlobalScope('lookupOwnFiles')->whereKey($file->getKey());
        self::constrain($query, $user, $branchId, [$file->getKey()], $viaLink);

        return $query->exists();
    }

    /**
     * Saring query `files` ke yang boleh dibuka pengguna.
     *
     * @param  Builder<File>  $files
     * @param  list<string>|\Illuminate\Database\Query\Builder  $candidates  id yang dinilai; menentukan jenis dokumen yang perlu diperiksa
     */
    public static function constrain(Builder $files, ?User $user, ?string $branchId, mixed $candidates, bool $viaLink = false): void {
        $id        = $files->qualifyColumn('id');
        $signature = User::query()->whereNotNull('signature_file_id')->select('signature_file_id');
        $readable  = $user === null ? null : self::rules($files, $user, $branchId, $candidates, $viaLink);

        $files->where(function (Builder $any) use ($id, $user, $signature, $readable): void {
            $any->where($any->qualifyColumn('is_public'), true)
                ->orWhereIn($id, CoreSetting::query()->whereNotNull('company_image_id')->select('company_image_id'));
            if ($user === null) {
                return;
            }
            // Berkas tanda tangan hanya mengikuti aturan tanda tangan, walau juga dilampirkan atau dipakai sebagai avatar.
            $any->orWhereIn($id, User::query()->whereNotNull('signature_file_id')
                ->where(fn (Builder $owner) => $owner->whereKey($user->getKey())
                    ->orWhereIn('id', app(ApprovalAccessService::class)->visibleSignerIds($user)))
                ->select('signature_file_id'));
            $any->orWhere(fn (Builder $other) => $other->whereNotIn($id, $signature)->where($readable));
        });
    }

    /**
     * Folder (tanpa isi) atau berkas yang boleh dibuka; dipakai pustaka berkas dan saringan log.
     *
     * @param  Builder<File>  $files
     */
    public static function constrainListing(Builder $files, User $user, ?string $branchId, mixed $candidates): void {
        $files->where(fn (Builder $any) => $any->where($any->qualifyColumn('mime_type'), 'folder')
            ->orWhere(fn (Builder $file) => self::constrain($file, $user, $branchId, $candidates)));
    }

    /** Izin `read`, hanya-pembuat, dan cabang atas satu dokumen; kelas yang bukan model dijawab tidak boleh. */
    public static function canReadDocument(User $user, string $class, string $id, ?string $branchId): bool {
        $permissions = $user->is(request()->user())
            ? PermissionChecker::forUser(request())
            : new PermissionChecker(AppMiddleware::resolvePermissionsFor($user->id));

        return self::documents($class, $user, $branchId, $permissions, viaLink: false)?->whereKey($id)->exists() ?? false;
    }

    public static function isSignature(File $file): bool {
        return User::query()->where('signature_file_id', $file->id)->exists();
    }

    /** Aturan untuk berkas bukan publik dan bukan tanda tangan. */
    private static function rules(Builder $files, User $user, ?string $branchId, mixed $candidates, bool $viaLink): \Closure {
        $permissions = $user->is(request()->user())
            ? PermissionChecker::forUser(request())
            : new PermissionChecker(AppMiddleware::resolvePermissionsFor($user->id));
        $id     = $files->qualifyColumn('id');
        $mime   = $files->qualifyColumn('mime_type');
        $owner  = $files->qualifyColumn('created_by_id');
        $types  = Fileable::query()->whereIn('file_id', $candidates)->distinct()->get(['fileable_type', 'is_generated_pdf']);
        $pdfIds = Fileable::query()->where('is_generated_pdf', true)->select('file_id');

        // [jenis, hanya PDF hasil generate, dokumen terbuka penuh, dokumen yang hanya gambarnya terbuka]
        $attached = [];
        foreach ($types as $type) {
            $class     = $type->fileable_type;
            $generated = (bool) $type->is_generated_pdf;
            if ($generated && ! PdfAttachmentService::visibleTo($permissions, $class)) {
                continue;
            }
            $attached[] = [
                $class,
                $generated,
                self::documents($class, $user, $branchId, $permissions, $viaLink),
                self::audienceDocuments($class, $user, $branchId, $permissions),
            ];
        }

        $byDocument = function (Builder $any, bool $generated) use ($attached, $id, $mime): void {
            foreach ($attached as [$class, $onlyGenerated, $open, $audience]) {
                if ($generated && ! $onlyGenerated) {
                    continue;
                }
                $rows = fn (Builder $documents) => Fileable::query()->select('file_id')->where('fileable_type', $class)
                    ->when($generated, fn (Builder $q) => $q->where('is_generated_pdf', true))->whereIn('fileable_id', $documents);
                if ($open !== null) {
                    $any->orWhereIn($id, $rows($open));
                }
                if ($audience !== null) {
                    $any->orWhere(fn (Builder $image) => $image->whereIn($mime, File::IMAGE_MIME_TYPES)->whereIn($id, $rows($audience)));
                }
            }
        };

        return function (Builder $rules) use ($byDocument, $pdfIds, $id, $mime, $owner, $user): void {
            // PDF hasil generate hanya dinilai lewat lampiran hasil generate (kolom terbatas, `generatedPdfVisibility`).
            $rules->where(fn (Builder $pdf) => $pdf->whereIn($id, $pdfIds)->where(function (Builder $any) use ($byDocument, $id): void {
                $any->whereIn($id, []);
                $byDocument($any, true);
            }))->orWhere(fn (Builder $other) => $other->whereNotIn($id, $pdfIds)->where(function (Builder $any) use ($byDocument, $id, $mime, $owner, $user): void {
                $any->whereIn($id, User::query()->whereNotNull('image')->select('image'))
                    ->orWhere(fn (Builder $image) => $image->whereIn($mime, File::IMAGE_MIME_TYPES)->where(
                        fn (Builder $item) => $item->whereIn($id, Item::query()->whereNotNull('image')->select('image'))
                            ->orWhereIn($id, ItemVariant::query()->whereNotNull('image')->select('image')),
                    ))
                    ->orWhere(fn (Builder $draft) => $draft->where($owner, $user->getKey())
                        ->whereNotIn($id, Fileable::query()->select('file_id')));
                $byDocument($any, false);
            }));
        };
    }

    /** Query id dokumen `$class` yang lampirannya boleh dibuka lewat izin; null bila tidak satu pun. */
    private static function documents(string $class, User $user, ?string $branchId, PermissionChecker $permissions, bool $viaLink): ?Builder {
        if ($class === AssetServiceActivity::class) {
            $services = self::documents(AssetService::class, $user, $branchId, $permissions, $viaLink);

            return $services === null ? null : AssetServiceActivity::query()->select('id')->whereIn('asset_service_id', $services);
        }
        $query = self::inBranch($class, $user, $branchId);
        if ($query === null || (method_exists($class, 'ignoresPermission') && $class::ignoresPermission())) {
            return $query === null ? null : self::followReference($query, $class, $user, $branchId);
        }

        $model   = $query->getModel();
        $granted = $viaLink ? self::grantedByLink($user, $class) : [];
        $read    = $permissions->canAction($class, 'read');
        $onlyOwn = $read && $permissions->isOnlyCreator($class, Permission::Read);
        if (! $read && $granted === []) {
            return null;
        }
        if (! $read || $onlyOwn) {
            $query->where(function (Builder $any) use ($model, $granted, $onlyOwn, $user): void {
                $any->whereIn($model->getQualifiedKeyName(), $granted);
                if ($onlyOwn && SchemaColumnCache::hasColumn($model->getTable(), 'created_by_id')) {
                    $any->orWhere($model->qualifyColumn('created_by_id'), $user->getKey());
                }
            });
        }

        return self::followReference($query, $class, $user, $branchId);
    }

    /** ToDo mengikuti cabang dokumen rujukannya, sama dengan rincian ToDo. */
    private static function followReference(Builder $query, string $class, User $user, ?string $branchId): Builder {
        if ($class !== Todo::class) {
            return $query;
        }

        return $query->where(function (Builder $any) use ($user, $branchId): void {
            $any->whereNull('reference_type');
            foreach (Todo::query()->withoutGlobalScopes()->whereNotNull('reference_type')->distinct()->pluck('reference_type') as $type) {
                $references = self::inBranch($type, $user, $branchId);
                if ($references !== null) {
                    $any->orWhere(fn (Builder $one) => $one->where('reference_type', $type)->whereIn('reference_id', $references));
                }
            }
        });
    }

    /**
     * Pembaca isian yang melihat GAMBARnya tanpa izin `read` atas dokumennya: hasil cetak, pemakai template surel dan
     * template bagian penawaran, serta pelihat dashboard Desk.
     */
    private static function audienceDocuments(string $class, User $user, ?string $branchId, PermissionChecker $permissions): ?Builder {
        if (! \in_array($class, [PrintTemplate::class, EmailTemplate::class, QuotationSectionTemplate::class, Dashboard::class, NumberCard::class, Chart::class], true)) {
            return null;
        }
        $query = self::inBranch($class, $user, $branchId);
        if ($query === null) {
            return null;
        }
        $printable = fn (): array => $class::query()->distinct()->pluck('model')
            ->filter(fn (?string $model): bool => $model !== null && $permissions->canAction($model, 'print'))->values()->all();
        $desks = fn (): array => app(DeskResolverService::class)->visibleDesksFor($user, $permissions)->pluck('dashboard_id')->filter()->values()->all();

        if ($class === PrintTemplate::class) {
            // Boleh mencetak dengan template ini, atau dengan template yang memakainya sebagai kop.
            $models = $printable();

            return $query->select('id')->where(fn (Builder $any) => $any->whereIn('model', $models)
                ->orWhereIn('id', PrintTemplate::query()->whereIn('model', $models)->whereNotNull('letter_head_id')->select('letter_head_id')));
        }
        if ($class === EmailTemplate::class) {
            return $query->whereIn('model', $printable());
        }
        if ($class === QuotationSectionTemplate::class) {
            // Daftar template dikirim ke form buat/ubah Quotation.
            return $permissions->canAction(Quotation::class, 'create') || $permissions->canAction(Quotation::class, 'write') ? $query : null;
        }
        if ($class === Dashboard::class) {
            return $query->whereIn('id', $desks());
        }

        $column  = $class === Chart::class ? 'chart_id' : 'number_card_id';
        $sources = $class::query()->distinct()->pluck('model_class')->filter(function (?string $source) use ($user): bool {
            $source = WidgetSourceAccess::canonical($source);

            return $source === null || ($user->is(request()->user()) && WidgetSourceAccess::canUse(request(), $source));
        })->filter()->values()->all();

        return $query->whereIn('id', DashboardWidget::query()->whereIn('dashboard_id', $desks())->whereNotNull($column)->select($column))
            ->where(fn (Builder $any) => $any->whereNull('model_class')->orWhereIn('model_class', $sources));
    }

    /** Aturan Cabang rincian (`BranchAccess::assertDocumentsAccessible`) sebagai query id; null bila tidak satu pun. */
    private static function inBranch(string $class, User $user, ?string $branchId): ?Builder {
        if (! is_subclass_of($class, Model::class)) {
            return null;
        }
        // Scope cabang dilepas: cabang diterapkan eksplisit (scope lolos bila sesi tidak memuat cabang aktif).
        $query = $class::query()->withoutGlobalScope('branch');
        $query->select($query->getModel()->getQualifiedKeyName());
        if (! BranchAccess::isDocumentGuarded($class) || BranchAccess::isMainBranchUser($user)) {
            return $query;
        }
        if (! BranchAccess::usableActive($user, $branchId)) {
            return null;
        }
        $column     = $query->qualifyColumn($class::getBranchColumn());
        $unassigned = method_exists($class, 'branchFilterIncludesUnassigned') && $class::branchFilterIncludesUnassigned();

        return $query->where(fn (Builder $any) => $unassigned ? $any->where($column, $branchId)->orWhereNull($column) : $any->where($column, $branchId));
    }
}
