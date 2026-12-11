<?php

return [
    'note'    => 'Penyusutan aset :asset jadwal :date (catch-up: :reason; dibukukan pada periode terbuka pertama berikutnya)',
    'reasons' => [
        'hard_closed' => 'periode jadwal hard closed',
        'soft_closed' => 'periode jadwal soft closed',
        'no_period'   => 'tidak ada periode untuk tanggal jadwal',
    ],
];
