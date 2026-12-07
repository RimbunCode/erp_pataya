<?php

namespace App\Models\Report;

use App\Models\Finances\GeneralLedger;
use App\Models\Model;
use App\Traits\DataTable;
use App\Traits\GuardsGenericLookup;
use App\Traits\HasBranch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Baris jurnal untuk laporan keuangan (Finance Fase 5, Requirement 1): pembacaan read-only atas view
 * `report_ledger_line_view`. Izin dicek pada modul sumber (Journal/GeneralLedger) oleh controller laporan; pembatasan
 * cabang mengikuti cabang baris lewat HasBranch.
 */
class LedgerLineRow extends Model {
    use DataTable, GuardsGenericLookup, HasBranch;

    protected $table                        = 'report_ledger_line_view';
    protected $guarded                      = ['*'];
    public $timestamps                      = false;
    public $incrementing                    = false;
    protected $keyType                      = 'string';
    protected static bool $ignorePermission = true;
    protected $casts                        = [
        'transaction_date'  => 'datetime',
        'journal_posted_at' => 'datetime',
        'debit'             => 'decimal:4',
        'credit'            => 'decimal:4',
        'journal_missing'   => 'boolean',
        'legacy_unbalanced' => 'boolean',
        'is_closing'        => 'boolean',
    ];
    protected $configColumns = [
        'transaction_date' => [
            'type'  => 'datetime',
            'show'  => true,
            'order' => 0,
        ],
        'journal_code' => [
            'show'  => true,
            'order' => 1,
        ],
        'account_number' => [
            'show'  => true,
            'order' => 2,
        ],
        'account_name' => [
            'show'  => true,
            'order' => 3,
        ],
        'description' => [
            'show'  => true,
            'order' => 4,
        ],
        'debit' => [
            'type'  => 'currency',
            'show'  => true,
            'order' => 5,
        ],
        'credit' => [
            'type'  => 'currency',
            'show'  => true,
            'order' => 6,
        ],
        'journal_id' => [
            'ignore' => true,
        ],
        'fiscal_period_id' => [
            'ignore' => true,
        ],
        'branch_id' => [
            'ignore' => true,
        ],
        'account_id' => [
            'ignore' => true,
        ],
        'partyable_type' => [
            'ignore' => true,
        ],
        'partyable_id' => [
            'ignore' => true,
        ],
        'source_type' => [
            'ignore' => true,
        ],
        'source_id' => [
            'ignore' => true,
        ],
        'tax_rule_version_id' => [
            'ignore' => true,
        ],
        'is_closing' => [
            'ignore' => true,
        ],
    ];

    /**
     * Baris jurnal penutup tahun buku dikecualikan (Finance Fase 6, Requirement 6.7): isi Laba Rugi, mutasi Neraca Saldo,
     * dan Arus Kas tidak memuatnya secara bawaan.
     */
    public function scopeExcludeClosing(Builder $query, bool $exclude = true): Builder {
        return $exclude ? $query->where($query->getModel()->qualifyColumn('is_closing'), 0) : $query;
    }

    public static function getDefaultSortColumn(): string {
        return 'transaction_date';
    }

    public static function templateLink(): string {
        return ':journal_code - :account_number';
    }

    public static function initPermissions() {
        // Sengaja kosong: view tidak boleh diberi kolom runtime, dan laporan memakai izin modul sumber.
    }

    /**
     * Lookup generik (`ModelController`) wajib memeriksa izin: baris ini adalah isi buku besar. Tanpa entri izin
     * sendiri, jadi mengikuti izin `select` `GeneralLedger`.
     *
     * @return class-string
     */
    public static function lookupPermissionModel(): string {
        return GeneralLedger::class;
    }

    /** Baris laporan tidak bisa disaring per pembuat, jadi izin yang hanya `only_creator` ditolak. */
    public static function lookupRejectsOnlyCreator(): bool {
        return true;
    }

    public function canDelete() {
        return false;
    }
}
