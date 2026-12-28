<?php

namespace App\Services\Finances\Ledger;

use App\Enums\FormStatus;
use App\Events\Core\AuditableModelSaved;
use App\Exceptions\Finances\ClosedPeriodException;
use App\Http\Middleware\AppMiddleware;
use App\Models\Core\ApprovalInstance;
use App\Models\Core\CoreSetting;
use App\Models\Finances\FinanceSetting;
use App\Models\Finances\FiscalPeriod;
use App\Models\Finances\FiscalPeriodTransition;
use App\Models\Finances\FiscalYear;
use App\Models\Finances\GeneralLedger;
use App\Models\Finances\PeriodCloseRun;
use App\Models\Model;
use App\Models\User\RolePermission;
use App\Models\User\User;
use App\Notifications\PeriodReopenedNotification;
use App\Services\Core\Notification\NotifyUser;
use App\Services\Core\Setting\SettingsService;
use App\Services\Finances\Closing\PeriodCloseService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Tahun dan periode fiskal (Finance Fase 1, Requirement 6) beserta siklus status tiga nilai dan penegakannya
 * (Finance Fase 6, Task 3): `open`, `soft_closed`, `hard_closed`.
 *
 * Penegakan posting: `assertCanPost()` (dipanggil `JournalService::post()`). Transisi: `softClose()`, `hardClose()`,
 * `reopen()`, masing-masing satu transaksi dengan `lockForUpdate` pada baris periode, memeriksa izin pelaku (peran di
 * database, bukan sesi; izin hanya-pembuat tidak cukup), urutan (D-23, setting `finance_close_sequential`), mencatat
 * riwayat `fiscal_period_transitions` dan log audit; pembukaan kembali memberi tahu pemegang izin `close_period`.
 * Soft close dan hard close digerbang putaran pemeriksaan pra-penutupan (`closeGate()`, Requirement 2); antarmukanya
 * adalah halaman Tutup Periode (`PeriodCloseController`).
 *
 * "Hari" sebuah jurnal ditentukan dalam zona waktu perusahaan (`CoreSetting.timezone`, default `Asia/Jakarta`;
 * keputusan pemilik produk Q-P1-5, 2026-11-04), bukan zona penyimpanan `transaction_date` (APP_TIMEZONE, UTC).
 * Transaksi 00.30 WIB tanggal 1 (= 17.30 UTC tanggal terakhir bulan sebelumnya) masuk periode bulan WIB. Basis yang
 * sama dipakai pemecahan per hari pada backfill (D-8). Setting dibaca lewat `SettingsService::getForRead()`: tanpa
 * memo (tidak basi di worker/tes yang mengubah setting) dan tanpa efek samping membuat baris singleton
 * `CoreSetting` di dalam transaksi posting; harganya satu query ringan per pemanggilan.
 */
final class FiscalPeriodService {
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Zona waktu perusahaan (`CoreSetting.timezone`); kosong jatuh ke `config('app.timezone')`.
     */
    public function companyTimezone(): string {
        $timezone = $this->settings->getForRead(CoreSetting::class)->timezone;

        return \is_string($timezone) && $timezone !== '' ? $timezone : (string) config('app.timezone');
    }

    /**
     * Tanggal kalender (`Y-m-d`) dari sebuah instan dalam zona waktu perusahaan.
     */
    public function businessDay(CarbonInterface $date): string {
        return $date->copy()->setTimezone($this->companyTimezone())->toDateString();
    }

    /**
     * Ekspresi SQL yang memotong kolom instan menjadi per jam (per menit bila selisih zona perusahaan bukan jam bulat),
     * supaya pengelompokan per periode perusahaan tidak memuat satu baris per record. Tanpa `CONVERT_TZ`: butuh tabel
     * zona MySQL dan tidak ada di SQLite. Hasilnya dibaca dengan `companyTime()`.
     */
    public function instantBucket(string $column): string {
        $timezone = $this->companyTimezone();
        foreach (['2026-01-01', '2026-07-01'] as $day) {
            if (CarbonImmutable::parse($day, $timezone)->getOffset() % 3600 !== 0) {
                return "SUBSTR({$column}, 1, 16)";
            }
        }

        return "SUBSTR({$column}, 1, 13)";
    }

    /** Nilai `instantBucket()` (zona penyimpanan) sebagai waktu zona perusahaan. */
    public function companyTime(string $bucket): Carbon {
        return Carbon::parse(\strlen($bucket) === 13 ? "{$bucket}:00" : $bucket, (string) config('app.timezone'))
            ->setTimezone($this->companyTimezone());
    }

    /**
     * Awal sebuah hari kalender (`Y-m-d`) zona perusahaan sebagai instan zona penyimpanan, `Y-m-d H:i:s`; batas yang
     * dipakai menyaring `transaction_date`. `$addDays` = 1 menghasilkan batas atas eksklusif hari itu.
     */
    public function storageDayStart(string $day, int $addDays = 0, ?string $timezone = null): string {
        return CarbonImmutable::parse($day, $timezone ?? $this->companyTimezone())
            ->addDays($addDays)
            ->startOfDay()
            ->setTimezone((string) config('app.timezone'))
            ->format('Y-m-d H:i:s');
    }

    /**
     * Apakah ada aktivitas buku besar sesudah `$since` yang membuat hasil pemeriksaan penutupan periode tidak lagi
     * berlaku (dasar kedaluwarsa putaran, Requirement 2.7): (1) jurnal periode yang diposting atau berubah (mis.
     * di-void); jurnal periode = berperiode fiskal itu atau bertanggal dalam rentangnya (jurnal yang diposting tanpa
     * penegakan dapat tidak berperiode); (2) antrean posting GL `pending`/`failed` yang dibuat sesudahnya (pemeriksaan
     * antrean berlaku untuk seluruh antrean, bukan satu periode). Setiap syarat adalah query `EXISTS` terpisah (tanpa OR
     * lintas kolom); tiap query memindai jurnal satu periode lewat indeks cakupan (`fiscal_period_id` atau `transaction_date`),
     * karena `posted_at`/`updated_at` sendiri tidak berindeks. Celah sisa (U-6-16): antrean yang dibuat sebelum `$since`
     * tetapi di-commit sesudahnya tidak terdeteksi.
     */
    public function hasLedgerActivitySince(FiscalPeriod $period, CarbonInterface $since): bool {
        [$start, $end] = $this->storageRange($period);

        $journals = fn () => DB::table('journals');
        $inPeriod = fn ($query) => $query->where('fiscal_period_id', $period->getKey());
        $dated    = fn ($query) => $query->where('transaction_date', '>=', $start)->where('transaction_date', '<', $end);

        foreach ([$inPeriod, $dated] as $scope) {
            foreach (['posted_at', 'updated_at'] as $column) {
                if ($scope($journals())->where($column, '>', $since)->exists()) {
                    return true;
                }
            }
        }

        return DB::table('gl_posting_statuses')
            ->whereIn('status', [FormStatus::PENDING->value, FormStatus::FAILED->value])
            ->where('created_at', '>', $since)
            ->exists();
    }

