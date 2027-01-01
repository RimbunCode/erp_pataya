<?php

namespace App\Http\Requests\Rules;

use App\Models\Sales\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Cabang pelanggan harus milik pelanggannya (W5A-18). Cabang nonaktif hanya ditolak sebagai pilihan baru: cabang yang sudah
 * tersimpan pada dokumen ini, faktur yang diretur, atau pesanan sumbernya tetap boleh dipakai.
 */
final class CustomerBranchRules {
    /**
     * @param  array<string, array<int, mixed>>  $sources  tabel => id dokumen yang cabang tersimpannya tetap boleh dipakai
     * @return list<Exists>
     */
    public static function make(mixed $customerId, mixed $branchId, array $sources): array {
        if (! \is_string($customerId) || $customerId === '') {
            return [];
        }

        $rule = Rule::exists('branches', 'id')->where('branchable_type', Customer::class)->where('branchable_id', $customerId);

        return [self::isStored($branchId, $sources) ? $rule : $rule->where('is_disabled', 0)];
    }

    /**
     * Dokumen internal (tanpa pelanggan): tujuannya cabang perusahaan yang aktif (K-b5), dengan pengecualian tersimpan yang sama.
     *
     * @param  array<string, array<int, mixed>>  $sources
     * @return list<Exists>
     */
    public static function company(mixed $branchId, array $sources): array {
        $rule = Rule::exists('branches', 'id')->whereNull('branchable_type');

        return [self::isStored($branchId, $sources) ? $rule : $rule->where('is_disabled', 0)];
    }

    /**
     * @param  array<string, array<int, mixed>>  $sources
     */
    private static function isStored(mixed $branchId, array $sources): bool {
        if (! \is_string($branchId)) {
            return false;
        }

        foreach ($sources as $table => $ids) {
            $ids = array_filter($ids, is_string(...));
            if ($ids !== [] && DB::table($table)->whereIn('id', $ids)->where('customer_branch_id', $branchId)->exists()) {
                return true;
            }
        }

        return false;
    }
}
