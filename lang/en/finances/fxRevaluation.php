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

    'description' => 'Revalues foreign-currency receivables, payables, and cash/bank at the closing rate at period end. The difference is booked as unrealized FX and reversed automatically on the first day of the next period.',

    'periods' => [
        'title'  => 'Periods',
        'select' => 'Select period :period',
        'empty'  => 'No fiscal periods yet.',
        'none'   => 'Select a period to see the revaluation preview.',
        'range'  => ':start to :end',
    ],

    'preview' => [
        'title'          => 'Revaluation preview',
        'no_permission'  => 'You do not have permission to view the revaluation preview.',
        'as_of'          => 'As of',
        'rate_type'      => 'Rate type',
        'base_currency'  => 'Base currency',
        'reverse_on'     => 'Reversed on',
        'next_period'    => 'Reversal period',
        'gain'           => 'Unrealized gain',
        'loss'           => 'Unrealized loss',
        'count'          => 'Positions adjusted',
        'complete'       => 'Revaluation complete: no adjustment left.',
        'missing_rates'  => 'No closing rate for :currencies dated :date or earlier within :days days. Enter it on the Exchange Rates page (type closing); the latest rate on or before the period end is used.',
        'stale_rates'    => 'The closing rate dated before the period end :date is used: :rates. No closing rate is dated exactly the period end for those currencies.',
        'missing_link'   => 'Open Exchange Rates',
        'unmapped_roles' => 'Account roles not mapped in the Posting Profile: :roles.',
        'skipped'        => ':count foreign-currency advances are not covered by revaluation.',
        'blockers'       => [
            'no_base_currency'     => 'The base currency is not set.',
            'period_hard_closed'   => 'The period is hard-closed; reopen it first.',
            'next_period_missing'  => 'The next period does not exist; create it (or the next fiscal year) so the automatic reversal can be posted.',
            'next_period_not_open' => 'The next period is not open, so the automatic reversal cannot be posted.',
            'role_unmapped'        => 'The unrealized gain/loss account roles are not mapped in the Posting Profile.',

            'already_posted' => 'The revaluation of this period is already posted. Reverse it first if you need to revalue again.',

            'previous_reversal_pending' => 'The reversal of the previous period revaluation has not been posted yet. Reverse it first (automatically, or manually from the history below) before revaluing this period.',
        ],
        'summary' => [
            'title' => 'Summary by kind',
        ],
        'positions' => [
            'title'  => 'Positions',
            'empty'  => 'No foreign-currency position needs adjusting.',
            'hidden' => 'Per-document and party detail is only shown to users without a branch restriction; the summary is still shown.',
        ],
        'columns' => [
            'kind'       => 'Kind',
            'account'    => 'Account',
            'party'      => 'Party',
            'document'   => 'Document',
            'currency'   => 'Currency',
            'foreign'    => 'Foreign amount',
            'carrying'   => 'Carrying value',
            'target'     => 'Closing-rate value',
            'adjustment' => 'Adjustment',
            'rate'       => 'Rate',
            'rate_date'  => 'Rate date',
            'count'      => 'Positions',
        ],
        'kinds' => [
            'receivable' => 'Receivable',
            'payable'    => 'Payable',
            'cash_bank'  => 'Cash/bank',
        ],
        'non_revaluable' => [
            'title'   => 'Positions that cannot be revalued',
            'note'    => 'Skipped and reported; their foreign value is not guessed.',
            'reasons' => [
                'lines_without_foreign' => 'Some lines have no foreign amount (:count).',
                'account_unavailable'   => 'Account is deleted or disabled.',
                'no_control_line'       => 'The document has no control-account line.',
                'sign_mismatch'         => 'The document balance side does not match its kind.',
            ],
        ],
    ],

    'actions' => [
        'post'    => 'Post revaluation',
        'reverse' => 'Reverse manually',
        'cancel'  => 'Cancel',
    ],

    'dialogs' => [
        'post' => [
            'title'       => 'Post revaluation :period',
            'description' => 'The revaluation journal will be posted as of :date and reversed automatically on :reverse. What is posted is the preview you are looking at.',
            'confirm'     => 'Post',
        ],
        'reverse' => [
            'title'              => 'Reverse revaluation :period',
            'description'        => 'The reversing journal is posted on the scheduled reversal date (:reverse). A reason is required.',
            'reason'             => 'Reason',
            'reason_placeholder' => 'Why is the revaluation reversed manually?',
            'confirm'            => 'Reverse',
        ],
    ],

    'history' => [
        'title'    => 'Revaluation history',
        'empty'    => 'No revaluation has been posted yet.',
        'period'   => 'Period',
        'as_of'    => 'As of',
        'status'   => 'Status',
        'reverse'  => 'Reversed on',
        'gain'     => 'Gain',
        'loss'     => 'Loss',
        'journal'  => 'Journal',
        'reversal' => 'Reversal journal',
        'by'       => 'By',
        'actions'  => 'Actions',
    ],

    'command' => [
        'done' => 'Revaluations reversed: :reversed; still pending: :remaining.',
    ],

    'http' => [
        'forbidden' => 'You do not have permission for this action.',
        'too_many'  => 'Too many requests. Try again shortly.',
    ],

    'messages' => [
        'posted'   => 'Revaluation of period :period posted.',
        'reversed' => 'Revaluation of period :period reversed.',
    ],

    'errors' => [
        'permission_required'       => 'You do not have permission to post or reverse FX revaluations.',
        'branch_limited'            => 'FX revaluation spans all branches, so only users without a branch limit can post or reverse it. Select the main branch (all branches) in the branch switcher, or ask a user without a branch limit to do it.',
        'scope_unsupported'         => 'This revaluation scope is not supported yet.',
        'already_posted'            => 'The revaluation of period :period is already posted. Reverse the previous one first if you need to revalue again.',
        'lock_conflict'             => 'The revaluation collided with another posting running on the same accounts. Nothing was saved; try posting again shortly.',
        'preview_changed'           => 'The revaluation changed since the preview was loaded. Reload the preview and post again.',
        'nothing_to_post'           => 'There is no adjustment to post.',
        'missing_rates'             => 'No closing rate dated :date or earlier within :days days for: :currencies. Enter it on the Exchange Rates page.',
        'no_base_currency'          => 'The base currency is not set.',
        'period_hard_closed'        => 'The period is hard-closed; reopen it first.',
        'next_period_missing'       => 'The next period does not exist; create it so the automatic reversal can be posted.',
        'next_period_not_open'      => 'The next period is not open, so the automatic reversal cannot be posted.',
        'role_unmapped'             => 'Account roles not mapped in the Posting Profile: :roles.',
        'previous_reversal_pending' => 'The reversal of the previous period revaluation has not been posted yet. Reverse it first before revaluing period :period.',
        'reason_invalid'            => 'A reason is required (at most :max characters).',
        'not_reversible'            => 'This revaluation cannot be reversed.',
        'reverse_period_missing'    => 'The period for the reversal date :date does not exist.',
        'reverse_period_closed'     => 'The period for the reversal date :date is hard-closed; reopen it first.',
    ],

    'journal_description' => 'Unrealized FX revaluation of period :period (as of :date)',
    'line_description'    => 'Revaluation :currency @:rate :reference',
    'counter_gain'        => 'Unrealized FX gain',
    'counter_loss'        => 'Unrealized FX loss',
    'auto_reverse_reason' => 'Automatic reversal of FX revaluation',
];