    /**
     * Rentang penyimpanan sebuah periode: awal hari pertama (inklusif) dan awal hari sesudah hari terakhir (eksklusif),
     * `Y-m-d H:i:s` zona penyimpanan, dibaca dalam zona waktu perusahaan. Dipakai pemeriksaan penutupan untuk menyaring
     * `transaction_date` (bukan `fiscal_period_id`, yang kosong pada jurnal yang diposting tanpa penegakan).
     *
     * @return array{0: string, 1: string}
     */
    public function storageRange(FiscalPeriod $period): array {
        $timezone = $this->companyTimezone();

        return [
            $this->storageDayStart($period->start_date->toDateString(), 0, $timezone),
            $this->storageDayStart($period->end_date->toDateString(), 1, $timezone),
        ];
    }

    /**
     * Periode yang mencakup tanggal itu, atau null bila tidak ada periode terdefinisi.
     *
     * Dengan `$lockForShare` baris periode dibaca ulang dengan kunci bersama (record lock lewat primary key) agar
     * penutupan periode yang bersamaan (`close()` memakai `lockForUpdate`) menunggu posting yang sedang berjalan,
     * dan posting sesudah penutupan melihat status `closed` (P-8).
     */
    public function resolve(CarbonInterface $date, bool $lockForShare = false): ?FiscalPeriod {
        return $this->resolveBusinessDay($this->businessDay($date), $lockForShare);
    }

    /**
     * Pencarian periode untuk hari bisnis yang sudah dihitung (satu konversi zona per pemanggilan publik).
     */
    private function resolveBusinessDay(string $day, bool $lockForShare): ?FiscalPeriod {
        $period = FiscalPeriod::query()
            ->whereDate('start_date', '<=', $day)
            ->whereDate('end_date', '>=', $day)
            ->orderBy('start_date')
            ->first();

        if ($period !== null && $lockForShare) {
            return FiscalPeriod::query()->whereKey($period->getKey())->sharedLock()->first();
        }

        return $period;
    }

    /**
     * Jumlah baris GL aktif (tidak soft-deleted) yang "hari"-nya, dalam zona waktu perusahaan, tidak tercakup periode
     * mana pun. Dipakai peringatan saat mengaktifkan penegakan periode (Requirement 11.5): dengan penegakan aktif,
     * posting ke tanggal seperti ini akan ditolak (`ClosedPeriodException::notDefined`). Batas tiap periode dihitung
     * sebagai instan UTC dari tengah malam zona perusahaan (start_date 00:00 sampai end_date + 1 hari 00:00).
     */
    public function uncoveredTransactionCount(): int {
        $timezone = $this->companyTimezone();
        $storage  = (string) config('app.timezone');

        $ranges = [];
        foreach (FiscalPeriod::query()->orderBy('start_date')->get(['start_date', 'end_date']) as $period) {
            $start = CarbonImmutable::parse($period->start_date->toDateString(), $timezone)->startOfDay()->setTimezone($storage);
            $end   = CarbonImmutable::parse($period->end_date->toDateString(), $timezone)->addDay()->startOfDay()->setTimezone($storage);

            $last = \count($ranges) - 1;
            if ($last >= 0 && $start->lessThanOrEqualTo($ranges[$last][1])) {
                if ($end->greaterThan($ranges[$last][1])) {
                    $ranges[$last][1] = $end;
                }

                continue;
            }
            $ranges[] = [$start, $end];
        }

        $query = GeneralLedger::query();
        if ($ranges === []) {
            return $query->count();
        }

        $format = 'Y-m-d H:i:s';

        return $query->where(function ($outside) use ($ranges, $format) {
            $outside->where('transaction_date', '<', $ranges[0][0]->format($format))
                ->orWhere('transaction_date', '>=', $ranges[\count($ranges) - 1][1]->format($format));

            for ($i = 0; $i < \count($ranges) - 1; $i++) {
                $outside->orWhere(fn ($gap) => $gap
                    ->where('transaction_date', '>=', $ranges[$i][1]->format($format))
                    ->where('transaction_date', '<', $ranges[$i + 1][0]->format($format)));
            }
        })->count();
    }

    /**
     * Pemeriksaan ketat "periode harus `open`" (tanpa jalur izin): hanya untuk pemanggil yang memang menolak soft
     * close juga. Penegakan posting jurnal memakai `assertCanPost()`.
     *
     * @throws ClosedPeriodException bila periode tidak `open` atau tidak ditemukan
     */
    public function assertOpen(CarbonInterface $date, bool $lockForShare = false): FiscalPeriod {
        $day    = $this->businessDay($date);
        $period = $this->resolveBusinessDay($day, $lockForShare);

        if ($period === null) {
            throw ClosedPeriodException::notDefined($day);
        }
        if (! $period->isOpen()) {
            throw ClosedPeriodException::closed($period->name, $day);
        }

        return $period;
    }

