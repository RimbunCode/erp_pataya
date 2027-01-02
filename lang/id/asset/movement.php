<?php

return [
    'cancel_from_delivery_note' => 'Perpindahan sewa, retur sewa, dan penjualan dicatat dari Delivery Note dan tidak bisa dibatalkan di sini.',
    'target_not_in_branch'      => 'Lokasi tujuan harus berada di cabang yang boleh Anda pakai.',
    'title'                     => 'Perpindahan Aset',
    'add'                       => 'Perpindahan Baru',
    'new'                       => 'Perpindahan Baru',
    'delete'                    => 'Hapus Perpindahan',
    'delete.description'        => 'Apakah Anda yakin ingin menghapus perpindahan ini?',
    'delete.confirm'            => 'Hapus',
    'cancel'                    => 'Batal',

    'asset_must_be_active'             => 'Aset :code harus berstatus Active untuk disertakan dalam perpindahan.',
    'transfer_requires_both_locations' => 'Transfer membutuhkan lokasi asal dan lokasi tujuan.',
    'issue_requires_target_location'   => 'Issue membutuhkan lokasi tujuan.',
    'receipt_requires_source_location' => 'Receipt membutuhkan lokasi asal.',
    'source_location_mismatch'         => 'Lokasi asal tidak sesuai dengan lokasi aset :code saat ini.',
    'mixed_source_branches'            => 'Semua aset dalam satu perpindahan harus berasal dari cabang yang sama.',
    'duplicate_asset'                  => 'Aset yang sama tidak boleh ada di lebih dari satu baris perpindahan.',
    'same_source_and_target'           => 'Lokasi tujuan aset :code sama dengan lokasi asalnya.',
    'same_location'                    => 'Lokasi tujuan harus berbeda dari lokasi asal.',
    'cancel_blocked_by_later_change'   => 'Perpindahan tidak dapat dibatalkan karena lokasi, pemegang, atau status aset :code sudah berubah lagi. Batalkan perpindahan yang lebih baru lebih dulu.',
    'cancel_blocked_by_asset_status'   => 'Perpindahan tidak dapat dibatalkan karena aset :code sudah tidak berstatus aktif atau diserahkan (mis. dibuang, dijual, atau disewakan).',

    'purpose' => [
        'issue'              => 'Keluar',
        'receipt'            => 'Diterima',
        'transfer'           => 'Transfer',
        'transfer_and_issue' => 'Transfer dan Keluar',
        'rent_out'           => 'Disewakan',
        'return_from_rent'   => 'Retur dari Sewa',
        'sell'               => 'Dijual',
    ],

    'columns' => [

        'canCancel' => 'Dapat Dibatalkan',

        'reference_id' => 'Dokumen Referensi',

        'reference_type'     => 'Jenis Referensi',
        'to_custodian_id'    => 'Penanggung Jawab Tujuan',
        'code'               => 'Kode',
        'purpose'            => 'Tujuan',
        'transaction_date'   => 'Tanggal Transaksi',
        'branch_id'          => 'Cabang',
        'status'             => 'Status',
        'asset_id'           => 'Aset',
        'source_location_id' => 'Lokasi Sumber',
        'target_location_id' => 'Lokasi Tujuan',
    ],
];
