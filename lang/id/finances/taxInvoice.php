<?php

return [
    'transaction_code' => [
        'options' => [
            '01' => '01 - Penyerahan yang terutang PPN (selain kode 04-09)',
            '02' => '02 - Penyerahan kepada Pemungut PPN Bendaharawan Pemerintah',
            '03' => '03 - Penyerahan kepada Pemungut PPN Selain Bendaharawan Pemerintah',
            '04' => '04 - DPP Nilai Lain',
            '07' => '07 - Penyerahan yang PPN-nya Tidak Dipungut',
            '08' => '08 - Penyerahan yang PPN-nya Dibebaskan',
            '09' => '09 - Penyerahan Aset (Pasal 16D)',
            '10' => '10 - Penyerahan dengan Tarif Lain',
        ],
    ],
    // Aksi Faktur Pajak hasil Coretax (spek finance-tax-invoice-issue). ERP hanya mencatat hasilnya.
    'errors' => [
        'status_not_allowed'  => 'Faktur Pajak hanya dapat dicatat pada faktur yang sudah disetujui dan belum dibatalkan.',
        'is_return'           => 'Faktur retur tidak dapat diberi Faktur Pajak.',
        'already_recorded'    => 'Faktur Pajak sudah tercatat.',
        'serial_format'       => 'Nomor Faktur Pajak hanya boleh berisi angka, titik, dan tanda hubung, paling banyak 32 karakter.',
        'serial_duplicate'    => 'Nomor Faktur Pajak ini sudah pernah dicatat.',
        'code_invalid'        => 'Kode transaksi Faktur Pajak tidak valid.',
        'date_before_invoice' => 'Tanggal Faktur Pajak tidak boleh sebelum tanggal faktur (:date).',
        'date_in_future'      => 'Tanggal Faktur Pajak tidak boleh sesudah hari ini.',
        'zero_ppn'            => 'Faktur ini tidak punya PPN. Faktur Pajak hanya dapat dicatat dengan kode transaksi 07 atau 08.',
        'no_active'           => 'Faktur ini tidak punya Faktur Pajak aktif.',
        'no_history'          => 'Faktur Pajak pada faktur ini tidak punya riwayat (data lama), sehingga tidak dapat ditandai dibatalkan atau diganti dari sini.',
        'no_replace_target'   => 'Tidak ada Faktur Pajak aktif yang dapat diganti pada faktur ini atau faktur asal revisinya.',
        'ambiguous_target'    => 'Lebih dari satu Faktur Pajak aktif ditemukan pada faktur asal revisi ini, sehingga yang diganti tidak dapat ditentukan.',
    ],
    'success' => [
        'recorded'       => 'Faktur Pajak dicatat.',
        'canceled'       => 'Faktur Pajak ditandai dibatalkan.',
        'replaced'       => 'Faktur Pajak pengganti dicatat.',
        'input_recorded' => 'Faktur Pajak Masukan dicatat.',
    ],
];
