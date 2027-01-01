<?php

namespace App\Http\Controllers\Core;

use App\Enums\FormStatus;
use App\Events\Asset\AssetDepreciationDue;
use App\Events\Asset\AssetScrapped;
use App\Events\Asset\AssetSoldViaInvoice;
use App\Events\Asset\AssetValueAdjustmentApproved;
use App\Events\Finances\PurchaseInvoiceGeneralLedgerPostingRequested;
use App\Events\Finances\SalesInvoiceGeneralLedgerPostingRequested;
use App\Events\Inventory\DeliveryNoteGeneralLedgerPostingRequested;
use App\Events\Purchase\PurchaseReceiptGeneralLedgerPostingRequested;
use App\Http\Controllers\Controller;
use App\Models\Asset\Asset;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Asset\AssetValueAdjustment;
use App\Models\Core\GlPostingStatus;
use App\Models\Finances\PurchaseInvoice;
use App\Models\Finances\PurchaseInvoiceItem;
use App\Models\Finances\SalesInvoice;
use App\Models\Finances\SalesInvoiceItem;
use App\Models\Inventory\DeliveryNote;
use App\Models\Inventory\StockLedgerEntry;
use App\Models\Purchase\PurchaseReceipt;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Inventory\Accounting\DeliveryNoteLineAmounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class GlPostingStatusController extends Controller {
    public function __construct(Request $request) {
        parent::__construct($request, GlPostingStatus::class);
    }

    protected function enforcePermission(string $method) {
        if ($method === 'retry') {
            return 'write';
        }
    }

    public function index(Request $request) {
        $this->setBreadcrumbs();
        // Hanya status dokumen sumber yang cabangnya boleh diakses pengguna (aturan `FinanceBranchAccess`, sama dengan `retry`).
        $listed = [FormStatus::PENDING->value, FormStatus::FAILED->value];
        GlPostingStatus::query()
            ->tap(fn ($query) => app(FinanceBranchAccess::class)->scopeSources($query, typeFilter: ['status' => $listed]))
            // Di query, bukan lewat parameter permintaan yang bisa diubah klien (QA RT35A-4).
            ->whereIn('gl_posting_statuses.status', $listed)
            ->dataTable($request);

        return Inertia::render('Core/GlPostingStatuses/Index');
    }

    public function retry(GlPostingStatus $glPostingStatus) {
        // Cabang dokumen sumber diperiksa lebih dulu dari status, dan dijawab 404 seperti dokumen yang tidak ada, supaya
        // pengguna berbatas cabang tidak dapat menebak keberadaan atau status dokumen cabang lain (M-7). Sumber dibaca
        // dari kolom tersimpan tanpa global scope; relasi `referenceable` tersaring cabang sesi dan bisa bernilai null.
        // Pengguna cabang utama tidak dibatasi cabang aktifnya (Aturan Cabang butir 3).
        $access = app(FinanceBranchAccess::class);
        abort_unless($access->isUnrestricted() || $access->canAccessSource(
            $glPostingStatus->getRawOriginal('referenceable_type'),
            $glPostingStatus->getRawOriginal('referenceable_id'),
        ), 404);
        abort_unless($glPostingStatus->canRetry, 422);

        $event = $this->resolveRetryEvent($glPostingStatus);

        // Purchase Receipt non-retur dengan baris tetapi total 0: jangan ditandai posted tanpa jurnal, biarkan tetap
        // failed. Retur bernilai 0 tetap boleh di-retry, sama seperti approve yang juga mem-posting retur bernilai 0.
        if ($event instanceof PurchaseReceiptGeneralLedgerPostingRequested
            && ! $event->isReturn
            && $event->totalRatesForGL <= 0
            && $event->purchaseReceipt->items->isNotEmpty()) {
            throw ValidationException::withMessages([
                'retry' => __('core/glPostingStatus.zero_total_retry'),
            ]);
        }

        // Diperiksa ulang di bawah kunci: job asli baris `pending` bisa memposting di antara pembacaan dan penulisan, dan
        // `posted` yang ditimpa `pending` tidak pernah berubah lagi. `event()` tetap di luar transaksi, agar kegagalan
        // inline dicatat `failed` (`PostingExecutionRouter::runInline`).
        DB::transaction(function () use ($glPostingStatus): void {
            $locked = GlPostingStatus::query()->whereKey($glPostingStatus->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($locked->canRetry, 422);
            $locked->update([
                'status'      => FormStatus::PENDING,
                'retry_count' => 0,
                'last_error'  => null,
            ]);
        });

        event($event);

        // Kegagalan posting inline hanya dicatat pada baris status, jadi dibaca ulang supaya pengguna diberi tahu.
        $glPostingStatus->refresh();
        if ($glPostingStatus->status === FormStatus::FAILED) {
            throw ValidationException::withMessages([
                'retry' => __('core/glPostingStatus.retry_failed', ['error' => $glPostingStatus->last_error]),
            ]);
        }

        return back();
    }

    /**
     * Resolve ulang event GL dari dokumen sumber.
     * ponytail: re-query data terbaru dari dokumen sumber, bukan replay payload stale.
     */
    private function resolveRetryEvent(GlPostingStatus $glPostingStatus) {
        $doc = $glPostingStatus->sourceDocument();

        // Dokumen sumber sudah tidak ada (dihapus) atau jenisnya tidak punya event posting: tolak dengan pesan jelas,
        // jangan 500. Status tetap `failed` supaya jejaknya tidak hilang.
        if ($doc === null) {
            throw ValidationException::withMessages(['retry' => __('core/glPostingStatus.source_missing_retry')]);
        }

        return match (true) {
            $doc instanceof PurchaseReceipt => $this->purchaseReceiptRetryEvent($doc),
            $doc instanceof DeliveryNote    => new DeliveryNoteGeneralLedgerPostingRequested(
                deliveryNote: $doc->load('items.item', 'items.returnAgainstItem'),
                totalPicked: $this->recalcDeliveryNoteGL($doc),
                isReturn: (bool) $doc->return_against_id,
                // Task 11.1 (12 Desember 2026): tanggal pembukuan = tanggal dokumen, sama dengan saat approve.
                transactionDate: app(FiscalPeriodService::class)->bookingDate($doc->delivery_date ?? now()),
                approvedById: Auth::id() === null ? null : (string) Auth::id(),
            ),
            $doc instanceof SalesInvoice => $this->salesInvoiceRetryEvent($doc),
            // Baris penjualan aset: status posting jurnal pelepasan dicatat per baris faktur (`SalesInvoiceItem`). Tanpa
            // faktur induk (terhapus) tanggal pembukuannya tidak dapat ditentukan: ditolak seperti sumber yang hilang.
            $doc instanceof SalesInvoiceItem => $this->assetDisposalRetryEvent($doc),
            $doc instanceof PurchaseInvoice  => new PurchaseInvoiceGeneralLedgerPostingRequested(
                purchaseInvoice: $doc->load(['items.purchaseOrderItem', 'items.returnAgainstItem', 'expenseHeadAccount', 'creditAccount']),
                totalStockGL: $this->recalcPurchaseInvoiceStockGL($doc),
                totalAmount: (float) $doc->amount,
                isReturn: (bool) $doc->return_against_id,
                // D-21 (4 Desember 2026): tanggal pembukuan faktur = tanggal dokumen, sama dengan saat approve, agar
                // ulangan posting tidak pindah periode.
                transactionDate: app(FiscalPeriodService::class)->bookingDate($doc->date ?? now()),
                expenseHeadAccountId: $doc->expenseHeadAccount?->id,
                creditAccountId: $doc->creditAccount?->id,
                // Ulangan posting dijalankan sebagai pengguna yang menekan ulang (bukan pengguna approve asal, yang tidak
                // tersimpan): ia sendiri harus memegang izin periode soft close, dan hard close tetap menolak.
                approvedById: Auth::id() === null ? null : (string) Auth::id(),
            ),
            // Task 11.2 (12 Desember 2026): penyusutan dijurnal pada tanggal jadwal, scrap pada tanggal pelepasan, penyesuaian
            // nilai pada tanggal dokumen; ulangan membawa pengguna yang menekan ulang.
            $doc instanceof AssetDepreciationSchedule => $this->depreciationRetryEvent($doc),
            $doc instanceof Asset                     => new AssetScrapped(
                asset: $doc,
                writeOffAmount: $doc->bookValue(),
                transactionDate: app(FiscalPeriodService::class)->bookingDate($doc->disposal_date ?? now()),
                approvedById: Auth::id() === null ? null : (string) Auth::id(),
            ),
            $doc instanceof AssetValueAdjustment => new AssetValueAdjustmentApproved(
                adjustment: $doc,
                transactionDate: app(FiscalPeriodService::class)->bookingDate($doc->date ?? now()),
                approvedById: Auth::id() === null ? null : (string) Auth::id(),
            ),
            default => throw ValidationException::withMessages(['retry' => __('core/glPostingStatus.unsupported_retry')]),
        };
    }

    /**
     * Ulangan penyusutan memakai aturan catch-up yang sama dengan perintah, termasuk penanda pada keterangan jurnal.
     */
    private function depreciationRetryEvent(AssetDepreciationSchedule $schedule): AssetDepreciationDue {
        [$bookingDate, $caughtUp, $reason] = app(FiscalPeriodService::class)->bookingDateWithCatchUp($schedule->schedule_date ?? now(), Auth::user());

        return new AssetDepreciationDue(
            schedule: $schedule,
            transactionDate: $bookingDate,
            approvedById: Auth::id() === null ? null : (string) Auth::id(),
            description: $caughtUp ? AssetDepreciationDue::catchUpNote($schedule, (string) $reason) : null,
        );
    }

    private function assetDisposalRetryEvent(SalesInvoiceItem $line): AssetSoldViaInvoice {
        $salesInvoice = $line->salesInvoice;
        if ($salesInvoice === null) {
            throw ValidationException::withMessages(['retry' => __('core/glPostingStatus.source_missing_retry')]);
        }

        return new AssetSoldViaInvoice(
            $line,
            app(FiscalPeriodService::class)->bookingDate($salesInvoice->date ?? now()),
            Auth::id() === null ? null : (string) Auth::id(),
        );
    }

    /**
     * Event posting Sales Invoice dibangun ulang dengan rumus `SalesInvoiceService::onApproved`: total kotor = Σ(dasar -
     * diskon) + Σ pajak baris (pajak withholding tidak menambah total), tanggal pembukuan = tanggal dokumen (D-21).
     */
    private function salesInvoiceRetryEvent(SalesInvoice $salesInvoice): SalesInvoiceGeneralLedgerPostingRequested {
        $salesInvoice->load(['items.returnAgainstItem', 'items.taxLines', 'debitAccount', 'incomeAccount']);

        $totalAmount = 0.0;
        foreach ($salesInvoice->items as $item) {
            $totalAmount += (float) $item->basic_amount - (float) $item->discount_amount + (float) $item->tax_amount;
        }

        return new SalesInvoiceGeneralLedgerPostingRequested(
            salesInvoice: $salesInvoice,
            totalAmount: $totalAmount,
            isReturn: (bool) $salesInvoice->return_against_id,
            transactionDate: app(FiscalPeriodService::class)->bookingDate($salesInvoice->date ?? now()),
            debitAccountId: $salesInvoice->debitAccount?->id,
            creditAccountId: $salesInvoice->incomeAccount?->id,
            approvedById: Auth::id() === null ? null : (string) Auth::id(),
        );
    }

    private function purchaseReceiptRetryEvent(PurchaseReceipt $pr): PurchaseReceiptGeneralLedgerPostingRequested {
        $pr->load('items.purchaseOrderItem');
        $lineAmounts = $this->storedPurchaseReceiptLineAmounts($pr);

        return new PurchaseReceiptGeneralLedgerPostingRequested(
            purchaseReceipt: $pr,
            totalRatesForGL: $lineAmounts !== [] ? (float) array_sum($lineAmounts) : $this->recalcPurchaseReceiptGL($pr),
            isReturn: (bool) $pr->return_against_id,
            transactionDate: app(FiscalPeriodService::class)->bookingDate($pr->date ?? now()),
            lineAmounts: $lineAmounts,
            approvedById: Auth::id() === null ? null : (string) Auth::id(),
        );
    }

    /**
     * Nilai GL per baris yang dicatat saat approve (id baris => nilai), dipakai apa adanya sehingga retry sama persis dengan
     * posting asli. Kosong untuk dokumen yang diposting sebelum nilai per baris dicatat: total dihitung ulang dari SLE
     * (`recalcPurchaseReceiptGL`) dan jurnal memakai bentuk tingkat dokumen.
     *
     * @return array<string, float>
     */
    private function storedPurchaseReceiptLineAmounts(PurchaseReceipt $pr): array {
        $stored = [];
        foreach ($pr->items as $item) {
            if ($item->gl_value !== null) {
                $stored[(string) $item->getKey()] = (float) $item->gl_value;
            }
        }

        return $stored;
    }

    /**
     * Nilai jurnal stok Purchase Receipt dihitung dari SLE yang ditulis receipt ini sendiri, bukan dari `rate` PO Item:
     * SLE itu sudah memuat nilai persis yang dipakai posting asli (rate bersih ALUR-2, rate entri queue pada retur),
     * sehingga percobaan ulang selalu sama dengan nilai persediaan (Finance Fase 2, Task 13.4).
     *
     * - Retur: seluruh SLE-nya ditulis dan dinilai oleh receipt retur itu sendiri; total = Σ -`change_in_stock_value`.
     * - Receipt biasa (hanya ALUR-2 yang memposting jurnal stok): hanya SLE yang DINILAI receipt saat dibuat. SLE pending
     *   (sisa over-receipt, baris ALUR-1) yang kemudian dinilai Purchase Invoice tetap berreferensi ke receipt ini dan
     *   berstatus `is_valuated`, tetapi nilainya dijurnal oleh Purchase Invoice itu; pembedanya snapshot `stock_queue`
     *   milik SLE: entri terakhirnya (entri yang baru dibuat SLE itu) berstatus `is_valuated` hanya bila receipt sendiri
     *   yang menilainya, dan penilaian Purchase Invoice tidak pernah menulis ulang snapshot itu. Bila tak satu pun SLE
     *   valued punya snapshot (data legacy/impor), total memakai Σ `change_in_stock_value` seluruh SLE valued itu; total
     *   0 dicatat sebagai `Log::warning`, tidak diam-diam dianggap sukses.
     */
    private function recalcPurchaseReceiptGL(PurchaseReceipt $pr): float {
        $entries = StockLedgerEntry::query()
            ->where('referenceable_type', PurchaseReceipt::class)
            ->where('referenceable_id', $pr->id)
            ->where('is_valuated', true)
            ->get(['id', 'change_in_stock_value', 'stock_queue']);

        if ($pr->return_against_id) {
            return -$entries->sum(fn ($entry) => (float) $entry->change_in_stock_value);
        }

        // Data legacy/impor bisa tak punya snapshot `stock_queue`: bila TIDAK ADA SLE ber-snapshot, pembeda di atas tak
        // bisa dipakai dan total diambil dari seluruh SLE valued receipt ini.
        $withSnapshot = $entries->filter(fn ($entry) => ! empty($entry->stock_queue));
        if ($withSnapshot->isEmpty()) {
            $total = (float) $entries->sum(fn ($entry) => (float) $entry->change_in_stock_value);
        } else {
            $total = 0.0;
            foreach ($withSnapshot as $entry) {
                $snapshot = $entry->stock_queue;
                $last     = end($snapshot);
                if (\is_array($last) && ($last['is_valuated'] ?? false)) {
                    $total += (float) $entry->change_in_stock_value;
                }
            }
        }

        if ($total == 0.0) {
            Log::warning('Percobaan ulang GL Purchase Receipt: total jurnal stok tidak dapat dihitung dari SLE (0).', [
                'purchase_receipt_id' => $pr->id,
                'valued_sle_count'    => $entries->count(),
                'with_snapshot_count' => $withSnapshot->count(),
            ]);
        }

        return $total;
    }

    private function recalcDeliveryNoteGL(DeliveryNote $dn): float {
        // Retur memakai layer yang dicatat di baris retur sendiri; data lama tanpa catatan memakai nilai baris dokumen asal.
        return DeliveryNoteLineAmounts::total(
            DeliveryNoteLineAmounts::forDocument($dn, (bool) $dn->return_against_id),
        );
    }

    /**
     * Total jurnal stok Purchase Invoice = Σ `stock_gl_value` baris, nilai yang dicatat saat approve dari penilaian stok
     * yang benar-benar dilakukan faktur ini (ALUR-1, baris receipt di luar PO, item bebas; ALUR-2 bernilai 0 karena
     * receipt yang datang kemudian yang menilai dan menjurnalnya). Tidak dihitung ulang dari jumlah baris faktur, sebab
     * itu menjurnal stok kedua kali oleh faktur dan receipt (Finance Fase 4, keputusan pemilik produk 13 Desember 2026).
     * Retur tidak menjurnal stok. Nilai null (faktur disetujui sebelum kolom ada, tanpa backfill) dibedakan dari 0 (ALUR-2
     * yang sah): bila SEMUA baris null, retry ditolak dan status tetap failed. Penjumlahan berurut id, sama dengan approve.
     */
    private function recalcPurchaseInvoiceStockGL(PurchaseInvoice $pi): float {
        if ($pi->return_against_id) {
            return 0.0;
        }

        $values = PurchaseInvoiceItem::query()
            ->where('purchase_invoice_id', $pi->id)
            ->orderBy('id')
            ->pluck('stock_gl_value')
            ->filter(fn ($value) => $value !== null);

        if ($values->isEmpty() && $pi->items()->exists()) {
            throw ValidationException::withMessages(['retry' => __('core/glPostingStatus.legacy_invoice_retry')]);
        }

        $total = 0.0;
        foreach ($values as $value) {
            $total += (float) $value;
        }

        return $total;
    }
}
