<?php

return [
    'approval' => [
        'approved' => [
            'title'   => 'Document Approved',
            'message' => 'Document :document has been approved.',
        ],
        'rejected' => [
            'title'   => 'Document Rejected',
            'message' => 'Document :document has been rejected.',
        ],
        'pending' => [
            'title'   => 'Awaiting Your Approval',
            'message' => 'Document :document is awaiting your decision.',
        ],
        'canceled' => [
            'title'   => 'Document Canceled',
            'message' => 'Document :document has been canceled, no review needed.',
        ],
    ],
    'document_submitted' => [
        'title'   => 'New Document',
        'message' => 'New :document from :creator needs your attention.',
        // Dokumen buatan job (mis. aset dari pembelian) tidak punya pembuat.
        'system' => 'the system',
    ],
    'mention' => [
        'title'   => 'You Were Mentioned',
        'message' => ':commenter mentioned you in a comment on :document.',
    ],
    'todo_assigned' => [
        'title'   => 'New ToDo Assigned',
        'message' => ':assigner assigned you a ToDo: :document',
    ],
    'todo_reminder' => [
        'lead' => [
            'title'   => 'ToDo Due Soon',
            'message' => 'ToDo :document is due in :days day(s) — :due_date.',
        ],
        'day_of' => [
            'title'   => 'ToDo Due Today',
            'message' => 'ToDo :document is due today at :due_date.',
        ],
        'overdue' => [
            'title'   => 'ToDo Overdue',
            'message' => 'ToDo :document passed its due date :days day(s) ago (:due_date).',
        ],
    ],
    'period_reopened' => [
        'title'   => 'Fiscal Period Reopened',
        'message' => ':user reopened period :period (:from to :to). Reason: :reason',
    ],
    'todo_auto_closed' => [
        'title'   => 'ToDo Closed Automatically',
        'message' => 'ToDo :document was automatically closed after its due date passed.',
    ],
    'email_changed' => [
        'subject'  => 'Your account email was changed',
        'greeting' => 'Hello :name,',
        'line'     => 'The email address of your account was just changed, so this address is no longer used for it.',
        'action'   => 'If you did not request this change, contact your administrator immediately.',
    ],
    'user_invited' => [
        'subject'  => 'You Have Been Invited',
        'greeting' => 'Hello :name,',
        'line'     => 'You have been invited to join. Open the link below to activate your account.',
        'action'   => 'Activate Account',
        'expiry'   => 'This link is valid for :days days and can only be used once.',
    ],
    'panel' => [
        'title'            => 'Notifications',
        'mark_all_as_read' => 'Mark all as read',
        'empty'            => [
            'title'    => 'No Notifications Yet',
            'subtitle' => 'New notifications will appear here.',
        ],
    ],
];
