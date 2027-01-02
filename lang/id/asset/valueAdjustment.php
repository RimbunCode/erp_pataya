<?php

return [
    'cancel_blocked_disposed'      => 'Penyesuaian nilai tidak bisa dibatalkan karena aset :code sudah dibuang, dijual, atau dibatalkan. Batalkan dulu dokumen pelepasannya.',
    'cancel_blocked_below_salvage' => 'Penyesuaian nilai tidak bisa dibatalkan karena nilai buku aset :code akan turun di bawah nilai sisa.',
    'title'                        => 'Penyesuaian Nilai Aset',
    'add'                          => 'Penyesuaian Nilai Baru',
    'new'                          => 'Penyesuaian Nilai Baru',
    'delete'                       => 'Hapus Penyesuaian Nilai',
    'delete.description'           => 'Apakah Anda yakin ingin menghapus penyesuaian nilai ini?',
    'delete.confirm'               => 'Hapus',
    'cancel'                       => 'Batal',

    'account_not_found' => 'Akun GL tidak ditemukan untuk kategori/cabang aset ini. Lengkapi konfigurasi AssetCategoryAccount terlebih dahulu.',

    'columns' => [
        'code'                  => 'Kode',
        'asset_id'              => 'Aset',
        'asset'                 => 'Aset',
        'date'                  => 'Tanggal',
        'current_asset_value'   => 'Nilai Aset Saat Ini',
        'new_asset_value'       => 'Nilai Aset Baru',
        'difference_amount'     => 'Selisih',
        'difference_account_id' => 'Akun Selisih',
        'status'                => 'Status',
    ],
];
