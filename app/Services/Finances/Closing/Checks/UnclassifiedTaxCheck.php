<?php

namespace App\Services\Finances\Closing\Checks;

use App\Enums\FormStatus;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\Tax;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use App\Services\Finances\Ledger\FiscalPeriodService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Warning (Requirement 2.3j): pajak yang masih `unclassified` dipakai pada invoice penjualan atau pembelian bertanggal
 * dalam periode (pivot pajak item, atau kolom `tax_id` item lama tanpa pivot). Invoice yang dibatalkan tidak dihitung.
 * Sistem tidak menebak klasifikasi (laporan: `finance:report-unclassified-taxes`).
 */
final class UnclassifiedTaxCheck implements PeriodCloseCheck {
    /**
     * Per jenis invoice: tabel invoice, tabel item, kunci item ke invoice, tabel pivot pajak item dan kunci item pada pivot.
     *
     * @var array<string, array{invoice: string, item: string, invoice_key: string, pivot: string, pivot_key: string}>
     */
    private const SOURCES = [
        'sales_invoice'    => ['invoice' => 'sales_invoices', 'item' => 'sales_invoice_items', 'invoice_key' => 'sales_invoice_id', 'pivot' => 'sales_invoice_item_taxes', 'pivot_key' => 'sales_invoice_item_id'],
        'purchase_invoice' => ['invoice' => 'purchase_invoices', 'item' => 'purchase_invoice_items', 'invoice_key' => 'purchase_invoice_id', 'pivot' => 'purchase_invoice_item_taxes', 'pivot_key' => 'purchase_invoice_item_id'],
    ];

    public function __construct(private readonly FiscalPeriodService $periods) {}

    public function key(): string {
        return 'unclassified_tax';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Warning;
    }

    public function run(FiscalPeriod $period): CheckResult {
        [$start, $end] = $this->periods->storageRange($period);
        $limit         = (int) config('finance.closing.sample_limit', 20);

        $counts  = [];
        $samples = [];
        foreach (self::SOURCES as $type => $source) {
            $ids = $this->invoiceIds($source, $start, $end)->pluck('id');
            if ($ids->isNotEmpty()) {
                $counts[$type]  = $ids->count();
                $samples[$type] = $ids->sort()->take($limit)->values()->all();
            }
        }

        if ($counts === []) {
            return CheckResult::pass(__('finances/periodClose.checks.unclassified_tax.pass'));
        }

        return CheckResult::warn(
            __('finances/periodClose.checks.unclassified_tax.warn', ['count' => array_sum($counts)]),
            ['counts' => $counts, 'sample_ids' => $samples],
        );
    }

    /**
     * Invoice (id berbeda) bertanggal dalam periode yang memakai pajak `unclassified`.
     *
     * @param  array{invoice: string, item: string, invoice_key: string, pivot: string, pivot_key: string}  $source
     */
    private function invoiceIds(array $source, string $start, string $end): Collection {
        $invoices = fn (): Builder => DB::table("{$source['invoice']} as inv")
            ->join("{$source['item']} as itm", "itm.{$source['invoice_key']}", '=', 'inv.id')
            ->whereNull('inv.deleted_at')
            ->where('inv.date', '>=', $start)
            ->where('inv.date', '<', $end)
            ->whereJsonDoesntContain('inv.status', FormStatus::CANCELED->value);

        $unclassified = fn () => DB::table('taxes')->select('id')->where('category', Tax::CATEGORY_UNCLASSIFIED);

        $viaPivot = $invoices()
            ->join("{$source['pivot']} as piv", "piv.{$source['pivot_key']}", '=', 'itm.id')
            ->whereIn('piv.tax_id', $unclassified())
            ->select('inv.id');

        $viaItem = $invoices()
            ->whereIn('itm.tax_id', $unclassified())
            ->whereNotExists(fn ($pivot) => $pivot->selectRaw('1')->from($source['pivot'])->whereColumn("{$source['pivot']}.{$source['pivot_key']}", 'itm.id'))
            ->select('inv.id');

        return $viaPivot->union($viaItem)->get();
    }
}
