<?php

return [
    'title'              => 'Perawatan Aset',
    'add'                => 'Perawatan Aset Baru',
    'new'                => 'Perawatan Aset Baru',
    'delete'             => 'Hapus Perawatan Aset',
    'delete.description' => 'Apakah Anda yakin ingin menghapus data perawatan aset ini?',
    'delete.confirm'     => 'Hapus',
    'cancel'             => 'Batal',

    'columns' => [
        'asset'            => 'Aset',
        'maintenanceTeam'  => 'Tim Perawatan',
        'maintenance_team' => 'Tim Perawatan',
    ],

    'task' => [
        'title'   => 'Tugas Perawatan Aset',
        'columns' => [
            'task_name'            => 'Nama Tugas',
            'maintenance_type'     => 'Jenis Perawatan',
            'periodicity'          => 'Periode (hari)',
            'next_due_date'        => 'Tanggal Jatuh Tempo Berikutnya',
            'last_completion_date' => 'Tanggal Selesai Terakhir',
            'assign_to'            => 'Ditugaskan Ke',
            'certificate_required' => 'Butuh Sertifikat',
            'description'          => 'Deskripsi',
        ],
    ],

    'has_open_service' => 'Masih ada servis terbuka: :codes. Selesaikan atau batalkan servisnya lebih dulu.',
    'already_exists'   => 'Jadwal perawatan untuk aset ini sudah ada.',
    'team_in_use'      => 'Tim ini masih dipakai jadwal perawatan aset, jadi tidak dapat dihapus.',

    'team' => [
        'title'              => 'Tim Perawatan',
        'add'                => 'Tim Baru',
        'new'                => 'Tim Baru',
        'delete'             => 'Hapus Tim',
        'delete.description' => 'Apakah Anda yakin ingin menghapus tim ini?',
        'delete.confirm'     => 'Hapus',
        'cancel'             => 'Batal',

        'columns' => [
            'team_name' => 'Nama Tim',
            'manager'   => 'Manajer',
            'branch'    => 'Cabang',
        ],
    ],
];
