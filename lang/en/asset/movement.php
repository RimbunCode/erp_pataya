<?php

return [
    'cancel_from_delivery_note' => 'Rent out, return from rent, and sale movements come from a Delivery Note and cannot be canceled here.',
    'target_not_in_branch'      => 'The target location must belong to a branch you can use.',
    'title'                     => 'Asset Movement',
    'add'                       => 'New Movement',
    'new'                       => 'New Movement',
    'delete'                    => 'Delete Movement',
    'delete.description'        => 'Are you sure you want to delete this movement?',
    'delete.confirm'            => 'Delete',
    'cancel'                    => 'Cancel',

    'asset_must_be_active'             => 'Asset :code must be Active to be included in a movement.',
    'transfer_requires_both_locations' => 'Transfer requires both source and target location.',
    'issue_requires_target_location'   => 'Issue requires a target location.',
    'receipt_requires_source_location' => 'Receipt requires a source location.',
    'source_location_mismatch'         => 'Source location does not match the current location of asset :code.',
    'mixed_source_branches'            => 'All assets in one movement must come from the same branch.',
    'duplicate_asset'                  => 'The same asset cannot appear in more than one movement row.',
    'same_source_and_target'           => 'The target location of asset :code is the same as its source location.',
    'same_location'                    => 'The target location must be different from the source location.',
    'cancel_blocked_by_later_change'   => 'The movement cannot be canceled because the location, custodian, or status of asset :code has changed again. Cancel the later movement first.',
    'cancel_blocked_by_asset_status'   => 'This movement cannot be canceled because asset :code is no longer active or issued (for example scrapped, sold, or rented out).',

    'purpose' => [
        'issue'              => 'Issue',
        'receipt'            => 'Receipt',
        'transfer'           => 'Transfer',
        'transfer_and_issue' => 'Transfer and Issue',
        'rent_out'           => 'Rent Out',
        'return_from_rent'   => 'Return from Rent',
        'sell'               => 'Sell',
    ],

    'columns' => [

        'canCancel' => 'Can Cancel',

        'reference_id' => 'Reference Document',

        'reference_type'     => 'Reference Type',
        'to_custodian_id'    => 'Target Custodian',
        'code'               => 'Code',
        'purpose'            => 'Purpose',
        'transaction_date'   => 'Transaction Date',
        'branch_id'          => 'Branch',
        'status'             => 'Status',
        'asset_id'           => 'Asset',
        'source_location_id' => 'Source Location',
        'target_location_id' => 'Target Location',
    ],
];