    /**
     * Penegakan status periode untuk satu posting jurnal (Finance Fase 6, Requirement 1.4-1.5), menggantikan
     * `assertOpen()` pada `JournalService::post()`:
     *
     * | status       | pengguna                                              | hasil                          |
     * |--------------|-------------------------------------------------------|--------------------------------|
     * | `open`       | siapa pun                                             | diizinkan                      |
     * | `soft_closed`| `$draft->allowSoftClosed`                             | diizinkan                      |
     * | `soft_closed`| pengguna terautentikasi dengan izin `post_in_soft_closed` | diizinkan                  |
     * | `soft_closed`| tanpa pengguna (job/perintah) atau tanpa izin         | `ClosedPeriodException`        |
     * | `hard_closed`| siapa pun, termasuk `allowSoftClosed`                 | `ClosedPeriodException`        |
     * | tidak ada    | siapa pun                                             | `ClosedPeriodException`        |
     *
     * Izin `post_in_soft_closed` dibaca dari peran pengguna di database dan harus bukan izin hanya-pembuat. Pemanggil
     * hanya memanggil metode ini bila penegakan (`finance_enforce_fiscal_period`) aktif. Penanda jurnal
     * (`posted_in_soft_closed`, `posted_in_reopened_period`) dihitung `JournalService` dari periode yang dikembalikan.
     *
     * @throws ClosedPeriodException
     */
    public function assertCanPost(CarbonInterface $date, ?User $user, JournalDraft $draft, bool $lockForShare = false): FiscalPeriod {
        $day    = $this->businessDay($date);
        $period = $this->resolveBusinessDay($day, $lockForShare);

        if ($period === null) {
            throw ClosedPeriodException::notDefined($day);
        }

        if ($period->isHardClosed()) {
            throw ClosedPeriodException::hardClosed($period->name, $day);
        }

        if ($period->isSoftClosed() && ! $draft->allowSoftClosed && ! ($user !== null && $this->userHolds($user, 'post_in_soft_closed'))) {
            throw ClosedPeriodException::softClosed($period->name, $day);
        }

        return $period;
    }

    /**
     * Pengaturan yang mengendalikan penutupan periode (`close_sequential`, `enforce_fiscal_period`) hanya boleh diubah
     * pengguna yang memegang izin `close_period` dari peran di database, selain izin `write` pada setting (keputusan
     * pemilik produk 6 Desember 2026: pengaturan keuangan biasa tidak boleh melemahkan kontrol penutupan). Pemanggil
     * hanya memanggil ini bila nilainya benar-benar berubah.
     *
     * @throws AuthorizationException
     */
    public function assertMayChangeClosingControl(?User $user): void {
        if ($user === null || ! $this->userHolds($user, 'close_period')) {
            throw new AuthorizationException(__('finances/fiscalPeriod.errors.permission_required', ['permission' => 'close_period']));
        }
    }

