<?php

namespace App\Services\Core\PrintTemplate;

use App\Models\Core\CoreSetting;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Inventory\Item;
use App\Models\Inventory\ItemVariant;
use App\Models\User\User;
use App\Services\Core\FileAccess;
use Illuminate\Support\Facades\Storage;

/**
 * Gambar unggahan (`/files/{id}/preview`) yang boleh ditanam ke PDF server (`data:`) dan surel (`cid:`), karena renderer
 * PDF tidak boleh mengambil apa pun dari jaringan atau disk dan penerima surel tidak bisa memuatnya.
 *
 * Izin pemicu saja tidak cukup: alamat bisa ditanam orang lain. Hanya berkas publik, logo, gambar item/varian, atau yang
 * terlampir pada `$owners` (dokumen yang dirender, template, kop) yang ditanam, dan pemicu tetap harus boleh membukanya
 * (`FileAccess`). Khusus surel, unggahan pengirim sendiri boleh ditanam walau tidak terlampir. Tanda tangan selalu ditolak (ditanam `SignatureResolverService`). Keputusan pemilik produk
 * 29 Desember 2026. Berkas dicari lewat id-nya; path disk tidak pernah dibentuk dari `src`.
 */
final class OwnImageInliner {
    private const MAX_BYTES = 10 * 1024 * 1024;

    /** @var array<string, array{0: File, 1: string}|null> per id berkas; gambar berulang cukup diperiksa sekali */
    private array $resolved = [];

    /** @param  list<array{0: string, 1: ?string}>  $owners  [kelas, id] yang lampirannya boleh ditanam */
    public function __construct(private ?User $user, private ?string $branchId, private array $owners) {}

    /** `data:` untuk `src` yang boleh ditanam; selain itu null (`src` dibiarkan apa adanya). */
    public function dataUri(string $src): ?string {
        $image = $this->resolve($src);

        return $image === null ? null : 'data:' . $image[1] . ';base64,' . base64_encode((string) Storage::get($image[0]->path));
    }

    /**
     * Ganti `src` gambar unggahan yang boleh ditanam dengan `cid:`; isi surel selebihnya tidak disentuh.
     *
     * @return array{0: string, 1: list<array{cid: string, path: string, mime: string}>}
     */
    public function embedInMail(string $body): array {
        $embeds = [];
        $body   = preg_replace_callback('~(<img\b[^>]*?\ssrc\s*=\s*)(["\'])(.*?)\2~is', function (array $match) use (&$embeds): string {
            $image = $this->resolve(html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5), ownUploads: true);
            if ($image === null) {
                return $match[0];
            }
            $cid          = 'img-' . $image[0]->id;
            $embeds[$cid] = ['cid' => $cid, 'path' => $image[0]->path, 'mime' => $image[1]];

            return $match[1] . $match[2] . 'cid:' . $cid . $match[2];
        }, $body) ?? $body;

        return [$body, array_values($embeds)];
    }

    /** @return array{0: File, 1: string}|null berkas, tipe */
    private function resolve(string $src, bool $ownUploads = false): ?array {
        if (! OwnImageGuard::allows($src)) {
            return null;
        }
        $path = (string) parse_url(trim($src), PHP_URL_PATH);
        if (preg_match('~(?:^|/)files/([0-9a-z]{26})/preview$~i', $path, $match) !== 1) {
            return null;
        }
        $key = (int) $ownUploads . strtolower($match[1]);
        if (! \array_key_exists($key, $this->resolved)) {
            $this->resolved[$key] = $this->check($match[1], $ownUploads);
        }

        return $this->resolved[$key];
    }

    /** @return array{0: File, 1: string}|null */
    private function check(string $id, bool $ownUploads): ?array {
        $file = File::query()->find($id);
        $own  = $ownUploads && $this->user !== null && $file?->created_by_id === $this->user->id;
        if ($file === null || FileAccess::isSignature($file) || (! $own && ! $this->belongs($file))
            || ! FileAccess::allows($file, $this->user, $this->branchId) || ! Storage::exists($file->path)) {
            return null;
        }
        if (Storage::size($file->path) > self::MAX_BYTES) {
            return null;
        }
        // Tipe dibaca dari isinya: `Storage::mimeType()` jatuh ke ekstensi bila isinya teks biasa.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer((string) Storage::get($file->path));

        return \in_array($mime, File::IMAGE_MIME_TYPES, true) ? [$file, $mime] : null;
    }

    private function belongs(File $file): bool {
        return $file->is_public
            || CoreSetting::query()->where('company_image_id', $file->id)->exists()
            || Item::query()->where('image', $file->id)->exists()
            || ItemVariant::query()->where('image', $file->id)->exists()
            || Fileable::query()->where('file_id', $file->id)->where(function ($any): void {
                $any->whereRaw('1 = 0');
                foreach ($this->owners as [$class, $id]) {
                    if ($id !== null) {
                        $any->orWhere(fn ($one) => $one->where('fileable_type', $class)->where('fileable_id', $id));
                    }
                }
            })->exists();
    }
}
