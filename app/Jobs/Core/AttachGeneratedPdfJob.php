<?php

namespace App\Jobs\Core;

use App\Models\Core\ApprovalInstance;
use App\Models\Core\PrintTemplate;
use App\Models\User\User;
use App\Services\Core\PrintTemplate\PdfAttachmentService;
use App\Services\Core\PrintTemplate\PdfExportService;
use App\Services\Core\PrintTemplate\PrintTemplateRenderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Renders the approved document's default print template to PDF and
 * attaches it, off the request/response cycle. Runs after the approval
 * transaction has already committed (dispatched from
 * ApprovalInstanceController::approve()), so a failure here — missing
 * template, render error, PDF engine failure — only prevents the
 * attachment; it never affects an approval decision that already happened.
 */
class AttachGeneratedPdfJob implements ShouldQueue {
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Bukan promoted: payload yang sudah antre sebelum properti ini ada tetap bisa dibaca.
    public ?string $userId   = null;
    public ?string $branchId = null;

    public function __construct(
        public ApprovalInstance $approval,
        ?string $userId = null,
        ?string $branchId = null,
    ) {
        $this->userId   = $userId;
        $this->branchId = $branchId;
    }

    public function handle(
        PrintTemplateRenderService $renderService,
        PdfExportService $pdfExportService,
        PdfAttachmentService $attachmentService,
    ): void {
        try {
            $document = $this->approval->document;

            if ($document === null) {
                return;
            }

            $template = PrintTemplate::where('model', $document::class)
                ->where('is_default', true)
                ->first();

            if ($template === null) {
                Log::info('PDF auto-attach skipped: no default PrintTemplate configured', [
                    'model'       => $document::class,
                    'document_id' => $document->getKey(),
                ]);

                return;
            }

            $pdf = $pdfExportService->generate($renderService->renderDocument($document, $template), $template, $this->userId === null ? null : User::find($this->userId), $this->branchId, $document);

            $attachmentService->attach($pdf, $document);
        } catch (Throwable $e) {
            Log::error('PDF auto-attach failed after approval', [
                'approval_instance_id' => $this->approval->id,
                'error'                => $e->getMessage(),
            ]);
        }
    }
}
