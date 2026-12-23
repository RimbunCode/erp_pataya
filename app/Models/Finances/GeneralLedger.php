<?php

namespace App\Models\Finances;

use App\Exceptions\Finances\ImmutableLedgerException;
use App\Models\Asset\AssetDepreciationSchedule;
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

    protected $guarded = ['id'];
    protected $casts   = [
        'debit'            => 'float',
        'credit'           => 'float',
        'transaction_date' => 'datetime',
        'line_no'          => 'integer',
        'foreign_debit'    => 'decimal:4',
        'foreign_credit'   => 'decimal:4',
        'exchange_rate'    => 'decimal:8',
    ];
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

        // Guard immutability (Finance Fase 1, Requirement 4.1-4.2, D-7). Hanya baris yang sudah punya `journal_id`
        // yang dilindungi; baris legacy tanpa jurnal tidak berubah perilakunya. Guard ini tidak dipicu oleh
        // update/delete massal lewat query builder (mis. hook cancel `Submitable`, pengecualian legacy Requirement
        // 4.5) maupun SQL langsung (Requirement 4.4).
        self::updating(function (self $model) {
            $originalJournalId = $model->getOriginal('journal_id');

            if ($originalJournalId === null) {
                // Jalur backfill: baris tanpa jurnal boleh diberi `journal_id` dan `line_no`, tidak ada yang lain.
                if ($model->journal_id === null || array_diff(array_keys($model->getDirty()), self::BACKFILL_ASSIGNABLE) === []) {
                    return;
                }
            }

            throw ImmutableLedgerException::line();
        });

        self::deleting(function (self $model) {
            if ($model->journal_id !== null) {
                throw ImmutableLedgerException::line();
            }
        });
    }

    /**
     * Kolom yang boleh berubah saat baris legacy diberi jurnal oleh backfill (Requirement 4.1).
     *
     * @var list<string>
     */
    public const BACKFILL_ASSIGNABLE = ['journal_id', 'line_no', 'updated_at'];

    public function journal() {
        return $this->belongsTo(Journal::class, 'journal_id');
    }

    /**
     * Versi aturan pajak yang dipakai baris jurnal pajak (Finance Fase 3, Requirement 5.4); null pada baris lain.
     */
    public function taxRuleVersion() {
        return $this->belongsTo(TaxRuleVersion::class, 'tax_rule_version_id');
    }

    /*
     * Kolom Fase 1 (Task 10.4): `journal` (tautan ke header jurnal) dan "Beberapa akun" bila `against_account_id`
     * null (jurnal 3 baris atau lebih tidak punya satu akun lawan, Requirement 1.3/11.3).
     * - `multiple_accounts` (number, tersembunyi) bernilai 1 bila `against_account_id` null; dipakai `template`
     *   kolom virtual `against_account_view` lewat `<when>` dan `|trans` (label di
     *   `finances.generalLedger.multiple_accounts_state`).
     * - `debit`/`credit` bertipe `decimal(20,4)` di database (Task 8.3) tetapi cast model tetap `float`: JSON ke frontend
     *   tetap angka dan hasil characterization Fase 0 tidak berubah.
     */
    protected $configColumns = [
        'code' => [
            'order'  => 0,
            'show'   => true,
            'isLink' => true,
        ],
        'journal' => [
            'order' => 1,
            'show'  => true,
        ],
        'account' => [
            'order'     => 2,
            'show'      => true,
            'groupable' => true,
        ],
        // Akun lawan: kolom relasi tetap ada (filter/urut/tautan) tetapi disembunyikan; tampilan memakai kolom virtual
        // `against_account_view` yang jatuh ke label "Beberapa akun" bila `against_account_id` null.
        'againstAccount' => [
            'order' => 3,
            'show'  => false,
        ],
        'against_account_view' => [
            'order'      => 3,
            'show'       => true,
            'template'   => '<nav-link to="against_account">:against_account.account_name</nav-link><when field="multiple_accounts"><muted>:multiple_accounts|trans</muted></when>',
            'valueTrans' => 'finances.generalLedger.multiple_accounts_state',
            'searchable' => true,
        ],
        'multiple_accounts' => [
            'type'       => 'number',
            'expression' => 'CASE WHEN general_ledgers.against_account_id IS NULL THEN 1 ELSE 0 END',
            'order'      => 7,
            'show'       => false,
        ],
        'debit' => [
            'order'          => 4,
            'show'           => true,
            'groupAggregate' => 'sum',
        ],
        'credit' => [
            'order'          => 5,
            'show'           => true,
            'groupAggregate' => 'sum',
        ],
        'created_at' => [
            'order' => 6,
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
        'journal_id' => [
            'ignore' => true,
        ],
        'line_no' => [
            'ignore' => true,
        ],
        'foreign_currency_code' => [
            'ignore' => true,
        ],
        'foreign_debit' => [
            'ignore' => true,
        ],
        'foreign_credit' => [
            'ignore' => true,
        ],
        'exchange_rate' => [
            'ignore' => true,
        ],
        'exchange_rate_id' => [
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
        return ['account', 'againstAccount', 'branch', 'referenceable', 'journal'];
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

    /** `morphWith` memuat relasi yang dirujuk `templateLink` dokumen sumber; tanpanya label tampil sebagai token mentah. */
    public function referenceable() {
        return $this->morphTo()->morphWith([
            AssetDepreciationSchedule::class => ['asset'],
            SalesInvoiceItem::class          => ['item', 'asset'],
        ]);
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
