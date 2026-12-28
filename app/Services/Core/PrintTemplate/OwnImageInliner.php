<?php

namespace App\Services\Core\PrintTemplate;

use App\Models\Core\File;
use App\Models\User\User;
use App\Services\Core\FileAccess;
use Illuminate\Support\Facades\Storage;

/**
 * Renderer PDF tidak boleh mengambil apa pun dari jaringan atau disk, jadi gambar unggahan (`/files/{id}/preview`)
 * disisipkan sebagai `data:`. Berkas dicari lewat id-nya (path disk tidak pernah dibentuk dari `src`), dan izinnya
 * `FileAccess` untuk pengguna pemicu (juga di job antrean). Tanpa pengguna hanya berkas publik. Keputusan pemilik
 * produk 28 Desember 2026.
 */
final class OwnImageInliner {
    private const MAX_BYTES = 10 * 1024 * 1024;

    /** `data:` untuk `src` gambar unggahan yang boleh disisipkan; selain itu null (`src` dibiarkan apa adanya). */
    public function dataUri(string $src, ?User $user, ?string $branchId): ?string {
        if (! OwnImageGuard::allows($src)) {
            return null;
        }
        $path = (string) parse_url(trim($src), PHP_URL_PATH);
        if (preg_match('~(?:^|/)files/([0-9a-z]{26})/preview$~i', $path, $match) !== 1) {
            return null;
        }
        $file = File::query()->find($match[1]);
        if ($file === null || ! FileAccess::allows($file, $user, $branchId) || ! Storage::exists($file->path)) {
            return null;
        }
        if (Storage::size($file->path) > self::MAX_BYTES) {
            return null;
        }
        // Tipe dibaca dari isinya: `Storage::mimeType()` jatuh ke ekstensi bila isinya teks biasa.
        $bytes = (string) Storage::get($file->path);
        $mime  = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! \in_array($mime, File::IMAGE_MIME_TYPES, true)) {
            return null;
        }

        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }
}