    /**
     * Apakah `$user` memegang `$action` pada `$model` (bawaan `FiscalPeriod`; revaluasi FX memakai `FxRevaluation`) lewat peran aktifnya (level 0, BUKAN hanya-pembuat).
     * Dibaca dari database (`AppMiddleware::resolvePermissionsFor`), bukan sesi, agar berlaku juga di luar request web.
     */
    public function userHolds(User $user, string $action, string $model = FiscalPeriod::class): bool {
        $entries = AppMiddleware::resolvePermissionsFor((string) $user->getKey())[$model][0] ?? [];

        foreach ($entries as $entry) {
            if (($entry['only_creator'] ?? false) === false && ($entry['permissions'][$action] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tanggal pembukuan sebuah dokumen (D-21, disetujui pemilik produk 4 Desember 2026): tanggal dokumen, bukan saat
     * approve. Pukul 12.00 pada hari dokumen dalam zona waktu perusahaan: `businessDay()` selalu sama dengan hari
     * dokumen (periode, laporan, dan pajak membaca hari yang sama), dan tengah hari menjaga hari kalender UTC yang
     * tersimpan pada `transaction_date` tetap sama dengan hari itu untuk zona waktu perusahaan sampai selisih 12 jam.
     */
    public function bookingDate(\DateTimeInterface|string|null $documentDate): CarbonImmutable {
        return CarbonImmutable::parse($this->documentDay($documentDate), $this->companyTimezone())->setTime(12, 0);
    }

    /**
     * Hari (`Y-m-d`) sebuah tanggal dokumen dalam zona waktu perusahaan: satu-satunya pembaca "hari dokumen" untuk
     * tanggal pembukuan, periode, kurs, versi aturan pajak, dan masa pajak (keputusan 6 Desember 2026), supaya semuanya
     * membaca hari yang sama. Null = hari ini. String tanggal saja (`Y-m-d`) dipakai apa adanya; instan (objek Carbon atau
     * string bertanda waktu, mis. 17.30 UTC = 00.30 WIB hari berikutnya) dikonversi ke zona perusahaan.
     */
    public function documentDay(\DateTimeInterface|string|null $documentDate): string {
        if ($documentDate === null) {
            return $this->businessDay(CarbonImmutable::now());
        }
        if (\is_string($documentDate)) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $documentDate) === 1) {
                return $documentDate;
            }
            $documentDate = CarbonImmutable::parse($documentDate);
        }

        return $this->businessDay(CarbonImmutable::instance($documentDate));
    }

    /**
     * Pra-pemeriksaan saat approve dokumen (D-21, Requirement 9.2): tanggal pembukuan dokumen tidak boleh jatuh pada
     * periode tertutup atau tak terdefinisi. Tidak berbuat apa-apa bila penegakan nonaktif. Dipanggil SEBELUM efek
     * apa pun supaya penolakan membatalkan approve dengan pesan yang jelas; `JournalService` tetap penjaga terakhir.
     *
     * @throws ValidationException bila periode tertutup (untuk pengguna ini) atau tak terdefinisi
     */
    public function assertDocumentDateCanBePosted(CarbonInterface $bookingDate, ?User $user): void {
        if (! (bool) $this->settings->getForRead(FinanceSetting::class)->enforce_fiscal_period) {
            return;
        }

        $draft = new JournalDraft($bookingDate, []);

        try {
            $this->assertCanPost($bookingDate, $user, $draft);
        } catch (ClosedPeriodException $e) {
            $day    = $this->businessDay($bookingDate);
            $period = $this->resolveBusinessDay($day, false);

            throw ValidationException::withMessages(['date' => $period === null
                ? __('finances/journal.errors.document_period_not_defined', ['date' => $day])
                : __('finances/journal.errors.document_period_closed', ['period' => $period->name, 'date' => $day, 'status' => FiscalPeriod::statusLabel((string) $period->status)])]);
        }
    }

    /**
     * Pra-pemeriksaan saat SUBMIT dokumen stok (Delivery Note, Purchase Receipt, Stock Entry; review 12 Desember 2026):
     * hanya yang tidak bergantung pada siapa yang kelak meng-approve ditolak di sini, yaitu periode `hard_closed` dan
     * tanpa periode (bila penegakan aktif). Periode `soft_closed` ditolak hanya bila submit itu akan auto-approve (tanpa
     * skema approval aktif, skema tanpa langkah, atau pemohon cocok dengan langkah terakhir sehingga auto-approve pemohon), karena pemostingnya pengirim sendiri; pada approval manual
     * pemostingnya approver dan `onApproved` memeriksa izin `post_in_soft_closed` miliknya (Requirement 9.6).
     *
     * @throws ValidationException
     */
    public function assertDocumentDateCanBeSubmitted(CarbonInterface $bookingDate, ?User $user, Model $document): void {
        try {
            $this->assertDocumentDateCanBePosted($bookingDate, $user);
        } catch (ValidationException $e) {
            $period = $this->resolveBusinessDay($this->businessDay($bookingDate), false);
            if ($period !== null && $period->status === FiscalPeriod::STATUS_SOFT_CLOSED && ! ApprovalInstance::wouldAutoApproveOnSubmit($document)) {
                return;
            }

            throw $e;
        }
    }

    /**
     * Tanggal pembukuan dengan catch-up (Finance Fase 6 Task 11.2, keputusan pemilik produk 12 Desember 2026; praktik
     * SAP/Odoo): tanggal dokumen bila periodenya dapat diposting oleh `$user`; bila tidak (periode tertutup, atau tanpa
     * periode, dan penegakan aktif), tanggal awal periode TERBUKA pertama pada atau sesudah hari dokumen. Mengembalikan
     * `[tanggal pembukuan, apakah dikejar, penyebab]` (penyebab `hard_closed`, `soft_closed`, atau `no_period`; null bila tidak
     * dikejar). Tanpa periode terbuka sesudahnya, galat penolakan asli dilempar ulang.
     *
     * @return array{0: CarbonImmutable, 1: bool, 2: ?string}
     *
     * @throws ValidationException bila tidak ada periode terbuka pada atau sesudah hari dokumen
     */
    public function bookingDateWithCatchUp(\DateTimeInterface|string|null $documentDate, ?User $user): array {
        $bookingDate = $this->bookingDate($documentDate);

        try {
            $this->assertDocumentDateCanBePosted($bookingDate, $user);

            return [$bookingDate, false, null];
        } catch (ValidationException $e) {
            $period = FiscalPeriod::query()
                ->whereDate('start_date', '>=', $this->documentDay($documentDate))
                ->where('status', FiscalPeriod::STATUS_OPEN)
                ->orderBy('start_date')
                ->first();

            if ($period === null) {
                throw $e;
            }

            $origin = $this->resolveBusinessDay($this->documentDay($documentDate), false);

            return [$this->bookingDate($period->start_date->toDateString()), true, $origin === null ? 'no_period' : (string) $origin->status];
        }
    }

    /**
     * Tahun kalender berisi 12 periode bulanan, semua `open`. Idempoten: tahun yang sudah ada dikembalikan dan
     * periode yang hilang dilengkapi.
     *
     * @throws ValidationException bila rentang tahun tumpang-tindih dengan tahun fiskal lain, atau tahun bernama sama
     *                             sudah ada dengan rentang non-kalender (tidak dilengkapi dengan periode bulanan kalender)
     */
    public function generateYear(int $year): FiscalYear {
        try {
            return $this->generateYearOnce($year);
        } catch (UniqueConstraintViolationException) {
            // Permintaan serentak membuat tahun/periode yang sama lebih dulu; generate idempoten, ulangi sekali.
            return $this->generateYearOnce($year);
        }
    }

    private function generateYearOnce(int $year): FiscalYear {
        $name  = (string) $year;
        $start = CarbonImmutable::create($year, 1, 1)->startOfDay();
        $end   = CarbonImmutable::create($year, 12, 31)->startOfDay();

        return DB::transaction(function () use ($name, $start, $end, $year): FiscalYear {
            $fiscalYear = FiscalYear::query()->where('name', $name)->lockForUpdate()->first();

            if ($fiscalYear === null) {
                // Pelanggaran kunci unik nama (permintaan serentak) dibiarkan naik: `generateYear()` mengulang sekali.
                // Deadlock MySQL (1213) di antara dua permintaan serentak diulang oleh transaksi ini (attempts: 3);
                // tes SQLite tidak dapat mensimulasikannya.
                $fiscalYear = $this->insertYearLocked($name, $start, $end);
            } elseif ($fiscalYear->start_date->toDateString() !== $start->toDateString() || $fiscalYear->end_date->toDateString() !== $end->toDateString()) {
                throw ValidationException::withMessages(['year' => __('finances/fiscalYear.errors.not_calendar_year', [
                    'name'  => $name,
                    'start' => $fiscalYear->start_date->toDateString(),
                    'end'   => $fiscalYear->end_date->toDateString(),
                ])]);
            }

            for ($month = 1; $month <= 12; $month++) {
                $periodName = sprintf('%d-%02d', $year, $month);
                $monthStart = CarbonImmutable::create($year, $month, 1)->startOfDay();

                if (FiscalPeriod::query()->where('fiscal_year_id', $fiscalYear->id)->where('name', $periodName)->exists()) {
                    continue;
                }

                $this->createPeriod($fiscalYear, $periodName, $monthStart, $monthStart->endOfMonth()->startOfDay());
            }

            return $fiscalYear;
        }, attempts: 3);
    }

    /**
     * @throws ValidationException bila rentang tidak valid atau tumpang-tindih dengan tahun fiskal lain
     */
    public function createYear(string $name, CarbonInterface $start, CarbonInterface $end): FiscalYear {
        try {
            return DB::transaction(fn (): FiscalYear => $this->insertYearLocked($name, $start, $end), attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Dua permintaan serentak dengan nama yang sama: yang kalah dijawab 422, bukan galat basis data.
            throw ValidationException::withMessages(['name' => __('finances/fiscalYear.errors.duplicate_name', ['name' => $name])]);
        }
    }

    /**
     * Membuat tahun fiskal di dalam transaksi pemanggil. Seluruh baris tahun dikunci lebih dulu (tabelnya kecil) supaya
     * dua permintaan serentak tidak sama-sama lolos pemeriksaan tumpang-tindih; nama yang sama ditahan kunci unik.
     *
     * @throws ValidationException bila rentang tidak valid atau tumpang-tindih dengan tahun fiskal lain
     */
    private function insertYearLocked(string $name, CarbonInterface $start, CarbonInterface $end): FiscalYear {
        if ($end->toDateString() < $start->toDateString()) {
            throw ValidationException::withMessages(['end_date' => __('finances/fiscalYear.errors.invalid_range')]);
        }

        FiscalYear::query()->lockForUpdate()->pluck('id');

        $overlap = FiscalYear::query()
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->first();
        if ($overlap !== null) {
            throw ValidationException::withMessages(['start_date' => __('finances/fiscalYear.errors.overlap', ['name' => $overlap->name])]);
        }

        return FiscalYear::forceCreate([
            'name'       => $name,
            'start_date' => $start->toDateString(),
            'end_date'   => $end->toDateString(),
            'status'     => FiscalYear::STATUS_OPEN,
        ]);
    }

    /**
     * @throws ValidationException bila rentang tidak valid, di luar tahun fiskalnya, tumpang-tindih, atau nama ganda
     */
    public function createPeriod(FiscalYear $year, string $name, CarbonInterface $start, CarbonInterface $end): FiscalPeriod {
        try {
            return DB::transaction(fn (): FiscalPeriod => $this->insertPeriodLocked($year, $name, $start, $end), attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Dua permintaan serentak dengan nama yang sama: yang kalah dijawab 422, bukan galat basis data.
            throw ValidationException::withMessages(['name' => __('finances/fiscalPeriod.errors.duplicate_name', ['name' => $name])]);
        }
    }

    /**
     * Membuat periode di dalam transaksi pemanggil. Baris tahun induknya dikunci lebih dulu (urutan yang sama dengan
     * penutupan: tahun, lalu periode), jadi dua permintaan serentak pada tahun yang sama berjalan bergantian dan
     * pemeriksaan tumpang-tindih serta nama ganda membaca keadaan yang sudah pasti.
     *
     * @throws ValidationException
     */
    private function insertPeriodLocked(FiscalYear $year, string $name, CarbonInterface $start, CarbonInterface $end): FiscalPeriod {
        $year     = FiscalYear::query()->whereKey($year->getKey())->lockForUpdate()->first() ?? $year;
        $startDay = $start->toDateString();
        $endDay   = $end->toDateString();

        if ($endDay < $startDay) {
            throw ValidationException::withMessages(['end_date' => __('finances/fiscalPeriod.errors.invalid_range')]);
        }

        if ($startDay < $year->start_date->toDateString() || $endDay > $year->end_date->toDateString()) {
            throw ValidationException::withMessages(['start_date' => __('finances/fiscalPeriod.errors.outside_year', [
                'year'  => $year->name,
                'start' => $year->start_date->toDateString(),
                'end'   => $year->end_date->toDateString(),
            ])]);
        }

        $overlap = FiscalPeriod::query()
            ->whereDate('start_date', '<=', $endDay)
            ->whereDate('end_date', '>=', $startDay)
            ->first();
        if ($overlap !== null) {
            throw ValidationException::withMessages(['start_date' => __('finances/fiscalPeriod.errors.overlap', ['name' => $overlap->name])]);
        }

        if (FiscalPeriod::query()->where('fiscal_year_id', $year->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => __('finances/fiscalPeriod.errors.duplicate_name', ['name' => $name])]);
        }

        return FiscalPeriod::forceCreate([
            'fiscal_year_id' => $year->id,
            'name'           => $name,
            'start_date'     => $startDay,
            'end_date'       => $endDay,
            'status'         => FiscalPeriod::STATUS_OPEN,
        ]);
    }

    /**
     * Soft close: `open` menjadi `soft_closed` (izin `close_period`). Hanya pengguna ber-izin `post_in_soft_closed`
     * (dan layanan penutupan dengan `allowSoftClosed`) yang masih dapat memposting. Idempoten: periode yang sudah
     * `soft_closed` dikembalikan tanpa riwayat baru.
     *
     * Gerbang checklist (Requirement 2.8, U-6-13, Task 5): soft close dari `open` mensyaratkan putaran pemeriksaan
     * terbaru yang selesai, segar, dan tanpa blocking yang gagal (kecuali check yang boleh ditunda sampai hard close).
     * Berlaku untuk semua pemanggil (halaman Tutup Periode dan tombol Soft Close pada halaman Periode Fiskal).
     *
     * @throws AuthorizationException bila pelaku tidak berizin
     * @throws ValidationException bila transisi tidak sah, melompati urutan (D-23), atau status sudah berubah
     */
    public function softClose(FiscalPeriod $period, ?User $actor, ?string $reason = null): FiscalPeriod {
        return $this->transition('soft_close', $period, FiscalPeriod::STATUS_SOFT_CLOSED, $actor, $reason, ['close_period']);
    }

    /**
     * Hard close: `soft_closed` menjadi `hard_closed` (izin `close_period` DAN `hard_close_period`). Gerbang:
     * putaran pemeriksaan terbaru ada, tidak kedaluwarsa, dan tidak gagal (Requirement 2.5 dan 2.7); tanpa putaran
     * pemeriksaan (`PeriodCloseService::runChecks()`) hard close ditolak, gagal tertutup.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function hardClose(FiscalPeriod $period, ?User $actor, ?string $reason = null): FiscalPeriod {
        return $this->transition('hard_close', $period, FiscalPeriod::STATUS_HARD_CLOSED, $actor, $reason, ['close_period', 'hard_close_period']);
    }

    /**
     * Pembukaan kembali (izin `reopen_period`, alasan WAJIB): `hard_closed` menjadi `soft_closed`, dan `soft_closed`
     * menjadi `open` (transisi eksplisit berikutnya, Requirement 7.4). Tujuan ditentukan dari status yang dilihat
     * pemanggil (`$period->status`): bila baris sudah dibuka operator lain sampai tujuan itu, hasilnya idempoten;
     * bila statusnya berubah ke hal lain, ditolak (tidak pernah membuka dua langkah sekaligus).
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function reopen(FiscalPeriod $period, ?User $actor, ?string $reason): FiscalPeriod {
        $to = match ($period->status) {
            FiscalPeriod::STATUS_HARD_CLOSED => FiscalPeriod::STATUS_SOFT_CLOSED,
            FiscalPeriod::STATUS_SOFT_CLOSED => FiscalPeriod::STATUS_OPEN,
            default                          => throw ValidationException::withMessages(['status' => __('finances/fiscalPeriod.errors.invalid_transition', ['from' => FiscalPeriod::statusLabel((string) $period->status), 'to' => FiscalPeriod::statusLabel(FiscalPeriod::STATUS_OPEN)])]),
        };

        return $this->transition('reopen', $period, $to, $actor, $reason, ['reopen_period']);
    }

    /**
     * @param  'soft_close'|'hard_close'|'reopen'  $operation
     * @param  list<string>  $permissions  semua izin yang wajib dipegang pelaku
     */
    private function transition(string $operation, FiscalPeriod $period, string $to, ?User $actor, ?string $reason, array $permissions): FiscalPeriod {
        $from = (string) $period->status;
        $this->assertLegalTransition($operation, $from, $to);

        $note = $reason === null ? null : trim($reason);
        $note = $note === '' ? null : $note;
        if ($operation === 'reopen' && $note === null) {
            throw ValidationException::withMessages(['reason' => __('finances/fiscalPeriod.errors.reopen_reason_required')]);
        }

        $changed = false;
        $result  = DB::transaction(function () use ($operation, $period, $from, $to, $actor, $note, $permissions, &$changed): FiscalPeriod {
            // Tahun fiskal dikunci lebih dulu (urutan yang sama dengan `YearEndClosingService`: tahun, lalu periode): periode
            // pada tahun yang sudah ditutup hanya dapat dibuka lewat pembukaan kembali tahun (Requirement 7.2), yang
            // membalik jurnal penutupnya. Pemeriksaannya dilakukan setelah kunci agar tidak berlomba dengan penutupan tahun.
            if ($operation === 'reopen') {
                $year = FiscalYear::query()->whereKey($period->fiscal_year_id)->lockForUpdate()->first();
                if ($year !== null && $year->status === FiscalYear::STATUS_CLOSED) {
                    throw ValidationException::withMessages(['status' => __('finances/fiscalPeriod.errors.year_closed', ['period' => $period->name, 'year' => $year->name])]);
                }
            }

            // Seluruh periode tahun itu dikunci menurut urutan tanggal (anti-deadlock): dua operator pada periode
            // bersaudara menunggu satu sama lain, sehingga pemeriksaan urutan membaca keadaan yang sudah pasti.
            $siblings = FiscalPeriod::query()
                ->where('fiscal_year_id', $period->fiscal_year_id)
                ->orderBy('start_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var FiscalPeriod|null $locked */
            $locked = $siblings->firstWhere('id', $period->getKey());
            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel(FiscalPeriod::class, [$period->getKey()]);
            }

            $this->assertActorHolds($actor, $permissions);

            if ($locked->status === $to) {
                return $locked;
            }
            if ($locked->status !== $from) {
                throw ValidationException::withMessages(['status' => __('finances/fiscalPeriod.errors.status_changed', ['period' => $locked->name, 'status' => FiscalPeriod::statusLabel((string) $locked->status)])]);
            }

            // Gerbang checklist (Requirement 2.5 dan 2.8): hard close, dan soft close dari `open` (bukan pembukaan kembali).
            $runId = null;
            if ($to === FiscalPeriod::STATUS_HARD_CLOSED) {
                $runId = $this->assertCloseGate($locked, forSoftClose: false);
            } elseif ($to === FiscalPeriod::STATUS_SOFT_CLOSED && $from === FiscalPeriod::STATUS_OPEN) {
                $runId = $this->assertCloseGate($locked, forSoftClose: true);
            }
            $this->assertSequence($locked, $siblings, $to);

            $this->applyStatus($locked, $from, $to, $actor, $note, $runId);

            $changed = true;

            return $locked;
        });

        if ($changed && $this->isReopen($from, $to)) {
            $this->notifyReopened($result, $actor, (string) $note, $from, $to);
        }

        return $result;
    }

    /**
     * Transisi status satu periode oleh penutupan tahun buku (Finance Fase 6, Task 8): `soft_closed` menjadi
     * `hard_closed` saat tahun ditutup, dan `hard_closed` menjadi `soft_closed` saat tahun dibuka kembali. Tanpa izin,
     * gerbang, atau urutan: `YearEndClosingService` (izin `YearEndClosing`, gerbang periode terakhir, kunci seluruh
     * periode tahun itu) bertanggung jawab atasnya dan memanggil ini di dalam transaksinya. Riwayat transisi dan log audit
     * ditulis seperti transisi biasa; notifikasi pembukaan kembali dikirim pemanggil sesudah transaksi
     * (`notifyReopened()`).
     *
     * @param  FiscalPeriod  $locked  periode yang barisnya sudah dikunci pemanggil
     *
     * @throws ValidationException bila status asalnya bukan yang diharapkan
     */
    public function transitionForYearEnd(FiscalPeriod $locked, string $to, ?User $actor, string $reason, ?string $runId = null): void {
        $from    = (string) $locked->status;
        $allowed = [FiscalPeriod::STATUS_SOFT_CLOSED => FiscalPeriod::STATUS_HARD_CLOSED, FiscalPeriod::STATUS_HARD_CLOSED => FiscalPeriod::STATUS_SOFT_CLOSED];
        if (($allowed[$from] ?? null) !== $to) {
            throw ValidationException::withMessages(['status' => __('finances/fiscalPeriod.errors.invalid_transition', ['from' => FiscalPeriod::statusLabel($from), 'to' => FiscalPeriod::statusLabel($to)])]);
        }

        $this->applyStatus($locked, $from, $to, $actor, $reason, $runId);
    }

    /**
     * Menulis perubahan status, riwayat transisi, dan log audit satu periode yang barisnya sudah dikunci pemanggil.
     */
    private function applyStatus(FiscalPeriod $locked, string $from, string $to, ?User $actor, ?string $note, ?string $runId): void {
        $before = $this->statusSnapshot($locked);
        $now    = now();

        match (true) {
            $to === FiscalPeriod::STATUS_SOFT_CLOSED && $from === FiscalPeriod::STATUS_OPEN => $locked->forceFill([
                'status'            => $to,
                'soft_closed_at'    => $now,
                'soft_closed_by_id' => $actor?->getKey(),
                'closed_at'         => $now,
                'closed_by_id'      => $actor?->getKey(),
            ]),
            $to === FiscalPeriod::STATUS_HARD_CLOSED => $locked->forceFill([
                'status'            => $to,
                'hard_closed_at'    => $now,
                'hard_closed_by_id' => $actor?->getKey(),
                'closed_at'         => $now,
                'closed_by_id'      => $actor?->getKey(),
            ]),
            // hard_closed -> soft_closed: kembali bisa diposting oleh pemegang izin; jejak hard close dikosongkan
            // (riwayatnya ada di `fiscal_period_transitions`).
            $to === FiscalPeriod::STATUS_SOFT_CLOSED => $locked->forceFill([
                'status'            => $to,
                'hard_closed_at'    => null,
                'hard_closed_by_id' => null,
                'reopened_at'       => $now,
                'reopened_by_id'    => $actor?->getKey(),
                'reopen_reason'     => $note,
            ]),
            // soft_closed -> open
            default => $locked->forceFill([
                'status'            => $to,
                'soft_closed_at'    => null,
                'soft_closed_by_id' => null,
                'closed_at'         => null,
                'closed_by_id'      => null,
                'reopened_at'       => $now,
                'reopened_by_id'    => $actor?->getKey(),
                'reopen_reason'     => $note,
            ]),
        };
        $locked->save();

        FiscalPeriodTransition::forceCreate([
            'fiscal_period_id'    => $locked->id,
            'from_status'         => $from,
            'to_status'           => $to,
            'user_id'             => $actor?->getKey(),
            'reason'              => $note,
            'period_close_run_id' => $runId,
        ]);

        event(new AuditableModelSaved($locked, $this->auditAction($from, $to), $before, [
            ...$this->statusSnapshot($locked),
            'from'     => $from,
            'to'       => $to,
            'reason'   => $note,
            'actor_id' => $actor?->getKey(),
        ]));
    }

    private function isReopen(string $from, string $to): bool {
        return ($from === FiscalPeriod::STATUS_HARD_CLOSED && $to === FiscalPeriod::STATUS_SOFT_CLOSED)
            || ($from === FiscalPeriod::STATUS_SOFT_CLOSED && $to === FiscalPeriod::STATUS_OPEN);
    }

    private function auditAction(string $from, string $to): string {
        if ($this->isReopen($from, $to)) {
            return 'reopened';
        }

        return $to === FiscalPeriod::STATUS_HARD_CLOSED ? 'hard_closed' : 'soft_closed';
    }

    /**
     * Transisi sah (Requirement 1.2): soft close hanya dari `open`, hard close hanya dari `soft_closed`, pembukaan
     * kembali `hard_closed -> soft_closed` atau `soft_closed -> open`. Operasi pada status yang sudah menjadi
     * tujuannya diteruskan (idempoten; diputuskan di bawah kunci).
     *
     * @param  'soft_close'|'hard_close'|'reopen'  $operation
     */
    private function assertLegalTransition(string $operation, string $from, string $to): void {
        $allowedFrom = [
            'soft_close' => [FiscalPeriod::STATUS_OPEN],
            'hard_close' => [FiscalPeriod::STATUS_SOFT_CLOSED],
            'reopen'     => [FiscalPeriod::STATUS_HARD_CLOSED, FiscalPeriod::STATUS_SOFT_CLOSED],
        ];

        if (\in_array($from, $allowedFrom[$operation], true) || $from === $to && $operation !== 'reopen') {
            return;
        }

        throw ValidationException::withMessages(['status' => __('finances/fiscalPeriod.errors.invalid_transition', ['from' => FiscalPeriod::statusLabel($from), 'to' => FiscalPeriod::statusLabel($to)])]);
    }

    /**
     * @param  list<string>  $permissions
     *
     * @throws AuthorizationException
     */
    private function assertActorHolds(?User $actor, array $permissions): void {
        foreach ($permissions as $permission) {
            if ($actor === null || ! $this->userHolds($actor, $permission)) {
                throw new AuthorizationException(__('finances/fiscalPeriod.errors.permission_required', ['permission' => $permission]));
            }
        }
    }

    /**
     * Urutan antarperiode dalam tahun fiskal yang sama (D-23, setting `finance_close_sequential`, default true):
     * menutup menuntut semua periode sebelumnya sudah tertutup (soft atau lebih); membuka menuntut dimulai dari yang
     * terakhir. Tidak berlaku bila setting dimatikan.
     *
     * @param  Collection<int, FiscalPeriod>  $siblings  periode tahun itu, terurut tanggal
     */
    private function assertSequence(FiscalPeriod $target, Collection $siblings, string $to): void {
        if (! $this->closeSequential()) {
            return;
        }

        $rank        = [FiscalPeriod::STATUS_OPEN => 0, FiscalPeriod::STATUS_SOFT_CLOSED => 1, FiscalPeriod::STATUS_HARD_CLOSED => 2];
        $targetStart = $target->start_date->toDateString();
        $earlier     = $siblings->filter(fn (FiscalPeriod $other) => $other->start_date->toDateString() < $targetStart);
        $later       = $siblings->filter(fn (FiscalPeriod $other) => $other->start_date->toDateString() > $targetStart);

        if ($rank[$to] > $rank[$target->status]) {
            $blocking = $earlier->first(fn (FiscalPeriod $other) => $other->isOpen());
            if ($blocking !== null) {
                throw ValidationException::withMessages(['status' => __('finances/fiscalPeriod.errors.previous_period_open', ['period' => $target->name, 'previous' => $blocking->name])]);
            }

            return;
        }

        // Pembukaan kembali: periode setelahnya tidak boleh tertutup lebih dalam (hard) atau, untuk membuka penuh
        // ke `open`, tidak boleh tertutup sama sekali.
        $blocking = $to === FiscalPeriod::STATUS_OPEN
            ? $later->first(fn (FiscalPeriod $other) => $other->isClosed())
            : $later->first(fn (FiscalPeriod $other) => $other->isHardClosed());
        if ($blocking !== null) {
            throw ValidationException::withMessages(['status' => __('finances/fiscalPeriod.errors.later_period_closed', ['period' => $target->name, 'later' => $blocking->name])]);
        }
    }

    /**
     * Periode paling awal sebelumnya (satu tahun fiskal) yang masih `open` selama urutan penutupan aktif (D-23, setting
     * `finance_close_sequential`); null bila urutan dimatikan atau tidak ada. Dipakai halaman Tutup Periode untuk
     * menerangkan mengapa Tutup tidak dapat dilakukan; server tetap menolak lewat `assertSequence()` bila dipaksa.
     */
    public function previousOpenPeriod(FiscalPeriod $period): ?FiscalPeriod {
        if (! $this->closeSequential()) {
            return null;
        }

        return FiscalPeriod::query()
            ->where('fiscal_year_id', $period->fiscal_year_id)
            ->where('status', FiscalPeriod::STATUS_OPEN)
            ->whereDate('start_date', '<', $period->start_date->toDateString())
            ->orderBy('start_date')
            ->first();
    }

    /** Setting `finance_close_sequential` (D-23): urutan penutupan antarperiode dan antartahun. */
    public function closeSequential(): bool {
        return (bool) $this->settings->getForRead(FinanceSetting::class)->close_sequential;
    }

    /** Setting `finance_enforce_fiscal_period`: apakah status periode menolak posting. */
    public function enforcesPeriods(): bool {
        return (bool) $this->settings->getForRead(FinanceSetting::class)->enforce_fiscal_period;
    }

    /**
     * Gerbang soft close (Requirement 2.8, U-6-13) dan hard close (Requirement 2.5 dan 2.7): putaran pemeriksaan terbaru
     * periode ada, selesai, tanpa blocking yang tidak lulus, mencakup setiap check blocking terdaftar, dan tidak
     * kedaluwarsa (tidak ada jurnal baru pada periode itu sesudah putaran dimulai). Pada soft close, check yang boleh
     * ditunda sampai hard close (`closing.deferrable_for_soft_close`) tidak dihitung. Gagal tertutup di semua cabang.
     *
     * Tidak melempar dan tidak menulis apa pun: dipakai juga halaman Tutup Periode untuk mengaktifkan tombol. `problem`
     * salah satu dari `needs_run`, `run_failed`, `run_incomplete`, `run_stale` (pesan: `errors.{soft|hard}_close_{problem}`).
     *
     * `$stale` (opsional) memakai hasil kedaluwarsa yang sudah dihitung pemanggil untuk putaran terbaru, supaya halaman
     * tidak memindai jurnal dua kali; null = dihitung di sini.
     *
     * @return array{run_id: string|null, problem: string|null}
     */
    public function closeGate(FiscalPeriod $period, bool $forSoftClose, ?bool $stale = null): array {
        $run = PeriodCloseRun::query()
            ->where('fiscal_period_id', $period->getKey())
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->first();

        if ($run === null || $run->finished_at === null) {
            return ['run_id' => null, 'problem' => 'needs_run'];
        }

        $deferrable = $forSoftClose ? (array) config('finance.closing.deferrable_for_soft_close', []) : [];

        // Gagal tertutup: status putaran fail (hard close), atau ada item blocking yang tidak lulus walau status putarannya menyimpang.
        $failing = $run->items()
            ->where('severity', 'blocking')
            ->where('status', '!=', PeriodCloseRun::STATUS_PASS)
            ->when($deferrable !== [], fn ($items) => $items->whereNotIn('check_key', $deferrable))
            ->exists();
        if ($failing || (! $forSoftClose && $run->status === PeriodCloseRun::STATUS_FAIL)) {
            return ['run_id' => null, 'problem' => 'run_failed'];
        }

        // Setiap check blocking yang terdaftar sekarang (selain yang boleh ditunda) harus punya item `pass` pada putaran
        // ini; putaran tanpa item (atau dari daftar check yang lebih lama) tidak membuktikan apa pun. Tanpa check
        // blocking terdaftar: ditolak.
        $required = array_values(array_diff(app(PeriodCloseService::class)->blockingKeys(), $deferrable));
        $passed   = $run->items()->where('severity', 'blocking')->where('status', PeriodCloseRun::STATUS_PASS)->pluck('check_key')->all();
        if ($required === [] || array_diff($required, $passed) !== []) {
            return ['run_id' => null, 'problem' => 'run_incomplete'];
        }

        if ($run->stale || ($stale ?? $this->hasLedgerActivitySince($period, $run->started_at))) {
            return ['run_id' => null, 'problem' => 'run_stale'];
        }

        return ['run_id' => (string) $run->id, 'problem' => null];
    }

    /**
     * Menolak transisi tutup bila gerbangnya tidak lolos; mengembalikan id putaran untuk riwayat transisi.
     *
     * @throws ValidationException
     */
    private function assertCloseGate(FiscalPeriod $period, bool $forSoftClose): string {
        $gate = $this->closeGate($period, $forSoftClose);

        if ($gate['problem'] !== null) {
            $kind = $forSoftClose ? 'soft' : 'hard';

            throw ValidationException::withMessages(['status' => __("finances/fiscalPeriod.errors.{$kind}_close_{$gate['problem']}", ['period' => $period->name])]);
        }

        return (string) $gate['run_id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function statusSnapshot(FiscalPeriod $period): array {
        return [
            'status'         => $period->status,
            'closed_at'      => $period->closed_at?->toIso8601String(),
            'closed_by_id'   => $period->closed_by_id,
            'soft_closed_at' => $period->soft_closed_at?->toIso8601String(),
            'hard_closed_at' => $period->hard_closed_at?->toIso8601String(),
            'reopened_at'    => $period->reopened_at?->toIso8601String(),
        ];
    }

    /**
     * Notifikasi in-app ke pemegang izin `close_period` (Requirement 7.6). Dikirim SETELAH transaksi selesai dan
     * kegagalan pengirimannya tidak membatalkan pembukaan kembali (dilaporkan saja).
     */
    public function notifyReopened(FiscalPeriod $period, ?User $actor, string $reason, string $from, string $to): void {
        try {
            $holders = $this->closePeriodHolders();
            if ($holders->isNotEmpty()) {
                app(NotifyUser::class)->send($holders, new PeriodReopenedNotification($period, $actor, $reason, $from, $to));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Pengguna (yang belum dihapus) yang memegang `close_period` (bukan hanya-pembuat) lewat peran yang tidak dinonaktifkan.
     *
     * @return Collection<int, User>
     */
    private function closePeriodHolders(): Collection {
        $roleIds = RolePermission::query()
            ->where('model', FiscalPeriod::class)
            ->where('level', 0)
            ->where('only_creator', false)
            ->get(['role_id', 'permissions'])
            ->filter(fn ($rule) => ($rule->permissions['close_period'] ?? false) === true)
            ->pluck('role_id')
            ->unique()
            ->values();

        if ($roleIds->isEmpty()) {
            return collect();
        }

        return User::query()
            ->whereHas('roles', fn ($roles) => $roles->whereIn('roles.id', $roleIds->all())->where('roles.is_disabled', false))
            ->get();
    }
}
