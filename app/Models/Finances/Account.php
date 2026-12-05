<?php

namespace App\Models\Finances;

use App\Models\Core\Currency;
use App\Models\Model;
use App\Traits\DataTable;
use App\Traits\TreeView;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class Account extends Model {
    use DataTable, HasUlids, SoftDeletes, TreeView;

    public string $formComponent = 'Finances/Accounts/Form';
    protected $guarded           = ['id'];
    protected $casts             = [
        'is_group'       => 'boolean',
        'is_disabled'    => 'boolean',
        'tax_rate'       => 'float',
        'balance_amount' => 'float',
    ];

    protected static function loadRelationsOnShow() {
        return [
            'parentAccount',
            'currency',
        ];
    }

    public $keyBreadcrumb = 'code';

    public function code(): Attribute {
        return new Attribute(get: function () {
            return "{$this->account_number} - {$this->account_name}";
        });
    }

    protected $appends = ['code'];

    public static function templateLink() {
        return ':account_number - :account_name';
    }

    public $translateKey           = 'finances.account';
    protected array $configColumns = [
        'code' => [
            'show'      => true,
            'order'     => 0,
            'isLink'    => true,
            'dependsOn' => ['account_number', 'account_name'],
        ],
        'is_group' => [
            'show'      => true,
            'order'     => 1,
            'groupable' => true,
        ],
        'parentAccount' => [
            'show'  => true,
            'order' => 2,
        ],
        'is_disabled' => [
            'show'  => true,
            'order' => 3,
        ],
        // `linkable`: kolom grup LinkModel (AccountLinkModel group root_type > account_type)
        // harus lolos gerbang kolom aman endpoint lookup.
        'account_type' => [
            'valueTrans' => 'finances.account.columns.account_type.options',
            'linkable'   => true,
            'groupable'  => true,
        ],
        'root_type' => [
            'valueTrans' => 'finances.account.columns.root_type.options',
            'linkable'   => true,
            'groupable'  => true,
        ],
        'balance_type' => [
            'valueTrans' => 'finances.account.columns.balance_type.options',
            'groupable'  => true,
        ],
        // Kategori arus kas akun neraca, diisi pengguna (Finance Fase 5, D-20); dapat disaring dan dikelompokkan di
        // daftar akun untuk mencari yang belum berkategori.
        'cash_flow_category' => [
            'valueTrans' => 'finances.account.columns.cash_flow_category.options',
            'groupable'  => true,
        ],
        'report_type' => [
            'valueTrans' => 'finances.account.columns.report_type.options',
            'groupable'  => true,
        ],

    ];

    public function currency() {
        return $this->belongsTo(Currency::class);
    }

    public function parentAccount() {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    public function generalLedgerEntries() {
        return $this->hasMany(GeneralLedger::class, 'account_id');
    }
}
