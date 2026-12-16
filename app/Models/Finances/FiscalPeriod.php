<?php

namespace App\Models\Finances;

use App\Models\Model;
use App\Models\User\User;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Periode fiskal (Finance Fase 1, Requirement 6.1; siklus tiga status Finance Fase 6, Requirement 1). Bila
 * `finance_enforce_fiscal_period` aktif, jurnal bebas diposting pada periode `open`; `soft_closed` hanya untuk
 * pemegang izin `post_in_soft_closed` (ditandai); `hard_closed` tidak menerima posting sama sekali.
 */
class FiscalPeriod extends Model {
    use DataTable, HasUlids;

    public const STATUS_OPEN        = 'open';
    public const STATUS_SOFT_CLOSED = 'soft_closed';
    public const STATUS_HARD_CLOSED = 'hard_closed';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_OPEN, self::STATUS_SOFT_CLOSED, self::STATUS_HARD_CLOSED];

    /**
     * Status dan jejak penutupan hanya diubah lewat transisi `FiscalPeriodService` (izin, riwayat, audit), bukan
     * mass assignment.
     *
     * @var list<string>
     */
    protected $guarded = [
        'id', 'status', 'closed_at', 'closed_by_id',
        'soft_closed_at', 'soft_closed_by_id', 'hard_closed_at', 'hard_closed_by_id',
        'reopened_at', 'reopened_by_id', 'reopen_reason',
    ];

    public string $translateKey = 'finances.fiscalPeriod';
    protected $casts            = [
        'start_date'     => 'date',
        'end_date'       => 'date',
        'closed_at'      => 'datetime',
        'soft_closed_at' => 'datetime',
        'hard_closed_at' => 'datetime',
        'reopened_at'    => 'datetime',
    ];

    /**
     * Izin penutupan periode (Finance Fase 6, Requirement 10.2). D-22 (4 Desember 2026): diberikan manual lewat
     * peran; hanya profil `full` (System Manager) yang memperolehnya dari seeder, peran lain tidak otomatis.
     * `post_in_soft_closed` diperiksa `FiscalPeriodService::assertCanPost()` terhadap peran pengguna.
     *
     * @return string[]
     */
    protected static function extraPermissions(): array {
        return ['close_period', 'hard_close_period', 'reopen_period', 'post_in_soft_closed', 'override_close_warning', 'lock_tax_period'];
    }

    protected $configColumns = [
        'name' => [
            'order'  => 0,
            'show'   => true,
            'isLink' => true,
        ],
        'fiscalYear' => [
            'order' => 1,
            'show'  => true,
        ],
        'start_date' => [
            'order' => 2,
            'show'  => true,
        ],
        'end_date' => [
            'order' => 3,
            'show'  => true,
        ],
        'status' => [
            'order'      => 4,
            'show'       => true,
            'valueTrans' => 'finances.fiscalPeriod.columns.status.options',
            'groupable'  => true,
        ],
        'closed_at' => [
            'order' => 5,
            'show'  => true,
        ],
        'fiscal_year_id' => [
            'ignore' => true,
        ],
        'closed_by_id' => [
            'ignore' => true,
        ],
        'soft_closed_at' => [
            'ignore' => true,
        ],
        'soft_closed_by_id' => [
            'ignore' => true,
        ],
        'hard_closed_at' => [
            'ignore' => true,
        ],
        'hard_closed_by_id' => [
            'ignore' => true,
        ],
        'reopened_at' => [
            'ignore' => true,
        ],
        'reopened_by_id' => [
            'ignore' => true,
        ],
        'reopen_reason' => [
            'ignore' => true,
        ],
    ];

    public static function templateLink() {
        return ':name';
    }

    /**
     * Label status untuk pesan dan notifikasi (`finances/fiscalPeriod.status_labels`), mengikuti bahasa aktif; kode
     * status yang tidak dikenal dikembalikan apa adanya.
     */
    public static function statusLabel(string $status): string {
        $key   = "finances/fiscalPeriod.status_labels.{$status}";
        $label = __($key);

        return $label === $key ? $status : $label;
    }

    public function isOpen(): bool {
        return $this->status === self::STATUS_OPEN;
    }

    public function isSoftClosed(): bool {
        return $this->status === self::STATUS_SOFT_CLOSED;
    }

    public function isHardClosed(): bool {
        return $this->status === self::STATUS_HARD_CLOSED;
    }

    /** Soft close atau hard close: periode tidak lagi terbuka bagi posting biasa. */
    public function isClosed(): bool {
        return $this->isSoftClosed() || $this->isHardClosed();
    }

    public function fiscalYear() {
        return $this->belongsTo(FiscalYear::class, 'fiscal_year_id');
    }

    public function closedBy() {
        return $this->belongsTo(User::class, 'closed_by_id');
    }

    public function transitions() {
        return $this->hasMany(FiscalPeriodTransition::class, 'fiscal_period_id')->orderBy('created_at')->orderBy('id');
    }
}
