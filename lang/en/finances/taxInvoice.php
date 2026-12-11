<?php

return [
    'transaction_code' => [
        'options' => [
            '01' => '01 - Standard VAT-liable Supply (excl. codes 04-09)',
            '02' => '02 - Supply to Government Treasurer VAT Collector',
            '03' => '03 - Supply to Non-Government VAT Collector',
            '04' => '04 - Other Value Tax Base (DPP Nilai Lain)',
            '07' => '07 - Supply with VAT Not Collected',
            '08' => '08 - Supply with VAT Exempted',
            '09' => '09 - Asset Disposal (Article 16D)',
            '10' => '10 - Supply with Other Rate',
        ],
    ],
    // Tax invoice actions recorded from Coretax (spec finance-tax-invoice-issue). The ERP only records the outcome.
    'errors' => [
        'status_not_allowed'  => 'A tax invoice can only be recorded on an invoice that is approved and not canceled.',
        'is_return'           => 'A return invoice cannot have a tax invoice.',
        'already_recorded'    => 'The tax invoice is already recorded.',
        'serial_format'       => 'The tax invoice number may only contain digits, dots, and hyphens, up to 32 characters.',
        'serial_duplicate'    => 'This tax invoice number has already been recorded.',
        'code_invalid'        => 'The tax invoice transaction code is not valid.',
        'date_before_invoice' => 'The tax invoice date cannot be before the invoice date (:date).',
        'date_in_future'      => 'The tax invoice date cannot be after today.',
        'zero_ppn'            => 'This invoice has no VAT. A tax invoice can only be recorded with transaction code 07 or 08.',
        'no_active'           => 'This invoice has no active tax invoice.',
        'no_history'          => 'The tax invoice on this invoice has no history (legacy data), so it cannot be marked canceled or replaced from here.',
        'no_replace_target'   => 'There is no active tax invoice to replace on this invoice or on the invoice it was amended from.',
        'ambiguous_target'    => 'More than one active tax invoice was found on the amended-from invoices, so the one to replace cannot be determined.',
    ],
    'success' => [
        'recorded'       => 'Tax invoice recorded.',
        'canceled'       => 'Tax invoice marked as canceled.',
        'replaced'       => 'Replacement tax invoice recorded.',
        'input_recorded' => 'Input tax invoice recorded.',
    ],
];
