<?php

namespace App\Services\Core\PrintTemplate;

use App\Models\Core\File;
use App\Models\Core\Fileable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Renderer PDF tidak boleh mengambil apa pun dari jaringan atau disk, jadi gambar unggahan (`/files/{id}/preview`)
 * disisipkan sebagai `data:`. Berkas dicari lewat id-nya (path disk tidak pernah dibentuk dari `src`), dan izinnya
 * sama dengan `FileController::preview`: pengguna yang masuk, atau berkas publik. Tanpa pengguna (job antrean) hanya
 * berkas publik atau lampiran dokumen yang dicetak. Keputusan pemilik produk 28 Desember 2026.
 */
final class OwnImageInliner {
    private const MAX_BYTES = 10 * 1024 * 1024;

    /** `data:` untuk `src` gambar unggahan yang boleh disisipkan; selain itu null (`src` dibiarkan apa adanya). */
    public function dataUri(string $src, ?Model $document): ?string {
        if (! OwnImageGuard::allows($src)) {
            return null;
        }
        $path = (string) parse_url(trim($src), PHP_URL_PATH);
        if (preg_match('~(?:^|/)files/([0-9a-z]{26})/preview$~i', $path, $match) !== 1) {
            return null;
        }
        $file = File::query()->find($match[1]);
        if ($file === null || ! $this->mayEmbed($file, $document) || ! Storage::exists($file->path)) {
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

    private function mayEmbed(File $file, ?Model $document): bool {
        if ($file->is_public || auth()->user() !== null) {
            return true;
        }

        return $document !== null && Fileable::query()
            ->where('file_id', $file->id)
            ->where('fileable_type', $document::class)
            ->where('fileable_id', $document->getKey())
            ->exists();
    }
}
