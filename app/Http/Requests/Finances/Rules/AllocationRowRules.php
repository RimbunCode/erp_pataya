<?php

namespace App\Http\Requests\Finances\Rules;

/**
 * Format baris alokasi dari klien (Finance Fase 4, Task 10): `allocations[] = {id, amount, payment_amount?}`. Dipakai
 * draft Payment Entry, pratinjau, dan aksi alokasi uang muka/kredit. Aturan alokasinya sendiri diperiksa service.
 */
final class AllocationRowRules {
    public const MAX_ROWS = 200;
    private const AMOUNT  = ['numeric', 'gt:0', 'lt:10000000000000000', 'decimal:0,4'];

    /**
     * @param  list<mixed>  $listRules  aturan pada daftarnya (mis. `required`, `nullable`)
     * @param  list<mixed>  $idRules  aturan tambahan pada id dokumen
     * @return array<string, list<mixed>>
     */
    public static function make(array $listRules = ['nullable'], array $idRules = []): array {
        return [
            'allocations'                  => [...$listRules, 'array', 'max:' . self::MAX_ROWS],
            'allocations.*'                => ['array'],
            'allocations.*.id'             => ['required', 'string', 'max:26', 'distinct', ...$idRules],
            'allocations.*.amount'         => ['required', ...self::AMOUNT],
            'allocations.*.payment_amount' => ['nullable', ...self::AMOUNT],
        ];
    }

    /**
     * Nama isian untuk pesan validasi (T-ALLOC-3/4), bukan `allocations.0.amount`.
     *
     * @return array<string, string>
     */
    public static function attributes(): array {
        return [
            'allocations.*.amount'         => __('finances/paymentAllocation.columns.allocated_amount'),
            'allocations.*.payment_amount' => __('finances/paymentAllocation.columns.payment_amount'),
        ];
    }
}
