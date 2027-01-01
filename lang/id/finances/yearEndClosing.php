<?php

return [
    'title' => 'Tutup Tahun',
    'name'  => 'Tutup Tahun',

    'columns' => [
        'name'           => 'Nama',
        'start_date'     => 'Tanggal Mulai',
        'end_date'       => 'Tanggal Selesai',
        'status'         => 'Status',
        'status.options' => [
            'open'   => 'Terbuka',
            'closed' => 'Ditutup',
        ],
    ],

    'description' => 'Menutup tahun buku: akun laba rugi tahun itu dinolkan oleh satu jurnal penutup dan hasil bersihnya dipindahkan ke akun laba ditahan. Semua periode tahun itu menjadi hard close. Buka kembali membalik jurnal penutup.',

    'years' => [
        'title'  => 'Tahun buku',
        'select' => 'Pilih tahun buku :year',
        'empty'  => 'Belum ada tahun buku.',
        'none'   => 'Pilih tahun buku untuk melihat pratinjau penutupan.',
        'range'  => ':start sampai :end',
    ],

    'preview' => [
        'title'          => 'Pratinjau penutupan',
        'no_permission'  => 'Anda tidak punya izin untuk melihat pratinjau penutupan.',
        'closing_date'   => 'Tanggal jurnal penutup',
        'retained'       => 'Akun laba ditahan',
        'retained_none'  => 'Belum dipetakan',
        'net_profit'     => 'Laba bersih yang dipindahkan ke laba ditahan',
        'net_loss'       => 'Rugi bersih yang dipindahkan ke laba ditahan',
        'net_zero'       => 'Hasil bersih',
        'accounts'       => 'Akun yang dinolkan',
        'closed_by'      => 'Ditutup oleh',
        'closed_at'      => 'Ditutup pada',
        'journal'        => 'Jurnal penutup',
        'no_journal'     => 'Tahun ini tidak punya saldo laba rugi, jadi ditutup tanpa jurnal.',
        'nothing'        => 'Tahun ini tidak punya saldo laba rugi: penutupan hanya mengunci periodenya dan mengubah statusnya, tanpa jurnal.',
        'already_closed' => 'Tahun buku ini sudah ditutup.',
        'periods'        => 'Periode',
        'blockers'       => 'Penutupan tertahan',
        'ready'          => 'Semua prasyarat terpenuhi. Periksa angkanya, lalu tutup tahunnya.',
        'columns'        => [
            'account' => 'Akun',
            'debit'   => 'Debit',
            'credit'  => 'Kredit',
            'balance' => 'Saldo',
            'closing' => 'Jurnal penutup',
        ],
        'accounts_table' => [
            'title'  => 'Akun laba rugi',
            'hidden' => 'Angka per akun tidak ditampilkan bagi pengguna yang dibatasi cabang tertentu, karena mencakup semua cabang.',
            'empty'  => 'Tidak ada saldo laba rugi pada tahun ini.',
            'debit'  => 'Debit :amount',
            'credit' => 'Kredit :amount',
        ],
    ],

    'actions' => [
        'close'  => 'Tutup tahun',
        'reopen' => 'Buka kembali tahun',
        'cancel' => 'Batal',
    ],

    'dialogs' => [
        'close' => [
            'title'       => 'Tutup tahun buku :year?',
            'description' => 'Jurnal penutup diposting pada :date, semua periode menjadi hard close, dan tahun menjadi ditutup. Ini hanya dapat dibatalkan dengan membuka kembali tahun itu beserta alasannya.',
            'confirm'     => 'Tutup tahun',
        ],
        'reopen' => [
            'title'              => 'Buka kembali tahun buku :year?',
            'description'        => 'Jurnal penutup dibalik dan periode terakhir menjadi soft close. Periode lain tetap hard close sampai Anda membukanya satu per satu mulai dari yang terakhir. Isi alasannya.',
            'reason'             => 'Alasan',
            'reason_placeholder' => 'Mengapa tahun ini dibuka kembali?',
            'confirm'            => 'Buka kembali tahun',
        ],
    ],

    'history' => [
        'title'     => 'Tahun yang sudah ditutup',
        'empty'     => 'Belum ada tahun yang ditutup.',
        'year'      => 'Tahun',
        'closed_at' => 'Ditutup pada',
        'closed_by' => 'Ditutup oleh',
        'journal'   => 'Jurnal penutup',
    ],

    'http' => [
        'forbidden' => 'Anda tidak punya izin untuk aksi ini.',
        'too_many'  => 'Terlalu banyak percobaan. Tunggu sebentar lalu coba lagi.',
    ],

    'messages' => [
        'closed'            => 'Tahun buku :year ditutup.',
        'closed_no_journal' => 'Tahun buku :year ditutup tanpa jurnal (tidak ada saldo laba rugi).',
        'reopened'          => 'Tahun buku :year dibuka kembali.',
    ],

    'gate' => [
        'needs_run'      => 'jalankan dulu pemeriksaan pra-penutupan pada periode terakhir',
        'run_failed'     => 'pemeriksaan pra-penutupan terbaru pada periode terakhir ada yang gagal',
        'run_incomplete' => 'pemeriksaan pra-penutupan terbaru pada periode terakhir belum lengkap',
        'run_stale'      => 'pemeriksaan pra-penutupan periode terakhir sudah usang (ada jurnal baru); jalankan lagi',
    ],

    'transition_reason'   => 'Penutupan tahun buku :year',
    'line_description'    => 'Penutupan tahun buku :year',
    'journal_description' => 'Jurnal penutup tahun buku :year',

    'errors' => [
        'permission_required'            => 'Anda memerlukan izin :permission untuk aksi ini.',
        'reason_invalid'                 => 'Alasan wajib diisi (maksimal :max karakter).',
        'preview_changed'                => 'Angkanya berubah sejak pratinjau ditampilkan. Periksa pratinjau lagi sebelum menutup.',
        'enforcement_off'                => 'Penegakan periode sedang nonaktif. Aktifkan dulu "Penegakan periode fiskal", jika tidak penutupan tahun tidak mengunci periodenya.',
        'no_periods'                     => 'Tahun buku ini belum punya periode.',
        'period_open'                    => 'Periode ini masih terbuka: :periods. Tutup dulu setiap periode (soft close atau lebih).',
        'last_period_hard_closed'        => 'Periode terakhir :period sudah hard close, jadi jurnal penutup tidak dapat diposting. Buka kembali dulu ke soft close.',
        'last_period_gate'               => 'Periode terakhir :period belum dapat di-hard-close: :reason.',
        'closing_date_uncovered'         => 'Tanggal penutupan :date tidak tercakup periode terakhir tahun ini.',
        'previous_year_open'             => 'Tahun buku :year sebelum tahun ini belum ditutup; tutup tahun secara berurutan.',
        'role_unmapped'                  => 'Akun laba ditahan belum dipetakan. Petakan dulu peran "retained_earnings" pada profil posting yang aktif.',
        'retained_earnings_not_equity'   => 'Akun yang dipetakan ke peran laba ditahan harus akun ekuitas pada neraca.',
        'accounts_unavailable'           => 'Akun laba rugi ini punya saldo tetapi tidak dapat diposting (terhapus, nonaktif, atau grup): :accounts.',
        'next_year_closed'               => 'Tahun buku :year sesudah tahun ini sudah ditutup; buka kembali dulu.',
        'closing_journal_not_reversible' => 'Jurnal penutup sudah dibalik atau tidak dapat dibalik. Periksa jurnalnya sebelum membuka kembali tahun itu.',
        'retained_earnings_unavailable'  => 'Akun yang dipetakan ke peran laba ditahan tidak dapat dipakai (terhapus, nonaktif, atau akun grup). Petakan akun ekuitas lain pada profil posting yang aktif.',
        'accounts_unavailable_hidden'    => 'Ada akun laba rugi bersaldo yang tidak dapat diposting (terhapus, nonaktif, atau grup). Minta pengguna tanpa batas cabang memeriksanya.',
        'closing_journal_missing'        => 'Jurnal penutup tahun ini tidak ditemukan. Periksa datanya sebelum membuka kembali tahun itu.',
        'closed_without_journal'         => 'Tahun ini berstatus ditutup tanpa jurnal penutup, padahal akun laba rugi tahun ini masih bersaldo (kemungkinan data lama). Periksa dengan akuntan sebelum membuka kembali tahunnya.',
        'year_changed'                   => 'Status tahun buku ini berubah saat diproses. Muat ulang halaman, lalu coba lagi.',
        'lock_conflict'                  => 'Ada posting atau penutupan lain yang sedang berjalan pada data yang sama, sehingga proses ini dibatalkan dan tidak ada yang tersimpan. Coba lagi sebentar lagi.',
    ],
    'and_more' => 'dan :count lainnya',
];
