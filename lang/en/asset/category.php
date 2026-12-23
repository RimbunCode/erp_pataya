<?php

return [
    'title'              => 'Asset Category',
    'add'                => 'Add Asset Category',
    'categories'         => 'Asset Categories',
    'new'                => 'New Asset Category',
    'delete'             => 'Delete Asset Category',
    'delete.description' => 'Are you sure you want to delete this asset category?',
    'delete.confirm'     => 'Delete',
    'cancel'             => 'Cancel',
    'category'           => 'Asset Category',
    'columns'            => [
        'category_name'            => 'Category Name',
        'non_depreciable_category' => 'Non-Depreciable',
        'enable_cwip_accounting'   => 'Enable CWIP Accounting',
    ],
    'accounts' => [
        'title'   => 'Accounts per Branch',
        'columns' => [
            'branch'                           => 'Branch',
            'fixed_asset_account'              => 'Fixed Asset Account',
            'accumulated_depreciation_account' => 'Accumulated Depreciation',
            'depreciation_expense_account'     => 'Depreciation Expense',
            'capital_work_in_progress_account' => 'CWIP Account',
            'gain_loss_disposal_account'       => 'Gain/Loss on Disposal',
        ],
    ],
];
