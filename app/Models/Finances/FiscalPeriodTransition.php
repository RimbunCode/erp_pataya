<?php

namespace App\Models\Finances;

use App\Models\Model;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat transisi status periode fiskal (Finance Fase 6, Requirement 1.3): satu baris per transisi, tidak pernah
 * diubah atau dihapus (tanpa `updated_at`). Hanya `FiscalPeriodService` yang menulis (`forceCreate()`).
 *
 * Tidak memakai `DataTable` (pola `PostingProfileAccount`): riwayat ditampilkan pada halaman Tutup Periode (Task 5)
 * dan mengikuti izin `FiscalPeriod`.
 */
class FiscalPeriodTransition extends Model {
    use HasUlids;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.fiscalPeriod';

    public function fiscalPeriod(): BelongsTo {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function user(): BelongsTo {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function closeRun(): BelongsTo {
        return $this->belongsTo(PeriodCloseRun::class, 'period_close_run_id');
    }
}
