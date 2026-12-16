<?php

return [
    'title' => 'Peran Akun',

    'roles' => [
        'receivable'                    => 'Piutang',
        'payable'                       => 'Hutang',
        'revenue'                       => 'Pendapatan',
        'cost_of_goods_sold'            => 'Harga Pokok Penjualan',
        'stock'                         => 'Persediaan',
        'stock_received_but_not_billed' => 'Stok Diterima Belum Ditagih',
        'expense'                       => 'Beban Dokumen',
        'stock_adjustment'              => 'Penyesuaian Stok',
        'expense_included_in_valuation' => 'Biaya Termasuk Valuasi',
        'fixed_asset'                   => 'Aset Tetap',
        'accumulated_depreciation'      => 'Akumulasi Penyusutan',
        'depreciation_expense'          => 'Beban Penyusutan',
        'capital_work_in_progress'      => 'Aset Dalam Pengerjaan',
        'gain_loss_disposal'            => 'Untung/Rugi Pelepasan Aset',
        'asset_revaluation'             => 'Selisih Penyesuaian Nilai Aset',
        'cash_or_bank'                  => 'Kas atau Bank',
        'tax_output'                    => 'Pajak Keluaran',
        'tax_input'                     => 'Pajak Masukan',
        'withholding_receivable'        => 'Piutang Pajak Dipotong',
        'withholding_payable'           => 'Hutang Pajak Dipotong',
        'rounding'                      => 'Pembulatan',
        'discount'                      => 'Diskon',
        'fx_gain'                       => 'Untung Selisih Kurs',
        'fx_loss'                       => 'Rugi Selisih Kurs',
        'customer_advance'              => 'Uang Muka Pelanggan',
        'supplier_advance'              => 'Uang Muka Pemasok',
        'payment_difference'            => 'Selisih Pembayaran',
        'unrealized_fx_gain'            => 'Untung Selisih Kurs Belum Terealisasi',
        'unrealized_fx_loss'            => 'Rugi Selisih Kurs Belum Terealisasi',
        'retained_earnings'             => 'Laba Ditahan',
        'suspense'                      => 'Akun Penampung',
    ],
    // Peran khusus dokumen (dipilih pengguna pada dokumen, bukan dipetakan di profil).
    'document_roles' => [
        'transfer_source'      => 'Akun Asal Transfer',
        'transfer_destination' => 'Akun Tujuan Transfer',
    ],
];
