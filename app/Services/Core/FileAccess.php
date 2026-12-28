<?php

namespace App\Services\Core;

use App\Models\Core\Chart;
use App\Models\Core\Dashboard;
use App\Models\Core\NumberCard;
use App\Models\Core\PrintTemplate;
use App\Models\DashboardWidget;
use App\Services\Core\Desk\DeskResolverService;
use App\Services\Core\WidgetSource\WidgetSourceAccess;
use App\Enums\Permission;
use App\Http\Middleware\AppMiddleware;
use App\Models\Asset\AssetServiceActivity;
use App\Models\Core\CoreSetting;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\Todo;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\User\User;
use App\Services\Core\Approval\ApprovalAccessService;
use App\Services\Core\PrintTemplate\PdfAttachmentService;
use Illuminate\Database\Eloquent\Model;

/**
 * Siapa yang boleh membuka isi/metadata sebuah berkas (keputusan pemilik produk 28 Desember 2026). Urutan: berkas publik
 * dan logo perusahaan; tanda tangan (aturan `user.signature.show`); lampiran dokumen (boleh melihat salah satu
 * dokumennya: izin `read`, hanya-pembuat, dan cabang); avatar dan gambar item/varian (semua pengguna
 * masuk); selain itu hanya pengunggahnya. Tidak membaca `Auth`/sesi untuk cabang supaya job antrean memakai aturan yang sama.
 */
final class FileAccess {
    private const LINK_GRANTS = 'documentLinkGrants';

    /** Tautan dokumen bertanda tangan yang sah membuka lampiran dokumen itu di sesi ini sampai tautannya kedaluwarsa. */
    public static function grantByLink(User $user, string $class, string $id, int $expires): void {
        $grants = array_filter((array) session(self::LINK_GRANTS, []), fn (int $until): bool => $until > now()->timestamp);

        session([self::LINK_GRANTS => [...$grants, "{$user->id}|{$class}|{$id}" => $expires]]);
    }

    private static function grantedByLink(User $user, string $class, string $id): bool {
        return (session(self::LINK_GRANTS, [])["{$user->id}|{$class}|{$id}"] ?? 0) > now()->timestamp;
    }

    /** `$viaLink` hanya untuk membuka berkas: hibah tautan tidak boleh dipakai melampirkan ulang. */
    public static function allows(File $file, ?User $user, ?string $branchId, bool $viaLink = false): bool {
        if ($file->is_public || self::isCompanyLogo($file)) {
            return true;
        }
        if ($user === null) {
            return false;
        }

        $owner = User::query()->where('signature_file_id', $file->id)->first();
        if ($owner !== null) {
            return app(ApprovalAccessService::class)->canViewSignatureOf($user, $owner);
        }

        $permissions = $user->is(request()->user())
            ? PermissionChecker::forUser(request())
            : new PermissionChecker(AppMiddleware::resolvePermissionsFor($user->id));

        $attachments = Fileable::query()->where('file_id', $file->id)->get();
        // PDF hasil generate hanya dinilai lewat lampiran hasil generate (kolom terbatas, `generatedPdfVisibility`).
        $generated = $attachments->where('is_generated_pdf', true);
        if ($generated->isNotEmpty()) {
            return $generated->contains(fn (Fileable $a): bool => PdfAttachmentService::visibleTo($permissions, $a->fileable_type)
                && self::canViewDocument($a->fileable_type, $a->fileable_id, $user, $branchId, $permissions, $viaLink));
        }

        if (User::query()->where('image', $file->id)->exists()) {
            return true;
        }
        if (\in_array($file->mime_type, File::IMAGE_MIME_TYPES, true) && (Item::query()->where('image', $file->id)->exists()
            || ItemVariant::query()->where('image', $file->id)->exists())) {
            return true;
        }

        if ($attachments->isNotEmpty()) {
            return $attachments->contains(fn (Fileable $a): bool => self::canViewDocument($a->fileable_type, $a->fileable_id, $user, $branchId, $permissions, $viaLink));
        }

        return $file->created_by_id !== null && $file->created_by_id === $user->getKey();
    }

