<?php

namespace App\Listeners\Finances\Ledger;

use App\Enums\FormStatus;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Models\Core\GlPostingStatus;
use App\Services\Finances\Posting\PostingActor;
use App\Services\Finances\Posting\PostingGateway;
use App\Services\Finances\Settlement\PaymentAllocationService;
use App\Services\Sales\Accounting\SalesInvoicePostingContextFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class PostSalesInvoiceGeneralLedger implements ShouldQueue {
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $tries     = 3;
    public array $backoff = [10, 30, 60];

    /**
     * Dijalankan sebagai pengguna yang meng-approve (`$event->approvedById`), juga pada mode antrean, agar penegakan
     * status periode memeriksa izin `post_in_soft_closed` pengguna itu (lihat `PostingActor`).
     */
    public function handle(SalesInvoiceGeneralLedgerPostingRequested $event): void {
        PostingActor::runAs($event->approvedById ?? null, fn () => $this->process($event));
    }

    private function process(SalesInvoiceGeneralLedgerPostingRequested $event): void {
        $posted = DB::transaction(function () use ($event): bool {
            $salesInvoice = $event->salesInvoice;

            // Gateway Posting Engine (Finance Fase 2, Task 8.2; closure legacy dihapus Task 14.1): akun datang dari peran
            // profil (retur menukar sisi lewat rule), dan `UnresolvedAccountRoleException`
            // membuat job gagal ke `failed`. Konteks lengkap hanya dibangun bila dokumen tidak `canceled`.
            $outcome = app(PostingGateway::class)->postDeferred(
                app(SalesInvoicePostingContextFactory::class)->forGuard($salesInvoice, Carbon::instance($event->transactionDate)),
                fn () => app(SalesInvoicePostingContextFactory::class)->forPosting($salesInvoice, (float) $event->totalAmount, $event->isReturn, Carbon::instance($event->transactionDate)),
            );

            // Q-P2-12: jangan menimpa `skipped` (dokumen dibatalkan sebelum job berjalan) menjadi `posted`.
            if ($outcome->isSkipped()) {
                return false;
            }

            GlPostingStatus::where('referenceable_type', $salesInvoice::class)
                ->where('referenceable_id', $salesInvoice->id)
                ->update([
                    'status'    => FormStatus::POSTED->value,
                    'posted_at' => now(),
                ]);

            return true;
        });

        // Posting masuk antrean: nota kredit retur baru dapat dibuat sesudah jurnalnya ada (Finance Fase 4,
        // Requirement 6.1). Pada posting langsung dokumennya belum berstatus `returned`, jadi service invoice yang
        // membuatnya. Sengaja di luar transaksi posting: persetujuan retur sudah tersimpan, sehingga kredit yang ditolak
        // tidak boleh ikut membuang jurnalnya. Job tetap gagal dan terlihat pada status posting; mengulangnya aman karena
        // posting idempoten.
        if ($posted && $event->isReturn) {
            app(PaymentAllocationService::class)->autoAllocateCreditNote($event->salesInvoice->fresh());
        }
    }

    public function failed(SalesInvoiceGeneralLedgerPostingRequested $event, Throwable $e): void {
        $salesInvoice = $event->salesInvoice;

        GlPostingStatus::where('referenceable_type', $salesInvoice::class)
            ->where('referenceable_id', $salesInvoice->id)
            ->update([
                'status'      => FormStatus::FAILED->value,
                'retry_count' => DB::raw('retry_count + 1'),
                'last_error'  => GlPostingStatus::safeError($e),
            ]);
    }
}
