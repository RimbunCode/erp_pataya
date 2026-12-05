<?php

namespace App\Services\Finances\Settlement;

use App\Enums\AccountRole;
use App\Models\Finances\PostingProfile;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Himpunan akun kontrol piutang/utang (Finance Fase 4, Requirement 4.5; keputusan pemilik produk 2 Desember 2026, K5,
 * diubah 3 Desember 2026). SATU-SATUNYA titik kode yang menjawab "akun mana yang menjadi akun kontrol"; dipakai bersama
 * oleh `PartyLedgerService` dan backfill party (Task 5.3).
 *
 * Isi (gabungan, semua lewat `DB::table` tanpa global scope, jadi akun soft-deleted, nonaktif, dan data contoh ikut):
 *
 * 1. akun peran `receivable`, `payable`, `customer_advance`, dan `supplier_advance` pada peta akun
 *    (`posting_profile_accounts`) dan aturan bersyarat (`posting_profile_rules`) dari SEMUA versi Posting Profile yang
 *    pernah berlaku (`active` dan `retired`; `draft` belum pernah dipakai posting, jadi tidak ikut), apa pun jenis
 *    akunnya. Akun uang muka ikut sejak Task 7 (keputusan pemilik produk 4 Desember 2026: uang muka menjadi sumber
 *    `openItems`, Requirement 7.9), sehingga saldo pihak sudah neto terhadap uang mukanya;
 * 2. akun yang tercatat pada dokumen: `sales_invoices.debit_account_id`, `purchase_invoices.credit_account_id`, dan pada
 *    `payment_entries` HANYA kolom sisi pihak menurut `payment_type`: `receive` = `account_paid_from_id`, `pay` =
 *    `account_paid_to_id` (arah mengikuti `PaymentEntryPostedAccountRecorder`; kolom sisi kas/bank dan `internal_transfer`
 *    tidak pernah ikut). Dokumen yang di-soft-delete atau dibatalkan tetap dihitung: akunnya pernah dipakai posting.
 *    Akun dari sumber ini HANYA ikut bila `account_type`-nya `receivable` atau `payable` (keputusan 3 Desember 2026):
 *    form lama mengizinkan akun kas/bank sebagai akun debit penjualan tunai dan menyalinnya ke Payment Entry. Yang
 *    dikeluarkan dilaporkan lewat `excludedDocumentAccounts()`.
 *
 * Tanpa fallback `legacyPair` berbasis `account_type`: jenis akun hanya MENYARING akun dokumen, tidak pernah menambah.
 * Akun yang hanya bertipe `receivable`/`payable` tetapi tidak pernah dipetakan profil maupun dicatat dokumen BUKAN akun
 * kontrol.
 *
 * Hasil di-memo per instance (satu operasi); jangan menyimpan instance ini lintas request/job karena profil dan
 * dokumen dapat berubah.
 */
final class ControlAccountSet {
    /** Nilai `accounts.account_type` yang dipakai `AccountSeeder`, form akun, dan `AccountRole::legacyPair()`. */
    private const DOCUMENT_ACCOUNT_TYPES = ['receivable', 'payable'];

    /**
     * @var array{ids: list<string>, excluded: list<array{account_id: string, account_number: string|null, account_name: string|null, account_type: string|null, sources: list<string>}>}|null
     */
    private ?array $memo = null;

    /**
     * @return list<string> id akun unik, terurut menaik
     */
    public function ids(): array {
        return $this->resolve()['ids'];
    }

    /**
     * Akun yang tercatat pada dokumen tetapi TIDAK menjadi akun kontrol karena jenisnya bukan `receivable`/`payable`
     * (dan tidak dipetakan Posting Profile), terurut menurut id.
     *
     * @return list<array{account_id: string, account_number: string|null, account_name: string|null, account_type: string|null, sources: list<string>}>
     */
    public function excludedDocumentAccounts(): array {
        return $this->resolve()['excluded'];
    }

    /**
     * Bagian himpunan akun kontrol milik satu sisi (Finance Fase 5, Requirement 7.4): sisi piutang untuk Customer, sisi
     * utang untuk Supplier. Isinya akun peran sisi itu pada Posting Profile, akun yang dicatat invoice sisi itu, dan akun
     * sisi pihak pada Payment Entry berpihak jenis itu. Selalu irisan dengan `ids()`; sebuah akun dapat masuk kedua
     * sisi bila memang dipakai keduanya.
     *
     * @param  class-string<Model>  $partyClass  `Customer` atau `Supplier`
     * @return list<string> terurut menaik
     *
     * @throws InvalidArgumentException untuk jenis pihak lain
     */
    public function idsForParty(string $partyClass): array {
        [$roles, $table, $column] = match ($partyClass) {
            Customer::class => [[AccountRole::Receivable, AccountRole::CustomerAdvance], 'sales_invoices', 'debit_account_id'],
            Supplier::class => [[AccountRole::Payable, AccountRole::SupplierAdvance], 'purchase_invoices', 'credit_account_id'],
            default         => throw new InvalidArgumentException("Unknown party class: {$partyClass}"),
        };

        $payments = fn (string $paymentType, string $accountColumn): Collection => DB::table('payment_entries')
            ->where('partyable_type', (new $partyClass)->getMorphClass())
            ->where('payment_type', $paymentType)
            ->whereNotNull($accountColumn)
            ->distinct()
            ->pluck($accountColumn);

        $side = $this->profileAccountIds(array_map(fn (AccountRole $role): string => $role->value, $roles))
            ->merge(DB::table($table)->whereNotNull($column)->distinct()->pluck($column))
            ->merge($payments('receive', 'account_paid_from_id'))
            ->merge($payments('pay', 'account_paid_to_id'))
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return array_values(array_intersect($this->ids(), $side));
    }

