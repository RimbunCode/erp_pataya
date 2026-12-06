<?php

namespace App\Models\Finances;

use App\Models\Core\Branch;
use App\Models\Model;
use App\Traits\GuardsGenericLookup;
use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Satu baris proyeksi saldo (Finance Fase 5, Requirement 3.1): total debit/kredit per akun, periode fiskal, dan cabang.
 * Cache turunan: penulisnya hanya `AccountBalanceProjector` (lewat query builder, dengan penguncian baris akun), bukan
 * model ini. Sengaja tanpa `DataTable`: tidak punya halaman, izin, maupun kolom runtime.
 */
class AccountBalance extends Model {
    use GuardsGenericLookup, HasUlids;

    protected $guarded = ['*'];
    protected $casts   = [
        'debit_total'     => 'decimal:4',
        'credit_total'    => 'decimal:4',
        'last_journal_at' => 'datetime',
    ];

    /**
     * `LinkModel` pada model dasar membuat model ini tetap dapat dipilih endpoint lookup generik (`ModelController`)
     * walau tanpa `DataTable`; saldo hanya boleh dibaca pemegang izin buku besar, dibatasi cabang aktif.
     *
     * @return class-string
     */
    public static function lookupPermissionModel(): string {
        return GeneralLedger::class;
    }

    /** Saldo adalah agregat, tidak bisa disaring per pembuat: izin yang hanya `only_creator` ditolak. */
    public static function lookupRejectsOnlyCreator(): bool {
        return true;
    }

    public static function getBranchColumn(): string {
        return 'branch_id';
    }

    public function account() {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function fiscalPeriod() {
        return $this->belongsTo(FiscalPeriod::class, 'fiscal_period_id');
    }

    public function branch() {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
