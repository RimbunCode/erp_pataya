<?php

return [
    'title'              => 'Kategori Aset',
    'add'                => 'Tambah Kategori Aset',
    'categories'         => 'Kategori Aset',
    'new'                => 'Kategori Aset Baru',
    'delete'             => 'Hapus Kategori Aset',
    'delete.description' => 'Apakah Anda yakin ingin menghapus kategori aset ini?',
    'delete.confirm'     => 'Hapus',
    'cancel'             => 'Batal',
    'category'           => 'Kategori Aset',
    'columns'            => [
        'category_name'            => 'Nama Kategori',
        'non_depreciable_category' => 'Tidak Disusutkan',
        'enable_cwip_accounting'   => 'Aktifkan Akuntansi CWIP',
    ],
    'accounts' => [
        'title'   => 'Akun per Cabang',
        'columns' => [
            'branch'                           => 'Cabang',
            'fixed_asset_account'              => 'Akun Aset Tetap',
            'accumulated_depreciation_account' => 'Akumulasi Penyusutan',
            'depreciation_expense_account'     => 'Beban Penyusutan',
            'capital_work_in_progress_account' => 'Akun CWIP',
            'gain_loss_disposal_account'       => 'Laba/Rugi Pelepasan',
        ],
    ],
];
