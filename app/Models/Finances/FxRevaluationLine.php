<?php

namespace App\Models\Finances;

use App\Models\Model;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris rinci revaluasi unrealized FX (Finance Fase 6, Requirement 4.4-4.5): satu per pos moneter (akun kas/bank
 * valas, atau dokumen piutang/utang valas bersama pihaknya). Diisi `FxRevaluationService` (Task 6).
 *
 * Tidak memakai `DataTable` dan tidak punya entri izin sendiri; seperti `PostingProfileAccount`, lookup generiknya
 * dijaga lewat `lookupRequiresSelectPermission()` dan mengikuti izin `select` `FxRevaluation`.
 */
class FxRevaluationLine extends Model {
    use HasUlids;

    public static $parentRelation = 'fxRevaluation';

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.fxRevaluation';
    protected $casts            = [
        'foreign_amount' => 'decimal:4',
        'carrying_base'  => 'decimal:4',
        'target_base'    => 'decimal:4',
        'adjustment'     => 'decimal:4',
        'rate'           => 'decimal:8',
        'rate_date'      => 'date',
    ];

    public function fxRevaluation(): BelongsTo {
        return $this->belongsTo(FxRevaluation::class, 'fx_revaluation_id');
    }

    public function account(): BelongsTo {
        return $this->belongsTo(Account::class, 'account_id')->withTrashed();
    }

    /**
     * Lookup generik (`ModelController`) wajib memeriksa izin: baris revaluasi memuat akun, pihak, dan nilai.
     * Model ini tidak punya entri izin sendiri, jadi mengikuti izin `select` `FxRevaluation`.
     */
    public static function lookupRequiresSelectPermission(): bool {
        return true;
    }

    /**
     * @return class-string
     */
    public static function lookupPermissionModel(): string {
        return FxRevaluation::class;
    }
}
