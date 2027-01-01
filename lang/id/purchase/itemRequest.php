<?php

return [
    'title'     => 'Permintaan Barang',
    'empty'     => 'Tidak ada kebutuhan barang yang kurang.',
    'selectRow' => 'Pilih baris',
    'actions'   => [
        'createPurchaseRequest' => 'Buat PR',
        'createPurchaseOrder'   => 'Buat PO',
        'moreActions'           => 'Aksi lainnya',
    ],
    'filters' => [
        'warehouse'      => 'Gudang',
        'allWarehouses'  => 'Semua Gudang',
        'branch'         => 'Cabang',
        'allBranches'    => 'Semua Cabang',
        'sourceType'     => 'Dokumen Sumber',
        'allSourceTypes' => 'Semua Dokumen Sumber',
    ],
    'columns' => [
        'item'      => 'Barang',
        'source'    => 'Sumber',
        'warehouse' => 'Gudang',
        'branch'    => 'Cabang',
        'required'  => 'Dibutuhkan',
        'covered'   => 'Sudah Dicover',
        'available' => 'Tersedia',
        'shortage'  => 'Kekurangan',
    ],
];
