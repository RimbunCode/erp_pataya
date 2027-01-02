<?php

namespace App\Listeners\Asset\Rental;

use App\Enums\FormStatus;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetCategoryAccount;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\Journal;
use App\Models\Finances\SalesInvoiceItem;
use App\Services\Asset\Accounting\AssetPostingContextFactory;
use App\Services\Asset\AssetSaleReturnService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Posting\PostingActor;
use App\Services\Finances\Posting\PostingGateway;
use App\Services\Finances\Posting\Rules\AssetDisposalRule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

class PostAssetDisposalGainLoss implements ShouldQueue {
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $tries     = 3;
    public array $backoff = [10, 30, 60];

    /**
     * Dijalankan sebagai pengguna yang meng-approve (`$event->approvedById`), juga pada mode antrean, agar penegakan
     * status periode memeriksa izin `post_in_soft_closed` pengguna itu (lihat `PostingActor`). Dibaca dengan `?? null`:
     * event yang diserialisasi sebelum properti itu ada tidak memilikinya, dan dianggap tanpa pengguna.
     */
    public function handle(AssetSoldViaInvoice $event): void {
        PostingActor::runAs($event->approvedById ?? null, fn () => $this->process($event));
    }

    private function process(AssetSoldViaInvoice $event): void {
        DB::transaction(function () use ($event) {
            // Kunci aset lebih dulu (sebelum pembacaan biasa apa pun) agar bergantian dengan `SalesInvoiceService::cancel`
            // yang mengunci aset yang sama: status invoice yang dibaca guard sesudahnya sudah mencakup pembatalan yang commit.
            if ($event->line->asset_id !== null) {
                Asset::withoutGlobalScope('branch')->whereKey($event->line->asset_id)->lockForUpdate()->first(['id']);
            }

            $line = $event->line->fresh();
            if ($this->settleFinished($event->line, $line)) {
                return;
            }

            // Baris sewa juga tidak (QA W5B-30), termasuk lewat jalur ulang posting.
            // Baris RETUR membalik pelepasan baris asalnya (keputusan pemilik produk 31 Desember 2026). Tanpa baris asal
            // atau aset, statusnya `skipped` tanpa `processed_at`, sama dengan jalur Sales Invoice dibatalkan.
            $isReturn = $line->salesInvoice?->return_against_id !== null;
            $origin   = $isReturn ? $line->returnAgainstItem : null;
            if ($line->isRental() || ($isReturn && ($origin === null || $line->asset_id === null))) {
                GlPostingStatus::updateOrCreate(
                    ['referenceable_type' => $line::class, 'referenceable_id' => $line->id],
                    ['status' => FormStatus::SKIPPED->value],
                );

                return;
            }

            // Retur yang dibatalkan sebelum job berjalan tidak boleh melepas apa pun, juga pada jalur tanpa jurnal.
            if ($isReturn && \in_array(FormStatus::CANCELED, (array) $line->salesInvoice->status, true)) {
                GlPostingStatus::updateOrCreate(
                    ['referenceable_type' => $line::class, 'referenceable_id' => $line->id],
                    ['status' => FormStatus::SKIPPED->value],
                );

                return;
            }

            $asset       = $line->asset;
            $releaseOnly = false;
            if ($isReturn) {
                $originStatus = GlPostingStatus::query()->where('referenceable_type', $origin::class)->where('referenceable_id', $origin->id)->value('status');
                $originStatus = $originStatus instanceof \BackedEnum ? $originStatus->value : $originStatus;
                if ($originStatus === FormStatus::SKIPPED->value) {
                    GlPostingStatus::updateOrCreate(
                        ['referenceable_type' => $line::class, 'referenceable_id' => $line->id],
                        ['status' => FormStatus::SKIPPED->value],
                    );

                    return;
                }
                // Pelepasan asal belum selesai: gagal agar dapat diulang dari halaman Status Posting.
                if ($origin->processed_at === null) {
                    throw new LogicException("Pelepasan aset baris faktur asal {$origin->id} belum terposting.");
                }
                // Asal tanpa jurnal (harga perolehan 0): tidak ada yang dibalik, kuantitasnya tetap dilepas.
                $releaseOnly = ! Journal::query()->withoutGlobalScopes()
                    ->where('posting_key', "{$asset->getMorphClass()}:{$asset->id}:" . AssetDisposalRule::purpose((string) $origin->id))
                    ->exists();
            }

            // Bentuk baku (T-7): hasil penjualan = DPP baris dikurangi diskon (basic_amount - discount_amount, TANPA pajak
            // yang masih menyatu di pendapatan sampai Fase 3, F-03), bukan harga satuan. Harga perolehan dan akumulasi
            // penyusutan (jadwal terposting + saldo awal) proporsional terhadap qty baris / qty aset. Jadwal penyusutan
            // tidak dikurangi setelah penjualan sebagian (risiko terpisah, dicatat di spek).
            $ratio    = (float) $asset->asset_quantity > 0 ? (float) $line->quantity / (float) $asset->asset_quantity : 0.0;
            $proceeds = (float) $line->basic_amount - (float) $line->discount_amount;
            $cost     = (float) $asset->total_asset_cost * $ratio;
            // Tanggal pelepasan = tanggal pembukuan Sales Invoice (tanggal dokumen, D-21; null = waktu job, perilaku lama):
            // akumulasi penyusutan dihitung sampai tanggal itu.
            $disposalDate = $event->invoiceDate !== null ? Carbon::instance($event->invoiceDate) : now();
            // Penjaga terakhir (pemeriksaan utama ada di approve Sales Invoice): penyusutan yang terposting sesudah approve
            // dan bertanggal sesudah tanggal faktur akan tertinggal sebagai akumulasi pada aset yang sudah terjual.
            $laterDepreciation = $event->invoiceDate !== null && ! $isReturn ? $asset->latestPostedDepreciationDateAfter($event->invoiceDate) : null;
            if ($laterDepreciation !== null) {
                throw new LogicException("Asset {$asset->id} memiliki penyusutan terposting sampai {$laterDepreciation}, sesudah tanggal pembukuan faktur.");
            }
            // Retur memakai akumulasi pada tanggal faktur asal, sama dengan jurnal yang dibaliknya.
            // shortcut: harga perolehan dan akumulasi dibaca dari aset saat ini, bukan jurnal asal; simpan di baris bila revaluasi atau
            // penyusutan bertanggal mundur antara jual dan retur jadi lazim (spec asset-rental-migration).
            $accumulatedAsOf = $isReturn ? app(FiscalPeriodService::class)->bookingDate($line->salesInvoice->returnAgainst->date ?? now()) : $event->invoiceDate;
            $accumulated     = $asset->accumulatedDepreciation($accumulatedAsOf) * $ratio;

            $branchId = $asset->branch()?->id;
            $accounts = $asset->assetCategory?->accounts()
                ->where('branch_id', $branchId)
                ->first();

            // Penjaga terakhir (pemeriksaan utama di Sales Invoice). Tanpa jurnal (harga perolehan 0, atau hanya melepas
            // kuantitas) akun tidak diperlukan.
            if (! $accounts && ! $releaseOnly && $cost > 0) {
                throw new LogicException("AssetCategoryAccount tidak ditemukan untuk Asset {$asset->id} (branch {$branchId}).");
            }

            // Gateway Posting Engine (Finance Fase 2, Task 7.1; closure legacy dihapus Task 14.1). Dokumen penjaga guard
            // cancel adalah Sales Invoice sumber baris (Q-P2-13), bukan aset. Kunci idempotensi per baris invoice
            // (`disposal:{sales_invoice_item_id}`, Q-P1-6) dipegang rule engine.
            $outcome = $releaseOnly ? null : app(PostingGateway::class)->post(
                app(AssetPostingContextFactory::class)->disposal($line, $asset, $accounts ?? new AssetCategoryAccount, $proceeds, $cost, $accumulated, $disposalDate, $event->invoiceDate),
            );

            if ($outcome?->isSkipped()) {
                // Q-P2-13: Sales Invoice dibatalkan sebelum job berjalan. Baris status disposal (`pending` sejak persetujuan, atau
                // belum ada untuk dokumen lama) menjadi `skipped` (tidak pernah `posted`; baris `failed` dari percobaan sebelumnya menjadi `skipped`).
                // `processed_at` sengaja tidak diisi: tidak ada posting yang diproses.
                GlPostingStatus::updateOrCreate(
                    ['referenceable_type' => $line::class, 'referenceable_id' => $line->id],
                    ['status' => FormStatus::SKIPPED->value],
                );

                return;
            }

            // Upsert dengan kunci yang sama dengan `failed()` dan jalur `skipped` (satu baris per disposal): baris `failed`
            // dari percobaan sebelumnya menjadi `posted` saat retry berhasil, bukan berdampingan dengan baris baru (M-9,
            // disetujui pemilik produk 2026-11-14; pengecualian Requirement 6.2).
            GlPostingStatus::updateOrCreate(
                ['referenceable_type' => $line::class, 'referenceable_id' => $line->id],
                ['status' => FormStatus::POSTED->value, 'posted_at' => now()],
            );

            $line->update(['processed_at' => now()]);

            if ($isReturn) {
                app(AssetSaleReturnService::class)->release($line, $asset, (float) $line->quantity);
                // Juga untuk penjualan tanpa Delivery Note, yang tidak mengubah `sold_quantity`.
                $asset->refresh();
                if (! $asset->isFullySold() && ! \in_array(FormStatus::SCRAPPED, (array) $asset->status, true)) {
                    $asset->restoreStoppedDepreciation();
                }

                return;
            }

            // Seluruh qty aset sudah dilepas lewat jurnal terposting (walau DN belum/tak pernah dibuat): hentikan jadwal
            // penyusutan yang belum terposting agar tidak ada akumulasi bersaldo kredit tanpa aset. Idempoten.
            if ($asset->hasFullyPostedDisposal()) {
                $asset->deleteUnpostedDepreciationSchedules();
            }
        });
    }

