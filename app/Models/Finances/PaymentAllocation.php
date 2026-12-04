<?php

namespace App\Models\Finances;

use App\Exceptions\Finances\ImmutableAllocationException;
use App\Models\Model;
use App\Services\Finances\Settlement\FinanceBranchAccess;
use App\Traits\DataTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Alokasi pembayaran (Finance Fase 4, Requirement 5.1): sebagian pembayaran yang dipakai melunasi satu dokumen.
 * Catatan pencocokan, bukan sumber uang; sumber uang tetap jurnal.
 *
 * Nota kredit tidak punya Payment Entry (`payment_entry_id` kosong); dokumen returnya pada `source_type`/`source_id`
 * (Requirement 6.2, K-4).
 *
 * Seluruh kolom dijaga dari mass assignment: hanya `PaymentAllocationService` yang menulis (`forceCreate`/`forceFill`)
 * setelah validasi. Alokasi tidak diubah atau dihapus (Requirement 5.7); perubahan yang diterima hanya `active` menjadi
 * `reversed` beserta `reversed_at`, dan satu kali pengisian `journal_id` yang masih kosong pada alokasi aktif (jurnal
 * baru ada sesudah alokasi disimpan; Task 7).
 *
 * `allocated_at`/`reversed_at` adalah hari kalender perusahaan (keputusan K2): alokasi aktif pada `asOf` bila
 * `allocated_at <= asOf` dan (`reversed_at` null atau `reversed_at > asOf`).
 *
 * JANGAN menambah relasi `hasMany`/`morphMany` ke model ini pada Payment Entry atau invoice tanpa mengecualikannya dari
 * `Submitable::amend()`: amend menyalin seluruh relasi itu, sehingga draft hasil amend akan membawa alokasi aktif.
 */
class PaymentAllocation extends Model {
    use DataTable, HasUlids;

    public const KIND_INVOICE             = 'invoice';
    public const KIND_CREDIT_NOTE         = 'credit_note';
    public const KIND_ADVANCE_APPLICATION = 'advance_application';

    /** @var list<string> */
    public const KINDS = [self::KIND_INVOICE, self::KIND_CREDIT_NOTE, self::KIND_ADVANCE_APPLICATION];

    public const STATUS_ACTIVE   = 'active';
    public const STATUS_REVERSED = 'reversed';

    /** Kolom yang boleh berubah, dan hanya pada transisi `active` menjadi `reversed`. */
    private const REVERSAL_COLUMNS = ['status', 'reversed_at', 'updated_at'];

    /** Kolom yang boleh berubah saat jurnal alokasi aktif dicatat, sekali, selagi `journal_id` masih kosong. */
    private const JOURNAL_LINK_COLUMNS = ['journal_id', 'updated_at'];

    /** @var list<string> */
    protected $guarded = ['*'];

    public string $translateKey = 'finances.paymentAllocation';
    protected $casts            = [
        'allocated_amount'     => 'decimal:4',
        'payment_amount'       => 'decimal:4',
        'invoice_rate'         => 'decimal:8',
        'payment_rate'         => 'decimal:8',
        'base_at_invoice_rate' => 'decimal:4',
        'base_at_payment_rate' => 'decimal:4',
        'realized_fx'          => 'decimal:4',
        // Cast hanya untuk MEMBACA; penulisan dinormalkan `Y-m-d` oleh mutator agar sama di SQLite dan MySQL.
        'allocated_at' => 'date:Y-m-d',
        'reversed_at'  => 'date:Y-m-d',
        'legacy'       => 'boolean',
    ];

    /**
     * Requirement 12.3: hanya `select` dan `read`; alokasi tidak dibuat atau diubah lewat UI generik.
     *
     * @return string[]
     */
    protected static function permissions() {
        return [
            'select',
            'read',
        ];
    }

    /** Lookup generik (`ModelController`) wajib memeriksa izin `select`: alokasi memuat nilai pembayaran. */
    public static function lookupRequiresSelectPermission(): bool {
        return true;
    }

    protected $configColumns = [
        'paymentEntry' => [
            'order' => 0,
            'show'  => true,
        ],
        'allocatable' => [
            'order' => 1,
            'show'  => true,
        ],
        'source' => [
            'order' => 9,
        ],
        'kind' => [
            'order'      => 2,
            'show'       => true,
            'valueTrans' => 'finances.paymentAllocation.columns.kind.options',
            'groupable'  => true,
        ],
        'allocated_amount' => [
            'order' => 3,
            'type'  => 'numeric',
            'show'  => true,
        ],
        'payment_amount' => [
            'order' => 4,
            'type'  => 'numeric',
            'show'  => true,
        ],
        'realized_fx' => [
            'order' => 5,
            'type'  => 'numeric',
            'show'  => true,
        ],
        'status' => [
            'order'      => 6,
            'show'       => true,
            'valueTrans' => 'finances.paymentAllocation.columns.status.options',
            'groupable'  => true,
        ],
        'allocated_at' => [
            'order' => 7,
            'show'  => true,
        ],
        'reversed_at' => [
            'order' => 8,
        ],
    ];

    public static function templateLink() {
        return ':allocated_at :allocated_amount';
    }

    protected static function booted(): void {
        // Setiap daftar alokasi, termasuk lookup dan DataTable generik, dibatasi per cabang (Finance Fase 4, Task 10;
        // M-5 dan UI-1). Service yang membaca untuk menulis memakai `withoutGlobalScopes()`.
        static::addGlobalScope('financeBranch', fn (Builder $query) => app(FinanceBranchAccess::class)->scopeAllocations($query));

        static::updating(function (self $allocation): void {
            $isReversal = $allocation->getOriginal('status') === self::STATUS_ACTIVE
                && $allocation->getAttribute('status') === self::STATUS_REVERSED
                && $allocation->getAttributes()['reversed_at'] !== null
                && array_diff(array_keys($allocation->getDirty()), self::REVERSAL_COLUMNS) === [];

            $isJournalLink = $allocation->getOriginal('status') === self::STATUS_ACTIVE
                && $allocation->getOriginal('journal_id') === null
                && $allocation->getAttribute('journal_id') !== null
                && array_diff(array_keys($allocation->getDirty()), self::JOURNAL_LINK_COLUMNS) === [];

            if (! $isReversal && ! $isJournalLink) {
                throw ImmutableAllocationException::update();
            }
        });

        static::deleting(function (self $allocation): void {
            throw ImmutableAllocationException::delete();
        });
    }

    public function setAllocatedAtAttribute(mixed $value): void {
        $this->attributes['allocated_at'] = self::dateOnly($value);
    }

    public function setReversedAtAttribute(mixed $value): void {
        $this->attributes['reversed_at'] = self::dateOnly($value);
    }

    private static function dateOnly(mixed $value): mixed {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return \is_string($value) ? substr($value, 0, 10) : $value;
    }

    public function canDelete() {
        return false;
    }

    public function paymentEntry(): BelongsTo {
        return $this->belongsTo(PaymentEntry::class);
    }

    public function allocatable(): MorphTo {
        return $this->morphTo('allocatable');
    }

    /** Dokumen retur sumber nota kredit; kosong pada alokasi yang punya Payment Entry. */
    public function source(): MorphTo {
        return $this->morphTo('source');
    }

    public function journal(): BelongsTo {
        return $this->belongsTo(Journal::class);
    }
}
