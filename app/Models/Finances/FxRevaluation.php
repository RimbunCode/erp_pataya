<?php

namespace App\Models\Finances;

use App\Models\Model;
use App\Models\User\User;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Revaluasi unrealized FX akhir periode (Finance Fase 6, Requirement 4): satu jurnal revaluasi per periode per
 * cakupan, dibalik otomatis pada `reverse_on`. Model dan tabel disiapkan Task 2.3; `FxRevaluationService` (Task 6)
 * yang menulisnya (`forceCreate()`/query builder).
 *
 * Izin (Requirement 10.2): `select`, `read`, `post`. Tidak ada `write`/`create`/`delete`: revaluasi hanya terjadi
 * lewat service dan tidak diubah lewat UI generik.
 */
class FxRevaluation extends Model {
    use DataTable, HasUlids;

    public const STATUS_POSTED   = 'posted';
    public const STATUS_REVERSED = 'reversed';

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.fxRevaluation';
    protected $casts            = [
        'as_of_date' => 'date',
        'reverse_on' => 'date',
        'total_gain' => 'decimal:4',
        'total_loss' => 'decimal:4',
    ];

    /**
     * @return string[]
     */
    protected static function permissions() {
        return ['select', 'read'];
    }

    /**
     * @return string[]
     */
    protected static function extraPermissions(): array {
        return ['post'];
    }

    public static function getDefaultSortColumn(): string {
        return 'as_of_date';
    }

    protected $configColumns = [
        'as_of_date' => [
            'order' => 0,
            'show'  => true,
        ],
        'rate_type' => [
            'order' => 1,
            'show'  => true,
        ],
        'scope' => [
            'order' => 2,
            'show'  => true,
        ],
        'status' => [
            'order'      => 3,
            'show'       => true,
            'valueTrans' => 'finances.fxRevaluation.columns.status.options',
            'groupable'  => true,
        ],
        'reverse_on' => [
            'order' => 4,
            'show'  => true,
        ],
        'total_gain' => [
            'order' => 5,
            'show'  => true,
        ],
        'total_loss' => [
            'order' => 6,
            'show'  => true,
        ],
        'fiscal_period_id' => [
            'ignore' => true,
        ],
        'journal_id' => [
            'ignore' => true,
        ],
        'reversal_journal_id' => [
            'ignore' => true,
        ],
        'created_by_id' => [
            'ignore' => true,
        ],
    ];

    public function canDelete() {
        return false;
    }

    public static function templateLink() {
        return ':as_of_date :scope';
    }

    public function fiscalPeriod(): BelongsTo {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function journal(): BelongsTo {
        return $this->belongsTo(Journal::class, 'journal_id');
    }

    public function reversalJournal(): BelongsTo {
        return $this->belongsTo(Journal::class, 'reversal_journal_id');
    }

    public function createdBy(): BelongsTo {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function lines(): HasMany {
        return $this->hasMany(FxRevaluationLine::class, 'fx_revaluation_id');
    }

    /**
     * Lookup generik (`ModelController`) wajib memeriksa izin `select`: data revaluasi bersifat keuangan.
     */
    public static function lookupRequiresSelectPermission(): bool {
        return true;
    }
}