    /**
     * Baris yang sudah diproses atau sudah hilang tidak punya pekerjaan lagi: baris status `pending`/`failed` ditutup
     * (`posted`, atau `skipped` bila barisnya hilang) agar tidak menahan Tutup Periode. Baris terminal tidak diubah.
     */
    private function settleFinished(SalesInvoiceItem $eventLine, ?SalesInvoiceItem $line): bool {
        // `fresh()` mengembalikan baris yang sudah di-soft-delete: diperlakukan sama dengan hilang.
        $gone = $line === null || $line->trashed();
        if (! $gone && ! $line->processed_at) {
            return false;
        }

        GlPostingStatus::query()
            ->where('referenceable_type', $eventLine::class)
            ->where('referenceable_id', $eventLine->id)
            ->whereNotIn('status', [FormStatus::POSTED->value, FormStatus::SKIPPED->value])
            ->update(! $line?->processed_at
                ? ['status' => FormStatus::SKIPPED->value, 'last_error' => null]
                : ['status' => FormStatus::POSTED->value, 'posted_at' => now(), 'last_error' => null]);

        return true;
    }

    public function failed(AssetSoldViaInvoice $event, Throwable $e): void {
        // Kunci sama dengan jalur `skipped`: queue:retry berulang tidak membuat baris FAILED ganda. Kegagalan pertama
        // tetap membuat baris dengan `retry_count` 1 (perilaku `off` tidak berubah).
        $row = GlPostingStatus::firstOrNew([
            'referenceable_type' => $event->line::class,
            'referenceable_id'   => $event->line->id,
        ]);

        // Baris TERMINAL tidak boleh ditimpa menjadi FAILED: worker yang mati sebelum ack lalu job diambil lagi dengan
        // MaxAttemptsExceeded memanggil `failed()` tanpa menjalankan `handle()`, padahal disposal sudah `posted`/`skipped`.
        $status = $row->status instanceof \BackedEnum ? $row->status->value : $row->status;
        if ($row->exists && \in_array($status, [FormStatus::POSTED->value, FormStatus::SKIPPED->value], true)) {
            return;
        }
        if ($this->settleFinished($event->line, $event->line->fresh())) {
            return;
        }

        $row->status      = FormStatus::FAILED->value;
        $row->retry_count = $row->exists ? ((int) $row->retry_count) + 1 : 1;
        $row->last_error  = GlPostingStatus::safeError($e);
        $row->save();
    }
}
