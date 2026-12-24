<?php

namespace App\Http\Requests\Finances;

use App\Http\Requests\Finances\Rules\AllocationRowRules;
use App\Services\Finances\Settlement\AllocationInput;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Baris alokasi untuk memakai uang muka atau kredit retur (Finance Fase 4, Task 10). Hanya id faktur dan jumlah yang
 * diambil dari klien; jenis dokumennya ditentukan server. Izin dan cabang diperiksa `PaymentAllocationController`.
 */
class AllocationActionRequest extends FormRequest {
    public function authorize(): bool {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array {
        return [...parent::attributes(), ...AllocationRowRules::attributes()];
    }

    /** @return array<string, mixed> */
    public function rules(): array {
        return [
            ...AllocationRowRules::make(['required']),
            // Alasan memakai kurs tersirat di luar toleransi; hanya dibaca pemakaian uang muka.
            'allocations.*.override_reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return list<string> id faktur tujuan, urut baris */
    public function targetIds(): array {
        return array_values(array_map(fn (array $row): string => (string) $row['id'], $this->validated('allocations')));
    }

    /**
     * @param  class-string  $class  jenis faktur tujuan
     * @return list<AllocationInput> urutan sama dengan input, sehingga kunci galat `allocations.{indeks}` cocok
     */
    public function inputs(string $class): array {
        return array_values(array_map(fn (array $row): AllocationInput => new AllocationInput(
            $class,
            $row['id'],
            $row['amount'],
            $row['payment_amount'] ?? null,
            $row['override_reason'] ?? null,
        ), $this->validated('allocations')));
    }
}
