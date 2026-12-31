<?php

namespace App\Services\Report\Finance;

use App\Enums\FormStatus;
use App\Models\Model;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Posting jurnal yang belum masuk buku besar (Finance Fase 5, Task 4.3, Requirement 9.1; D-1 opsi B): `GlPostingStatus`
 * `pending`/`failed` yang dibuat sampai akhir rentang laporan.
 *
 * `gl_posting_statuses` tidak punya kolom cabang. Laporan yang dibatasi cabang hanya menghitung baris yang dokumen
 * sumbernya pasti milik cabang itu (agar jumlah milik cabang lain tidak terbaca, P-10); baris yang cabangnya tidak
 * dapat ditentukan hanya ditandai `undetermined` tanpa jumlah, supaya peringatannya tidak hilang.
 */
final class PostingLagIndicator {
    private const TABLE = 'gl_posting_statuses';

    public function __construct(private readonly FiscalPeriodService $periods) {}

    /**
     * @param  string|null  $to  hari terakhir rentang (`Y-m-d` zona perusahaan); null = tanpa batas
     * @param  string|null  $branchId  cabang efektif laporan; null = semua cabang
     * @return array{pending: int, failed: int, undetermined: bool}
     */
    public function forRange(?string $to, ?string $branchId): array {
        $end   = $to === null ? null : $this->periods->storageDayStart($to, 1);
        $query = fn (): Builder => DB::table(self::TABLE)
            ->whereIn('status', [FormStatus::PENDING->value, FormStatus::FAILED->value])
            ->when($end !== null, fn (Builder $q) => $q->where('created_at', '<', $end));

        if ($branchId === null) {
            return $this->count($query()) + ['undetermined' => false];
        }

        $result = ['pending' => 0, 'failed' => 0, 'undetermined' => false];
        foreach ($query()->distinct()->pluck('referenceable_type') as $type) {
            $ofType = fn (): Builder => $query()->where('referenceable_type', $type);
            $table  = is_subclass_of($type, Model::class) ? (new $type)->getTable() : null;
            // Baris faktur tidak punya cabang sendiri: cabangnya dari faktur induk.
            [$parent, $foreignKey] = FinanceBranchAccess::SOURCE_PARENTS[$type] ?? [null, null];
            $header                = $parent === null ? $table : (new $parent)->getTable();
            if ($header === null || ! Schema::hasColumn($header, 'branch_id')) {
                $result['undetermined'] = true;

                continue;
            }
            $document = fn (Builder $q): Builder => $q->selectRaw('1')
                ->from($table)
                ->when($parent !== null, fn (Builder $q) => $q->join($header, "{$header}.id", '=', "{$table}.{$foreignKey}"))
                ->whereColumn("{$table}.id", self::TABLE . '.referenceable_id');

            $own = $this->count($ofType()->whereExists(fn (Builder $q) => $document($q)->where("{$header}.branch_id", $branchId)));
            $result['pending'] += $own['pending'];
            $result['failed'] += $own['failed'];
            $result['undetermined'] = $result['undetermined']
                || $ofType()->whereNotExists(fn (Builder $q) => $document($q)->whereNotNull("{$header}.branch_id"))->exists();
        }

        return $result;
    }

    /**
     * @return array{pending: int, failed: int}
     */
    private function count(Builder $query): array {
        $counts = $query->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'pending' => (int) ($counts[FormStatus::PENDING->value] ?? 0),
            'failed'  => (int) ($counts[FormStatus::FAILED->value] ?? 0),
        ];
    }
}
