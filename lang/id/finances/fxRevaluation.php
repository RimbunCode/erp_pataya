<?php

return [
    'title' => 'Revaluasi Kurs',
    'name'  => 'Revaluasi Kurs',

    'columns' => [
        'as_of_date'     => 'Per Tanggal',
        'rate_type'      => 'Tipe Kurs',
        'scope'          => 'Cakupan',
        'status'         => 'Status',
        'status.options' => [
            'posted'   => 'Diposting',
            'reversed' => 'Dibalik',
        ],
        'reverse_on' => 'Dibalik Pada',
        'total_gain' => 'Total Untung Belum Terealisasi',
        'total_loss' => 'Total Rugi Belum Terealisasi',
    ],
];
