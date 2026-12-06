<?php

namespace App\Services\Finances\Closing\Checks;

use App\Enums\FormStatus;
use App\Enums\PostingDocumentType;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Support\Facades\DB;

/**
 * Warning (Requirement 2.3i): dokumen yang belum disetujui (status `draft` atau `need_approval`) dan bertanggal dalam
 * periode. Pesannya netral: hanya jumlah dokumen belum disetujui di periode itu, tanpa janji jurnalnya jatuh di periode
 * mana (tanggal pembukuan baru mengikuti tanggal dokumen untuk Sales/Purchase Invoice; jenis lain menunggu Task 11).
 * Jenis dokumen yang diperiksa dikonfigurasi lewat setting
 * `finance_pending_doc_check_types` (daftar `PostingDocumentType`); null = `DEFAULT_TYPES`, daftar kosong = tidak ada yang diperiksa. Jenis tanpa dokumen
 * berdraf (depresiasi, scrap, pelepasan aset) tidak punya sumber dan dilewati. Dibaca tanpa scope cabang: hasil hanya
 * hitungan per jenis dan id contoh.
 */
final class PendingDocumentsCheck implements PeriodCloseCheck {
    /** Bawaan bila setting kosong: dokumen yang memposting GL saat disetujui dan punya tanggal dokumen. */
    public const DEFAULT_TYPES = [
        'sales_invoice', 'purchase_invoice', 'payment_entry', 'delivery_note', 'purchase_receipt', 'stock_entry',
    ];

    /**
     * Sumber per jenis: tabel, kolom tanggal dokumen, rute daftar, dan `date_only` untuk kolom bertipe DATE (dibandingkan
     * dengan tanggal awal dan akhir periode, bukan batas datetime zona penyimpanan: di zona negatif batas datetime
     * membuang hari pertama periode). `asset_value_adjustment` tidak ada pada daftar bawaan.
     *
     * @var array<string, array{table: string, date: string, route: string, date_only?: bool}>
     */
    private const SOURCES = [
        'sales_invoice'          => ['table' => 'sales_invoices', 'date' => 'date', 'route' => 'salesInvoices.index'],
        'purchase_invoice'       => ['table' => 'purchase_invoices', 'date' => 'date', 'route' => 'purchaseInvoices.index'],
        'payment_entry'          => ['table' => 'payment_entries', 'date' => 'date', 'route' => 'paymentEntries.index'],
        'delivery_note'          => ['table' => 'delivery_notes', 'date' => 'delivery_date', 'route' => 'deliveryNotes.index'],
        'purchase_receipt'       => ['table' => 'purchase_receipts', 'date' => 'date', 'route' => 'purchaseReceipts.index'],
        'stock_entry'            => ['table' => 'stock_entries', 'date' => 'date', 'route' => 'stockEntries.index'],
        'asset_value_adjustment' => ['table' => 'asset_value_adjustments', 'date' => 'date', 'route' => 'assetValueAdjustments.index', 'date_only' => true],
    ];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly FiscalPeriodService $periods,
    ) {}

    public function key(): string {
        return 'pending_documents';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Warning;
    }

    public function run(FiscalPeriod $period): CheckResult {
        [$start, $end] = $this->periods->storageRange($period);
        $limit         = (int) config('finance.closing.sample_limit', 20);

        $counts  = [];
        $samples = [];
        $links   = [];
        foreach ($this->types() as $type) {
            $source = self::SOURCES[$type] ?? null;
            if ($source === null) {
                continue;
            }

            $query = DB::table($source['table'])->whereNull('deleted_at');
            if ($source['date_only'] ?? false) {
                $query->where($source['date'], '>=', $period->start_date->toDateString())->where($source['date'], '<=', $period->end_date->toDateString());
            } else {
                $query->where($source['date'], '>=', $start)->where($source['date'], '<', $end);
            }
            $query->where(fn ($pending) => $pending
                ->whereJsonContains('status', FormStatus::DRAFT->value)
                ->orWhereJsonContains('status', FormStatus::NEED_APPROVAL->value));

            $count = (clone $query)->count();
            if ($count > 0) {
                $counts[$type]  = $count;
                $samples[$type] = (clone $query)->orderBy('id')->limit($limit)->pluck('id')->all();
                $links[]        = ['route' => $source['route']];
            }
        }

        if ($counts === []) {
            return CheckResult::pass(__('finances/periodClose.checks.pending_documents.pass'));
        }

        return CheckResult::warn(
            __('finances/periodClose.checks.pending_documents.warn', ['count' => array_sum($counts)]),
            ['counts' => $counts, 'sample_ids' => $samples],
            $links,
        );
    }

    /**
     * @return list<string>
     */
    private function types(): array {
        $configured = $this->settings->getForRead(FinanceSetting::class)->pending_doc_check_types;
        $types      = \is_array($configured) ? $configured : self::DEFAULT_TYPES;

        return array_values(array_intersect(array_unique($types), PostingDocumentType::values()));
    }
}
