<?php

return [
    'title'       => 'Tutup Periode',
    'name'        => 'Tutup Periode',
    'description' => 'Jalankan pemeriksaan pra-penutupan, lalu tutup periode bertahap: soft close, kemudian hard close. Periode yang sudah ditutup dapat dibuka kembali dengan alasan.',

    'status' => [
        'pass' => 'Lulus',
        'warn' => 'Peringatan',
        'fail' => 'Gagal',
    ],
    'severity' => [
        'blocking' => 'Blocking',
        'warning'  => 'Peringatan',
    ],

    'banner' => [
        'enforcement_title'       => 'Penegakan periode fiskal belum aktif',
        'enforcement_description' => 'Soft close dan hard close tetap dicatat, tetapi selama penegakan nonaktif sistem masih menerima posting ke periode yang sudah ditutup. Aktifkan penegakan di halaman Periode Fiskal agar penutupan berlaku.',
        'enforcement_link'        => 'Buka halaman Periode Fiskal',
    ],

    'periods' => [
        'title'  => 'Periode',
        'empty'  => 'Belum ada tahun fiskal. Buat satu di halaman Periode Fiskal.',
        'select' => 'Pilih periode :period',
        'none'   => 'Pilih satu periode untuk melihat hasil pemeriksaannya.',
        'range'  => ':start s.d. :end',
    ],

    'actions' => [
        'run_checks'  => 'Jalankan Pemeriksaan',
        'soft_close'  => 'Soft Close',
        'hard_close'  => 'Hard Close',
        'reopen'      => 'Buka Kembali',
        'override'    => 'Override',
        'cancel'      => 'Batal',
        'close_panel' => 'Tutup',
    ],

    'dialogs' => [
        'soft_close' => [
            'title'              => 'Soft Close Periode',
            'description'        => 'Periode :period ditutup untuk posting biasa. Hanya pengguna dengan izin posting saat soft close yang masih dapat memposting jurnal ke periode ini.',
            'reason'             => 'Alasan (opsional)',
            'reason_placeholder' => 'Mengapa periode ini ditutup?',
            'confirm'            => 'Soft Close Periode',
        ],
        'hard_close' => [
            'title'              => 'Hard Close Periode',
            'description'        => 'Periode :period tidak akan menerima posting sama sekali. Satu-satunya jalan sesudahnya adalah membukanya kembali dengan alasan. Hard close memerlukan izin close_period dan hard_close_period.',
            'reason'             => 'Alasan (wajib)',
            'reason_placeholder' => 'Mengapa periode ini di-hard close?',
            'confirm'            => 'Hard Close Periode',
        ],
        'reopen' => [
            'title'              => 'Buka Kembali Periode',
            'description'        => 'Periode hard close menjadi soft close; periode soft close menjadi terbuka. Pemegang izin close_period diberi tahu. Alasan wajib diisi.',
            'reason'             => 'Alasan (wajib)',
            'reason_placeholder' => 'Mengapa periode ini dibuka kembali?',
            'confirm'            => 'Buka Kembali Periode',
        ],
        'override' => [
            'title'              => 'Override Peringatan',
            'description'        => 'Peringatan ":check" diakui dan dicatat bersama alasan Anda. Hanya peringatan yang dapat di-override; pemeriksaan blocking tidak.',
            'reason'             => 'Alasan (wajib)',
            'reason_placeholder' => 'Mengapa peringatan ini dapat diabaikan?',
            'confirm'            => 'Override Peringatan',
        ],
    ],

    'run' => [
        'title'        => 'Hasil Pemeriksaan',
        'success'      => 'Pemeriksaan selesai: :status.',
        'none'         => 'Belum ada pemeriksaan untuk periode ini. Jalankan pemeriksaan untuk melihat kesiapan penutupan.',
        'status'       => 'Hasil putaran',
        'started_at'   => 'Dimulai',
        'finished_at'  => 'Selesai',
        'triggered_by' => 'Dijalankan oleh',
        'stale'        => 'Hasil ini sudah kedaluwarsa karena ada jurnal baru atau perubahan sesudahnya. Jalankan pemeriksaan lagi sebelum menutup atau meng-override.',
        'hard_closed'  => 'Periode di-hard close; hasil terkunci sampai periode dibuka kembali dan diperiksa ulang.',
        'unfinished'   => 'Putaran pemeriksaan terakhir sedang berjalan atau tidak selesai (prosesnya terhenti). Hasilnya tidak dipakai; jalankan pemeriksaan lagi.',
    ],

    'checklist' => [
        'details'         => 'Rincian',
        'overridden'      => 'Di-override oleh :user: :reason',
        'overridden_anon' => 'Di-override: :reason',
        'open_link'       => 'Buka daftar penyebab',
    ],

    'gate' => [
        'soft' => [
            'needs_run'            => 'Soft close memerlukan satu putaran pemeriksaan yang sudah selesai. Jalankan pemeriksaan lebih dulu.',
            'run_failed'           => 'Ada pemeriksaan blocking yang gagal. Perbaiki penyebabnya lalu jalankan pemeriksaan lagi.',
            'run_incomplete'       => 'Putaran terbaru tidak mencakup semua pemeriksaan blocking. Jalankan pemeriksaan lagi.',
            'run_stale'            => 'Putaran terbaru sudah kedaluwarsa. Jalankan pemeriksaan lagi.',
            'previous_period_open' => 'Periode :previous masih terbuka. Tutup periode secara berurutan, mulai dari yang paling awal.',
        ],
        'hard' => [
            'needs_run'            => 'Hard close memerlukan satu putaran pemeriksaan yang sudah selesai. Jalankan pemeriksaan lebih dulu.',
            'run_failed'           => 'Ada pemeriksaan blocking yang gagal. Perbaiki penyebabnya lalu jalankan pemeriksaan lagi.',
            'run_incomplete'       => 'Putaran terbaru tidak mencakup semua pemeriksaan blocking. Jalankan pemeriksaan lagi.',
            'run_stale'            => 'Putaran terbaru sudah kedaluwarsa. Jalankan pemeriksaan lagi.',
            'previous_period_open' => 'Periode :previous masih terbuka. Tutup periode secara berurutan, mulai dari yang paling awal.',
        ],
    ],

    'http' => [
        'too_many'  => 'Terlalu banyak permintaan. Coba lagi sebentar.',
        'forbidden' => 'Izin Anda untuk aksi ini sudah dicabut atau berubah. Muat ulang halaman.',
    ],

    'history' => [
        'title'   => 'Riwayat Transisi',
        'empty'   => 'Belum ada transisi status untuk periode ini.',
        'when'    => 'Waktu',
        'from'    => 'Dari',
        'to'      => 'Ke',
        'user'    => 'Oleh',
        'reason'  => 'Alasan',
        'no_user' => '-',
    ],

    'hard_close' => [
        'success' => 'Periode :period di-hard close.',
    ],
    'override' => [
        'success' => 'Peringatan di-override dan dicatat.',
    ],

    'links' => [
        'default'                     => 'Buka daftar',
        'journals_index'              => 'Jurnal',
        'gl_posting_statuses_index'   => 'Status Posting',
        'reports_trialBalance'        => 'Neraca Saldo',
        'reports_receivableAging'     => 'Umur Piutang',
        'reports_payableAging'        => 'Umur Utang',
        'fiscalPeriods_index'         => 'Periode Fiskal',
        'salesInvoices_index'         => 'Faktur Penjualan',
        'purchaseInvoices_index'      => 'Faktur Pembelian',
        'paymentEntries_index'        => 'Pembayaran',
        'deliveryNotes_index'         => 'Surat Jalan',
        'purchaseReceipts_index'      => 'Penerimaan Pembelian',
        'stockEntries_index'          => 'Pergerakan Stok',
        'assetValueAdjustments_index' => 'Penyesuaian Nilai Aset',
        'taxes_index'                 => 'Pajak',
        'assets_index'                => 'Aset',
        'exchangeRates_index'         => 'Kurs',
        'fxRevaluations_index'        => 'Revaluasi Kurs',
    ],

    'hints' => [
        'balance_projection' => 'Perbaikannya adalah membangun ulang proyeksi saldo dengan perintah finance:rebuild-balances (dijalankan administrator), lalu jalankan pemeriksaan lagi.',
    ],

    'checks' => [
        'posting_queue' => [
            'name' => 'Antrean posting',
            'pass' => 'Tidak ada posting GL yang masih pending atau gagal.',
            'fail' => ':count posting GL masih pending atau gagal; dokumennya belum masuk ke buku besar sampai diposting.',
        ],
        'ledger_integrity' => [
            'name' => 'Integritas buku besar',
            'pass' => 'Semua jurnal periode seimbang dan konsisten.',
            'fail' => ':count pelanggaran integritas buku besar pada periode.',
        ],
        'trial_balance' => [
            'name' => 'Neraca saldo',
            'pass' => 'Neraca saldo seimbang sampai akhir periode.',
            'fail' => 'Neraca saldo tidak seimbang sampai akhir periode.',
        ],
        'balance_projection' => [
            'name' => 'Proyeksi saldo',
            'pass' => 'Proyeksi saldo periode sama dengan buku besar.',
            'fail' => ':count selisih antara proyeksi saldo dan buku besar pada periode; jalankan pembangunan ulang saldo lebih dulu.',
        ],
        'subledger' => [
            'name' => 'Sub-ledger piutang/utang',
            'pass' => 'Sub-ledger piutang dan utang cocok dengan buku besar pada akhir periode.',
            'fail' => ':count pelanggaran sub-ledger pada akhir periode.',
        ],
        'depreciation_posted' => [
            'name' => 'Depresiasi aset',
            'pass' => 'Semua jadwal depresiasi sampai akhir periode sudah diposting.',
            'fail' => ':count jadwal depresiasi sampai akhir periode belum diposting.',
        ],
        'fx_revaluation_posted' => [
            'name'          => 'Revaluasi FX belum terealisasi',
            'no_balance'    => 'Tidak ada saldo mata uang asing pada akhir periode; revaluasi tidak diperlukan.',
            'pass'          => 'Revaluasi FX belum terealisasi periode ini lengkap: tidak ada penyesuaian yang tersisa.',
            'fail'          => ':count pos mata uang asing masih perlu disesuaikan; posting revaluasi FX belum terealisasi periode ini.',
            'missing_rates' => 'Kurs closing pada atau sebelum akhir periode (dalam batas umur kurs) belum ada untuk :count mata uang; isi di halaman Kurs lalu periksa ulang.',
        ],
        'previous_periods_closed' => [
            'name'         => 'Periode sebelumnya tertutup',
            'not_required' => 'Penutupan berurutan dimatikan; periode sebelumnya tidak wajib tertutup.',
            'pass'         => 'Semua periode sebelumnya di tahun fiskal ini sudah tertutup.',
            'fail'         => ':count periode sebelumnya di tahun fiskal ini masih terbuka.',
        ],
        'revaluation_reversal_pending' => [
            'name' => 'Pembalikan revaluasi tertunda',
            'pass' => 'Tidak ada revaluasi FX belum terealisasi yang menunggu dibalik.',
            'fail' => ':count revaluasi FX belum terealisasi seharusnya sudah dibalik sampai akhir periode ini tetapi belum.',
        ],
        'pending_documents' => [
            'name' => 'Dokumen belum disetujui',
            'pass' => 'Tidak ada dokumen belum disetujui yang bertanggal di periode ini.',
            'warn' => ':count dokumen belum disetujui (draf atau menunggu persetujuan) bertanggal di periode ini.',
        ],
        'unclassified_tax' => [
            'name' => 'Pajak belum diklasifikasi',
            'pass' => 'Tidak ada pajak belum diklasifikasi yang dipakai pada invoice periode ini.',
            'warn' => ':count invoice periode ini memakai pajak yang belum diklasifikasi.',
        ],
        'legacy_unbalanced' => [
            'name' => 'Jurnal lama tak seimbang',
            'pass' => 'Tidak ada jurnal lama tak seimbang yang bertanggal di periode ini.',
            'warn' => ':count jurnal lama tak seimbang bertanggal di periode ini.',
        ],
        'suspense_balance' => [
            'name'    => 'Saldo akun penampung',
            'pass'    => 'Saldo akun penampung nol pada akhir periode ini.',
            'warn'    => 'Akun penampung masih bersaldo pada akhir periode ini; klasifikasikan transaksinya ke akun yang sebenarnya.',
            'skipped' => 'Dilewati: peran Akun Penampung belum dipetakan. Petakan di halaman Posting Profile (peran "suspense") bila perusahaan memakai akun penampung.',
        ],
    ],

    'errors' => [
        'check_crashed'            => 'Pemeriksaan tidak dapat diselesaikan; lihat log aplikasi.',
        'override_reason_required' => 'Alasan wajib diisi untuk meng-override peringatan.',
        'override_reason_too_long' => 'Alasan tidak boleh lebih dari :max karakter.',
        'run_not_found'            => 'Putaran pemeriksaan tidak ditemukan untuk periode ini.',
        'run_outdated'             => 'Hanya putaran pemeriksaan terbaru yang masih berlaku yang dapat dipakai; jalankan pemeriksaan lagi.',
        'item_not_found'           => 'Pemeriksaan tidak ditemukan pada putaran ini.',
        'period_hard_closed'       => 'Periode sudah di-hard close; buka kembali dan jalankan pemeriksaan lagi sebelum mengubah hasil.',
        'not_overridable'          => 'Hanya peringatan yang perlu perhatian yang dapat di-override; pemeriksaan blocking tidak dapat di-override.',
        'run_hard_closed'          => 'Periode sudah di-hard close; buka kembali lebih dulu sebelum menjalankan pemeriksaan.',
        'run_in_progress'          => 'Pemeriksaan untuk periode ini sedang berjalan; tunggu sampai selesai.',
        'run_too_soon'             => 'Pemeriksaan baru saja dijalankan; tunggu :seconds detik sebelum menjalankannya lagi.',
    ],

    'command' => [
        'running'          => 'Menjalankan pemeriksaan pra-penutupan untuk periode :period.',
        'period_not_found' => 'Periode ":period" tidak ditemukan.',
        'period_ambiguous' => 'Lebih dari satu periode bernama ":period"; pakai id periode.',
        'result'           => 'Hasil: :status.',
        'json_failed'      => 'Hasil tidak dapat dikodekan sebagai JSON; putaran sudah tersimpan, pakai keluaran tabel.',
        'blocking_failed'  => 'Pemeriksaan blocking gagal; periode tidak dapat ditutup sebelum lulus.',
    ],
];
