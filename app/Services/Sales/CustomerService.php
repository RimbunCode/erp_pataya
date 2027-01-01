<?php

namespace App\Services\Sales;

use App\Models\Core\Branch;
use App\Models\Sales\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Uid\Ulid;

class CustomerService {
    /** Kolom dokumen yang menunjuk cabang pelanggan. */
    private const BRANCH_REFERENCES = [
        'sales_orders'         => ['customer_branch_id'],
        'sales_invoices'       => ['customer_branch_id'],
        'delivery_notes'       => ['customer_branch_id'],
        'work_orders'          => ['customer_branch_id'],
        'asset_movement_items' => ['customer_branch_id'],
        'asset_services'       => ['customer_branch_id'],
        'assets'               => ['ownership_customer_branch_id'],
    ];

    /**
     * Hapus (soft delete) cabang non-utama yang tidak lagi dikirim form; ditolak bila sudah dipakai dokumen.
     */
    public function removeMissingBranches(Customer $customer, array $branches): void {
        $removed = $customer->branches()
            ->where('is_main_branch', false)
            ->whereNotIn('branches.id', collect($branches)->pluck('id')->filter()->values()->all())
            ->orderBy('branches.id')
            // Dikunci sebelum pemeriksaan pemakaian, yang juga membaca berkunci (snapshot bisa sudah terbentuk).
            ->lockForUpdate()
            ->get();

        foreach ($removed as $branch) {
            foreach (self::BRANCH_REFERENCES as $table => $columns) {
                foreach ($columns as $column) {
                    if (DB::table($table)->where($column, $branch->id)->sharedLock()->value($column) !== null) {
                        throw ValidationException::withMessages([
                            'branches' => __('sales/customer.errors.branch_in_use', ['branch' => $branch->name]),
                        ]);
                    }
                }
            }
            $branch->delete();
        }
    }

    public function storeBranches(Customer $customer, array $branches) {
        $mainBranch = $customer->branches()->where('is_main_branch', true)->first();
        $branches   = [
            [
                'id'                  => $mainBranch?->id,
                'code'                => str_replace(' ', '-', $customer->name),
                'name'                => $customer->name,
                'is_main_branch'      => true,
                'shipping_country_id' => $customer->country_id,
                'shipping_street'     => $customer->street,
                'shipping_city'       => $customer->city,
                'shipping_state'      => $customer->province,
                'shipping_zip_code'   => $customer->zip_code,
                'billing_address'     => 'same_shipping',
            ],
            ...$branches,
        ];
        $branchIds = collect($branches)
            ->pluck('id')
            ->filter(fn ($id) => Ulid::isValid((string) $id))
            ->values()
            ->all();
        // Hanya cabang milik pelanggan ini yang bisa diubah; id lain (cabang pelanggan lain atau cabang perusahaan)
        // dianggap tidak ada dan baris itu tidak mengubah apa pun.
        $existingBranches = $customer->branches()
            ->whereIn('branches.id', $branchIds)
            ->get()
            ->keyBy('id');
        foreach ($branches as $branch) {
            $branch['branchable_type'] = Customer::class;
            $branch['branchable_id']   = $customer->id;
            if (isset($branch['shipping_country'])) {
                $branch['shipping_country_id'] = $branch['shipping_country']['code'];
            }
            switch ($branch['billing_address']) {
                case 'separate':
                    if (isset($branch['billing_country'])) {
                        $branch['billing_country_id'] = $branch['billing_country']['code'];
                    }
                    break;
                default:
                    $branch['billing_country_id'] = null;
                    $branch['billing_street']     = null;
                    $branch['billing_city']       = null;
                    $branch['billing_state']      = null;
                    $branch['billing_zip_code']   = null;
                    break;
            }
            if (isset($branch['id']) && Ulid::isValid($branch['id'])) {
                $existingBranches->get($branch['id'])?->update($branch);
            } elseif (! isset($branch['id']) || $branch['id'] === '' || ! Ulid::isValid((string) $branch['id'])) {
                Branch::create($branch);
            }
        }
    }
}
