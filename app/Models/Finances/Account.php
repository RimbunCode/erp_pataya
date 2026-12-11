<?php

namespace App\Models\Finances;

use App\Models\Core\Currency;
use App\Models\Model;
use App\Services\Finances\Ledger\AccountBalanceBucket;
use App\Services\Finances\Ledger\AccountBalanceProjector;
use App\Traits\DataTable;
use App\Traits\TreeView;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class Account extends Model {
    use DataTable, HasUlids, SoftDeletes, TreeView;

    public string $formComponent = 'Finances/Accounts/Form';
    protected $guarded           = ['id'];

    /**
     * `balance_amount` adalah cermin internal saldo buku besar (Finance Fase 5, Task 10.1, keputusan U-5-48): tidak ikut
     * `toArray()`/JSON, sehingga tidak terkirim ke klien lewat relasi akun pada halaman dokumen lain, daftar Akun, atau
     * log audit. Pembacaan internal memakai atribut atau query langsung.
     *
     * DEPRECATED sebagai sumber angka (Finance Fase 5, Task 10.3, keputusan pemilik produk 12 Desember 2026): jangan
     * membaca kolom ini untuk tampilan, laporan, atau keputusan; saldo akun dibaca lewat
     * `App\Services\Report\Finance\BalanceReader`. Kolom tetap ditulis `AccountBalanceProjector` sebagai cermin
     * (rebuild, rekonsiliasi, baseline snapshot audit) dan tidak dihapus.
     *
     * @var list<string>
     */
    protected $hidden = ['balance_amount'];

    protected $casts = [
        'is_group'       => 'boolean',
        'is_disabled'    => 'boolean',
        'tax_rate'       => 'float',
        'balance_amount' => 'float',
    ];

    /** Penanda dari `saving` ke `saved`: tanda cermin berubah pada simpanan ini. */
    private bool $mirrorSignChanged = false;

    /**
     * Tanda cermin `balance_amount` mengikuti `balance_type` (Finance Fase 5, Task 10.1), jadi mengubah saldo normal
     * akun menghitung ulang cerminnya agar tidak basi sampai posting berikutnya. Perubahan dicatat di `saving` dan
     * dijalankan di `saved`, bukan di `updated`: `TreeView` memindahkan akun lewat `updateQuietly` (menyimpan semua
     * atribut yang berubah, termasuk `balance_type`) sebelum UPDATE utama, sehingga `updated` tidak terpanggil bila
     * induk akun ikut berubah. Normalisasi sama dengan SQL cermin ('Credit' dan 'credit ' setara).
     */
    protected static function booted(): void {
        static::saving(function (self $account): void {
            if ($account->exists && $account->isDirty('balance_type')
                && AccountBalanceBucket::isCreditNormal($account->getOriginal('balance_type')) !== AccountBalanceBucket::isCreditNormal($account->balance_type)) {
                $account->mirrorSignChanged = true;
            }
        });

        static::saved(function (self $account): void {
            if ($account->mirrorSignChanged) {
                $account->mirrorSignChanged = false;
                app(AccountBalanceProjector::class)->refreshMirror([(string) $account->getKey()]);
            }
        });
    }

    /**
     * Kolom yang dicatat di log audit: tanpa cermin saldo (U-5-48).
     */
    public function logableFields() {
        return $this->getDefaultLogableField(['balance_amount']);
    }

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
