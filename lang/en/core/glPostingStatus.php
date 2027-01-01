<?php

return [
    'title'                => 'GL Posting Status',
    'name'                 => 'GL Posting Status',
    'retry'                => 'Retry',
    'zero_total_retry'     => 'The posting value of this receipt is 0, so no journal can be created. Check the receipt line values and the stock valuation first.',
    'retry_failed'         => 'Retry failed: :error',
    'source_missing_retry' => 'The source document of this posting no longer exists, so it cannot be retried.',
    'unsupported_retry'    => 'This document type cannot be retried from here.',
    'legacy_invoice_retry' => 'This invoice was approved before its stock journal value was recorded, so its posting cannot be retried here. Correct the journal manually.',

    'columns' => [
        'referenceable_type' => 'Document Type',
        'referenceable'      => 'Document',
        'status'             => 'Status',
        'retry_count'        => 'Retry Count',
        'last_error'         => 'Last Error',
        'posted_at'          => 'Posted At',
        'created_at'         => 'Created At',
    ],
    'safe_error' => [
        'database' => 'A database error occurred while posting. See the application log for details.',
    ],
];
