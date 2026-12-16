<?php

namespace App\Services\Finances\Tax;

use App\Enums\AccountRole;
use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\TaxPeriodLockedException;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\TaxLockChange;
use App\Models\User\User;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Ledger\FiscalPeriodService;
use App\Services\Finances\Ledger\NormalizedJournal;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kunci masa pajak PPN (Finance Fase 6, Requirement 11): satu tanggal (`finance_settings.tax_lock_date`; null = tanpa
 * kunci) yang terpisah dari status periode akuntansi. Dokumen berefek pajak bertanggal pada atau sebelum tanggal itu
 * tidak boleh mendapat efek pajak baru atau ubahan, walau periode bukunya masih terbuka.
 *
 * Penegakan hanya di dua titik: (1) aksi Faktur Pajak (catat, tandai batal, ganti, dan pengosongan Faktur Pajak Masukan
 * saat Purchase Invoice dibatalkan) lewat `assertTaxInvoiceDateOpen()`, dan (2) `JournalService::post()` lewat
 * `assertJournalMayPost()` untuk jurnal yang memuat baris pada akun peran `tax_output`/`tax_input`. Seluruh penegakan
 * mengikuti sakelar `finance_enforce_fiscal_period` (nonaktif = tidak menegakkan apa pun, seperti status periode).
 *
 * Mengubah tanggal kunci lewat `change()`: izin `lock_tax_period` dibaca dari peran di database, alasan wajib saat
 * tanggal mundur atau kunci dilepas, dan setiap perubahan tercatat di `tax_lock_changes` serta log audit.
 */
final class TaxPeriodLockService {
    /** Peran akun PPN yang dijaga pada jurnal (Requirement 11.3). */
    private const TAX_ROLES = [AccountRole::TaxOutput->value, AccountRole::TaxInput->value];

    public const REASON_MAX_LENGTH = 1000;

