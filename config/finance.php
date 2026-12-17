<?php

use App\Services\Finances\Closing\Checks\BalanceProjectionCheck;
use App\Services\Finances\Closing\Checks\DepreciationPostedCheck;
use App\Services\Finances\Closing\Checks\FxRevaluationPostedCheck;
use App\Services\Finances\Closing\Checks\LedgerIntegrityCheck;
use App\Services\Finances\Closing\Checks\LegacyUnbalancedCheck;
use App\Services\Finances\Closing\Checks\PendingDocumentsCheck;
use App\Services\Finances\Closing\Checks\PostingQueueCheck;
use App\Services\Finances\Closing\Checks\PreviousPeriodsClosedCheck;
use App\Services\Finances\Closing\Checks\RevaluationReversalPendingCheck;
use App\Services\Finances\Closing\Checks\SubledgerCheck;
use App\Services\Finances\Closing\Checks\SuspenseBalanceCheck;
use App\Services\Finances\Closing\Checks\TrialBalanceCheck;
use App\Services\Finances\Closing\Checks\UnclassifiedTaxCheck;

return [
    /*
    |--------------------------------------------------------------------------
    | Toleransi kurs tersirat pelunasan valas (Finance, keputusan pemilik produk 17 Desember 2026)
    |--------------------------------------------------------------------------
    |
    | Faktur mata uang asing yang dilunasi dengan Payment Entry mata uang dasar memakai kurs tersirat
    | `jumlah pembayaran / jumlah dialokasikan`. Bila menyimpang dari kurs master pada tanggal pembayaran lebih dari
    | persentase ini, pelunasannya wajib izin `override_exchange_rate` dan alasan (seperti kurs ketikan). Nilai bawaan 2
    | (persen) dipilih sebagai bawaan dan dapat diubah pemilik produk lewat `FINANCE_PAYMENT_IMPLIED_RATE_TOLERANCE_PERCENT`.
    */
    'payment_implied_rate_tolerance_percent' => (float) env('FINANCE_PAYMENT_IMPLIED_RATE_TOLERANCE_PERCENT', 2),

    /*
    |--------------------------------------------------------------------------
    | Ambang pengaman konversi presisi general_ledgers (Finance Fase 1, Task 8.3)
    |--------------------------------------------------------------------------
    |
    | Migration `convert_general_ledgers_amounts_to_decimal` menolak jalan bila ada baris dengan
    | |ROUND(x,4) - x| lebih besar dari ambang ini pada `debit` atau `credit` (konversi `double` ke
    | `decimal(20,4)` akan membulatkannya). Default 1e-9 setara `hit_ketat` pada
    | `finance:check-ledger-precision` (Requirement 13.1). Ambang yang lebih longgar (mis. 1e-5 = `hit_bermakna`,
    | untuk nilai sangat besar dengan derau double) hanya boleh ditetapkan oleh pemilik produk setelah meninjau
    | hasil pra-pemeriksaan.
    */
    'ledger_precision_guard_threshold' => (float) env('FINANCE_LEDGER_PRECISION_GUARD_THRESHOLD', 1e-9),

    /*
    |--------------------------------------------------------------------------
    | Posting Engine (Finance Fase 2)
    |--------------------------------------------------------------------------
    |
    | legacy_account_fallback: lapis terakhir `AccountRoleResolver` (Requirement 3.1.4): bila tidak ada akun master,
    | aturan bersyarat, maupun akun default profil, peran dicari lewat pasangan lama (root_type, account_type) dengan
    | peringatan log. DIMATIKAN sejak Task 14.1 (default `false`, disetujui pemilik produk 2026-11-21): peran yang tidak
    | terpetakan melempar `UnresolvedAccountRoleException`. Jangan menyetel
    | `FINANCE_POSTING_LEGACY_ACCOUNT_FALLBACK=true` di server; kunci ini hanya dipertahankan agar uji lapis legacy
    | resolver tetap dapat menyalakannya secara eksplisit.
    |
    | parity_retention_days: retensi `posting_parity_logs` untuk `finance:prune-parity-logs` (Requirement 11.4).
    */
    'posting' => [
        'legacy_account_fallback' => (bool) env('FINANCE_POSTING_LEGACY_ACCOUNT_FALLBACK', false),
        'parity_retention_days'   => (int) env('FINANCE_POSTING_PARITY_RETENTION_DAYS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Penutupan periode (Finance Fase 6, Task 4)
    |--------------------------------------------------------------------------
    |
    | checks: daftar kelas `PeriodCloseCheck` yang dijalankan `PeriodCloseService::runChecks()`, berurutan. Check baru
    | cukup didaftarkan di sini. Kunci (`key()`) harus unik.
    |
    | deferrable_for_soft_close: kunci check blocking yang boleh belum lulus saat soft close dan baru wajib lulus saat
    | hard close (Requirement 2.8, D-22: tutup bertahap).
    |
    | sample_limit: jumlah id contoh per check yang disimpan pada detail hasil (hanya id, tanpa kode atau jumlah).
    |
    | run_cooldown_seconds: jeda minimum antara dua putaran pemeriksaan pada periode yang sama dari halaman Tutup Periode
    | (Task 5.0; putaran berat tidak boleh diulang beruntun). 0 = tanpa jeda. Kunci per periode mencegah dua putaran
    | berjalan bersamaan.
    |
    | run_lock_seconds: batas umur kunci putaran per periode bila proses mati sebelum melepasnya (minimal 60); juga batas
    | waktu PHP (`set_time_limit`) jalur web saat putaran berjalan (hanya dinaikkan bila batas sekarang > 0 dan lebih kecil;
    | dipulihkan sesudahnya); umur kunci ditambah margin 60 detik. Di Linux waktu tunggu database tidak dihitung batas PHP,
    | dan timeout web server atau proxy (mis. `fastcgi_read_timeout`, batas proxy) tetap dapat memotong putaran di luar
    | kendali PHP: sesuaikan di server, atau jalankan lewat `finance:run-close-checks` untuk periode yang sangat besar.
    */
    'closing' => [
        'checks' => [
            PostingQueueCheck::class,
            LedgerIntegrityCheck::class,
            TrialBalanceCheck::class,
            BalanceProjectionCheck::class,
            SubledgerCheck::class,
            DepreciationPostedCheck::class,
            FxRevaluationPostedCheck::class,
            PreviousPeriodsClosedCheck::class,
            RevaluationReversalPendingCheck::class,
            PendingDocumentsCheck::class,
            UnclassifiedTaxCheck::class,
            LegacyUnbalancedCheck::class,
            SuspenseBalanceCheck::class,
        ],
        'deferrable_for_soft_close' => ['fx_revaluation_posted', 'previous_periods_closed'],
        'sample_limit'              => 20,
        'run_cooldown_seconds'      => (int) env('FINANCE_CLOSING_RUN_COOLDOWN_SECONDS', 10),
        'run_lock_seconds'          => (int) env('FINANCE_CLOSING_RUN_LOCK_SECONDS', 300),
    ],
];
