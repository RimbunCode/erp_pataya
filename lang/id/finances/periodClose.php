<?php

return [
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
            'name'       => 'Revaluasi FX belum terealisasi',
            'no_balance' => 'Tidak ada saldo mata uang asing pada akhir periode; revaluasi tidak diperlukan.',
            'pass'       => 'Revaluasi FX belum terealisasi periode ini sudah diposting.',
            'fail'       => ':count saldo mata uang asing pada akhir periode, tetapi revaluasi FX belum terealisasi belum diposting.',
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
