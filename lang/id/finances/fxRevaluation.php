<?php

return [
    'title' => 'Revaluasi Kurs',
    'name'  => 'Revaluasi Kurs',

    'columns' => [
        'as_of_date'     => 'Per Tanggal',
        'rate_type'      => 'Tipe Kurs',
        'scope'          => 'Cakupan',
        'status'         => 'Status',
        'status.options' => [
            'posted'   => 'Diposting',
            'reversed' => 'Dibalik',
        ],
        'reverse_on' => 'Dibalik Pada',
        'total_gain' => 'Total Untung Belum Terealisasi',
        'total_loss' => 'Total Rugi Belum Terealisasi',
    ],

    'description' => 'Menilai ulang piutang, utang, dan kas/bank bermata uang asing ke kurs penutup di akhir periode. Selisihnya diakui sebagai selisih kurs belum terealisasi dan dibalik otomatis pada hari pertama periode berikutnya.',

    'periods' => [
        'title'  => 'Periode',
        'select' => 'Pilih periode :period',
        'empty'  => 'Belum ada periode fiskal.',
        'none'   => 'Pilih periode untuk melihat pratinjau revaluasi.',
        'range'  => ':start sampai :end',
    ],

    'preview' => [
        'title'          => 'Pratinjau revaluasi',
        'no_permission'  => 'Anda tidak memiliki izin untuk melihat pratinjau revaluasi.',
        'as_of'          => 'Per tanggal',
        'rate_type'      => 'Tipe kurs',
        'base_currency'  => 'Mata uang dasar',
        'reverse_on'     => 'Dibalik pada',
        'next_period'    => 'Periode pembalik',
        'gain'           => 'Untung belum terealisasi',
        'loss'           => 'Rugi belum terealisasi',
        'count'          => 'Pos yang disesuaikan',
        'complete'       => 'Revaluasi lengkap: tidak ada penyesuaian yang tersisa.',
        'missing_rates'  => 'Kurs closing belum ada untuk :currencies pada tanggal :date atau sebelumnya dalam batas :days hari. Isi di halaman Kurs (tipe closing); kurs terbaru pada atau sebelum akhir periode yang dipakai.',
        'stale_rates'    => 'Kurs closing bertanggal sebelum akhir periode :date dipakai: :rates. Tidak ada kurs closing yang bertanggal tepat akhir periode untuk mata uang tersebut.',
        'missing_link'   => 'Buka halaman Kurs',
        'unmapped_roles' => 'Peran akun belum dipetakan di Posting Profile: :roles.',
        'skipped'        => ':count uang muka valas belum dicakup revaluasi.',
        'blockers'       => [
            'no_base_currency'     => 'Mata uang dasar belum diatur.',
            'period_hard_closed'   => 'Periode sudah hard close; buka kembali lebih dulu.',
            'next_period_missing'  => 'Periode berikutnya belum ada; buat periodenya (atau tahun fiskal berikutnya) agar pembalikan otomatis dapat diposting.',
            'next_period_not_open' => 'Periode berikutnya tidak berstatus terbuka, sehingga pembalikan otomatis tidak dapat diposting.',
            'role_unmapped'        => 'Peran akun untung/rugi belum terealisasi belum dipetakan di Posting Profile.',

            'already_posted' => 'Revaluasi periode ini sudah diposting. Balik revaluasi itu lebih dulu bila perlu merevaluasi ulang.',

            'previous_reversal_pending' => 'Pembalikan revaluasi periode sebelumnya belum diposting. Balik dulu revaluasi itu (otomatis, atau manual di riwayat di bawah) sebelum merevaluasi periode ini.',
        ],
        'summary' => [
            'title' => 'Ringkasan per jenis pos',
        ],
        'positions' => [
            'title'  => 'Rincian pos',
            'empty'  => 'Tidak ada pos valas yang perlu disesuaikan.',
            'hidden' => 'Rincian per dokumen dan pihak hanya tampil bagi pengguna tanpa batas cabang; ringkasan tetap ditampilkan.',
        ],
        'columns' => [
            'kind'       => 'Jenis',
            'account'    => 'Akun',
            'party'      => 'Pihak',
            'document'   => 'Dokumen',
            'currency'   => 'Mata uang',
            'foreign'    => 'Jumlah asing',
            'carrying'   => 'Nilai tercatat',
            'target'     => 'Nilai kurs penutup',
            'adjustment' => 'Penyesuaian',
            'rate'       => 'Kurs',
            'rate_date'  => 'Tanggal kurs',
            'count'      => 'Jumlah pos',
        ],
        'kinds' => [
            'receivable' => 'Piutang',
            'payable'    => 'Utang',
            'cash_bank'  => 'Kas/bank',
        ],
        'non_revaluable' => [
            'title'   => 'Pos yang tidak dapat direvaluasi',
            'note'    => 'Dilewati dan dilaporkan; nilai asingnya tidak ditebak.',
            'reasons' => [
                'lines_without_foreign' => 'Ada baris tanpa jumlah asing (:count).',
                'account_unavailable'   => 'Akun terhapus atau nonaktif.',
                'no_control_line'       => 'Tidak ada baris akun kontrol dokumen.',
                'sign_mismatch'         => 'Sisi saldo dokumen tidak sesuai jenisnya.',
            ],
        ],
    ],

    'actions' => [
        'post'    => 'Posting revaluasi',
        'reverse' => 'Balik manual',
        'cancel'  => 'Batal',
    ],

    'dialogs' => [
        'post' => [
            'title'       => 'Posting revaluasi :period',
            'description' => 'Jurnal revaluasi akan diposting per :date dan otomatis dibalik pada :reverse. Yang diposting adalah isi pratinjau yang sedang Anda lihat.',
            'confirm'     => 'Posting',
        ],
        'reverse' => [
            'title'              => 'Balik revaluasi :period',
            'description'        => 'Jurnal pembalik diposting pada tanggal pembalik terjadwal (:reverse). Alasan wajib diisi.',
            'reason'             => 'Alasan',
            'reason_placeholder' => 'Mengapa revaluasi dibalik manual?',
            'confirm'            => 'Balik',
        ],
    ],

    'history' => [
        'title'    => 'Riwayat revaluasi',
        'empty'    => 'Belum ada revaluasi yang diposting.',
        'period'   => 'Periode',
        'as_of'    => 'Per tanggal',
        'status'   => 'Status',
        'reverse'  => 'Dibalik pada',
        'gain'     => 'Untung',
        'loss'     => 'Rugi',
        'journal'  => 'Jurnal',
        'reversal' => 'Jurnal pembalik',
        'by'       => 'Oleh',
        'actions'  => 'Aksi',
    ],

    'command' => [
        'done' => 'Revaluasi dibalik: :reversed; masih tertinggal: :remaining.',
    ],

    'http' => [
        'forbidden' => 'Anda tidak memiliki izin untuk aksi ini.',
        'too_many'  => 'Terlalu banyak permintaan. Coba lagi sebentar lagi.',
    ],

    'messages' => [
        'posted'   => 'Revaluasi periode :period diposting.',
        'reversed' => 'Revaluasi periode :period dibalik.',
    ],

    'errors' => [
        'permission_required'       => 'Anda tidak memiliki izin untuk memposting atau membalik revaluasi kurs.',
        'branch_limited'            => 'Revaluasi kurs bersifat lintas cabang, jadi hanya pengguna tanpa batas cabang yang dapat memposting atau membaliknya. Pilih cabang utama (semua cabang) di pemilih cabang, atau minta pengguna tanpa batas cabang melakukannya.',
        'scope_unsupported'         => 'Cakupan revaluasi ini belum didukung.',
        'already_posted'            => 'Revaluasi periode :period sudah diposting. Balik revaluasi sebelumnya lebih dulu bila perlu merevaluasi ulang.',
        'lock_conflict'             => 'Revaluasi bertabrakan dengan posting lain yang sedang berjalan pada akun yang sama. Tidak ada yang tersimpan; coba posting lagi sebentar lagi.',
        'preview_changed'           => 'Isi revaluasi berubah sejak pratinjau dimuat. Muat ulang pratinjau lalu posting lagi.',
        'nothing_to_post'           => 'Tidak ada penyesuaian yang perlu diposting.',
        'missing_rates'             => 'Kurs closing bertanggal :date atau sebelumnya (dalam batas :days hari) belum ada untuk: :currencies. Isi di halaman Kurs.',
        'no_base_currency'          => 'Mata uang dasar belum diatur.',
        'period_hard_closed'        => 'Periode sudah hard close; buka kembali lebih dulu.',
        'next_period_missing'       => 'Periode berikutnya belum ada; buat periodenya agar pembalikan otomatis dapat diposting.',
        'next_period_not_open'      => 'Periode berikutnya tidak berstatus terbuka, sehingga pembalikan otomatis tidak dapat diposting.',
        'role_unmapped'             => 'Peran akun belum dipetakan di Posting Profile: :roles.',
        'previous_reversal_pending' => 'Pembalikan revaluasi periode sebelumnya belum diposting. Balik dulu revaluasi itu sebelum merevaluasi periode :period.',
        'reason_invalid'            => 'Alasan wajib diisi (maksimal :max karakter).',
        'not_reversible'            => 'Revaluasi ini tidak dapat dibalik.',
        'reverse_period_missing'    => 'Periode untuk tanggal pembalik :date belum ada.',
        'reverse_period_closed'     => 'Periode untuk tanggal pembalik :date sudah hard close; buka kembali lebih dulu.',
    ],

    'journal_description' => 'Revaluasi kurs belum terealisasi periode :period (per :date)',
    'line_description'    => 'Revaluasi :currency @:rate :reference',
    'counter_gain'        => 'Untung kurs belum terealisasi',
    'counter_loss'        => 'Rugi kurs belum terealisasi',
    'auto_reverse_reason' => 'Pembalikan otomatis revaluasi kurs',
];