    /** @var list<string>|null */
    private ?array $taxAccountIds = null;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly FiscalPeriodService $periods,
    ) {}

    /** Tanggal kunci tersimpan (`Y-m-d`), terlepas dari sakelar penegakan; null bila tidak ada kunci. */
    public function lockDate(): ?string {
        $value = $this->settings->getForRead(FinanceSetting::class)->tax_lock_date;

        return $value === null || $value === '' ? null : substr((string) $value, 0, 10);
    }

    /** Tanggal kunci yang benar-benar ditegakkan: null bila tidak ada kunci atau penegakan periode nonaktif. */
    public function enforcedLockDate(): ?string {
        return $this->periods->enforcesPeriods() ? $this->lockDate() : null;
    }

    /**
     * Faktur Pajak bertanggal `$day` (`Y-m-d`) pada atau sebelum tanggal kunci ditolak.
     *
     * @throws ValidationException pada kolom `tax_invoice`
     */
    public function assertTaxInvoiceDateOpen(?string $day): void {
        $lock = $this->enforcedLockDate();
        if ($lock === null || $day === null || $day === '') {
            return;
        }

        $day = substr($day, 0, 10);
        if ($day <= $lock) {
            throw ValidationException::withMessages(['tax_invoice' => __('finances/taxLock.errors.tax_invoice_locked', ['date' => $day, 'lock' => $lock])]);
        }
    }

    /**
     * Sama dengan `assertTaxInvoiceDateOpen()` untuk nilai kolom `tax_invoice_date` faktur (instan; dibaca sebagai hari
     * zona waktu perusahaan). Null (belum ada Faktur Pajak) tidak ditolak.
     *
     * @throws ValidationException pada kolom `tax_invoice`
     */
    public function assertStoredDateOpen(?CarbonInterface $stored): void {
        if ($stored !== null) {
            $this->assertTaxInvoiceDateOpen($this->periods->businessDay($stored));
        }
    }

    /**
     * Jurnal bertanggal pada atau sebelum tanggal kunci yang memuat baris pada akun berperan PPN ditolak. Jurnal yang
     * tidak menyentuh akun itu (revaluasi, penutup tahun, pembalik pada tanggal sesudah kunci) tidak terpengaruh.
     * Dipanggil `JournalService` hanya bila penegakan periode aktif.
     *
     * @throws TaxPeriodLockedException
     */
    public function assertJournalMayPost(CarbonInterface $date, NormalizedJournal $journal): void {
        $lock = $this->lockDate();
        if ($lock === null) {
            return;
        }

        $day = $this->periods->businessDay($date);
        if ($day > $lock) {
            return;
        }

        if (array_intersect($journal->accountIds(), $this->taxAccountIds()) !== []) {
            throw TaxPeriodLockedException::locked($day, $lock);
        }
    }

    /**
     * Akun yang dipetakan ke peran `tax_output`/`tax_input` pada profil posting bukan draft, sebagai akun default
     * maupun lewat aturan akun bersyarat. Peran PPN kustom pada versi aturan pajak tidak dihitung.
     *
     * @return list<string>
     */
    public function taxAccountIds(): array {
        if ($this->taxAccountIds !== null) {
            return $this->taxAccountIds;
        }

        $ids = [];
        foreach (['posting_profile_accounts', 'posting_profile_rules'] as $table) {
            $rows = DB::table("{$table} as r")
                ->join('posting_profiles as p', 'p.id', '=', 'r.posting_profile_id')
                ->whereIn('r.role', self::TAX_ROLES)
                ->where('p.status', '!=', 'draft')
                ->pluck('r.account_id');
            foreach ($rows as $id) {
                $ids[(string) $id] = true;
            }
        }

        return $this->taxAccountIds = array_keys($ids);
    }

    /**
     * Ubah tanggal kunci. Menggeser maju (atau memasang kunci pertama) tidak butuh alasan; memundurkan atau melepas
     * kunci (`$newDate` null) wajib beralasan. Tanggal di masa depan ditolak. Mengembalikan null bila nilainya sama.
     *
     * @param  string|null  $newDate  `Y-m-d` atau null untuk melepas kunci
     *
     * @throws AuthorizationException tanpa izin `lock_tax_period` pada peran pengguna
     * @throws ValidationException tanggal tidak valid, di masa depan, atau alasan wajib tetapi kosong
     */
    public function change(?string $newDate, ?string $reason, ?User $actor): ?TaxLockChange {
        if ($actor === null || ! $this->periods->userHolds($actor, 'lock_tax_period')) {
            throw new AuthorizationException(__('finances/fiscalPeriod.errors.permission_required', ['permission' => 'lock_tax_period']));
        }

        $newDate = $newDate === null || trim($newDate) === '' ? null : trim($newDate);
        if ($newDate !== null) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $newDate);
            if ($parsed === false || $parsed->format('Y-m-d') !== $newDate) {
                throw ValidationException::withMessages(['tax_lock_date' => __('validation.date_format', ['attribute' => 'tax_lock_date', 'format' => 'Y-m-d'])]);
            }
            if ($newDate > $this->periods->businessDay(now())) {
                throw ValidationException::withMessages(['tax_lock_date' => __('finances/taxLock.errors.future_date')]);
            }
        }

        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);
        if ($reason !== null && mb_strlen($reason) > self::REASON_MAX_LENGTH) {
            throw ValidationException::withMessages(['reason' => __('validation.max.string', ['attribute' => 'reason', 'max' => self::REASON_MAX_LENGTH])]);
        }

        return DB::transaction(function () use ($newDate, $reason, $actor): ?TaxLockChange {
            $old = null;
            $this->settings->updateInternal(FinanceSetting::class, function (FinanceSetting $locked) use ($newDate, $reason, &$old): array {
                $current = $locked->tax_lock_date;
                $old     = $current === null || $current === '' ? null : substr((string) $current, 0, 10);

                if ($old === $newDate) {
                    return [];
                }
                if (($newDate === null || ($old !== null && $newDate < $old)) && $reason === null) {
                    throw ValidationException::withMessages(['reason' => __('finances/taxLock.errors.reason_required')]);
                }

                return ['tax_lock_date' => $newDate];
            });

            if ($old === $newDate) {
                return null;
            }

            $change = TaxLockChange::query()->forceCreate([
                'old_date'      => $old,
                'new_date'      => $newDate,
                'reason'        => $reason,
                'changed_by_id' => $actor->getKey(),
            ]);

            event(new AuditableModelSaved($change, 'tax_lock_changed', ['tax_lock_date' => $old], ['tax_lock_date' => $newDate, 'reason' => $reason, 'actor_id' => $actor->getKey()]));

            return $change;
        });
    }
}
