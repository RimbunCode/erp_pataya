<?php

namespace App\Services\Core;

use App\Models\Core\Chart;
use App\Models\Core\Dashboard;
use App\Models\Core\EmailTemplate;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\Log;
use App\Models\Core\NumberCard;
use App\Models\Core\PrintTemplate;
use App\Models\Core\Todo;
use App\Models\CRM\Quotation;
use App\Models\CRM\QuotationSection;
use App\Models\CRM\QuotationSectionTemplate;
use App\Models\DashboardWidget;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketResponse;
use App\Models\User\User;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gambar unggahan yang disisipkan lewat editor dilampirkan ke dokumennya saat disimpan, supaya pembaca dokumen itu bisa
 * melihatnya (keputusan pemilik produk 28 Desember 2026). Hanya alamat yang BARU ditambahkan pada penyimpanan ini dan
 * yang boleh dibuka penyimpannya; lampiran lain tidak dipindahkan. Gagal periksa: simpan tetap jalan, tanpa lampiran.
 * Editor baru wajib menambah modelnya di `MODELS`.
 */
final class EditorImages {
    public const MODELS = [
        Log::class, TicketResponse::class, Todo::class, QuotationSection::class, QuotationSectionTemplate::class,
        EmailTemplate::class, PrintTemplate::class, Chart::class, NumberCard::class, DashboardWidget::class,
    ];

    public static function saved(Model $model): void {
        $user = Auth::user();
        if (! $user instanceof User || ($model instanceof Log && $model->type !== 'comment')) {
            return;
        }
        // Di event `saved` nilai asli belum disinkronkan: isi sebelum penyimpanan ini (kosong untuk baris baru).
        $added = array_diff(self::imageIds($model->getAttributes()), self::imageIds($model->getRawOriginal()));
        // Penyalinan dokumen (`Submitable::amend`): hanya yang sudah terlampir di dokumen asal, supaya alamat tempelan
        // tidak ikut terlampir oleh penyalin.
        $copyOf = request()->attributes->get('editorImagesCopyOf');
        if ($copyOf !== null && $added !== []) {
            $added = Fileable::query()->where('fileable_type', $copyOf[0])->where('fileable_id', $copyOf[1])->whereIn('file_id', $added)->pluck('file_id')->all();
        }
        if ($added === []) {
            return;
        }
        [$class, $id] = self::document($model);
        if ($class === null || $id === null) {
            return;
        }
        if ($model instanceof QuotationSection) {
            $added = array_filter($added, fn (string $fileId): bool => ! self::plantedInSectionTemplate($fileId));
        }

        $request  = request();
        $branch   = session('currentBranch');
        $approved = $request->attributes->get('approvedFileIds', []);
        foreach (File::query()->whereIn('id', $added)->whereIn('mime_type', File::IMAGE_MIME_TYPES)->get() as $file) {
            if (! \in_array($file->id, $approved, true)) {
                if (FileAccess::isSignature($file) || ! FileAccess::allows($file, $user, $branch)) {
                    continue;
                }
                $approved[] = $file->id;
                $request->attributes->set('approvedFileIds', $approved);
            }
            Fileable::firstOrCreate(['fileable_type' => $class, 'fileable_id' => $id, 'file_id' => $file->id]);
            if ($file->is_draft) {
                $file->forceFill(['is_draft' => false])->saveQuietly();
            }
        }
    }

    /**
     * Alamat yang ada di template bagian tetapi tidak terlampir pada satu pun template yang memuatnya bisa jadi tempelan
     * orang yang tidak boleh membuka berkasnya; pemakai template tidak boleh melampirkannya untuk orang itu.
     */
    private static function plantedInSectionTemplate(string $fileId): bool {
        $templates = QuotationSectionTemplate::query()
            ->where(fn ($any) => $any->where('content', 'like', "%{$fileId}%")->orWhere('content_json', 'like', "%{$fileId}%"))
            ->pluck('id');

        return $templates->isNotEmpty() && ! Fileable::query()->where('file_id', $fileId)
            ->where('fileable_type', QuotationSectionTemplate::class)->whereIn('fileable_id', $templates)->exists();
    }

