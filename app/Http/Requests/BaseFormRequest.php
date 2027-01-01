<?php

namespace App\Http\Requests;

use App\Http\Controllers\Controller;
use App\Models\Core\Branch;
use App\Services\Core\PrintTemplate\OwnImageGuard;
use Illuminate\Foundation\Http\FormRequest;

abstract class BaseFormRequest extends FormRequest {
    /**
     * Isian ya/tidak bernilai null dibuang, sehingga nilai bawaan atau nilai lama dipakai (kolomnya NOT NULL).
     *
     * @param  list<string>  $keys
     */
    protected function dropNullFlags(array $keys): void {
        foreach ($keys as $key) {
            if ($this->exists($key) && $this->input($key) === null) {
                $this->offsetUnset($key);
            }
        }
    }

    /**
     * Set false pada Request untuk model global yang tidak punya kolom branch
     * (mis. Country, Currency), agar `branch` dan `branch_id` tidak disisipkan.
     */
    protected bool $tagsBranch = true;

    /**
     * Status dokumen diperiksa lebih dulu (galat `status` mendahului galat isian). `buffered_assignees` disimpan sesudah
     * dokumennya, di dalam transaksi controller, jadi gambarnya diperiksa di sini. Bukan di `prepareForValidation()`:
     * banyak turunan menimpanya. `TodoService` tetap penjaga terakhir.
     */
    public function validateResolved(): void {
        $route = $this->route();
        if ($route?->getControllerClass() !== null && ($controller = $route->getController()) instanceof Controller) {
            $controller->assertDocumentStatusBeforeValidation($route->getActionMethod());
        }

        foreach ((array) $this->input('buffered_assignees') as $index => $assignee) {
            $description = \is_array($assignee) ? ($assignee['description'] ?? null) : null;
            OwnImageGuard::assert("buffered_assignees.{$index}.description", $description, $description);
        }

        parent::validateResolved();
    }

    /**
     * Get validated data from the request.
     *
     * @param  array<string>|int|string|null  $key
     * @param  mixed  $default
     */
    public function validated($key = null, $default = null): mixed {
        $data = parent::validated();

        // Auto-tag branch_id dengan branch aktif HANYA kalau Request ini sendiri
        // tidak punya rule branch/branch_id (mis. StockEntryRequest yang tidak
        // pernah minta user pilih branch secara eksplisit). Kalau Request punya
        // rule branch.id/branch_id sendiri (mis. WarehouseRequest), nilai yang
        // sudah divalidasi+dicek akses (App\Rules\UserHasBranchAccess) itu yang
        // dipakai — jangan ditimpa diam-diam oleh branch session, karena itu
        // bikin pilihan Branch di form jadi percuma (selalu balik ke branch aktif).
        // Hanya saat membuat (POST): mengubah dokumen tidak memindahkan cabangnya (Aturan Cabang).
        if ($this->tagsBranch && ! $this->isMethod('PUT') && ! $this->isMethod('PATCH') && ! array_key_exists('branch', $data) && ! array_key_exists('branch_id', $data)) {
            $branch = $this->resolveCurrentBranch();

            if ($branch) {
                $data['branch']    = $branch;
                $data['branch_id'] = $branch['id'];
            }
        }

        if ($key !== null) {
            return data_get($data, $key, $default);
        }

        return $data;
    }

    protected function resolveCurrentBranch() {
        $branchId = session('currentBranch');

        if (\is_int($branchId) || \is_string($branchId)) {
            return Branch::find($branchId)?->toArray();
        }

        return null;
    }
}
