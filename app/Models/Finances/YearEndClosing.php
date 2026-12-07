<?php

namespace App\Models\Finances;

use App\Models\Model;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Jangkar izin dan menu halaman Tutup Tahun (Finance Fase 6, Requirement 10.2, Task 8): `select` (halaman), `read`
 * (pratinjau rinci), `close` (tutup tahun buku), dan `reopen` (buka kembali). Tidak punya tabel sendiri: membaca tabel
 * `fiscal_years`, dan datanya hanya diubah `YearEndClosingService` lewat model `FiscalYear` (tidak lewat UI generik).
 */
class YearEndClosing extends Model {
    use DataTable, HasUlids;

    protected $table = 'fiscal_years';

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.yearEndClosing';
    protected $casts            = [
        'start_date' => 'date',
        'end_date'   => 'date',
        'closed_at'  => 'datetime',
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
        return ['close', 'reopen'];
    }

    public static function getDefaultSortColumn(): string {
        return 'start_date';
    }

    protected $configColumns = [
        'name' => [
            'order' => 0,
            'show'  => true,
        ],
        'start_date' => [
            'order' => 1,
            'show'  => true,
        ],
        'end_date' => [
            'order' => 2,
            'show'  => true,
        ],
        'status' => [
            'order'      => 3,
            'show'       => true,
            'valueTrans' => 'finances.yearEndClosing.columns.status.options',
            'groupable'  => true,
        ],
        'closing_journal_id' => [
            'ignore' => true,
        ],
        'closed_at' => [
            'ignore' => true,
        ],
        'closed_by_id' => [
            'ignore' => true,
        ],
    ];

    public function canDelete() {
        return false;
    }

    public static function templateLink() {
        return ':name';
    }

    /**
     * Lookup generik (`ModelController`) wajib memeriksa izin `select`: data tahun buku bersifat keuangan.
     */
    public static function lookupRequiresSelectPermission(): bool {
        return true;
    }
}
