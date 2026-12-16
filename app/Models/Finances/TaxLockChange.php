<?php

namespace App\Models\Finances;

use App\Models\Model;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riwayat perubahan tanggal kunci masa pajak (Finance Fase 6, Requirement 11.5): satu baris per perubahan, tidak pernah
 * diubah atau dihapus (tanpa `updated_at`). Hanya `TaxPeriodLockService` yang menulis (`forceCreate()`). Tidak memakai
 * `DataTable` dan tidak punya entri izin sendiri; lookup generiknya mengikuti izin `select` `FiscalPeriod`.
 */
class TaxLockChange extends Model {
    use HasUlids;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.fiscalPeriod';
    protected $casts            = [
        'old_date' => 'date',
        'new_date' => 'date',
    ];

    public function changedBy(): BelongsTo {
        return $this->belongsTo(User::class, 'changed_by_id');
    }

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
