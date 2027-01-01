<?php

namespace App\Models\Finances;

use App\Models\Core\Currency;
use App\Models\Model;
use App\Services\Finances\PaymentEntryService;
use App\Traits\DataTable;
use App\Traits\LimitsFinanceBranch;
use App\Traits\Submitable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaymentEntry extends Model {
    use DataTable, HasUlids, LimitsFinanceBranch, SoftDeletes, Submitable;

    public static string $service              = PaymentEntryService::class;
    public string $formComponent               = 'Finances/PaymentEntries/Form';
    protected static string $defaultFormatCode = 'PaymentEntry-@[iiii]/@[yy]';
    protected $casts                           = [
        'date'                     => 'datetime',
        'paid_amount'              => 'float',
        'transfer_received_amount' => 'float',
        'base_paid_amount'         => 'float',
        'exchange_rate'            => 'float',
        'allocation_lines'         => 'array',
    ];
    protected $guarded = ['id'];

    protected static function booted(): void {
        // Nilai dalam mata uang dasar, dipakai total panel pembayaran di faktur (W10A-9).
        static::saving(function (PaymentEntry $entry): void {
            if ($entry->isDirty(['paid_amount', 'exchange_rate'])) {
                $entry->base_paid_amount = round((float) $entry->paid_amount * ((float) $entry->exchange_rate ?: 1.0), 2);
            }
        });
    }

    public static function templateLink() {
        return ':code';
    }

    /**
     * `override_exchange_rate`: menyimpan kurs yang berbeda dari kurs master, dengan alasan (Finance Fase 4, Task 10;
     * Requirement 3.5 dan 11.2). Diperiksa `PaymentEntryRequest`; pelakunya dicatat `PaymentEntryService` dan wajib ada
     * saat diajukan maupun disetujui selagi sakelar pelunasan nyala (`PaymentRateOverride`).
     */
    protected static function extraPermissions(): array {
        return ['override_exchange_rate'];
    }

    /**
     * Baris alokasi draft, alasan override kurs, dan pelakunya milik pembayaran asal; tidak boleh terbawa ke revisi
     * hasil amend (Finance Fase 4, Task 10; keputusan 5 Desember 2026, P1).
     *
     * @return array<int, string>
     */
    protected function amendExcludedColumns(): array {
        return ['allocation_lines', 'exchange_rate_override_reason', 'exchange_rate_override_by_id'];
    }

    protected static function loadRelationsOnShow() {
        return [
            'paymentMethod',
            'currency',
            'partyable',
            'paymentable',
            'paymentable.paymentSchedules',
            'paymentable.paymentSchedules.paymentMethod',
            'accountPaidTo',
            'accountPaidFrom',
        ];
    }

    /**
     * Akun asal dan tujuan dimuat dengan satu query akun, bukan dua query identik (yang ditandai detektor N+1 sebagai
     * `PaymentEntry->Account`). Akun terhapus lunak tetap dimuat bila `$withTrashed`, sama seperti relasinya.
     *
     * @param  array<int|string, mixed>  $toLoad
     * @return array<int|string, mixed>
     */
    protected function preloadRelationsInBatch(array $toLoad, bool $withTrashed): array {
        $columns = ['accountPaidTo' => 'account_paid_to_id', 'accountPaidFrom' => 'account_paid_from_id'];
        $present = array_filter($columns, fn (string $column, string $name) => \in_array($name, $toLoad, true), ARRAY_FILTER_USE_BOTH);

        // Model hasil select sebagian (kolom FK tidak ikut) jatuh ke load() biasa, bukan relasi null diam-diam.
        $attributes = $this->getAttributes();
        $complete   = \count(array_filter($columns, fn (string $column) => array_key_exists($column, $attributes))) === \count($columns);

        if (\count($present) < \count($columns) || ! $complete) {
            return $toLoad;
        }

        $ids      = array_values(array_unique(array_filter(array_map(fn (string $column) => $this->{$column}, $present))));
        $accounts = $ids === []
            ? collect()
            : Account::query()->when($withTrashed, fn ($query) => $query->withTrashed())->whereIn('id', $ids)->get()->keyBy('id');

        foreach ($present as $name => $column) {
            $this->setRelation($name, $accounts->get($this->{$column}));
        }

        return array_filter($toLoad, fn ($relation) => ! \is_string($relation) || ! isset($columns[$relation]));
    }

    protected array $configColumns = [
        'code' => [
            'order'  => 0,
            'show'   => true,
            'isLink' => true,

        ],
        'date' => [
            'order' => 1,
            'show'  => true,
        ],
        'payment_type' => [
            'valueTrans' => 'finances.paymentEntry.columns.payment_type.options',
        ],
        'party_type' => [
            'valueTrans' => 'finances.paymentEntry.columns.party_type.options',
        ],
        'paymentMethod' => [
            'order'     => 2,
            'show'      => true,
            'groupable' => true,
        ],
        'paymentable' => [
            'order' => 3,
            'show'  => true,
        ],
        'partyable' => [
            'order' => 4,
            'show'  => true,
        ],
        'paid_amount' => [
            'order' => 5,
            'show'  => true,
        ],
        'status' => [
            'order' => 6,
            'show'  => true,
        ],
        'accountPaidTo',
        'accountPaidFrom',
        'base_currency_code' => [
            'hidden' => true,
        ],
        'exchange_rate_id'     => ['ignore' => true],
        'exchange_rate_type'   => ['ignore' => true],
        'exchange_rate_date'   => ['ignore' => true],
        'exchange_rate_source' => ['ignore' => true],
        // Isian form alokasi (Task 10): bukan kolom daftar.
        'allocation_lines'              => ['ignore' => true],
        'exchange_rate_override_reason' => ['ignore' => true],
        'exchange_rate_override_by_id'  => ['ignore' => true],
        'base_paid_amount'              => [
            'hidden' => true,
        ],
    ];
    public string $translateKey = 'finances.paymentEntry';

    public static function relationPanel(): array {
        return [
            'title'   => 'finances.paymentEntry.panel.title',
            'columns' => [
                ['key' => 'code', 'label' => 'finances.paymentEntry.panel.code', 'align' => 'left'],
                ['key' => 'payment_method', 'label' => 'finances.paymentEntry.panel.method', 'align' => 'left'],
                ['key' => 'total', 'label' => 'finances.paymentEntry.panel.total', 'align' => 'right', 'format' => 'currency', 'aggregate' => 'sum', 'aggregate_key' => 'total_base'],
            ],
            'eager' => ['paymentMethod'],
        ];
    }

    public function relationPanelRow(): array {
        return [
            'code'           => $this->code,
            'payment_method' => $this->paymentMethod?->name,
            'total'          => $this->paid_amount,
            'total_base'     => $this->base_paid_amount,
        ];
    }

    public function paymentMethod() {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function currency() {
        return $this->belongsTo(Currency::class);
    }

    public function partyable() {
        return $this->morphTo('partyable');
    }

    public function paymentable() {
        return $this->morphTo('paymentable');
    }

    public function accountPaidTo() {
        return $this->belongsTo(Account::class, 'account_paid_to_id');
    }

    public function accountPaidFrom() {
        return $this->belongsTo(Account::class, 'account_paid_from_id');
    }
}
