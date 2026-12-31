<?php

namespace App\Models\Finances;

use App\Casts\Json;
use App\Enums\FormStatus;
use App\Models\Model;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Sales\SalesOrder;
use App\Services\Core\Lookup\LookupParentScope;
use App\Services\Core\PermissionChecker;
use App\Services\Finances\Settlement\FinancePermission;
use App\Services\Report\ReportAccess;
use App\Traits\DataTable;
use App\Traits\GuardsGenericLookup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class PaymentSchedule extends Model {
    use DataTable, GuardsGenericLookup, HasUlids, SoftDeletes;

    /**
     * Jenis dokumen induk jadwal (`referenceTo`). Pada endpoint lookup umum jadwal hanya keluar bagi jenis induk yang
     * izin `select`-nya dimiliki pengguna, dan hanya untuk induk yang lolos batas cabang (`LookupParentScope`).
     *
     * @var list<class-string>
     */
    private const PARENT_TYPES = [SalesInvoice::class, PurchaseInvoice::class, SalesOrder::class, PurchaseOrder::class];

    protected $withs = [
        'referenceTo',
    ];

    /**
     * Jadwal tidak punya satu induk tetap, jadi izin lookup-nya cukup `select` atas salah satu jenis induk
     * (`LookupGuard::allows`).
     *
     * @return list<class-string>
     */
    public static function lookupPermissionModels(): array {
        return self::PARENT_TYPES;
    }

    /**
     * Izin `select` "hanya data sendiri" tidak dihitung, kecuali saat menyalin termin satu pesanan (lookup disaring
     * `payment_scheduleable_id`): untuk SO/PO buatannya sendiri (`constrainLookupParent`).
     */
    public static function lookupRejectsOnlyCreator(): bool {
        return ! \is_string(request()->input('filters.payment_scheduleable_id'));
    }

    /**
     * Dipanggil `LookupGuard::constrain()` sesudah izin lolos: hanya jadwal milik jenis induk yang boleh dibaca pengguna,
     * dan bagi pengguna berbatas cabang hanya yang induknya lolos aturan cabang.
     *
     * @param  Builder<PaymentSchedule>  $query
     */
    public static function constrainLookupParent(Builder $query): void {
        $checker = PermissionChecker::forUser(request());
        $types   = \array_values(\array_filter(self::PARENT_TYPES, fn (string $type): bool => ReportAccess::allows($checker, $type)));
        $ownOnly = self::lookupRejectsOnlyCreator() ? [] : \array_values(\array_filter(
            [SalesOrder::class, PurchaseOrder::class],
            fn (string $type): bool => FinancePermission::onlyCreator($type, 'select') === true,
        ));
        if ($types === [] && $ownOnly === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $column     = $query->getModel()->getTable() . '.payment_scheduleable_type';
        $restricted = LookupParentScope::isRestricted();
        $query->where(function (Builder $visible) use ($types, $ownOnly, $column, $restricted): void {
            foreach ($types as $type) {
                if ($restricted) {
                    $visible->orWhereHasMorph('referenceTo', [$type], fn (Builder $parent) => LookupParentScope::constrainParent($parent));
                } else {
                    $visible->orWhere($column, $type);
                }
            }
            foreach ($ownOnly as $type) {
                $visible->orWhereHasMorph('referenceTo', [$type], function (Builder $parent) use ($restricted): void {
                    $parent->where($parent->getModel()->getTable() . '.created_by_id', Auth::id());
                    if ($restricted) {
                        LookupParentScope::constrainParent($parent);
                    }
                });
            }
        });
    }

    protected static function loadRelationsOnShow() {
        return [
            'referenceTo',
            'paymentMethod',
        ];
    }

    public static function templateLink() {
        return ':referenceTo';
    }

    protected array $configColumns = [
        'referenceTo' => [
            'order'              => 0,
            'show'               => true,
            'disabledNavigation' => true,
            'isLink'             => true,
        ],
        // `linkable`: form Payment Entry membaca kolom ini dari lookup `model` (jalur "Referensi ke").
        'due_date' => [
            'order'    => 1,
            'show'     => true,
            'linkable' => true,
        ],
        'payment_amount' => [
            'order'    => 2,
            'show'     => true,
            'linkable' => true,
        ],
        'paid_amount' => [
            'hidden'   => true,
            'linkable' => true,
        ],
        'outstanding_amount' => [
            'order'    => 3,
            'show'     => true,
            'linkable' => true,
        ],
        'credited_amount' => [
            'type'     => 'currency',
            'hidden'   => true,
            'linkable' => true,
        ],
        'status' => [
            'type'       => 'string',
            'order'      => 4,
            'show'       => true,
            'valueTrans' => 'status',
            'dependsOn'  => ['outstanding_amount', 'paid_amount', 'credited_amount'],
            // Accessor turunan (bukan kolom DB) -- default groupable `status` tak berlaku.
            'groupable' => false,
        ],
        'paymentMethod',
        // `linkable`: form faktur menyalin termin pesanan yang dipilih (QA W11C-14).
        'invoice_portion' => ['linkable' => true],
        'description'     => ['linkable' => true],
        'discount_type'   => ['linkable' => true],
        'discount'        => ['linkable' => true],
        'discount_date'   => ['linkable' => true],
    ];
    protected $appends          = ['status'];
    public string $translateKey = 'finances.paymentSchedule';
    protected $casts            = [
        'for_internal'       => 'boolean',
        'due_date'           => 'datetime',
        'payment_date'       => 'datetime',
        'submitted_at'       => 'datetime',
        'discount_date'      => 'datetime',
        'logs'               => Json::class,
        'invoice_portion'    => 'float',
        'payment_amount'     => 'float',
        'paid_amount'        => 'float',
        'outstanding_amount' => 'float',
        'credited_amount'    => 'float',
        'discount'           => 'float',
    ];
    protected $guarded = ['id'];

    public function status(): Attribute {
        return new Attribute(
            get: function () {
                if ($this->outstanding_amount <= 0) {
                    return FormStatus::COMPLETED;
                } elseif ($this->paid_amount > 0 || $this->credited_amount > 0) {
                    return FormStatus::PARTIALLY_PAID;
                } else {
                    return FormStatus::TO_BILL;
                }
            },
        );
    }

    public function paymentMethod() {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * Nama relasi harus sama dengan nama method: `MorphTo` memasang hasil eager load di bawah nama ini, dan `refresh()`
     * memuat ulang setiap relasi yang terpasang lewat nama itu. Kolomnya tetap `payment_scheduleable_type`/`_id`.
     */
    public function referenceTo() {
        return $this->morphTo('referenceTo', 'payment_scheduleable_type', 'payment_scheduleable_id');
    }

    /**
     * Rincian default pembayaran dari jadwal: `amount` = total sisa (`outstanding_amount`) jadwal yang sudah jatuh
     * tempo (jadwal pertama selalu ikut); jadwal yang sudah lunas dilewati. Pemanggil membatasinya dengan sisa
     * tagihan dokumen.
     *
     * @param  Collection<PaymentSchedule>  $paymentSchedules
     * @return array
     */
    public static function getDetailPayment($paymentSchedules) {
        $total = 0;
        foreach ($paymentSchedules as $idx => $paymentSchedule) {
            if (
                $paymentSchedule->outstanding_amount <= 0 ||
                ($idx > 0 && now()->lessThan($paymentSchedule->due_date))
            ) {
                continue;
            }

            $total += $paymentSchedule->outstanding_amount;
        }

        $paymentMethod = $paymentSchedules->first()->paymentMethod;

        return [
            'amount'        => $total,
            'paymentMethod' => $paymentMethod,
            'accountBank'   => $paymentMethod?->defaultAccount ?? null,
        ];
    }

    /**
     * Pembayaran, kredit retur, dan riwayatnya milik dokumen asal; salinan (amend faktur atau pesanan) mulai dari nol.
     */
    public function replicate(?array $except = null) {
        return parent::replicate([...($except ?? []), 'paid_amount', 'credited_amount', 'logs']);
    }
}
