<?php

namespace App\Services\Core\Lookup;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Throwable;

/**
 * Daftar model di `app/Models` beserta tabelnya, untuk pemeriksaan endpoint lookup.
 *
 * Memindai (memuat dan membuat tiap kelas) hanya sekali per isi folder: hasilnya disimpan di cache store dengan kunci
 * sidik jari berkas (path, mtime, ukuran), jadi deploy atau perubahan berkas otomatis memakai kunci baru. Di dalam satu
 * proses hasilnya diingat, sehingga sidik jari pun hanya dihitung sekali per request.
 */
final class LookupModels {
    /** @var array<class-string<Model>, string>|null */
    private static ?array $memo = null;

    /**
     * @return array<class-string<Model>, string> kelas model konkret => nama tabel
     */
    public static function all(): array {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $files = File::allFiles(app_path('Models'));
        $key   = 'lookup_models:' . \md5(\implode('|', \array_map(
            fn ($file) => $file->getRelativePathname() . ':' . $file->getMTime() . ':' . $file->getSize(),
            $files,
        )));

        try {
            return self::$memo = Cache::remember($key, (int) config('datatable.config_cache_ttl_seconds', 86400), fn () => self::scan($files));
        } catch (Throwable) {
            return self::$memo = self::scan($files);
        }
    }

    /**
     * @return list<class-string<Model>>
     */
    public static function forTable(string $table): array {
        return \array_keys(self::all(), $table, true);
    }

    /** Dipanggil test: static hidup selama seluruh proses PHPUnit. */
    public static function forgetMemo(): void {
        self::$memo = null;
    }

    /**
     * @param  array<int, SplFileInfo>  $files
     * @return array<class-string<Model>, string>
     */
    private static function scan(array $files): array {
        $models = [];
        foreach ($files as $file) {
            $class = 'App\\Models\\' . \str_replace(['/', '\\'], '\\', \substr($file->getRelativePathname(), 0, -4));
            if (\is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                $models[$class] = (new $class)->getTable();
            }
        }

        return $models;
    }
}
