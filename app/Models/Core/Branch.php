<?php

namespace App\Models\Core;

use App\Models\Model;
use App\Models\User\User;
use App\Traits\DataTable;
use Database\Factories\Core\BranchFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class Branch extends Model {
    /** @use HasFactory<BranchFactory> */
    use DataTable, HasFactory, HasUlids, SoftDeletes;

    protected $guarded = ['id'];
    protected $casts   = [
        'is_main_branch' => 'boolean',
        'is_disabled'    => 'boolean',
    ];
    protected $appends = [
        'title',
        'shippingAddress',
        'billingFullAddress',
    ];
    protected $with = [
        'billingCountry',
        'shippingCountry',
    ];

    public function getShippingAddressAttribute() {
        return collect([
            $this->shipping_street,
            $this->shipping_city,
            $this->shipping_state,
            $this->shipping_zip_code,
            $this->shippingCountry?->name,
        ])->filter()->implode(', ');
    }

    // Bukan `billingAddress`: aksesor itu juga menimpa kolom `billing_address` (QA W6-5).
    public function getBillingFullAddressAttribute() {
        return collect([
            $this->billing_street,
            $this->billing_city,
            $this->billing_state,
            $this->billing_zip_code,
            $this->billingCountry?->name,
        ])->filter()->implode(', ');
    }

    public function title(): Attribute {
        return new Attribute(
            get: function ($value) {
                if ($this->is_main_branch) {
                    $main = __('core/branch.main');

                    return "{$this->name} ({$main})";
                }

                return $this->name;
            },
        );
    }

    /** `is_main_branch` juga menandai alamat utama pelanggan/pemasok; "cabang utama" hanya cabang perusahaan (SEC-11). */
    public function isCompanyMainBranch(): bool {
        return $this->is_main_branch && $this->branchable_type === null && $this->branchable_id === null;
    }

    public static function boot() {
        parent::boot();
        static::addGlobalScope('country', function (Builder $builder) {
            $builder->with(['billingCountry', 'shippingCountry']);
        });

        // Cabang utama perusahaan tidak boleh dinonaktifkan (keputusan pemilik produk 13 Desember 2026, SEC-19).
        static::saving(function (Branch $branch): void {
            // Dinilai dari nilai asli dan nilai baru: cabang utama perusahaan asli juga tidak boleh berubah menjadi alamat pelanggan/pemasok.
            $wasMain = $branch->exists
                && $branch->getOriginal('is_main_branch')
                && $branch->getOriginal('branchable_type') === null
                && $branch->getOriginal('branchable_id') === null;

            if ($wasMain && ($branch->branchable_type !== null || $branch->branchable_id !== null)) {
                throw ValidationException::withMessages(['branchable_type' => __('core/branch.main_cannot_change_owner')]);
            }
            if ($branch->is_disabled && ($wasMain || $branch->isCompanyMainBranch())) {
                throw ValidationException::withMessages(['is_disabled' => __('core/branch.main_cannot_be_disabled')]);
            }
        });
    }

    public static function templateLink() {
        return ':name{:title}';
    }

    protected static function loadRelationsOnShow() {
        return ['shippingCountry', 'billingCountry'];
    }

    public string $formComponent   = 'Settings/Branches/Form';
    public string $translateKey    = 'core.branch';
    protected array $configColumns = [
        'title' => [
            'isLink'    => true,
            'show'      => true,
            'order'     => 0,
            'dependsOn' => ['name', 'is_main_branch'],
        ],
        'is_main_branch' => [
            'show'      => true,
            'order'     => 1,
            'linkable'  => true,
            'groupable' => true,
        ],
        'shippingAddress' => [
            'show'      => true,
            'order'     => 2,
            'dependsOn' => ['shipping_street', 'shipping_city', 'shipping_state', 'shipping_zip_code', 'shippingCountry.name'],
        ],
        'billingFullAddress' => [
            'show'      => true,
            'order'     => 3,
            'dependsOn' => ['billing_street', 'billing_city', 'billing_state', 'billing_zip_code', 'billingCountry.name'],
        ],
        'billingCountry',
        'shippingCountry',
        // 1 = cabang perusahaan (bukan alamat pelanggan/pemasok); dipakai kartu dashboard.
        'is_company' => [
            'type'       => 'number',
            'expression' => 'CASE WHEN branches.branchable_type IS NULL THEN 1 ELSE 0 END',
            'show'       => false,
        ],
        'branchable' => [
            'ignore' => true,
        ],
    ];

    public function billingCountry() {
        return $this->belongsTo(Country::class, 'billing_country_id', 'code');
    }

    public function shippingCountry() {
        return $this->belongsTo(Country::class, 'shipping_country_id', 'code');
    }

    public function users() {
        return $this->belongsToMany(User::class, 'user_branches', 'branch_id', 'user_id');
    }

    public function branchable() {
        return $this->morphTo();
    }
}
