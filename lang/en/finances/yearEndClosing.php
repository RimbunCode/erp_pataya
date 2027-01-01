<?php

return [
    'title' => 'Year End Closing',
    'name'  => 'Year End Closing',

    'columns' => [
        'name'           => 'Name',
        'start_date'     => 'Start Date',
        'end_date'       => 'End Date',
        'status'         => 'Status',
        'status.options' => [
            'open'   => 'Open',
            'closed' => 'Closed',
        ],
    ],

    'description' => 'Closes a fiscal year: the profit and loss accounts of that year are zeroed by one closing journal and the net result moves to the retained earnings account. All periods of the year become hard closed. Reopening reverses the closing journal.',

    'years' => [
        'title'  => 'Fiscal years',
        'select' => 'Select fiscal year :year',
        'empty'  => 'No fiscal years yet.',
        'none'   => 'Select a fiscal year to see the closing preview.',
        'range'  => ':start to :end',
    ],

    'preview' => [
        'title'          => 'Closing preview',
        'no_permission'  => 'You do not have permission to view the closing preview.',
        'closing_date'   => 'Closing journal date',
        'retained'       => 'Retained earnings account',
        'retained_none'  => 'Not mapped yet',
        'net_profit'     => 'Net profit moved to retained earnings',
        'net_loss'       => 'Net loss moved to retained earnings',
        'net_zero'       => 'Net result',
        'accounts'       => 'Accounts to zero out',
        'closed_by'      => 'Closed by',
        'closed_at'      => 'Closed at',
        'journal'        => 'Closing journal',
        'no_journal'     => 'This year had no profit and loss balance, so it was closed without a journal.',
        'nothing'        => 'This year has no profit and loss balance: closing only locks its periods and sets its status, without a journal.',
        'already_closed' => 'This fiscal year is closed.',
        'periods'        => 'Periods',
        'blockers'       => 'Closing is blocked',
        'ready'          => 'All prerequisites are met. Review the figures, then close the year.',
        'columns'        => [
            'account' => 'Account',
            'debit'   => 'Debit',
            'credit'  => 'Credit',
            'balance' => 'Balance',
            'closing' => 'Closing entry',
        ],
        'accounts_table' => [
            'title'  => 'Profit and loss accounts',
            'hidden' => 'Account figures are not shown to users limited to specific branches, because they cover all branches.',
            'empty'  => 'No profit and loss balance in this year.',
            'debit'  => 'Debit :amount',
            'credit' => 'Credit :amount',
        ],
    ],

    'actions' => [
        'close'  => 'Close year',
        'reopen' => 'Reopen year',
        'cancel' => 'Cancel',
    ],

    'dialogs' => [
        'close' => [
            'title'       => 'Close fiscal year :year?',
            'description' => 'The closing journal is posted on :date, all periods become hard closed, and the year becomes closed. This is reversed only by reopening the year with a reason.',
            'confirm'     => 'Close year',
        ],
        'reopen' => [
            'title'              => 'Reopen fiscal year :year?',
            'description'        => 'The closing journal is reversed and the last period becomes soft closed. Other periods stay hard closed until you reopen them one by one from the latest. Enter the reason.',
            'reason'             => 'Reason',
            'reason_placeholder' => 'Why is this year reopened?',
            'confirm'            => 'Reopen year',
        ],
    ],

    'history' => [
        'title'     => 'Closed years',
        'empty'     => 'No year has been closed yet.',
        'year'      => 'Year',
        'closed_at' => 'Closed at',
        'closed_by' => 'Closed by',
        'journal'   => 'Closing journal',
    ],

    'http' => [
        'forbidden' => 'You do not have permission for this action.',
        'too_many'  => 'Too many attempts. Please wait a moment and try again.',
    ],

    'messages' => [
        'closed'            => 'Fiscal year :year was closed.',
        'closed_no_journal' => 'Fiscal year :year was closed without a journal (no profit and loss balance).',
        'reopened'          => 'Fiscal year :year was reopened.',
    ],

    'gate' => [
        'needs_run'      => 'run the pre-closing checks on the last period first',
        'run_failed'     => 'the latest pre-closing checks of the last period have failures',
        'run_incomplete' => 'the latest pre-closing checks of the last period are incomplete',
        'run_stale'      => 'the pre-closing checks of the last period are outdated (new journals were posted); run them again',
    ],

    'transition_reason'   => 'Year end closing :year',
    'line_description'    => 'Year end closing :year',
    'journal_description' => 'Year end closing journal :year',

    'errors' => [
        'permission_required'            => 'You need the :permission permission for this action.',
        'reason_invalid'                 => 'A reason is required (at most :max characters).',
        'preview_changed'                => 'The figures changed since the preview was shown. Review the preview again before closing.',
        'enforcement_off'                => 'Period enforcement is turned off. Turn on "Enforce fiscal period" first, otherwise closing the year does not lock the periods.',
        'no_periods'                     => 'This fiscal year has no periods.',
        'period_open'                    => 'These periods are still open: :periods. Close every period (soft close or more) first.',
        'last_period_hard_closed'        => 'The last period :period is hard closed, so the closing journal cannot be posted. Reopen it to soft closed first.',
        'last_period_gate'               => 'The last period :period cannot be hard closed yet: :reason.',
        'closing_date_uncovered'         => 'The closing date :date is not covered by the last period of this year.',
        'previous_year_open'             => 'Fiscal year :year before this one is not closed yet; close years in order.',
        'role_unmapped'                  => 'The retained earnings account is not mapped. Map the "retained_earnings" role in the active posting profile first.',
        'retained_earnings_not_equity'   => 'The account mapped to the retained earnings role must be an equity account on the balance sheet.',
        'accounts_unavailable'           => 'These profit and loss accounts have a balance but cannot be posted (deleted, disabled, or group): :accounts.',
        'next_year_closed'               => 'Fiscal year :year after this one is closed; reopen it first.',
        'closing_journal_not_reversible' => 'The closing journal was already reversed or cannot be reversed. Check the journal before reopening the year.',
        'retained_earnings_unavailable'  => 'The account mapped to the retained earnings role cannot be used (deleted, disabled, or a group account). Map another equity account on the active posting profile.',
        'accounts_unavailable_hidden'    => 'Some profit and loss accounts with a balance cannot be posted (deleted, disabled, or group). Ask a user without a branch limit to check them.',
        'closing_journal_missing'        => 'The closing journal of this year was not found. Check the data before reopening the year.',
        'closed_without_journal'         => 'This year is marked closed without a closing journal, yet its profit and loss accounts still have a balance (probably legacy data). Check with an accountant before reopening the year.',
        'year_changed'                   => 'The status of this fiscal year changed while it was being processed. Reload the page, then try again.',
        'lock_conflict'                  => 'Another posting or closing is running on the same data, so this operation was cancelled and nothing was saved. Try again shortly.',
    ],
    'and_more' => 'and :count more',
];
