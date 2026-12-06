<?php

namespace App\Services\Finances\Closing\Checks;

use App\Enums\FormStatus;
use App\Models\Asset\AssetDepreciationSchedule;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\SalesInvoiceItem;
use App\Services\Finances\Closing\CheckResult;
use App\Services\Finances\Closing\CheckSeverity;
use App\Services\Finances\Closing\PeriodCloseCheck;
use Illuminate\Support\Facades\DB;

/**
 * Blocking (Requirement 2.2f): semua jadwal depresiasi aset bertanggal sampai akhir periode sudah selesai diproses.
 * Setara perintah `assets:post-depreciation`: jadwal yang belum dihapus; aset yang belum terjual habis (`sold_quantity`)
 * dan belum terlepas penuh lewat Sales Invoice terposting (`Asset::hasFullyPostedDisposal()`) dilewati karena perintah
 * itu tidak menyusutkannya lagi. Selesai = antrean `posted` atau `skipped`; `pending` dan `failed` belum selesai, dan
 * jadwal tanpa baris antrean sama sekali belum diproses. Dibaca dengan query builder (tanpa scope cabang atau data
 * contoh): pemeriksaan penutupan berlaku untuk seluruh perusahaan.
 */
final class DepreciationPostedCheck implements PeriodCloseCheck {
    public function key(): string {
        return 'depreciation_posted';
    }

    public function severity(): CheckSeverity {
        return CheckSeverity::Blocking;
    }

    public function run(FiscalPeriod $period): CheckResult {
        $query = DB::table('asset_depreciation_schedules as s')
            ->join('assets as a', 'a.id', '=', 's.asset_id')
            ->whereNull('s.deleted_at')
            ->whereNull('a.deleted_at')
            ->whereDate('s.schedule_date', '<=', $period->end_date->toDateString())
            ->whereColumn('a.sold_quantity', '<', 'a.asset_quantity')
            // Belum terlepas penuh lewat disposal terposting (Σ qty baris Sales Invoice berdisposal `posted` < qty aset).
            ->whereRaw('(select coalesce(sum(i.quantity), 0) from sales_invoice_items as i where i.asset_id = a.id and i.deleted_at is null and exists (select 1 from gl_posting_statuses as d where d.referenceable_id = i.id and d.referenceable_type = ? and d.status = ?)) < a.asset_quantity - 0.000001', [SalesInvoiceItem::class, FormStatus::POSTED->value])
            ->whereNotExists(fn ($done) => $done->selectRaw('1')
                ->from('gl_posting_statuses as g')
                ->whereColumn('g.referenceable_id', 's.id')
                ->where('g.referenceable_type', AssetDepreciationSchedule::class)
                ->whereIn('g.status', [FormStatus::POSTED->value, FormStatus::SKIPPED->value]));

        $count = (clone $query)->count('s.id');
        if ($count === 0) {
            return CheckResult::pass(__('finances/periodClose.checks.depreciation_posted.pass'));
        }

        return CheckResult::fail(
            __('finances/periodClose.checks.depreciation_posted.fail', ['count' => $count]),
            ['count' => $count, 'sample_ids' => (clone $query)->orderBy('s.id')->limit((int) config('finance.closing.sample_limit', 20))->pluck('s.id')->all()],
        );
    }
}
