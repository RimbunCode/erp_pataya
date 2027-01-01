<?php

return [
    'title' => 'Log Aktivitas',
    'name'  => 'Log',

    'columns' => [
        'activity'            => 'Isi aktivitas',
        'loggable_type'       => 'Modul',
        'id'                  => 'ID',
        'notes'               => 'Catatan',
        'code'                => 'Kode',
        'action'              => 'Aksi',
        'activity_text'       => 'Aktivitas',
        'loggable_type_label' => 'Modul',
        'loggable'            => 'Dokumen',
        'type'                => 'Jenis',
        'user'                => 'Pengguna',
        'created_at'          => 'Waktu',
    ],

    'action' => [
        'options' => [
            'created'   => 'Dibuat',
            'updated'   => 'Diperbarui',
            'deleted'   => 'Dihapus',
            'restored'  => 'Dipulihkan',
            'submitted' => 'Diajukan',
            'cancelled' => 'Dibatalkan',
            'amended'   => 'Diamandemen',
            'reversed'  => 'Dibalik',
            'closed'    => 'Ditutup',
            'reopened'  => 'Dibuka Kembali',
            'activated' => 'Diaktifkan',
            'retired'   => 'Dipensiunkan',
        ],
    ],

    'type' => [
        'options' => [
            'comment' => 'Komentar',
            'log'     => 'Catatan sistem',
        ],
    ],
];
