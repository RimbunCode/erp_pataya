<?php

namespace App\Services\Core;

use App\Models\CRM\Quotation;
use App\Models\CRM\QuotationSection;
use App\Models\CRM\QuotationSectionTemplate;
use App\Models\Core\Chart;
use App\Models\Core\Dashboard;
use App\Models\Core\EmailTemplate;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\Log;
use App\Models\Core\NumberCard;
use App\Models\Core\PrintTemplate;
use App\Models\Core\Todo;
use App\Models\DashboardWidget;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketResponse;
use App\Models\User\User;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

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
