<?php

return [
    'http' => [
        'default' => 'Terjadi kesalahan saat memproses permintaan Anda.',
        400       => 'Permintaan tidak valid. Silakan periksa data yang dikirim.',
        401       => 'Sesi Anda berakhir atau belum login. Silakan login kembali.',
        403       => 'Anda tidak memiliki izin untuk melakukan aksi ini.',
        404       => 'Data atau halaman yang diminta tidak ditemukan.',
        405       => 'Metode request tidak diizinkan untuk endpoint ini.',
        409       => 'Terjadi konflik data. Silakan muat ulang halaman dan coba lagi.',
        419       => 'Halaman kedaluwarsa. Silakan refresh lalu coba lagi.',
        422       => 'Data tidak valid. Silakan periksa kembali input Anda.',
        429       => 'Terlalu banyak permintaan. Coba lagi beberapa saat lagi.',
        500       => 'Terjadi kesalahan server internal.',
        502       => 'Server upstream sedang bermasalah.',
        503       => 'Layanan sementara tidak tersedia.',
        504       => 'Waktu tunggu ke server habis.',
    ],
    'network' => [
        'title'       => 'Koneksi gagal',
        'description' => 'Tidak dapat menghubungi server. Periksa koneksi Anda.',
    ],
    'cancel_not_allowed'      => 'Dokumen ini tidak dapat dibatalkan pada statusnya saat ini.',
    'cancel_downstream_first' => 'Batalkan dulu dokumen turunan dari dokumen ini.',
<<<<<<< Updated upstream
    'fetch_failed'            => 'Gagal memuat data. Silakan coba lagi.',
    'submit_not_draft'        => 'Dokumen yang bukan draft tidak dapat diajukan.',
    'update_not_draft'        => 'Dokumen yang bukan draft tidak dapat diubah.',
    'amend_not_allowed'       => 'Hanya dokumen yang dibatalkan atau ditolak yang dapat direvisi.',
=======
    'source_not_available' => 'Dokumen sumber tidak tersedia.',
    'fetch_failed'       => 'Gagal memuat data. Silakan coba lagi.',
    'submit_not_draft'   => 'Dokumen yang bukan draft tidak dapat diajukan.',
    'update_not_draft'   => 'Dokumen yang bukan draft tidak dapat diubah.',
    'amend_not_allowed'  => 'Hanya dokumen yang dibatalkan atau ditolak yang dapat direvisi.',
>>>>>>> Stashed changes
];