    /**
     * Akun satu peran pada profil aktif dan pensiun (peta akun dan aturan bersyarat).
     *
     * @return list<string>
     */
    public function profileAccountIdsFor(AccountRole ...$roles): array {
        return $this->profileAccountIds(array_map(fn (AccountRole $role): string => $role->value, $roles))->all();
    }

    /**
     * @return array{ids: list<string>, excluded: list<array{account_id: string, account_number: string|null, account_name: string|null, account_type: string|null, sources: list<string>}>}
     */
    private function resolve(): array {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $fromProfiles = $this->profileAccountIds([AccountRole::Receivable->value, AccountRole::Payable->value, AccountRole::CustomerAdvance->value, AccountRole::SupplierAdvance->value]);

        /** @var array<string, list<string>> $sources id akun dokumen => asal kolom */
        $sources = [];
        foreach ($this->documentAccountIds() as $source => $ids) {
            foreach ($ids as $id) {
                $sources[(string) $id][] = $source;
            }
        }

        $accounts = DB::table('accounts')
            ->whereIn('id', array_map(strval(...), array_keys($sources)))
            ->get(['id', 'account_number', 'account_name', 'account_type'])
            ->keyBy('id');

        $ids      = $fromProfiles->flip()->all();
        $excluded = [];
        foreach ($sources as $accountId => $columns) {
            $accountId = (string) $accountId;
            $account   = $accounts->get($accountId);

            if (\in_array($account?->account_type, self::DOCUMENT_ACCOUNT_TYPES, true)) {
                $ids[$accountId] = true;
            } elseif (! isset($ids[$accountId])) {
                $excluded[$accountId] = [
                    'account_id'     => $accountId,
                    'account_number' => $account?->account_number,
                    'account_name'   => $account?->account_name,
                    'account_type'   => $account?->account_type,
                    'sources'        => $columns,
                ];
            }
        }

        $ids = array_map(strval(...), array_keys($ids));
        sort($ids, SORT_STRING);
        ksort($excluded, SORT_STRING);

        return $this->memo = ['ids' => $ids, 'excluded' => array_values($excluded)];
    }

    /**
     * @param  list<string>  $roles
     * @return Collection<int, string> id akun peran-peran itu dari profil aktif dan pensiun
     */
    private function profileAccountIds(array $roles): Collection {
        $statuses = [PostingProfile::STATUS_ACTIVE, PostingProfile::STATUS_RETIRED];

        $fromProfileAccounts = DB::table('posting_profile_accounts as a')
            ->join('posting_profiles as p', 'p.id', '=', 'a.posting_profile_id')
            ->whereIn('p.status', $statuses)
            ->whereIn('a.role', $roles)
            ->pluck('a.account_id');

        $fromProfileRules = DB::table('posting_profile_rules as r')
            ->join('posting_profiles as p', 'p.id', '=', 'r.posting_profile_id')
            ->whereIn('p.status', $statuses)
            ->whereIn('r.role', $roles)
            ->pluck('r.account_id');

        return $fromProfileAccounts->merge($fromProfileRules)->map(fn ($id): string => (string) $id)->unique()->values();
    }

    /**
     * @return array<string, Collection<int, string>> asal kolom => id akun yang tercatat di sana
     */
    private function documentAccountIds(): array {
        $distinct = fn (string $table, string $column, ?string $paymentType = null): Collection => DB::table($table)
            ->when($paymentType !== null, fn ($query) => $query->where('payment_type', $paymentType))
            ->whereNotNull($column)
            ->distinct()
            ->pluck($column);

        return [
            'sales_invoices.debit_account_id'                => $distinct('sales_invoices', 'debit_account_id'),
            'purchase_invoices.credit_account_id'            => $distinct('purchase_invoices', 'credit_account_id'),
            'payment_entries.account_paid_from_id (receive)' => $distinct('payment_entries', 'account_paid_from_id', 'receive'),
            'payment_entries.account_paid_to_id (pay)'       => $distinct('payment_entries', 'account_paid_to_id', 'pay'),
        ];
    }
}
