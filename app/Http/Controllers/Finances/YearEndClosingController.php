<?php

namespace App\Http\Controllers\Finances;

use App\Exceptions\Finances\ClosedPeriodException;
use App\Exceptions\Finances\DuplicatePostingException;
use App\Exceptions\Finances\InvalidJournalException;
use App\Exceptions\Finances\UnbalancedJournalException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finances\YearEndClosingCloseRequest;
use App\Http\Requests\Finances\YearEndClosingReopenRequest;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\Journal;
use App\Models\Finances\YearEndClosing;
use App\Models\User\User;
use App\Services\Finances\Closing\ClosingPreview;
use App\Services\Finances\Closing\Exceptions\YearClosingException;
use App\Services\Finances\Closing\YearEndClosingService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Halaman Tutup Tahun (Finance Fase 6, Requirement 6 dan 7.2, Task 8.5): pratinjau penutupan tahun buku terpilih (query
 * `year`), penutupan, dan pembukaan kembali. Izin `YearEndClosing`: `select` (halaman dan riwayat), `read` (pratinjau
 * rinci), `close`, dan `reopen`; izin aksi diperiksa lagi dari peran di database oleh form request dan
 * `YearEndClosingService`, tombol di halaman hanya kemudahan.
 *
 * Tidak ada nilai uang, akun, atau status dari request: yang diterima hanya id tahun (diverifikasi server lewat rute),
 * sidik jari pratinjau, dan alasan (maksimal 1000 karakter). Penutupan memuat saldo seluruh cabang, jadi angka per akun
 * dan laba bersih hanya dikirim bagi pengguna tanpa batas cabang, dan aksi tutup dan buka kembali hanya untuk mereka
 * (U-6-41, disetujui pemilik produk 7 Desember 2026); pengguna berbatas cabang hanya melihat status, periode, dan
 * penghalang tanpa nomor akun. Pratinjau menjumlahkan seluruh baris laba rugi tahun itu, jadi halaman dibatasi lajunya
 * (`throttle:yearEndClosingPreview`).
 */
class YearEndClosingController extends Controller {
    private const HISTORY_LIMIT = 50;

    public function __construct(Request $request) {
        parent::__construct($request, YearEndClosing::class);
    }

    protected function enforcePermission(string $method) {
        return match ($method) {
            'close'  => 'close',
            'reopen' => 'reopen',
            default  => parent::enforcePermission($method),
        };
    }

    public function index(Request $request, YearEndClosingService $service, FinanceBranchAccess $branches): Response {
        Inertia::share(['breadcrumbs' => [['name' => 'finances.yearEndClosing.title']]]);

        $years    = FiscalYear::query()->orderByDesc('start_date')->get();
        $canRead  = $this->hasPermission('read');
        $detail   = $branches->allowedBranchIds() === null;
        $selected = $this->resolveSelected($request->query('year'), $years);

        return Inertia::render('Finances/YearEndClosing/Index', [
            'fiscalYears' => $years->map(fn (FiscalYear $year): array => [
                'id'         => $year->id,
                'name'       => $year->name,
                'start_date' => $year->start_date->toDateString(),
                'end_date'   => $year->end_date->toDateString(),
                'status'     => $year->status,
            ])->all(),
            'selectedId'      => $selected?->id,
            'preview'         => $canRead && $selected !== null ? $this->previewPayload($service->preview($selected), $detail) : null,
            'history'         => $this->history($years),
            'canPreview'      => $canRead,
            'canClose'        => $detail && $this->hasPermission('close'),
            'canReopen'       => $detail && $this->hasPermission('reopen'),
            'maxReasonLength' => 1000,
        ]);
    }

    public function close(YearEndClosingCloseRequest $request, FiscalYear $fiscalYear, YearEndClosingService $service): RedirectResponse {
        try {
            $journal = $service->close($fiscalYear, $request->user(), $request->validated('fingerprint'));
        } catch (YearClosingException|ClosedPeriodException|InvalidJournalException|UnbalancedJournalException|DuplicatePostingException $e) {
            throw ValidationException::withMessages(['closing' => $e->getMessage()]);
        }

        return back()->with('success', __($journal === null ? 'finances/yearEndClosing.messages.closed_no_journal' : 'finances/yearEndClosing.messages.closed', ['year' => $fiscalYear->name]));
    }

    public function reopen(YearEndClosingReopenRequest $request, FiscalYear $fiscalYear, YearEndClosingService $service): RedirectResponse {
        try {
            $service->reopen($fiscalYear, $request->user(), $request->validated('reason'));
        } catch (YearClosingException|ClosedPeriodException|InvalidJournalException|UnbalancedJournalException|DuplicatePostingException $e) {
            throw ValidationException::withMessages(['reopen' => $e->getMessage()]);
        }

        return back()->with('success', __('finances/yearEndClosing.messages.reopened', ['year' => $fiscalYear->name]));
    }

