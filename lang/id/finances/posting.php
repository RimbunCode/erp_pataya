<?php

return [
    'errors' => [
        'approve_blocked'                  => 'Dokumen tidak dapat disetujui. :message Konfigurasi di halaman Posting Profile (:url).',
        'approve_blocked_no_link'          => 'Dokumen tidak dapat disetujui. :message Minta pengguna yang berhak mengakses halaman Posting Profile untuk melengkapi konfigurasinya.',
        'unresolved_role'                  => 'Peran akun ":role" tidak dapat ditentukan untuk dokumen :document (varian :variant) pada tanggal :date. Lapis yang diperiksa: :layers. Lengkapi Posting Profile atau akun master terkait.',
        'withholding_role_unmapped'        => 'Dokumen memuat pajak potong (:amount) tetapi peran akun ":role" belum dipetakan pada Posting Profile yang berlaku pada tanggal :date. Petakan peran ini pada Posting Profile, lalu setujui kembali.',
        'unresolved_role_account'          => 'Akun untuk peran ":role" (dokumen :document, varian :variant, tanggal :date) tidak dapat dipakai: :reason (:account). Sumber akun: :layer.',
        'unresolved_role_ambiguous'        => 'Peran akun ":role" (dokumen :document, varian :variant, tanggal :date) ambigu pada fallback legacy: :candidates akun cocok dengan :root/:type dan tidak ada yang dipilih. Petakan peran ini pada Posting Profile.',
        'unknown_document_type'            => 'Jenis dokumen posting ":type" tidak memiliki aturan posting terdaftar.',
        'switch_mode_forbidden'            => 'Anda tidak memiliki izin untuk mengubah cara eksekusi posting.',
        'discount_split_no_profile'        => 'Tanggal cutover diskon terpisah :date untuk :document ditolak: tidak ada Posting Profile aktif yang berlaku pada tanggal itu. Aktifkan profil yang memetakan peran "discount" lebih dulu.',
        'discount_split_unmapped'          => 'Tanggal cutover diskon terpisah untuk :document ditolak: peran ":role" belum terpetakan pada Posting Profile aktif (:profiles). Petakan akun peran ini (akun default atau aturan akun bersyarat) di halaman Posting Profile lebih dulu.',
        'discount_split_unmapped_purchase' => 'Tanggal cutover diskon terpisah untuk :document ditolak: peran ":role" pada Posting Profile (:profiles) belum dipetakan lewat aturan akun bersyarat dengan jenis dokumen Purchase Invoice (varian normal dan retur). Akun default profil dan aturan tanpa jenis dokumen tidak dihitung karena dipakai bersama Sales Invoice. Buat aturan tersebut di halaman Posting Profile lebih dulu.',
        'partial_posting'                  => 'Posting sebagian untuk :source: jurnal :existing sudah ada, :missing belum ada. Diperlukan intervensi manual.',
    ],

    'layers' => [
        'pinned'               => 'akun saldo yang dipindahkan',
        'master'               => 'akun master',
        'rules'                => 'aturan akun bersyarat',
        'profile'              => 'akun default profil',
        'legacy'               => 'fallback legacy',
        'master_none'          => 'akun master: tidak ada',
        'rules_none'           => 'aturan akun bersyarat: tidak ada yang cocok',
        'profile_none'         => 'akun default profil: tidak ada profil aktif pada tanggal itu',
        'profile_role_missing' => 'akun default profil ":profile": peran belum dipetakan',
        'legacy_off'           => 'fallback legacy: dimatikan',
        'legacy_no_pair'       => 'fallback legacy: peran tidak memiliki padanan',
        'legacy_no_account'    => 'fallback legacy: tidak ada akun :root/:type',
    ],

    'account_problems' => [
        'not_found' => 'akun tidak ditemukan',
        'deleted'   => 'akun sudah dihapus',
        'group'     => 'akun grup tidak dapat diposting',
        'disabled'  => 'akun dinonaktifkan',
    ],
];
