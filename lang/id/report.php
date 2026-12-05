<?php

return [
    'issue' => [
        'subject'     => 'Laporan :report: KPI tidak cocok dengan tabel',
        'description' => "Filter aktif: :filter\nJumlah baris KPI: :kpi_rows\nJumlah baris tabel: :table_rows\nURL: :url",
        'no_filter'   => 'tidak ada',

        // Pemeriksaan konsistensi laporan keuangan (Finance Fase 5).
        'check_subject'     => 'Laporan :report: pemeriksaan konsistensi gagal',
        'check_description' => "Pemeriksaan gagal: :check\nFilter aktif: :filter\nURL: :url",
    ],

    'notification' => [
        'title'   => 'Laporan bermasalah',
        'message' => 'Ticket :ticket: KPI laporan :report tidak cocok dengan isi tabel.',
    ],

    'filter' => [
        'item'         => 'Item',
        'warehouse'    => 'Gudang',
        'category'     => 'Kategori',
        'date_from'    => 'Tanggal dari',
        'date_to'      => 'Tanggal sampai',
        'supplier'     => 'Supplier',
        'customer'     => 'Pelanggan',
        'status'       => 'Status',
        'pic'          => 'PIC',
        'asset'        => 'Aset',
        'service_type' => 'Jenis servis',

        // Laporan keuangan (Finance Fase 5).
        'fiscal_period'     => 'Periode fiskal',
        'branch'            => 'Cabang',
        'currency'          => 'Mata uang',
        'legacy_unbalanced' => 'Jurnal legacy tak seimbang',
        'excluded'          => 'Tidak disertakan',
        'account_id'        => 'Akun',
        'party_type'        => 'Jenis pihak',
        'party_id'          => 'Pihak',
        'source_type'       => 'Jenis dokumen sumber',
        'source_id'         => 'Dokumen sumber',
        'only_active'       => 'Tampilan akun',
        'as_of'             => 'Per tanggal',
        'as_of_with_period' => 'Pilih salah satu: periode fiskal atau per tanggal.',
        'period_with_dates' => 'Pilih salah satu: periode fiskal atau rentang tanggal.',
        'compare_from'      => 'Pembanding dari',
        'compare_to'        => 'Pembanding sampai',
        'compare_as_of'     => 'Tanggal pembanding',
        'only_with_balance' => 'Hanya akun bersaldo',
        'only_active_value' => 'Hanya akun bertransaksi',
    ],

    'transaction_type' => [
        'unknown'          => 'Tidak diketahui',
        'purchase_receipt' => 'Penerimaan Pembelian',
        'delivery_note'    => 'Delivery Note',
        'stock_entry'      => 'Stock Entry',
        'purchase_invoice' => 'Invoice Pembelian (penyesuaian nilai)',
    ],

    'stock_mutation' => [
        'title' => 'Mutasi Stock',
        'kpi'   => [
            'total_transaction' => 'Total Transaksi',
            'total_in'          => 'Total Item Masuk',
            'total_out'         => 'Total Item Keluar',
        ],
    ],

    'sales' => [
        'title' => 'Laporan Penjualan',
        'chart' => 'Nilai penjualan per tanggal',
        'kpi'   => [
            'total_transaction' => 'Total Transaksi',
            'total_quantity'    => 'Total Kuantitas',
            'sales_value'       => 'Nilai Penjualan',
            'tax_value'         => 'Nilai Pajak',
        ],
        'payment' => [
            'belum_ada'   => 'Belum ada invoice',
            'belum_lunas' => 'Belum lunas',
            'lunas'       => 'Lunas',
        ],
        'delivery' => [
            'belum'    => 'Belum dikirim',
            'sebagian' => 'Terkirim sebagian',
            'terkirim' => 'Terkirim',
        ],
    ],

    'purchase' => [
        'title' => 'Laporan Pembelian',
        'chart' => 'Total pembelian per tanggal',
        'kpi'   => [
            'total_transaction' => 'Total Transaksi',
            'total_quantity'    => 'Total Kuantitas',
            'purchase_value'    => 'Total Nilai',
            'tax_value'         => 'Nilai Pajak',
        ],
    ],

    'sales_invoice' => [
        'title' => 'Laporan Invoice Penjualan',
        'kpi'   => [
            'total_transaction'  => 'Jumlah Transaksi',
            'total_item'         => 'Jumlah Item',
            'total_amount'       => 'Total Invoice',
            'tax_value'          => 'Nilai PPN',
            'outstanding_amount' => 'Sisa Piutang',
        ],
        'payment' => [
            'lunas'    => 'Lunas',
            'sebagian' => 'Sebagian',
            'belum'    => 'Belum dibayar',
        ],
    ],

    'purchase_invoice' => [
        'title' => 'Laporan Invoice Pembelian',
        'kpi'   => [
            'total_transaction'  => 'Jumlah Transaksi',
            'total_item'         => 'Jumlah Item',
            'dpp_value'          => 'Nilai DPP',
            'tax_value'          => 'Nilai PPN',
            'outstanding_amount' => 'Sisa Hutang',
        ],
        'payment' => [
            'lunas'    => 'Lunas',
            'sebagian' => 'Sebagian',
            'belum'    => 'Belum dibayar',
        ],
    ],

    'work_order' => [
        'title'    => 'Monitoring Work Order',
        'progress' => [
            'berjalan' => 'Berjalan',
            'selesai'  => 'Selesai',
        ],
        'kpi' => [
            'total'    => 'Total Pekerjaan',
            'finished' => 'Pekerjaan Selesai',
            'running'  => 'Pekerjaan Berjalan',
            'avg_days' => 'Rata-rata Lama Pengerjaan (hari)',
        ],
    ],

    'sparepart_usage' => [
        'title' => 'Laporan Pemakaian Sparepart',
        'kpi'   => [
            'total_item'     => 'Total Jenis Item',
            'total_quantity' => 'Total Kuantitas',
            'total_value'    => 'Total Nilai Sparepart',
        ],
    ],

    'team_activity' => [
        'title' => 'Laporan Anggota Tim',
        'kpi'   => [
            'total_activity' => 'Total Aktivitas',
            'total_pic'      => 'Jumlah PIC Terlibat',
            'total_work'     => 'Pekerjaan Tersentuh',
        ],
    ],

    'team' => [
        'no_pic' => 'Tanpa PIC',
    ],

    'finance' => [
        'total'        => 'Total',
        'balance_type' => [
            'debit'  => 'Debit',
            'credit' => 'Kredit',
        ],
        'columns' => [
            'account_number' => 'Nomor Akun',
            'account_name'   => 'Nama Akun',
            'level'          => 'Level',
            'balance_type'   => 'Saldo Normal',
            'opening'        => 'Saldo Awal',
            'debit'          => 'Debit',
            'credit'         => 'Kredit',
            'closing'        => 'Saldo Akhir',
            'date'           => 'Tanggal',
            'journal_code'   => 'Jurnal',
            'source'         => 'Dokumen Sumber',
            'party'          => 'Pihak',
            'description'    => 'Keterangan',
            'balance'        => 'Saldo',
            'amount'         => 'Jumlah',
            'comparative'    => 'Pembanding',
            'difference'     => 'Selisih',
            'percent'        => 'Selisih (%)',
        ],
        'trial_balance' => [
            'title'   => 'Neraca Saldo',
            'own_row' => ':name (akun ini sendiri)',
            'kpi'     => [
                'opening_debit'  => 'Saldo Awal Sisi Debit',
                'opening_credit' => 'Saldo Awal Sisi Kredit',
                'debit'          => 'Mutasi Debit',
                'credit'         => 'Mutasi Kredit',
                'closing_debit'  => 'Saldo Akhir Sisi Debit',
                'closing_credit' => 'Saldo Akhir Sisi Kredit',
            ],
        ],
        'general_ledger' => [
            'title' => 'Buku Besar',
            'kpi'   => [
                'total_line' => 'Jumlah Baris',
                'debit'      => 'Total Debit',
                'credit'     => 'Total Kredit',
                'opening'    => 'Saldo Awal',
                'closing'    => 'Saldo Akhir',
            ],
            'opening_row' => 'Saldo awal',
            'total_row'   => 'Total akun',
        ],
        'income_statement' => [
            'title' => 'Laba Rugi',
            'kpi'   => [
                'revenue'      => 'Pendapatan',
                'cogs'         => 'Harga Pokok Penjualan',
                'gross_profit' => 'Laba Kotor',
                'expense'      => 'Beban',
                'unclassified' => 'Belum Terklasifikasi',
                'net_profit'   => 'Laba (Rugi) Bersih',
            ],
        ],
        'balance_sheet' => [
            'title' => 'Neraca',
            'kpi'   => [
                'assets'      => 'Total Aset',
                'liabilities' => 'Total Liabilitas',
                'equity'      => 'Total Ekuitas',
                'difference'  => 'Selisih',
            ],
        ],
        'statement' => [
            'section' => [
                'revenue'         => 'Pendapatan',
                'cogs'            => 'Harga Pokok Penjualan',
                'expense'         => 'Beban',
                'pl_unclassified' => 'Akun Laba Rugi Belum Terklasifikasi',
                'asset'           => 'Aset',
                'liability'       => 'Liabilitas',
                'equity'          => 'Ekuitas',
                'bs_unclassified' => 'Akun Neraca Belum Terklasifikasi',
            ],
            'total' => [
                'revenue'         => 'Total Pendapatan',
                'cogs'            => 'Total Harga Pokok Penjualan',
                'expense'         => 'Total Beban',
                'pl_unclassified' => 'Total Akun Laba Rugi Belum Terklasifikasi',
                'asset'           => 'Total Aset',
                'liability'       => 'Total Liabilitas',
                'equity'          => 'Total Ekuitas',
                'bs_unclassified' => 'Total Akun Neraca Belum Terklasifikasi',
            ],
            'result' => [
                'gross_profit'       => 'Laba Kotor',
                'net_profit'         => 'Laba (Rugi) Bersih',
                'liabilities_equity' => 'Total Liabilitas dan Ekuitas',
                'difference'         => 'Selisih (Aset - Liabilitas - Ekuitas)',
            ],
            'virtual' => [
                'current_earnings'  => 'Laba Berjalan',
                'retained_earnings' => 'Laba Ditahan Belum Ditutup',
                'unsplit_earnings'  => 'Laba Belum Ditutup (tidak dapat dipisah per tahun)',
            ],
            'period' => [
                'between' => ':from s.d. :to',
                'until'   => 's.d. :to',
                'since'   => 'sejak :from',
                'all'     => 'Semua tanggal',
                'as_of'   => 'Per :date',
            ],
            'basic_version' => 'Versi dasar dengan susunan umum; format akan disesuaikan oleh akuntan.',
        ],
        'check' => [
            'status' => [
                'ok'      => 'sesuai',
                'failed'  => 'TIDAK SESUAI',
                'skipped' => 'tidak diperiksa',
            ],
            'difference'  => 'seharusnya :expected, tercatat :actual',
            'tb_movement' => [
                'name' => 'Mutasi debit sama dengan mutasi kredit',
            ],
            'tb_closing' => [
                'name' => 'Saldo akhir sisi debit sama dengan sisi kredit',
            ],
            'gl_closing' => [
                'name'    => 'Saldo akhir Buku Besar sama dengan Neraca Saldo',
                'skipped' => 'Penyaring pihak atau dokumen sumber aktif, sehingga tidak sebanding dengan Neraca Saldo.',
                'failed'  => ':count akun berbeda, pertama akun :account.',
            ],
            'bs_balanced' => [
                'name'                => 'Aset sama dengan Liabilitas ditambah Ekuitas',
                'failed'              => ':column: selisih :difference. Angka tetap ditampilkan; minta tim IT menjalankan audit buku besar (perintah finance:audit-gl).',
                'failed_unclassified' => ':column: selisih :difference. Angka tetap ditampilkan. Betulkan klasifikasi akun berikut di bagan akun (tampil di bagian Akun Neraca Belum Terklasifikasi): :accounts. Bila selisih masih ada sesudah akun itu dibetulkan, minta pemeriksaan jurnal (perintah finance:audit-gl).',
            ],
            'bs_current_earnings' => [
                'name'    => 'Laba Berjalan sama dengan laba bersih sejak awal tahun fiskal',
                'failed'  => ':column: selisih :difference.',
                'skipped' => 'Tidak ada tahun fiskal yang mencakup tanggal laporan, jadi Laba Berjalan tidak dipisah.',
            ],
            'pl_earnings' => [
                'name'   => 'Laba bersih sama dengan jumlah langsung baris jurnal akun laba rugi pada rentang ini',
                'failed' => ':column: selisih :difference.',
            ],
        ],
        'notice' => [
            'posting_lag'      => 'Ada :total posting jurnal yang belum masuk buku besar (:pending menunggu, :failed gagal). Angka laporan belum lengkap.',
            'posting_lag_link' => 'Buka monitoring posting',

            'posting_lag_undetermined' => 'Ada posting jurnal yang belum masuk buku besar dan cabangnya tidak dapat ditentukan. Angka laporan mungkin belum lengkap.',
            'projection'               => [
                'failed'         => 'Rekonsiliasi saldo terakhir menemukan selisih. Angka dihitung langsung dari jurnal dan bisa lebih lambat.',
                'unknown'        => 'Ringkasan saldo belum diverifikasi. Angka dihitung langsung dari jurnal dan bisa lebih lambat.',
                'stale_timezone' => 'Zona waktu perusahaan berubah sejak rekonsiliasi saldo terakhir. Angka dihitung langsung dari jurnal dan bisa lebih lambat.',
            ],
            'missing_journal'   => ':count baris buku besar pada rentang ini belum punya jurnal.',
            'legacy_unbalanced' => ':count jurnal lama yang tidak seimbang ada pada rentang ini.',
            'legacy_excluded'   => 'Jurnal itu tidak disertakan dalam angka.',
            'no_period'         => ':count baris jurnal pada rentang ini tidak masuk periode fiskal mana pun.',
            'no_balance_type'   => 'Akun tanpa saldo normal disajikan sebagai debit: :accounts.',
            'tree'              => 'Susunan pohon akun tidak rapi. Angka induk disusun menurut akun induk yang tercatat.',
            'narrowed'          => 'Penyaring pihak atau dokumen sumber aktif: saldo awal dan saldo berjalan hanya mencakup baris yang cocok.',
            'comparison'        => 'Rentang pembanding: :message',
            'no_fiscal_year'    => 'Tidak ada tahun fiskal yang mencakup :dates, jadi laba belum ditutup tidak dapat dipisah menjadi Laba Berjalan dan Laba Ditahan.',
            'statement'         => [
                'unknown_report_type' => [
                    'income_statement' => 'Akun tanpa jenis laporan yang dikenal, tidak masuk Laba Rugi: :accounts.',
                    'balance_sheet'    => 'Akun tanpa jenis laporan yang dikenal, tampil sebagai belum terklasifikasi dan tidak dijumlahkan ke sisi mana pun: :accounts.',
                ],
                'classification_mismatch'  => 'Klasifikasi akun tidak sejalan dengan jenis akar atau induknya, periksa bagan akun: :accounts.',
                'cogs_outside_profit_loss' => 'Akun bertipe Harga Pokok Penjualan yang bukan akun laba rugi: :accounts.',
                'missing_balance_type'     => 'Akun tanpa saldo normal, disajikan menurut sisi bagiannya: :accounts.',
                'deleted_account'          => 'Akun yang sudah dihapus tetapi masih bernilai, tetap dihitung: :accounts.',
                'cogs_credit_normal'       => 'Akun Harga Pokok Penjualan bersaldo normal kredit di bagan akun, disajikan sebagai beban: :accounts.',
                'missing_account_type'     => 'Akun laba rugi tanpa tipe akun tidak dapat dipastikan apakah harga pokok, dihitung menurut jenis akarnya: :accounts.',
                'no_cogs_account'          => 'Tidak ada akun bertipe Harga Pokok Penjualan, sehingga Laba Kotor sama dengan Pendapatan.',
            ],
        ],
        'export' => [
            'pdf_too_large' => 'PDF Buku Besar dibatasi :limit baris. Persempit rentang atau akun, atau unduh CSV.',
        ],
        'page' => [
            'checks'              => 'Pemeriksaan konsistensi',
            'report_issue'        => 'Laporkan masalah ini',
            'report_issue_done'   => 'Ticket :ticket berhasil dibuat dan diteruskan ke tim IT.',
            'report_issue_failed' => 'Gagal membuat Ticket. Coba lagi.',
            'expand_all'          => 'Buka semua',
            'collapse_all'        => 'Ciutkan semua',
            'toggle'              => 'Buka atau ciutkan :name',
            'empty'               => 'Tidak ada data untuk filter ini.',
            'total_account'       => 'Total akun (seluruh rentang)',
            'opening'             => 'Saldo awal',
            'carried'             => 'Saldo pindahan dari halaman sebelumnya',
            'continues'           => 'Akun ini berlanjut ke halaman berikutnya.',
            'filter_source'       => 'Saring dokumen ini',
            'legacy'              => 'Jurnal lama tak seimbang',
            'own_balance'         => 'Termasuk saldo akun ini sendiri: awal :opening, debit :debit, kredit :credit, akhir :closing.',
            'own_ledger'          => 'Buku Besar :name (akun ini saja)',
        ],
    ],

    'group' => 'Laporan',

    'export' => [
        'generated_at' => 'Dibuat pada',
        'filter'       => 'Filter',
    ],

    'columns' => [
        'code'                => 'Nomor',
        'item_code'           => 'Kode Item',
        'item_name'           => 'Nama Item',
        'warehouse'           => 'Gudang',
        'unit'                => 'Satuan',
        'quantity'            => 'Kuantitas',
        'unit_price'          => 'Harga Satuan',
        'stock_value'         => 'Nilai Persediaan',
        'transaction_date'    => 'Tanggal',
        'transaction_type'    => 'Jenis Transaksi',
        'quantity_change'     => 'Perubahan Kuantitas',
        'quantity_after'      => 'Kuantitas Setelah',
        'customer'            => 'Pelanggan',
        'supplier'            => 'Supplier',
        'sales_value'         => 'Nilai Penjualan',
        'purchase_value'      => 'Total Nilai',
        'tax_value'           => 'Pajak',
        'invoice_code'        => 'Invoice',
        'payment'             => 'Status Pembayaran',
        'delivery'            => 'Status Pengiriman',
        'supplier_invoice'    => 'No. Invoice Supplier',
        'dpp'                 => 'DPP',
        'discount'            => 'Diskon',
        'total_amount'        => 'Total Invoice',
        'paid_total'          => 'Total Pelunasan',
        'last_payment_date'   => 'Tanggal Pelunasan Terakhir',
        'outstanding'         => 'Sisa',
        'note'                => 'Keterangan',
        'sales_order_code'    => 'SO Terkait',
        'purchase_order_code' => 'PO Terkait',
        'asset'               => 'Aset',
        'service_type'        => 'Jenis Servis',
        'progress'            => 'Status Pengerjaan',
        'start_date'          => 'Tanggal Mulai',
        'completion_date'     => 'Tanggal Selesai',
        'duration'            => 'Lama Pengerjaan (hari)',
        'total_value'         => 'Nilai Total',
        'pic'                 => 'PIC',
        'status'              => 'Status',
        'description'         => 'Keterangan',
    ],

    'stock_balance' => [
        'title' => 'Stok Persediaan',
        'kpi'   => [
            'total_item'  => 'Total Item Dipegang',
            'total_value' => 'Total Nilai Persediaan',
        ],
    ],
];
