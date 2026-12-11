<?php

namespace App\Models\Finances;

use App\Models\Model;
use App\Models\User\User;
use App\Traits\GuardsInvoiceChildLookup;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Riwayat Faktur Pajak Keluaran sebuah Sales Invoice (spek finance-tax-invoice-issue): satu baris per nomor yang pernah
 * dicatat, termasuk yang dibatalkan (`canceled`) atau diganti (`replaced`). Paling banyak satu baris `active` per faktur
 * (dijaga `SalesInvoiceTaxInvoiceService` di dalam kunci baris faktur); kolom `tax_invoice_*` faktur adalah salinan baris
 * `active` itu dan itulah yang dibaca Rekap Pajak.
 *
 * Hanya `SalesInvoiceTaxInvoiceService` yang menulis (`forceCreate()`/query builder). Tidak memakai `DataTable` dan tidak
 * punya entri izin sendiri; lookup generiknya dijaga `GuardsInvoiceChildLookup` (izin `select` dan batas cabang
 * Sales Invoice induknya, seperti baris faktur).
 */
class SalesInvoiceTaxInvoice extends Model {
    use GuardsInvoiceChildLookup, HasUlids;

    /** Lookup generik mengikuti izin dan batas cabang Sales Invoice induk (nomor, alasan, dan pelaku tidak bocor). */
    public static $parentRelation = 'salesInvoice';

    public const KIND_NORMAL      = 'normal';
    public const KIND_REPLACEMENT = 'replacement';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_CANCELED  = 'canceled';
    public const STATUS_REPLACED  = 'replaced';

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.salesInvoice';

    /**
     * Label baris pada lookup generik (`ModelController` memanggilnya untuk model apa pun yang dicari berdasarkan id).
     */
    public static function templateLink(): string {
        return ':serial_number';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'tax_invoice_date'  => 'date:Y-m-d',
            'dpp_amount'        => 'float',
            'ppn_amount'        => 'float',
            'recorded_at'       => 'datetime',
            'status_changed_at' => 'datetime',
        ];
    }

    public function salesInvoice(): BelongsTo {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id')->withTrashed();
    }

    public function replaces(): BelongsTo {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    public function replacedBy(): HasOne {
        return $this->hasOne(self::class, 'replaces_id');
    }

    public function recordedBy(): BelongsTo {
        return $this->belongsTo(User::class, 'recorded_by_id');
    }

    public function statusChangedBy(): BelongsTo {
        return $this->belongsTo(User::class, 'status_changed_by_id');
    }
}
