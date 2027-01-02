<?php

return [
    'cancel_blocked_disposed'      => 'This value adjustment cannot be canceled because asset :code has been scrapped, sold, or canceled. Cancel the disposal document first.',
    'cancel_blocked_below_salvage' => 'This value adjustment cannot be canceled because the book value of asset :code would fall below its salvage value.',
    'title'                        => 'Asset Value Adjustment',
    'add'                          => 'New Value Adjustment',
    'new'                          => 'New Value Adjustment',
    'delete'                       => 'Delete Value Adjustment',
    'delete.description'           => 'Are you sure you want to delete this value adjustment?',
    'delete.confirm'               => 'Delete',
    'cancel'                       => 'Cancel',

    'account_not_found' => 'GL account not found for this asset category/branch. Please configure AssetCategoryAccount first.',

    'columns' => [
        'code'                  => 'Code',
        'asset_id'              => 'Asset',
        'asset'                 => 'Asset',
        'date'                  => 'Date',
        'current_asset_value'   => 'Current Asset Value',
        'new_asset_value'       => 'New Asset Value',
        'difference_amount'     => 'Difference',
        'difference_account_id' => 'Difference Account',
        'status'                => 'Status',
    ],
];
