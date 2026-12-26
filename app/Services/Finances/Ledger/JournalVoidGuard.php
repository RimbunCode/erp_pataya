<?php

namespace App\Services\Finances\Ledger;

use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalYear;
use App\Services\Finances\Tax\TaxPeriodLockService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Penjaga pembatalan yang menghapus jurnal (jalur `void`, D-13): satu aturan bersama untuk semua dokumen yang
 * jurnalnya dihapus lewat `AccountBalanceProjector::void()` (hook `Submitable`, pembatalan pelepasan aset, dan
 * seterusnya). Pembatalan ditolak bila jurnal yang akan dihapus (a) berada di periode fiskal `hard_closed`, (b) berada
 * di tahun fiskal `closed`, atau (c) memuat akun berperan PPN pada tanggal yang sudah dikunci kunci masa pajak.
 * Periode `open` dan `soft_closed` tidak dihalangi.
 *
 * Mengikuti sakelar `finance_enforce_fiscal_period`: nonaktif berarti tidak ada yang ditegakkan (sama dengan posting).
 * Izin seperti `post_in_soft_closed` tidak berlaku di sini karena periode `hard_closed` tidak menerima perubahan apa pun.
 * Pesan galat netral dan berupa `ValidationException` pada kolom `status` (HTTP 422).
 */
final class JournalVoidGuard {
    public function __construct(
        private readonly FiscalPeriodService $periods,
        private readonly TaxPeriodLockService $taxLock,
    ) {}

    /**
     * Pembatalan dokumen stok, dengan atau tanpa jurnal (mis. transfer), memakai aturan yang sama: periode hard closed dan
     * tahun tertutup menolak, soft closed tidak (keputusan pemilik produk 26 Desember 2026, no. 8 dan 22).
     *
     * @throws ValidationException pada kolom `status`
     */
    public function assertDocumentMayBeCanceled(CarbonInterface $bookingDate): void {
        $this->assertMayVoid([['date' => $bookingDate, 'period_id' => null, 'account_ids' => []]]);
    }

    /**
     * @param  iterable<int, array{date: mixed, period_id: string|null, account_ids: list<string>}>  $journals  jurnal yang akan di-void
     *
     * @throws ValidationException pada kolom `status`
     */
    public function assertMayVoid(iterable $journals): void {
        if (! $this->periods->enforcesPeriods()) {
            return;
        }

        $lock      = $this->taxLock->enforcedLockDate();
        $taxIds    = null;
        $periodMap = [];
        $yearMap   = [];

        foreach ($journals as $journal) {
            $moment = Carbon::parse($journal['date']);
            $day    = $this->periods->businessDay($moment);

            $periodId = $journal['period_id'];
            $period   = $periodId !== null
                ? ($periodMap[$periodId] ??= FiscalPeriod::query()->find($periodId))
                : $this->periods->resolve($moment);

            if ($period !== null) {
                if ($period->isHardClosed()) {
                    throw ValidationException::withMessages(['status' => __('finances/journal.errors.void_period_hard_closed', ['period' => $period->name, 'date' => $day])]);
                }

                $year = $yearMap[$period->fiscal_year_id] ??= FiscalYear::query()->find($period->fiscal_year_id);
                if ($year !== null && $year->status === FiscalYear::STATUS_CLOSED) {
                    throw ValidationException::withMessages(['status' => __('finances/journal.errors.void_year_closed', ['year' => $year->name, 'date' => $day])]);
                }
            }

            if ($lock !== null && $day <= $lock) {
                $taxIds ??= $this->taxLock->taxAccountIds();
                if (array_intersect($journal['account_ids'], $taxIds) !== []) {
                    throw ValidationException::withMessages(['status' => __('finances/taxLock.errors.void_locked', ['date' => $day, 'lock' => $lock])]);
                }
            }
        }
    }
}
