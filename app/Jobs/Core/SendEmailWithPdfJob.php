<?php

namespace App\Jobs\Core;

use App\Models\Core\EmailTemplate;
use App\Models\Core\File;
use App\Models\Core\Fileable;
use App\Models\Core\PrintTemplate;
use App\Models\User\User;
use App\Notifications\AnonymousEmailNotifiable;
use App\Notifications\EmailTemplateSendNotification;
use App\Services\Core\EmailTemplate\EmailHtmlSanitizer;
use App\Services\Core\PrintTemplate\OwnImageInliner;
use App\Services\Core\PrintTemplate\PdfAttachmentService;
use App\Services\Core\PrintTemplate\PdfExportService;
use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Kirim email trigger manual, sekaligus generate PDF (jika diminta dan
 * belum tersimpan) dalam satu unit kerja queue. Berbeda dari
 * `AttachGeneratedPdfJob` (auto-attach saat approval, kegagalan attach
 * TIDAK PERNAH menggagalkan approval) — di sini kegagalan generate PDF,
 * ketika user secara eksplisit meminta `$includePdf`, SENGAJA
 * menggagalkan seluruh job: email tidak boleh terkirim tanpa PDF yang
 * diminta secara diam-diam.
 */
class SendEmailWithPdfJob implements ShouldQueue {
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Pemicu dan cabang aktifnya, untuk izin gambar privat di PDF. Bukan promoted: aman bagi payload lama.
    public ?string $userId   = null;
    public ?string $branchId = null;

    public function __construct(
        public string $modelClass,
        public mixed $documentId,
        public string $to,
        public array $cc,
        public array $bcc,
        public string $subject,
        public string $body,
        public array $fileIds,
        public bool $includePdf,
        public ?string $fromName,
    ) {
        $this->userId   = Auth::id();
        $this->branchId = session('currentBranch');
    }

    /**
     * Berkas yang boleh ikut surel sebuah dokumen: lampiran dokumen itu, atau draft unggahan pengirim sendiri (unggahan
     * dari dialog kirim surel). Satu aturan untuk penerimaan kiriman dan job, supaya berkas dokumen atau pengguna lain
     * tidak ikut terlampir.
     *
     * @param  list<string>  $fileIds
     * @return list<string>
     */
    public static function allowedFileIds(string $modelClass, mixed $documentId, array $fileIds, ?string $userId): array {
        if ($fileIds === []) {
            return [];
        }

        $attached = Fileable::where('fileable_id', $documentId)->where('fileable_type', $modelClass)
            ->whereIn('file_id', $fileIds)->pluck('file_id')->all();
        $drafts = $userId === null ? []
            : File::query()->whereKey($fileIds)->where('is_draft', true)->where('created_by_id', $userId)->pluck('id')->all();

        return array_values(array_intersect($fileIds, [...$attached, ...$drafts]));
    }

    public function handle(
        PrintTemplateRenderService $renderService,
        PdfExportService $pdfExportService,
        PdfAttachmentService $attachmentService,
    ): void {
        $document = $this->modelClass::findOrFail($this->documentId);

        $fileIds = self::allowedFileIds($this->modelClass, $document->getKey(), $this->fileIds, $this->userId);

        if (count($fileIds) !== count($this->fileIds)) {
            Log::warning('SendEmailWithPdfJob: fileIds ditolak karena bukan lampiran dokumen atau unggahan pengirim', [
                'model'      => $this->modelClass,
                'documentId' => $this->documentId,
                'rejected'   => array_values(array_diff($this->fileIds, $fileIds)),
            ]);
        }

        if ($this->includePdf) {
            $existing = Fileable::where('fileable_id', $document->getKey())
                ->where('fileable_type', $this->modelClass)
                ->where('is_generated_pdf', true)
                ->latest()
                ->first();

            if ($existing) {
                $fileIds[] = $existing->file_id;
            } else {
                // Sengaja TIDAK try-catch di sini — kegagalan generate PDF
                // ketika diminta eksplisit harus menggagalkan seluruh job.
                $template  = PrintTemplate::where('model', $this->modelClass)->where('is_default', true)->firstOrFail();
                $html      = $renderService->renderDocument($document, $template);
                $pdf       = $pdfExportService->generate($html, $template, $this->userId === null ? null : User::find($this->userId), $this->branchId, $document);
                $file      = $attachmentService->attach($pdf, $document);
                $fileIds[] = $file->id;
            }
        }

        $attachments = File::whereIn('id', $fileIds)
            ->get()
            ->map(fn (File $file) => ['path' => Storage::path($file->path), 'name' => $file->fullname])
            ->toArray();

        // Template yang dipakai tidak dikirim klien, jadi semua template milik model dokumen ini diperhitungkan.
        $owners = [[$this->modelClass, $document->getKey()], ...EmailTemplate::query()->where('model', $this->modelClass)->pluck('id')
            ->map(fn (string $id): array => [EmailTemplate::class, $id])->all()];
        [$body, $embeds] = (new OwnImageInliner($this->userId === null ? null : User::find($this->userId), $this->branchId, $owners))->embedInMail(EmailHtmlSanitizer::clean($this->body));

        Notification::send(
            new AnonymousEmailNotifiable($this->to, $this->cc, $this->bcc),
            new EmailTemplateSendNotification($this->subject, $body, $attachments, $this->fromName, $embeds),
        );
    }

    public function failed(Throwable $e): void {
        Log::error('SendEmailWithPdfJob gagal — email tidak terkirim', [
            'model'      => $this->modelClass,
            'documentId' => $this->documentId,
            'to'         => $this->to,
            'includePdf' => $this->includePdf,
            'error'      => $e->getMessage(),
        ]);
    }
}
