<?php

return [
    'title'       => 'Period Close',
    'name'        => 'Period Close',
    'description' => 'Run the pre-close checks, then close the period in steps: soft close, then hard close. A closed period can be reopened with a reason.',

    'status' => [
        'pass' => 'Passed',
        'warn' => 'Warning',
        'fail' => 'Failed',
    ],
    'severity' => [
        'blocking' => 'Blocking',
        'warning'  => 'Warning',
    ],

    'banner' => [
        'enforcement_title'       => 'Fiscal period enforcement is off',
        'enforcement_description' => 'Soft close and hard close are still recorded, but while enforcement is off the system still accepts postings into closed periods. Turn enforcement on in the Fiscal Periods page so closing takes effect.',
        'enforcement_link'        => 'Open the Fiscal Periods page',
    ],

    'periods' => [
        'title'  => 'Periods',
        'empty'  => 'No fiscal years yet. Generate one in the Fiscal Periods page.',
        'select' => 'Select period :period',
        'none'   => 'Select a period to see its check results.',
        'range'  => ':start to :end',
    ],

    'actions' => [
        'run_checks'  => 'Run Checks',
        'soft_close'  => 'Soft Close',
        'hard_close'  => 'Hard Close',
        'reopen'      => 'Reopen',
        'override'    => 'Override',
        'cancel'      => 'Cancel',
        'close_panel' => 'Close',
    ],

    'dialogs' => [
        'soft_close' => [
            'title'              => 'Soft Close Period',
            'description'        => 'Period :period is closed to regular posting. Only users with the post-in-soft-closed permission can still post journals into this period.',
            'reason'             => 'Reason (optional)',
            'reason_placeholder' => 'Why is this period closed?',
            'confirm'            => 'Soft Close Period',
        ],
        'hard_close' => [
            'title'              => 'Hard Close Period',
            'description'        => 'Period :period will accept no postings at all. The only way afterwards is to reopen it with a reason. Hard close needs both the close_period and hard_close_period permissions.',
            'reason'             => 'Reason (required)',
            'reason_placeholder' => 'Why is this period hard closed?',
            'confirm'            => 'Hard Close Period',
        ],
        'reopen' => [
            'title'              => 'Reopen Period',
            'description'        => 'A hard closed period becomes soft closed; a soft closed period becomes open. Holders of the close_period permission are notified. A reason is required.',
            'reason'             => 'Reason (required)',
            'reason_placeholder' => 'Why is this period reopened?',
            'confirm'            => 'Reopen Period',
        ],
        'override' => [
            'title'              => 'Override Warning',
            'description'        => 'The ":check" warning is acknowledged and recorded together with your reason. Only warnings can be overridden; blocking checks cannot.',
            'reason'             => 'Reason (required)',
            'reason_placeholder' => 'Why can this warning be ignored?',
            'confirm'            => 'Override Warning',
        ],
    ],

    'run' => [
        'title'        => 'Check Results',
        'success'      => 'Checks finished: :status.',
        'none'         => 'No checks have been run for this period. Run the checks to see whether it is ready to close.',
        'status'       => 'Run result',
        'started_at'   => 'Started',
        'finished_at'  => 'Finished',
        'triggered_by' => 'Run by',
        'stale'        => 'These results are outdated because journals were posted or changed after them. Run the checks again before closing or overriding.',
        'hard_closed'  => 'The period is hard closed; results are locked until it is reopened and checked again.',
        'unfinished'   => 'The latest check run is still running or did not finish (its process stopped). Its result is not used; run the checks again.',
    ],

    'checklist' => [
        'details'         => 'Details',
        'overridden'      => 'Overridden by :user: :reason',
        'overridden_anon' => 'Overridden: :reason',
        'open_link'       => 'Open the list of causes',
    ],

    'gate' => [
        'soft' => [
            'needs_run'            => 'Soft close needs a finished check run. Run the checks first.',
            'run_failed'           => 'A blocking check failed. Fix the cause, then run the checks again.',
            'run_incomplete'       => 'The latest run does not cover every blocking check. Run the checks again.',
            'run_stale'            => 'The latest run is outdated. Run the checks again.',
            'previous_period_open' => 'Period :previous is still open. Close periods in order, starting from the earliest.',
        ],
        'hard' => [
            'needs_run'            => 'Hard close needs a finished check run. Run the checks first.',
            'run_failed'           => 'A blocking check failed. Fix the cause, then run the checks again.',
            'run_incomplete'       => 'The latest run does not cover every blocking check. Run the checks again.',
            'run_stale'            => 'The latest run is outdated. Run the checks again.',
            'previous_period_open' => 'Period :previous is still open. Close periods in order, starting from the earliest.',
        ],
    ],

    'http' => [
        'too_many'  => 'Too many requests. Try again in a moment.',
        'forbidden' => 'Your permission for this action was revoked or changed. Reload the page.',
    ],

    'history' => [
        'title'   => 'Transition History',
        'empty'   => 'No status transitions for this period yet.',
        'when'    => 'When',
        'from'    => 'From',
        'to'      => 'To',
        'user'    => 'By',
        'reason'  => 'Reason',
        'no_user' => '-',
    ],

    'hard_close' => [
        'success' => 'Period :period was hard closed.',
    ],
    'override' => [
        'success' => 'The warning was overridden and recorded.',
    ],

    'links' => [
        'default'                     => 'Open the list',
        'journals_index'              => 'Journals',
        'gl_posting_statuses_index'   => 'Posting Status',
        'reports_trialBalance'        => 'Trial Balance',
        'reports_receivableAging'     => 'Receivable Aging',
        'reports_payableAging'        => 'Payable Aging',
        'fiscalPeriods_index'         => 'Fiscal Periods',
        'salesInvoices_index'         => 'Sales Invoices',
        'purchaseInvoices_index'      => 'Purchase Invoices',
        'paymentEntries_index'        => 'Payment Entries',
        'deliveryNotes_index'         => 'Delivery Notes',
        'purchaseReceipts_index'      => 'Purchase Receipts',
        'stockEntries_index'          => 'Stock Entries',
        'assetValueAdjustments_index' => 'Asset Value Adjustments',
        'taxes_index'                 => 'Taxes',
        'assets_index'                => 'Assets',
        'exchangeRates_index'         => 'Exchange Rates',
        'fxRevaluations_index'        => 'FX Revaluations',
    ],

    'hints' => [
        'balance_projection' => 'The fix is to rebuild the balance projection with the finance:rebuild-balances command (run by an administrator), then run the checks again.',
    ],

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
            'name'          => 'Unrealized FX revaluation',
            'no_balance'    => 'No foreign currency balance at the end of the period; no revaluation needed.',
            'pass'          => 'The unrealized FX revaluation of the period is complete: no adjustment left.',
            'fail'          => ':count foreign currency position(s) still need adjusting; post the unrealized FX revaluation of the period.',
            'missing_rates' => 'No closing rate on or before the period end (within the maximum rate age) for :count currency(ies); enter it on the Exchange Rates page and check again.',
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
        'suspense_balance' => [
            'name'    => 'Suspense account balance',
            'pass'    => 'The suspense account balance is zero at the end of the period.',
            'warn'    => 'The suspense account still has a balance at the end of the period; classify its transactions to the proper accounts.',
            'skipped' => 'Skipped: the Suspense Account role is not mapped. Map it on the Posting Profile page (role "suspense") if the company uses a suspense account.',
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
        'run_hard_closed'          => 'The period is hard closed; reopen it before running the checks.',
        'run_in_progress'          => 'The checks for this period are already running; wait for them to finish.',
        'run_too_soon'             => 'The checks were just run; wait :seconds seconds before running them again.',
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
