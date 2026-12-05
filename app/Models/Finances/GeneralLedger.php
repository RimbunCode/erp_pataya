<?php

namespace App\Models\Finances;

use App\Models\Core\Branch;
use App\Models\Core\FormatingSeries;
use App\Models\Model;
use App\Traits\DataTable;
use App\Traits\GuardsGenericLookup;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class GeneralLedger extends Model {
    use DataTable, HasUlids, SoftDeletes;
    use GuardsGenericLookup;

    protected $guarded                         = ['id'];
    protected $casts                           = ['debit' => 'float', 'credit' => 'float', 'transaction_date' => 'datetime'];
    protected static string $defaultFormatCode = 'GL-@[iiii]/@[yy]';
    protected static $generateCodeSeries       = true;
    public string $translateKey                = 'finances.generalLedger';

    public static function getDefaultSortColumn(): string {
        return 'transaction_date';
    }

    protected static function permissions() {
        return [
            'select',
            'read',
            'export',
            'print',
        ];
    }

    public static function boot() {
        parent::boot();
        self::creating(function ($model) {
            $model->code = FormatingSeries::generate(GeneralLedger::class, $model->toArray());
        });
    }

    protected $configColumns = [
        'code' => [
            'order'  => 0,
            'show'   => true,
            'isLink' => true,
        ],
        'account' => [
            'order'     => 1,
            'show'      => true,
            'groupable' => true,
        ],
        'againstAccount' => [
            'order' => 2,
            'show'  => true,
        ],
        'debit' => [
            'order'          => 3,
            'show'           => true,
            'groupAggregate' => 'sum',
        ],
        'credit' => [
            'order'          => 4,
            'show'           => true,
            'groupAggregate' => 'sum',
        ],
        'created_at' => [
            'order' => 5,
            'show'  => true,
        ],
        'branch' => [
            'ignore' => true,
        ],
        'partyable_id' => [
            'ignore' => true,
        ],
        'partyable_type' => [
            'ignore' => true,
        ],
        'referenceable_id' => [
            'ignore' => true,
        ],
        'referenceable_type' => [
            'ignore' => true,
        ],
    ];

    public function canDelete() {
        return false;
    }

    public static function templateLink() {
        return ':code';
    }

    public static function loadRelationsOnShow() {
        return ['account', 'againstAccount', 'branch', 'referenceable'];
    }

    public function branch() {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function account() {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function againstAccount() {
        return $this->belongsTo(Account::class, 'against_account_id');
    }

    public function partyable() {
        return $this->morphTo('partyable');
    }

    public function referenceable() {
        return $this->morphTo();
    }

    /*
     * Pembatasan cabang buku besar sengaja tidak memakai `HasBranch`: global scope-nya akan ikut menyaring proses tulis
     * (mis. pembatalan dokumen). `GuardsGenericLookup` hanya berlaku di endpoint lookup, aturan listing lewat macro
     * `dataTable`.
     */
    public static function getBranchColumn(): string {
        return 'branch_id';
    }

    /** Baris tanpa cabang (belum diisi proses posting) tetap terlihat oleh cabang mana pun. */
    public static function branchFilterIncludesUnassigned(): bool {
        return true;
    }
}
