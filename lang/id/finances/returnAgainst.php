<?php

return [
    'not_a_return'                           => 'Baris asal retur hanya boleh diisi pada dokumen retur.',
    'source_required'                        => 'Baris retur wajib menunjuk baris asal pada invoice yang diretur.',
    'item_not_in_invoice'                    => 'Baris asal retur tidak ditemukan pada invoice yang diretur.',
    'row_mismatch'                           => 'Isi baris retur tidak sesuai dengan baris asal (item, satuan, atau sumber berbeda).',
    'invoice_not_returnable'                 => 'Invoice yang diretur harus sudah disetujui, belum dibatalkan, dan bukan dokumen retur.',
    'quantity_exceeds_remaining'             => 'Kuantitas retur melebihi sisa yang dapat diretur (:max).',
    'cancel_exceeds_billing_tolerance'       => 'Pembatalan retur ditolak karena mengembalikan jumlah tertagih Sales/Purchase Order atau baris penerimaan melewati toleransi kelebihan tagih (:tolerance%). Periksa faktur yang sudah menagih ulang barang ini.',
    'cancel_exceeds_billing_value_tolerance' => 'Pembatalan retur ditolak karena mengembalikan nilai tagihan Sales/Purchase Order melewati toleransi kelebihan tagih (:tolerance%). Periksa faktur yang sudah menagih ulang barang ini.',
];
