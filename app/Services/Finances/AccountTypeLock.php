<?php

namespace App\Services\Finances;

use App\Models\Finances\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kunci `accounts.account_type` pada akun yang sudah dipakai (Finance Fase 4, temuan review R-4; keputusan pemilik produk
 * 3 Desember 2026). Keanggotaan akun kontrol dari kolom dokumen bergantung pada jenis akun (`ControlAccountSet`), jadi
 * mengubah jenisnya akan memindahkan saldo historis keluar atau masuk sub-ledger tanpa jejak.
 *
 * "Dipakai" = punya baris `general_ledgers`, atau tercatat pada kolom akun dokumen di bawah. Dibaca lewat `DB::table`
 * tanpa scope, jadi baris dan dokumen soft-deleted serta data contoh ikut dihitung.
 */
final class AccountTypeLock {
    /**
     * @var array<string, list<string>> tabel => kolom yang mencatat akun
     */
    private const USAGES = [
        'general_ledgers'   => ['account_id'],
        'sales_invoices'    => ['debit_account_id'],
        'purchase_invoices' => ['credit_account_id'],
        'payment_entries'   => ['account_paid_from_id', 'account_paid_to_id'],
    ];

    public function isLocked(string $accountId): bool {
        foreach (self::USAGES as $table => $columns) {
            foreach ($columns as $column) {
                if (DB::table($table)->where($column, $accountId)->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Ulangan pemeriksaan `AccountRequest` di dalam transaksi penyimpanan, karena pemakaian pertama dapat terjadi sesudah
     * validasi (temuan review R2-2). Panggil sebagai pembacaan PERTAMA transaksi itu: pada MySQL REPEATABLE READ snapshot
     * baru terbentuk pada pembacaan biasa pertama, sehingga pemeriksaan sesudah kunci melihat pemakaian yang sudah disimpan.
     *
     * Celah hanya tertutup terhadap penulis yang ikut mengunci baris akun. `JournalService::post` menguncinya
     * (`lockForUpdate`). Penyimpanan dokumen tidak mengunci secara eksplisit; di InnoDB pemeriksaan foreign key ke
     * `accounts` memberi kunci baca pada baris itu (belum diverifikasi di server MySQL). Terhadap penulis yang tidak
     * mengunci sama sekali, ini hanya mempersempit celah. SQLite tidak punya kunci baris.
     *
     * @param  array<string, mixed>  $data  input tervalidasi; tanpa `account_type` tidak ada yang diperiksa
     *
     * @throws ValidationException
     */
    public function assertAllowedUnderLock(Account $account, array $data): void {
        $parentId = $data['parent_account']['id'] ?? null;
        if (! \array_key_exists('account_type', $data) && empty($data['is_group']) && $parentId === null) {
            return;
        }

        $locked = Account::query()->withoutGlobalScopes()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();

        // Paling dulu: semua bacaannya berkunci sampai pemeriksaan jurnal, sebelum bacaan biasa membentuk snapshot.
        if ($this->rejectsParent($locked, $parentId, lock: true)) {
            throw ValidationException::withMessages(['parent_account.id' => __('finances/account.errors.root_type_locked')]);
        }
        if (\array_key_exists('account_type', $data) && $this->rejects($locked, $data['account_type'])) {
            throw ValidationException::withMessages(['account_type' => __('finances/account.errors.account_type_locked')]);
        }
        if ($this->rejectsGroup($locked, $data['is_group'] ?? null)) {
            throw ValidationException::withMessages(['is_group' => __('finances/account.errors.group_locked')]);
        }
    }

    /**
     * True bila akun hendak dipindah ke induk berjenis akar lain padahal akun itu atau salah satu turunannya sudah punya
     * jurnal (`general_ledgers`, termasuk soft-deleted): laporan periode lama tidak boleh berubah.
     */
    public function rejectsParent(Account $account, mixed $parentId, bool $lock = false): bool {
        if (! \is_string($parentId) || $parentId === '' || $parentId === $account->parent_id) {
            return false;
        }

        $query  = fn () => Account::query()->withoutGlobalScopes()->when($lock, fn ($q) => $q->lockForUpdate());
        $parent = $query()->whereKey($parentId)->first(['id', 'root_type']);
        if ($parent === null || $parent->root_type === $account->root_type) {
            return false;
        }

        $ids   = [(string) $account->getKey()];
        $level = $ids;
        while ($level !== []) {
            $level = array_values(array_diff($query()->whereIn('parent_id', $level)->pluck('id')->all(), $ids));
            $ids   = [...$ids, ...$level];
        }

        return DB::table('general_ledgers')->whereIn('account_id', $ids)->exists();
    }

    /** True bila akun yang sudah dipakai hendak dijadikan grup (grup tidak boleh memegang jurnal). */
    public function rejectsGroup(Account $account, mixed $isGroup): bool {
        return (bool) $isGroup && ! $account->is_group && $this->isLocked((string) $account->getKey());
    }

    /**
     * True bila `$newType` (input pengguna) mengubah jenis akun yang terkunci. Null dan string kosong dianggap sama.
     */
    public function rejects(Account $account, mixed $newType): bool {
        return ($newType ?? '') !== ($account->account_type ?? '') && $this->isLocked((string) $account->getKey());
    }
}