    public static function isSignature(File $file): bool {
        return User::query()->where('signature_file_id', $file->id)->exists();
    }

    private static function isCompanyLogo(File $file): bool {
        return CoreSetting::query()->where('company_image_id', $file->id)->exists();
    }

    private static function canViewDocument(string $class, string $id, User $user, ?string $branchId, PermissionChecker $permissions, bool $viaLink): bool {
        if ($class === AssetServiceActivity::class) {
            $service = AssetServiceActivity::query()->find($id)?->assetService;

            return $service !== null && self::canViewDocument($service::class, $service->getKey(), $user, $branchId, $permissions, $viaLink);
        }
        if (! is_subclass_of($class, Model::class)) {
            return false;
        }

        // Scope cabang dilepas: cabang diperiksa eksplisit di bawah (scope lolos bila sesi tidak memuat cabang aktif).
        $document = $class::query()->withoutGlobalScope('branch')->find($id);
        if ($document === null) {
            return false;
        }

        $open = (method_exists($class, 'ignoresPermission') && $class::ignoresPermission())
            || ($viaLink && self::grantedByLink($user, $class, $id))
            || self::isAudience($document, $user, $permissions);
        if (! $open) {
            if (! $permissions->canAction($class, 'read')) {
                return false;
            }
            if ($permissions->isOnlyCreator($class, Permission::Read) && $document->created_by_id !== $user->getKey()) {
                return false;
            }
        }

        // ToDo mengikuti cabang dokumen rujukannya, sama dengan rincian ToDo.
        if ($document instanceof Todo && $document->reference_type !== null) {
            $reference = $document->reference_type::query()->withoutGlobalScope('branch')->find($document->reference_id);

            return $reference !== null && self::inBranch($reference, $user, $branchId);
        }

        return self::inBranch($document, $user, $branchId);
    }

    /** Pembaca isian yang melihatnya tanpa izin `read` atas dokumennya (dashboard Desk dan hasil cetak). */
    private static function isAudience(Model $document, User $user, PermissionChecker $permissions): bool {
        if ($document instanceof PrintTemplate) {
            // Pengguna yang boleh mencetak dengan template ini (atau dengan template yang memakainya sebagai kop).
            return PrintTemplate::query()->where('id', $document->id)->orWhere('letter_head_id', $document->id)->pluck('model')
                ->contains(fn (?string $model): bool => $model !== null && $permissions->canAction($model, 'print'));
        }
        if ($document instanceof Dashboard) {
            return self::onVisibleDesk([$document->id], $user, $permissions);
        }
        if ($document instanceof NumberCard || $document instanceof Chart) {
            $column  = $document instanceof Chart ? 'chart_id' : 'number_card_id';
            $source  = WidgetSourceAccess::canonical($document->model_class);
            $widgets = DashboardWidget::query()->where($column, $document->id)->pluck('dashboard_id')->all();

            return ($source === null || ($user->is(request()->user()) && WidgetSourceAccess::canUse(request(), $source)))
                && self::onVisibleDesk($widgets, $user, $permissions);
        }

        return false;
    }

    /** @param  list<string>  $dashboardIds */
    private static function onVisibleDesk(array $dashboardIds, User $user, PermissionChecker $permissions): bool {
        return app(DeskResolverService::class)->visibleDesksFor($user, $permissions)->whereIn('dashboard_id', $dashboardIds)->isNotEmpty();
    }

    /** Aturan Cabang rincian, sama dengan `BranchAccess::assertDocumentsAccessible`. */
    private static function inBranch(Model $document, User $user, ?string $branchId): bool {
        $class = $document::class;
        if (! BranchAccess::isDocumentGuarded($class) || BranchAccess::isMainBranchUser($user)) {
            return true;
        }
        if (! BranchAccess::usableActive($user, $branchId)) {
            return false;
        }
        $documentBranch = $document->getAttribute($class::getBranchColumn());

        return $documentBranch === $branchId || ($documentBranch === null
            && method_exists($class, 'branchFilterIncludesUnassigned') && $class::branchFilterIncludesUnassigned());
    }
}
