<?php

return [
    'not_a_return'                           => 'A return source row can only be set on a return document.',
    'source_required'                        => 'A return row must reference its source row on the returned invoice.',
    'item_not_in_invoice'                    => 'The return source row does not belong to the invoice being returned.',
    'row_mismatch'                           => 'The return row does not match its source row (different item, unit, or source).',
    'invoice_not_returnable'                 => 'The returned invoice must be approved, not canceled, and not itself a return.',
    'quantity_exceeds_remaining'             => 'Return quantity exceeds the remaining returnable quantity (:max).',
    'cancel_exceeds_billing_tolerance'       => 'The return cannot be canceled because restoring its billed quantity would push the order or receipt row past the over-billing tolerance (:tolerance%). Check the invoices that already billed these items again.',
    'cancel_exceeds_billing_value_tolerance' => 'The return cannot be canceled because restoring its billed value would push the order past the over-billing tolerance (:tolerance%). Check the invoices that already billed these items again.',
    'cancel_blocked_by_pending_return'       => 'The invoice cannot be canceled while its return is waiting for approval. Approve or reject the return first.',
    'party_mismatch'                         => 'The customer or supplier of a return must match the original invoice.',
    'currency_mismatch'                      => 'The currency of a return must match the original invoice.',
    'price_exceeds_source'                   => 'The price exceeds the price on the original invoice (:max).',
    'value_exceeds_source'                   => 'The return value exceeds the value on the original invoice (:max). Check the price and discount.',
    'tax_mismatch'                           => 'The taxes of a return line must match the original invoice line.',
];
