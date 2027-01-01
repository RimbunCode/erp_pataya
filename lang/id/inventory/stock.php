<?php

return [
    'title'              => 'Stok',
    'add'                => 'Tambah Stok',
    'stocks'             => 'Stok',
    'new'                => 'Stok Baru',
    'delete'             => 'Hapus Stok',
    'delete.description' => 'Apakah Anda yakin ingin menghapus stok ini?',
    'delete.confirm'     => 'Hapus',
    'cancel'             => 'Batal',
    'stock'              => 'Stok',
    'columns'            => [
        'quantity'           => 'Kuantitas',
        'rented_quantity'    => 'Kuantitas Disewa',
        'reserved_quantity'  => 'Kuantitas Dipesan',
        'incoming_quantity'  => 'Kuantitas Masuk',
        'actual_quantity'    => 'Kuantitas Nyata (Actual)',
        'ready_quantity'     => 'Kuantitas Siap',
        'projected_quantity' => 'Kuantitas Proyeksi',
    ],
    'not_in_warehouse' => 'Item :item tidak ada di stok :warehouse',
    'insufficient'     => 'Stok :item di :warehouse tinggal :available, sedangkan dibutuhkan :needed (:ordered)',
];
