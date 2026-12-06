<?php

namespace App\Models\Finances;

use App\Models\Model;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hasil satu pemeriksaan pada sebuah putaran (Finance Fase 6, Requirement 2.4-2.6): `status` `pass`/`warn`/`fail`,
 * `severity` `blocking`/`warning`; override (hanya untuk warning) mencatat alasan dan pelakunya. Diisi Task 4.
 */
class PeriodCloseRunItem extends Model {
    use HasUlids;

    public const SEVERITY_BLOCKING = 'blocking';
    public const SEVERITY_WARNING  = 'warning';

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.fiscalPeriod';
    protected $casts            = [
        'details'    => 'array',
        'overridden' => 'boolean',
    ];

    public function run(): BelongsTo {
        return $this->belongsTo(PeriodCloseRun::class, 'period_close_run_id');
    }

    public function overriddenBy(): BelongsTo {
        return $this->belongsTo(User::class, 'overridden_by_id');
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
