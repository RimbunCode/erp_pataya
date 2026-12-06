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
 * Warning (Requirement 2.3i): dokumen berstatus draf atau menunggu persetujuan yang bertanggal dalam periode; kelak
 * disetujui, jurnalnya jatuh pada periode ini (D-21). Jenis dokumen yang diperiksa dikonfigurasi lewat setting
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
     * Sumber per jenis: tabel dan kolom tanggal dokumen.
     *
     * @var array<string, array{table: string, date: string}>
     */
    private const SOURCES = [
        'sales_invoice'          => ['table' => 'sales_invoices', 'date' => 'date'],
        'purchase_invoice'       => ['table' => 'purchase_invoices', 'date' => 'date'],
        'payment_entry'          => ['table' => 'payment_entries', 'date' => 'date'],
        'delivery_note'          => ['table' => 'delivery_notes', 'date' => 'delivery_date'],
        'purchase_receipt'       => ['table' => 'purchase_receipts', 'date' => 'date'],
        'stock_entry'            => ['table' => 'stock_entries', 'date' => 'date'],
        'asset_value_adjustment' => ['table' => 'asset_value_adjustments', 'date' => 'date'],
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
        foreach ($this->types() as $type) {
            $source = self::SOURCES[$type] ?? null;
            if ($source === null) {
                continue;
            }

            $query = DB::table($source['table'])
                ->whereNull('deleted_at')
                ->where($source['date'], '>=', $start)
                ->where($source['date'], '<', $end)
                ->where(fn ($pending) => $pending
                    ->whereJsonContains('status', FormStatus::DRAFT->value)
                    ->orWhereJsonContains('status', FormStatus::SUBMITTED->value));

            $count = (clone $query)->count();
            if ($count > 0) {
                $counts[$type]  = $count;
                $samples[$type] = (clone $query)->orderBy('id')->limit($limit)->pluck('id')->all();
            }
        }

        if ($counts === []) {
            return CheckResult::pass(__('finances/periodClose.checks.pending_documents.pass'));
        }

        return CheckResult::warn(
            __('finances/periodClose.checks.pending_documents.warn', ['count' => array_sum($counts)]),
            ['counts' => $counts, 'sample_ids' => $samples],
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
