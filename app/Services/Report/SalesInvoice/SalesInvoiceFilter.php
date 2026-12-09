<?php

namespace App\Services\Report\SalesInvoice;

use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Services\Report\ReportFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Filter dasar Laporan Invoice Penjualan (Req 11.2): rentang tanggal invoice,
 * pelanggan, dan status pembayaran (lunas, sebagian, belum).
 */
final class SalesInvoiceFilter extends ReportFilter {
    /** Kunci parameter query yang dibaca laporan ini. */
    public const KEYS = ['date_from', 'date_to', 'customer_id', 'payment_status'];

    /** Nilai status pembayaran yang valid, sama dengan kolom payment_status pada view. */
    public const PAYMENT_STATUSES = ['lunas', 'sebagian', 'belum'];

    public function __construct(
        private ?string $dateFrom = null,
        private ?string $dateTo = null,
        private ?string $customerId = null,
        private ?string $paymentStatus = null,
    ) {}

    /**
     * @param  array<string, string|null>  $values  nilai dari ReportFilterStore
     */
    public static function fromValues(array $values): self {
        return new self(
            dateFrom: $values['date_from'] ?? null,
            dateTo: $values['date_to'] ?? null,
            customerId: $values['customer_id'] ?? null,
            paymentStatus: $values['payment_status'] ?? null,
        );
    }

    public function applyTo(Builder $query): Builder {
        $this->limitToUserBranches($query);

        return $query
            ->when($this->dateFrom, fn (Builder $q, string $value) => $q->where('transaction_date', '>=', Carbon::parse($value)->startOfDay()))
            ->when($this->dateTo, fn (Builder $q, string $value) => $q->where('transaction_date', '<=', Carbon::parse($value)->endOfDay()))
            ->when($this->customerId, fn (Builder $q, string $value) => $q->where('customer_id', $value))
            ->when($this->paymentStatus, fn (Builder $q, string $value) => $q->where('payment_status', $value));
    }

    /**
     * Laporan dan ekspornya hanya memuat faktur dari cabang yang boleh diakses pengguna (P3). View laporan tidak punya
     * kolom cabang, jadi dibatasi lewat subselect pada tabel faktur; pengguna cabang utama tidak dibatasi. Satu titik
     * ini dipakai tabel, KPI, dan ekspor.
     *
     * @param  Builder<Model>  $query
     */
    private function limitToUserBranches(Builder $query): void {
        $allowed = app(FinanceBranchAccess::class)->allowedBranchIds();
        if ($allowed !== null) {
            $query->whereIn($query->getModel()->getTable() . '.id', DB::table('sales_invoices')->whereIn('branch_id', $allowed)->select('id'));
        }
    }

    public function toSummary(): array {
        $summary = [];

        if ($this->dateFrom !== null) {
            $summary[__('report.filter.date_from')] = $this->dateFrom;
        }
        if ($this->dateTo !== null) {
            $summary[__('report.filter.date_to')] = $this->dateTo;
        }
        if ($this->customerId !== null) {
            $summary[__('report.filter.customer')] = $this->customerId;
        }
        if ($this->paymentStatus !== null) {
            $summary[__('report.filter.status')] = __('report.sales_invoice.payment.' . $this->paymentStatus);
        }

        return $summary;
    }
}
