<?php

namespace App\Models\Finances;

use App\Models\Model;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu putaran pemeriksaan pra-penutupan sebuah periode (Finance Fase 6, Requirement 2.1). Tabel dan model ini
 * disiapkan Task 2.3; isinya diisi `PeriodCloseService::runChecks()` (Task 4). Hanya service yang menulis.
 *
 * Tidak memakai `DataTable` dan tidak punya entri izin sendiri; seperti `PostingProfileAccount`, lookup generiknya
 * dijaga lewat `lookupRequiresSelectPermission()` dan mengikuti izin `select` `FiscalPeriod`.
 */
class PeriodCloseRun extends Model {
    use HasUlids;

    public const STATUS_PASS = 'pass';
    public const STATUS_WARN = 'warn';
    public const STATUS_FAIL = 'fail';

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.fiscalPeriod';
    protected $casts            = [
        'started_at'  => 'datetime',
        'finished_at' => 'datetime',
        'stale'       => 'boolean',
    ];

    public function fiscalPeriod(): BelongsTo {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function triggeredBy(): BelongsTo {
        return $this->belongsTo(User::class, 'triggered_by_id');
    }

    public function items(): HasMany {
        return $this->hasMany(PeriodCloseRunItem::class, 'period_close_run_id');
    }

    /**
     * Lookup generik (`ModelController`) wajib memeriksa izin: hasil pemeriksaan penutupan periode tidak boleh bocor lewat lookup.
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
