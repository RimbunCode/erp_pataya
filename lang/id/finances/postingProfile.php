<?php

return [
    'title'      => 'Posting Profile',
    'name'       => 'Posting Profile',
    'open_ended' => 'tanpa batas akhir',
    'accounts'   => 'Akun Default Peran',
    'rules'      => 'Aturan Akun Bersyarat',

    'columns' => [
        'name'           => 'Nama',
        'effective_from' => 'Berlaku Dari',
        'effective_to'   => 'Berlaku Sampai',
        'status'         => 'Status',
        'status.options' => [
            'draft'   => 'Draft',
            'active'  => 'Aktif',
            'retired' => 'Dipensiunkan',
        ],
        'version'          => 'Versi',
        'notes'            => 'Catatan',
        'previous_profile' => 'Versi Sebelumnya',
        'role'             => 'Peran',
        'account'          => 'Akun',
        'document_type'    => 'Jenis Dokumen',
        'variant'          => 'Varian',
        'variant.options'  => [
            'normal' => 'Normal',
            'return' => 'Retur',
        ],
        'item_type'     => 'Tipe Barang',
        'is_stock_item' => 'Barang Stok',
        'item_category' => 'Kategori Barang',
        'priority'      => 'Prioritas',
    ],

    'errors' => [
        'invalid_range'                    => 'Tanggal berlaku akhir harus sama dengan atau setelah tanggal berlaku awal.',
        'overlap'                          => 'Profil aktif ":name" (:from sampai :to) tumpang-tindih dengan rentang berlaku profil ini.',
        'not_draft'                        => 'Profil berstatus :status tidak dapat diubah; buat versi baru.',
        'not_active'                       => 'Hanya profil aktif yang dapat dipensiunkan (status saat ini: :status).',
        'role_required'                    => 'Peran tidak boleh kosong.',
        'account_problem'                  => 'Akun :account untuk peran ":role" tidak dapat dipakai: :reason.',
        'rule_duplicate'                   => 'Aturan dengan kondisi yang sama untuk peran ":role" sudah ada pada profil ini.',
        'rule_item_condition_role'         => 'Peran ":role" bukan peran peka-barang; kondisi atribut barang hanya boleh untuk peran peka-barang.',
        'rule_unknown_document_type'       => 'Jenis dokumen ":type" tidak dikenal.',
        'rule_invalid_variant'             => 'Varian ":variant" tidak valid; gunakan normal atau return.',
        'version_starts_before_previous'   => 'Tanggal berlaku versi baru harus setelah tanggal berlaku profil sebelumnya (:from).',
        'version_ends_before_previous'     => 'Tanggal berakhir versi baru tidak boleh lebih awal dari tanggal berakhir profil sebelumnya (:to); selisihnya menjadi celah tanpa profil aktif.',
        'field_too_long'                   => 'Isian :field melebihi :max karakter.',
        'delete_referenced'                => 'Profil draft ini menjadi dasar versi baru lain dan tidak dapat dihapus; hapus versi barunya lebih dulu.',
        'rule_negative_priority'           => 'Prioritas tidak boleh negatif.',
        'rule_priority_too_large'          => 'Prioritas tidak boleh melebihi :max.',
        'version_not_contiguous'           => 'Versi baru harus mulai pada :from, sehari setelah profil sebelumnya berakhir, agar tidak ada tanggal tanpa profil aktif.',
        'rule_invalid_item_type'           => 'Tipe barang ":type" tidak dikenal; gunakan salah satu dari :allowed.',
        'rule_unknown_category'            => 'Kategori barang pada aturan tidak ditemukan.',
        'unknown_input'                    => 'Isian ":field" tidak dikenal dan ditolak.',
        'unknown_role'                     => 'Peran ":role" tidak ada dalam katalog peran akun.',
        'discount_split_unmapped'          => 'Profil tidak dapat diaktifkan: tanggal cutover diskon terpisah :document (:from) sudah terisi, tetapi profil ini tidak memetakan peran ":role" untuk dokumen itu. Petakan akun peran ini (akun default atau aturan akun bersyarat), atau kosongkan tanggal cutover di Finance Settings lebih dulu.',
        'discount_split_unmapped_purchase' => 'Profil tidak dapat diaktifkan: tanggal cutover diskon terpisah :document (:from) sudah terisi, tetapi profil ini tidak memetakan peran ":role" lewat aturan akun bersyarat dengan jenis dokumen Purchase Invoice (varian normal dan retur). Akun default profil dan aturan tanpa jenis dokumen tidak dihitung karena dipakai bersama Sales Invoice. Buat aturan tersebut, atau kosongkan tanggal cutover di Finance Settings lebih dulu.',
        'stock_received_misused'           => 'Profil tidak dapat diaktifkan: akun :account tidak cocok untuk peran ":role". Akun barang diterima belum ditagih hanya untuk peran "Stok Diterima Belum Ditagih" dan "Beban Dokumen", dan peran itu tidak boleh memakai akun berjenis lain.',
        'expense_not_stock_received'       => 'Profil tidak dapat diaktifkan: akun beban bawaan (:actual) harus sama dengan akun barang diterima belum ditagih (:expected), agar faktur dari Purchase Order menutup akun itu. Untuk barang non-stok, buat aturan akun bersyarat.',
        'non_stock_uses_stock_received'    => 'Profil tidak dapat diaktifkan: faktur pembelian jasa atau aset tetap (tipe barang: :types) masih masuk ke akun barang diterima belum ditagih dan akan mengendap di sana. Buat aturan akun untuk peran Beban Dokumen dengan jenis dokumen Purchase Invoice dan Barang Stok = Tidak, lalu arahkan ke akun beban atau aset tetap. Aturan khusus retur atau kategori juga tidak boleh menunjuk akun itu.',
        'copy_draft'                       => 'Profil draft tidak dapat disalin; ubah draft tersebut langsung atau aktifkan lebih dulu.',
    ],

    'warnings' => [
        'retire_gap' => 'Setelah profil ini dipensiunkan, tidak ada profil aktif untuk :from s.d. :to; posting pada tanggal itu akan gagal sampai profil lain diaktifkan.',
    ],

    'new' => 'Profil Baru',

    'list' => [
        'empty'    => 'Belum ada Posting Profile.',
        'add'      => 'Profil Baru',
        'range'    => ':from s.d. :to',
        'mapped'   => ':count peran terpetakan',
        'open'     => 'Buka',
        'subtitle' => 'Akun default per peran untuk seluruh perusahaan, berlaku pada rentang tanggal.',
    ],

    'form' => [
        'general'                  => 'Informasi Profil',
        'roles_description'        => 'Pilih akun default untuk tiap peran. Hanya akun non-grup yang aktif yang dapat dipilih.',
        'role_master_hint'         => 'Biasanya disuplai akun master; akun di sini hanya cadangan.',
        'role_line_sensitive_hint' => 'Dievaluasi per baris barang; dapat dikecualikan oleh aturan bersyarat.',
        'account_placeholder'      => 'Pilih akun',
        'rules_read_only'          => 'Aturan tidak dapat diubah pada profil ini. Buat versi baru (salin) untuk merevisi aturan.',
        'rules_empty'              => 'Belum ada aturan akun bersyarat.',
        'any'                      => 'Semua',
        'yes'                      => 'Ya',
        'no'                       => 'Tidak',
        'read_only'                => 'Profil berstatus :status tidak dapat diubah. Buat versi baru untuk mengubah akun.',
        'view_only'                => 'Anda tidak memiliki izin untuk mengubah profil ini.',
        'save'                     => 'Simpan',
        'create'                   => 'Buat Draft',
        'back'                     => 'Kembali ke Daftar',
        'unmapped_cell'            => 'Belum dipetakan',
    ],

    'rules_editor' => [
        'description'             => 'Akun dipilih otomatis menurut jenis dokumen, varian, dan barang. Kondisi kosong ("Semua") berarti tidak dibatasi; aturan paling spesifik menang, lalu prioritas lebih tinggi. Daftar ini menggantikan seluruh aturan draft saat disimpan.',
        'add'                     => 'Tambah Aturan',
        'remove'                  => 'Hapus aturan',
        'role_placeholder'        => 'Pilih peran',
        'category_placeholder'    => 'Semua kategori',
        'not_line_sensitive_hint' => 'Peran tingkat dokumen: kondisi barang tidak berlaku.',
        'discount_hint'           => 'Peran diskon dipakai Sales Invoice dan Purchase Invoice. Buat aturan terpisah per jenis dokumen; aturan khusus varian Retur saja tidak memenuhi syarat pemetaan diskon.',
        'custom_title'            => 'Aturan Peran Kustom',
        'custom_description'      => 'Aturan berperan kustom (di luar katalog peran) tidak dapat diedit di sini; aturan ini dipertahankan saat disimpan kecuali Anda menghapusnya dengan tombol Hapus.',
        'errors'                  => [
            'role_required'       => 'Pilih peran.',
            'account_required'    => 'Pilih akun.',
            'priority_invalid'    => 'Prioritas harus bilangan bulat 0 atau lebih.',
            'priority_too_large'  => 'Prioritas terlalu besar.',
            'item_condition_role' => 'Kondisi barang hanya boleh untuk peran peka-barang; kosongkan kondisi barang atau ganti peran.',
            'duplicate'           => 'Kombinasi peran dan kondisi yang sama sudah ada pada aturan lain.',
        ],
    ],

    'actions' => [
        'new_version' => 'Buat Versi Baru',
        'activate'    => 'Aktifkan',
        'retire'      => 'Pensiunkan',
        'discard'     => 'Hapus Draft',
    ],

    'new_version' => [
        'title'          => 'Buat Versi Baru',
        'description'    => 'Menyalin akun default dan aturan menjadi draft versi baru. Tanggal berlaku harus bersambung dengan profil sebelumnya.',
        'effective_from' => 'Berlaku Dari',
        'from_hint'      => 'Paling cepat :date. Transaksi sebelum tanggal berlaku tetap memakai profil lama.',
        'effective_to'   => 'Berlaku Sampai (opsional)',
        'name'           => 'Nama (opsional)',
        'confirm'        => 'Buat Versi',
        'cancel'         => 'Batal',
    ],

    'confirm' => [
        'activate' => [
            'title'       => 'Aktifkan Profil',
            'description' => 'Profil ":name" akan dipakai resolver akun untuk tanggal dalam rentang berlakunya.',
            'confirm'     => 'Aktifkan',
        ],
        'retire' => [
            'title'       => 'Pensiunkan Profil',
            'description' => 'Profil ":name" tidak lagi dipilih resolver. Posting pada tanggal yang tidak dicakup profil aktif lain akan gagal.',
            'confirm'     => 'Pensiunkan',
        ],
        'discard' => [
            'title'       => 'Hapus Draft',
            'description' => 'Draft ":name" beserta akun dan aturannya akan dihapus permanen.',
            'confirm'     => 'Hapus',
        ],
        'cancel' => 'Batal',
    ],

    'unmapped' => [
        'title'   => 'Peran wajib belum terpetakan',
        'note'    => 'Pemeriksaan hanya melihat akun default profil; aturan akun bersyarat tidak dihitung.',
        'message' => ':document: :roles',
    ],

    'retire_warning_title' => 'Peringatan celah tanggal',

    'messages' => [
        'created'         => 'Draft profil ":name" dibuat.',
        'updated'         => 'Profil ":name" disimpan.',
        'discarded'       => 'Draft profil ":name" dihapus.',
        'version_created' => 'Draft versi :version dibuat.',
        'activated'       => 'Profil ":name" diaktifkan.',
        'retired'         => 'Profil ":name" dipensiunkan.',
    ],
];
