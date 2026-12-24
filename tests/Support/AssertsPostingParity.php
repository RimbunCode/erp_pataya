<?php

namespace Tests\Support;

use App\Models\Finances\Account;
use App\Models\Finances\Journal;
use App\Models\Finances\PostingParityLog;
use App\Models\Finances\PostingProfile;
use App\Services\Finances\Posting\PostingProfileService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Pembantu parity test end-to-end Finance Fase 2 (Task 7.3, 8.4; P-1; diperbarui Task 14.1): dokumen diproses lewat
 * listener/service sungguhan lewat engine (satu-satunya jalur; mode `off`/`shadow` dihapus, Q-P2-23), lalu tanda tangan
 * jurnalnya (purpose, tanggal, akun, debit, kredit) dikunci terhadap nilai karakterisasi Fase 0. Dipakai bersama
 * `BuildsFinanceFixtures` (`setUpFinanceFixtures()` harus memuat `PostingProfile` dan `PostingParityLog`).
 */
trait AssertsPostingParity {
    /**
     * Label tunggal pada peta `$signaturesByMode`. Nilainya historis (`on`): mode `off`/`shadow` sudah dihapus
     * (Q-P2-23, 2026-11-22) sehingga hanya ada satu jalur, jalur engine.
     */
    private const ENGINE_LABEL = 'on';

    /**
     * `ParityComparator` berkelas `final` (tidak bisa di-mock): paksa kegagalan nyata pada insert `posting_parity_logs`.
     * Insert ke-N melempar `$errors[N-1]`; insert setelah daftar habis berjalan normal.
     *
     * @param  list<\Throwable>  $errors
     */
    protected function failParityLogInserts(array $errors): void {
        DB::listen(function ($query) use (&$errors): void {
            if ($errors !== [] && str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'posting_parity_logs')) {
                throw array_shift($errors);
            }
        });
    }

    /**
     * Profil aktif sejak 2020: peran => akun default, supaya hasil engine memakai akun fixture yang sama
     * dengan jalur lama.
     *
     * @param  array<string, Account>  $roleAccounts
     */
    protected function activateParityProfile(array $roleAccounts): PostingProfile {
        $profiles = app(PostingProfileService::class);

        $accounts = array_map(fn (Account $account): string => (string) $account->id, $roleAccounts);
        // Aktivasi menuntut barang non-stok tidak memakai akun barang diterima.
        $rules = isset($accounts['expense'], $accounts['stock_received_but_not_billed'])
            ? [['role' => 'expense', 'account_id' => $this->makeAccount('1110', 'Aset Tetap', 'asset')->id, 'is_stock_item' => false]]
            : [];

        return $profiles->activate($profiles->createDraft('Profil parity', '2020-01-01', null, $accounts, $rules));
    }

    /**
     * Tanda tangan jurnal dokumen sumber: per purpose, tanggal (hari) dan baris (akun, debit, kredit) terurut.
     *
     * @return array<string, array{date: string, lines: list<array{0: string, 1: float, 2: float}>}>
     */
    protected function journalSignature(Model $source): array {
        $prefix   = $source->getMorphClass() . ':' . $source->getKey() . ':';
        $accounts = Account::query()->withoutGlobalScopes()->pluck('account_number', 'id');
        $result   = [];

        $journals = Journal::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->get();

        foreach ($journals as $journal) {
            $purpose = str_starts_with((string) $journal->posting_key, $prefix) ? substr((string) $journal->posting_key, \strlen($prefix)) : (string) $journal->posting_key;

            $lines = [];
            foreach ($journal->lines as $line) {
                $lines[] = [(string) $accounts[$line->account_id], round((float) $line->debit, 4), round((float) $line->credit, 4)];
            }
            usort($lines, fn (array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);

            $result[$purpose] = ['date' => $journal->transaction_date->toDateString(), 'lines' => $lines];
        }

        ksort($result);

        return $result;
    }

    /**
     * Status parity log (riwayat mode `shadow`) untuk sebuah dokumen sumber (satu catatan), atau null bila tidak ada. Engine tidak lagi menulis catatan baru, jadi hasil normalnya null.
     */
    protected function parityLogStatus(Model $source): ?string {
        $logs = PostingParityLog::query()->where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())->get();
        $this->assertLessThanOrEqual(1, $logs->count(), 'Satu catatan parity per dokumen.');

        return $logs->first()?->status;
    }

    /**
     * Pastikan skenario hanya diproses lewat engine (satu-satunya jalur) dan tanda
     * tangan jurnalnya tidak kosong (kecuali `$allowEmpty`). Nilai tanda tangan itu sendiri dikunci eksplisit oleh
     * pemanggil terhadap hasil karakterisasi Fase 0 (bukti parity 100%, exit criteria 14.3).
     *
     * @param  array<string, array<string, mixed>>  $signaturesByMode  mode => tanda tangan
     */
    protected function assertSignaturesIdentical(string $scenario, array $signaturesByMode, bool $allowEmpty = false): void {
        $this->assertSame([self::ENGINE_LABEL], array_keys($signaturesByMode), $scenario);

        if (! $allowEmpty) {
            $this->assertNotEmpty($signaturesByMode[self::ENGINE_LABEL], "{$scenario}: engine harus menulis jurnal.");
        }
    }
}
