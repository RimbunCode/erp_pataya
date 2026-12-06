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
 * Tidak memakai `DataTable` dan tidak punya entri izin sendiri; seperti `PostingProfileAccount`, lookup generiknya
 * dijaga lewat `lookupRequiresSelectPermission()` dan mengikuti izin `select` `FiscalPeriod`. Riwayat ditampilkan pada
 * halaman Tutup Periode (Task 5).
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

    /**
     * Lookup generik (`ModelController`) wajib memeriksa izin: riwayat transisi periode memuat pengguna dan alasan.
     * Model ini tidak punya entri izin sendiri, jadi mengikuti izin `select` `FiscalPeriod`.
     */
    public static function lookupRequiresSelectPermission(): bool {
        return true;
    }

    /**
     * @return class-string
     */
    public static function lookupPermissionModel(): string {
        return FiscalPeriod::class;
    }
}
