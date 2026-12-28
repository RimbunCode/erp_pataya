<?php

namespace App\Services\Core;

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
 * dokumennya: izin `read`, hanya-pembuat, dan cabang); avatar (semua pengguna masuk); gambar item (izin `read`/`select`
 * Item); selain itu hanya pengunggahnya. Tidak membaca `Auth`/sesi untuk cabang supaya job antrean memakai aturan yang sama.
 */
final class FileAccess {
    public static function allows(File $file, ?User $user, ?string $branchId): bool {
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
                && self::canViewDocument($a->fileable_type, $a->fileable_id, $user, $branchId, $permissions));
        }

        if (User::query()->where('image', $file->id)->exists()) {
            return true;
        }
        foreach ([Item::class, ItemVariant::class] as $model) {
            // Izin Item juga membuka gambar variannya.
            if (($permissions->canAction(Item::class, 'read') || $permissions->canAction(Item::class, 'select')
                || $permissions->canAction($model, 'read') || $permissions->canAction($model, 'select'))
                && $model::query()->where('image', $file->id)->exists()) {
                return true;
            }
        }

        if ($attachments->isNotEmpty()) {
            return $attachments->contains(fn (Fileable $a): bool => self::canViewDocument($a->fileable_type, $a->fileable_id, $user, $branchId, $permissions));
        }

        return $file->created_by_id !== null && $file->created_by_id === $user->getKey();
    }

    public static function isSignature(File $file): bool {
        return User::query()->where('signature_file_id', $file->id)->exists();
    }

    private static function isCompanyLogo(File $file): bool {
        return CoreSetting::query()->where('company_image_id', $file->id)->exists();
    }

    private static function canViewDocument(string $class, string $id, User $user, ?string $branchId, PermissionChecker $permissions): bool {
        if ($class === AssetServiceActivity::class) {
            $service = AssetServiceActivity::query()->find($id)?->assetService;

            return $service !== null && self::canViewDocument($service::class, $service->getKey(), $user, $branchId, $permissions);
        }
        if (! is_subclass_of($class, Model::class)) {
            return false;
        }

        // Scope cabang dilepas: cabang diperiksa eksplisit di bawah (scope lolos bila sesi tidak memuat cabang aktif).
        $document = $class::query()->withoutGlobalScope('branch')->find($id);
        if ($document === null) {
            return false;
        }

        if (! (method_exists($class, 'ignoresPermission') && $class::ignoresPermission())) {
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
