<?php

return [
    'title' => 'Activity Log',
    'name'  => 'Log',

    'columns' => [
        'activity'            => 'Activity text',
        'loggable_type'       => 'Module',
        'id'                  => 'ID',
        'notes'               => 'Notes',
        'code'                => 'Code',
        'action'              => 'Action',
        'activity_text'       => 'Activity',
        'loggable_type_label' => 'Module',
        'loggable'            => 'Document',
        'type'                => 'Type',
        'user'                => 'User',
        'created_at'          => 'Time',
    ],

    'action' => [
        'options' => [
            'created'   => 'Created',
            'updated'   => 'Updated',
            'deleted'   => 'Deleted',
            'restored'  => 'Restored',
            'submitted' => 'Submitted',
            'cancelled' => 'Cancelled',
            'amended'   => 'Amended',
            'reversed'  => 'Reversed',
            'closed'    => 'Closed',
            'reopened'  => 'Reopened',
            'activated' => 'Activated',
            'retired'   => 'Retired',
        ],
    ],

    'type' => [
        'options' => [
            'comment' => 'Comment',
            'log'     => 'System log',
        ],
    ],
];
