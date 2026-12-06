<?php

return [
    'checks' => [
        'posting_queue' => [
            'name' => 'Posting queue',
            'pass' => 'No GL posting is pending or failed.',
            'fail' => ':count GL posting(s) are still pending or failed; documents are missing from the ledger until they are posted.',
        ],
        'ledger_integrity' => [
            'name' => 'Ledger integrity',
            'pass' => 'All journals of the period are balanced and consistent.',
            'fail' => ':count ledger integrity violation(s) in the period.',
        ],
        'trial_balance' => [
            'name' => 'Trial balance',
            'pass' => 'The trial balance is balanced up to the end of the period.',
            'fail' => 'The trial balance is not balanced up to the end of the period.',
        ],
        'balance_projection' => [
            'name' => 'Balance projection',
            'pass' => 'The balance projection of the period matches the ledger.',
            'fail' => ':count difference(s) between the balance projection and the ledger in the period; run the balance rebuild first.',
        ],
        'subledger' => [
            'name' => 'Receivable/payable sub-ledger',
            'pass' => 'The receivable and payable sub-ledger matches the ledger at the end of the period.',
            'fail' => ':count sub-ledger violation(s) at the end of the period.',
        ],
        'depreciation_posted' => [
            'name' => 'Asset depreciation',
            'pass' => 'All depreciation schedules up to the end of the period are posted.',
            'fail' => ':count depreciation schedule(s) up to the end of the period are not posted yet.',
        ],
        'fx_revaluation_posted' => [
            'name'       => 'Unrealized FX revaluation',
            'no_balance' => 'No foreign currency balance at the end of the period; no revaluation needed.',
            'pass'       => 'The unrealized FX revaluation of the period is posted.',
            'fail'       => ':count foreign currency balance(s) at the end of the period, but no unrealized FX revaluation is posted.',
        ],
        'previous_periods_closed' => [
            'name'         => 'Previous periods closed',
            'not_required' => 'Sequential closing is turned off; previous periods are not required to be closed.',
            'pass'         => 'All previous periods of the fiscal year are closed.',
            'fail'         => ':count previous period(s) of the fiscal year are still open.',
        ],
        'revaluation_reversal_pending' => [
            'name' => 'Pending revaluation reversal',
            'pass' => 'No unrealized FX revaluation is waiting to be reversed.',
            'fail' => ':count unrealized FX revaluation(s) should have been reversed by the end of this period but are not.',
        ],
        'pending_documents' => [
            'name' => 'Documents not approved yet',
            'pass' => 'No unapproved document is dated in the period.',
            'warn' => ':count document(s) not approved yet (draft or waiting for approval) are dated in the period.',
        ],
        'unclassified_tax' => [
            'name' => 'Unclassified taxes',
            'pass' => 'No unclassified tax is used on the invoices of the period.',
            'warn' => ':count invoice(s) of the period use a tax that is not classified yet.',
        ],
        'legacy_unbalanced' => [
            'name' => 'Legacy unbalanced journals',
            'pass' => 'No legacy unbalanced journal is dated in the period.',
            'warn' => ':count legacy unbalanced journal(s) are dated in the period.',
        ],
    ],

    'errors' => [
        'check_crashed'            => 'The check could not be completed; see the application log.',
        'override_reason_required' => 'A reason is required to override a warning.',
        'override_reason_too_long' => 'The reason may not be longer than :max characters.',
        'run_not_found'            => 'The check run was not found for this period.',
        'run_outdated'             => 'Only the latest check run that is still up to date can be used; run the checks again.',
        'item_not_found'           => 'The check was not found in this run.',
        'period_hard_closed'       => 'The period is hard closed; reopen it and run the checks again before changing results.',
        'not_overridable'          => 'Only a warning that needs attention can be overridden; blocking checks cannot be overridden.',
    ],

    'command' => [
        'running'          => 'Running pre-close checks for period :period.',
        'period_not_found' => 'Period ":period" was not found.',
        'period_ambiguous' => 'More than one period is named ":period"; use the period id.',
        'result'           => 'Result: :status.',
        'json_failed'      => 'The result could not be encoded as JSON; the run was saved, use the table output instead.',
        'blocking_failed'  => 'Blocking checks failed; the period cannot be closed until they pass.',
    ],
];