    /**
     * Tahun yang dipilih lewat `?year=`; id yang tidak ada atau bukan teks diabaikan. Tanpa pilihan: tahun terbuka paling
     * awal (yang berikutnya ditutup), atau tahun terakhir bila tidak ada yang terbuka.
     *
     * @param  Collection<int, FiscalYear>  $years
     */
    private function resolveSelected(mixed $requested, Collection $years): ?FiscalYear {
        if (\is_string($requested) && $requested !== '') {
            $found = $years->firstWhere('id', $requested);
            if ($found !== null) {
                return $found;
            }
        }

        $sorted = $years->sortBy(fn (FiscalYear $year): string => $year->start_date->toDateString())->values();

        return $sorted->first(fn (FiscalYear $year): bool => $year->status === FiscalYear::STATUS_OPEN) ?? $sorted->last();
    }

    /**
     * @return array<string, mixed>
     */
    private function previewPayload(ClosingPreview $preview, bool $detail): array {
        return [
            'year'           => ['id' => $preview->year->getKey(), 'name' => $preview->year->name, 'status' => $preview->year->status],
            'closing_date'   => $preview->closingDate,
            'already_closed' => $preview->alreadyClosed,
            'needs_journal'  => $preview->needsJournal(),
            // Jumlah dan nomor akun mencakup semua cabang: hanya bagi pengguna tanpa batas cabang (U-6-41).
            'account_count'    => $detail ? $preview->accountCount() : null,
            'retained_account' => $detail ? $preview->retainedAccountLabel : null,
            'blockers'         => array_map(fn (array $blocker): array => $this->blockerPayload($blocker, $detail), $preview->blockers),
            'can_close'        => $preview->canClose(),
            'periods'          => array_map(fn (array $period): array => ['id' => $period['id'], 'name' => $period['name'], 'status' => $period['status']], $preview->periods),
            'detail_visible'   => $detail,
            'net_profit'       => $detail ? $preview->netProfit : null,
            'rows'             => $detail ? array_map(fn (array $row): array => [
                'account'        => "{$row['account_number']} - {$row['account_name']}",
                'debit'          => $row['debit'],
                'credit'         => $row['credit'],
                'balance'        => $row['balance'],
                'closing_debit'  => $row['closing_debit'],
                'closing_credit' => $row['closing_credit'],
            ], $preview->rows) : null,
            // Sidik jari hanya bagi pengguna yang dapat menutup tahun itu; yang lain tidak membutuhkannya.
            'fingerprint' => $detail && $this->hasPermission('close') ? $preview->fingerprint() : null,
        ];
    }

    /**
     * Satu penghalang untuk tampilan. Bagi pengguna berbatas cabang, daftar nomor akun tidak ikut (lintas cabang).
     *
     * @param  array{code: string, replace: array<string, scalar>}  $blocker
     * @return array{code: string, message: string}
     */
    private function blockerPayload(array $blocker, bool $detail): array {
        $key = $blocker['code'] === 'accounts_unavailable' && ! $detail ? 'accounts_unavailable_hidden' : $blocker['code'];

        return ['code' => $blocker['code'], 'message' => __("finances/yearEndClosing.errors.{$key}", $blocker['replace'])];
    }

    /**
     * Tahun yang sudah ditutup (terbaru dulu) beserta jurnal penutup dan penutupnya.
     *
     * @param  Collection<int, FiscalYear>  $years
     * @return list<array<string, mixed>>
     */
    private function history(Collection $years): array {
        $closed   = $years->filter(fn (FiscalYear $year): bool => $year->status === FiscalYear::STATUS_CLOSED)->take(self::HISTORY_LIMIT)->values();
        $journals = Journal::query()->withoutGlobalScopes()->whereIn('id', $closed->pluck('closing_journal_id')->filter()->all())->pluck('code', 'id');
        $users    = User::query()->whereIn('id', $closed->pluck('closed_by_id')->filter()->all())->pluck('name', 'id');

        return $closed->map(fn (FiscalYear $year): array => [
            'id'        => $year->id,
            'name'      => $year->name,
            'closed_at' => $year->closed_at?->toIso8601String(),
            'closed_by' => $year->closed_by_id === null ? null : ($users[$year->closed_by_id] ?? null),
            'journal'   => $year->closing_journal_id === null ? null : ($journals[$year->closing_journal_id] ?? null),
        ])->all();
    }

    private function hasPermission(string $action): bool {
        try {
            YearEndClosing::_checkPermission($action);
        } catch (HttpException) {
            return false;
        }

        return true;
    }
}
