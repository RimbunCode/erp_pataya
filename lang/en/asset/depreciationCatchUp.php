<?php

return [
    'note'    => 'Depreciation of asset :asset scheduled :date (catch-up: :reason; booked in the first following open period)',
    'reasons' => [
        'hard_closed' => 'schedule period is hard closed',
        'soft_closed' => 'schedule period is soft closed',
        'no_period'   => 'no period exists for the schedule date',
    ],
];
