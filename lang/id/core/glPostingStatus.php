<?php

return [
    'title'                => 'Status Posting GL',
    'name'                 => 'Status Posting GL',
    'retry'                => 'Coba Lagi',
    'zero_total_retry'     => 'Nilai posting receipt ini 0 sehingga jurnal tidak dapat dibuat. Periksa nilai baris receipt dan valuasi stok terlebih dulu.',
    'retry_failed'         => 'Posting ulang gagal: :error',
    'source_missing_retry' => 'Dokumen sumber posting ini sudah tidak ada sehingga tidak dapat dicoba ulang.',
    'unsupported_retry'    => 'Jenis dokumen ini tidak dapat dicoba ulang dari sini.',
    'legacy_invoice_retry' => 'Faktur ini disetujui sebelum nilai jurnal stoknya dicatat sehingga posting tidak dapat dicoba ulang dari sini. Koreksi jurnalnya secara manual.',

    'columns' => [
        'referenceable_type' => 'Tipe Dokumen',
        'referenceable'      => 'Dokumen',
        'status'             => 'Status',
        'retry_count'        => 'Jumlah Percobaan',
        'last_error'         => 'Error Terakhir',
        'posted_at'          => 'Waktu Posting',
        'created_at'         => 'Waktu Dibuat',
    ],
    'safe_error' => [
        'database' => 'Kesalahan basis data saat posting. Rincian ada di log aplikasi.',
    ],
];