    /**
     * Isi ulang untuk isian yang sudah tersimpan. Hanya gambar, bukan tanda tangan atau PDF hasil generate. Berkas yang
     * sudah terlampir di dokumen lain dilewati (aksesnya tidak dilebarkan otomatis). Lampiran yang pernah dilepas tidak
     * dipulihkan. Query builder: tanpa event dan scope.
     *
     * @return array{attached: int, skipped_attached_elsewhere: int}
     */
    public static function backfill(): array {
        $wanted = [];
        foreach (self::MODELS as $class) {
            $table = (new $class)->getTable();
            if (! Schema::hasTable($table)) {
                continue;
            }
            $columns = array_values(array_map(fn (array $column): string => $column['name'], array_filter(
                Schema::getColumns($table),
                fn (array $column): bool => preg_match('/char|text|json/i', $column['type_name']) === 1,
            )));
            DB::table($table)
                ->where(function ($any) use ($columns): void {
                    foreach ($columns as $column) {
                        $any->orWhere($column, 'like', '%files%preview%');
                    }
                })
                ->when(Schema::hasColumn($table, 'deleted_at'), fn ($query) => $query->whereNull('deleted_at'))
                ->when($class === Log::class, fn ($query) => $query->where('type', 'comment'))
                ->chunkById(200, function ($rows) use ($class, &$wanted): void {
                    foreach ($rows as $row) {
                        $model        = (new $class)->setRawAttributes((array) $row);
                        [$owner, $id] = self::document($model);
                        if ($owner === null || $id === null) {
                            continue;
                        }
                        foreach (self::imageIds($model->getAttributes()) as $fileId) {
                            $wanted[$fileId]["{$owner}|{$id}"] = [$owner, $id];
                        }
                    }
                });
        }

        $result = ['attached' => 0, 'skipped_attached_elsewhere' => 0];
        foreach (array_chunk(array_keys($wanted), 200) as $chunk) {
            $files = DB::table('files')->whereIn('id', $chunk)->whereNull('deleted_at')->whereIn('mime_type', File::IMAGE_MIME_TYPES)
                ->whereNotIn('id', DB::table('users')->whereNotNull('signature_file_id')->select('signature_file_id'))
                ->whereNotIn('id', DB::table('fileables')->where('is_generated_pdf', true)->select('file_id'))
                ->pluck('id');
            // Termasuk yang sudah dihapus: baris yang dilepas pengguna tidak dibuat lagi.
            $existing = DB::table('fileables')->whereIn('file_id', $files)->get()->groupBy('file_id');
            foreach ($files as $fileId) {
                $rows = $existing->get($fileId, collect());
                // `imageIds()` mengecilkan huruf; id di tabel bisa beda huruf besar (MySQL menganggapnya sama).
                $new = array_filter($wanted[strtolower($fileId)], fn (array $owner): bool => ! $rows->contains(
                    fn (object $row): bool => $row->fileable_type === $owner[0] && strcasecmp($row->fileable_id, $owner[1]) === 0,
                ));
                if ($new !== [] && $rows->contains(fn (object $row): bool => $row->deleted_at === null)) {
                    $result['skipped_attached_elsewhere'] += \count($new);

                    continue;
                }
                foreach ($new as [$owner, $id]) {
                    DB::table('fileables')->insert(['file_id' => $fileId, 'fileable_type' => $owner, 'fileable_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                    $result['attached']++;
                }
                DB::table('files')->where('id', $fileId)->where('is_draft', true)->update(['is_draft' => false]);
            }
        }

        return $result;
    }

    /** @return array{0: ?string, 1: ?string} dokumen yang pembacanya melihat isian ini */
    private static function document(Model $model): array {
        return match (true) {
            $model instanceof Log              => [$model->loggable_type, $model->loggable_id],
            $model instanceof TicketResponse   => [Ticket::class, $model->ticket_id],
            $model instanceof QuotationSection => [Quotation::class, $model->quotation_id],
            $model instanceof DashboardWidget  => [Dashboard::class, $model->dashboard_id],
            default                            => [$model::class, $model->getKey()],
        };
    }

    /**
     * Id berkas pada `src`/`url()` yang menunjuk pratinjau milik aplikasi, di HTML, CSS, atau JSON.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    private static function imageIds(array $attributes): array {
        // Garis miring terbalik dibuang agar JSON bersarang (`\/`, `\"`) terbaca sama dengan HTML.
        $text = str_replace('\\', '', implode(' ', array_filter($attributes, 'is_string')));
        preg_match_all('~(?:\bsrc["\']?\s*[=:]\s*["\']?|url\(\s*["\']?)([^"\'\s<>()]*files/([0-9a-z]{26})/preview[^"\'\s<>()]*)~i', $text, $matches, PREG_SET_ORDER);

        return array_values(array_unique(array_map(
            fn (array $match): string => strtolower($match[2]),
            array_filter($matches, fn (array $match): bool => OwnImageGuard::allows($match[1])),
        )));
    }
}
