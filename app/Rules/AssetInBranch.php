<?php

namespace App\Rules;

use App\Models\Asset\Asset;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Aset yang dipilih di baris dokumen harus terlihat di cabang aktif (pengguna cabang utama tidak dibatasi), sama dengan
 * daftar pilihannya. Aset yang sudah tersimpan di dokumen itu tetap diterima walau sesudahnya pindah cabang. Persetujuan
 * tidak memeriksa cabang aset lagi, jadi penjagaannya di sini.
 */
class AssetInBranch implements ValidationRule {
    /** @param  array<array-key, ?string>  $storedIds  aset yang sudah ada di dokumen ini */
    public function __construct(private readonly array $storedIds = []) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void {
        // Bentuk selain teks ditolak `ExistsExcludingTrashed`.
        if (\is_string($value) && ! $this->allows($value)) {
            $fail('sales/offSource.asset_not_in_active_branch')->translate();
        }
    }

    public function allows(string $assetId): bool {
        return \in_array($assetId, $this->storedIds, true) || Asset::query()->whereKey($assetId)->exists();
    }
}
