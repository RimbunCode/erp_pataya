<?php

return [
    'title' => 'FX Revaluations',
    'name'  => 'FX Revaluation',

    'columns' => [
        'as_of_date'     => 'As Of Date',
        'rate_type'      => 'Rate Type',
        'scope'          => 'Scope',
        'status'         => 'Status',
        'status.options' => [
            'posted'   => 'Posted',
            'reversed' => 'Reversed',
        ],
        'reverse_on' => 'Reverse On',
        'total_gain' => 'Total Unrealized Gain',
        'total_loss' => 'Total Unrealized Loss',
    ],
];
