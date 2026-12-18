<?php

return [
    'title'              => 'VAT Tax Period Lock',
    'description'        => 'Tax-affecting documents dated on or before the lock date cannot be created, changed, or canceled. This lock is separate from accounting period closing.',
    'date'               => 'Lock date',
    'date_help'          => 'Leave empty for no lock. Use the end of the tax period that has been reported (e.g. 31 October).',
    'current_none'       => 'No lock set.',
    'current'            => 'Locked through :date.',
    'reason'             => 'Reason',
    'reason_placeholder' => 'Required when the date moves back or the lock is removed',
    'save'               => 'Save lock',
    'saved'              => 'Tax period lock updated.',
    'unchanged'          => 'The lock date did not change.',
    'read_only'          => 'Changing the lock requires the tax period lock permission.',
    'enforcement_off'    => 'Period enforcement is off, so the tax period lock does not apply yet. Turn on period enforcement for the lock to take effect.',
    'history'            => 'Change history',
    'history_empty'      => 'No changes yet.',
    'history_row'        => ':old to :new by :user',
    'none'               => 'no lock',
    'errors'             => [
        'tax_invoice_locked' => 'A tax invoice dated :date falls in a locked tax period (through :lock). Move the lock date first if this really needs to change.',
        'journal_locked'     => 'A journal with VAT accounts dated :date falls in a locked tax period (through :lock). Use a date after the lock date, or move the lock date first.',
        'void_locked'        => 'Cancellation rejected: the journal with VAT accounts dated :date is in a locked tax period (until :lock). Move the lock date first, or use a correcting document dated after the lock.',
        'future_date'        => 'The lock date cannot be in the future.',
        'reason_required'    => 'A reason is required when the lock date moves back or the lock is removed.',
    ],
];
