<?php

return [
    'title'           => 'Kelola Pelanggan (Customer)',
    'add'             => 'Tambah Pelanggan',
    'basic_info'      => 'Informasi Dasar',
    'customers'       => 'Pelanggan',
    'customer_detail' => 'Detail Pelanggan',
    'address'         => 'Alamat Pelanggan',
    'branches'        => 'Cabang',
    'new'             => 'Pelanggan Baru',
    'errors'          => [
        'branch_in_use' => 'Cabang :branch sudah dipakai dokumen sehingga tidak bisa dihapus. Nonaktifkan saja.',
    ],
    'columns' => [
        'name'                    => 'Nama',
        'phone'                   => 'Telepon',
        'email'                   => 'Email',
        'address'                 => 'Alamat',
        'street'                  => 'Jalan',
        'city'                    => 'Kota',
        'province'                => 'Provinsi',
        'zip_code'                => 'Kode Pos',
        'country'                 => 'Negara',
        'country.placeholder'     => 'Pilih negara',
        'vat'                     => 'Nomor PPN (VAT)',
        'is_internal'             => 'Pelanggan Internal',
        'is_disabled'             => 'Nonaktif',
        'created_at'              => 'Dibuat pada',
        'is_disabled.placeholder' => 'Pilih status',
        'is_disabled.options'     => [
            'active'   => 'Aktif',
            'disabled' => 'Nonaktif',
        ],
        'branch_name' => 'Nama Cabang',
    ],
];
