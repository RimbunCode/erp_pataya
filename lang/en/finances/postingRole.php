<?php

return [
    'title' => 'Account Roles',

    'roles' => [
        'receivable'                    => 'Receivable',
        'payable'                       => 'Payable',
        'revenue'                       => 'Revenue',
        'cost_of_goods_sold'            => 'Cost of Goods Sold',
        'stock'                         => 'Inventory',
        'stock_received_but_not_billed' => 'Stock Received But Not Billed',
        'expense'                       => 'Document Expense',
        'stock_adjustment'              => 'Stock Adjustment',
        'expense_included_in_valuation' => 'Expense Included in Valuation',
        'fixed_asset'                   => 'Fixed Asset',
        'accumulated_depreciation'      => 'Accumulated Depreciation',
        'depreciation_expense'          => 'Depreciation Expense',
        'capital_work_in_progress'      => 'Capital Work in Progress',
        'gain_loss_disposal'            => 'Gain/Loss on Asset Disposal',
        'asset_revaluation'             => 'Asset Value Adjustment Difference',
        'cash_or_bank'                  => 'Cash or Bank',
        'tax_output'                    => 'Output Tax',
        'tax_input'                     => 'Input Tax',
        'withholding_receivable'        => 'Withholding Tax Receivable',
        'withholding_payable'           => 'Withholding Tax Payable',
        'rounding'                      => 'Rounding',
        'discount'                      => 'Discount',
        'fx_gain'                       => 'FX Gain',
        'fx_loss'                       => 'FX Loss',
        'customer_advance'              => 'Customer Advance',
        'supplier_advance'              => 'Supplier Advance',
        'payment_difference'            => 'Payment Difference',
        'unrealized_fx_gain'            => 'Unrealized FX Gain',
        'unrealized_fx_loss'            => 'Unrealized FX Loss',
        'retained_earnings'             => 'Retained Earnings',
        'suspense'                      => 'Suspense Account',
    ],
    // Document-specific roles (chosen by the user on the document, not mapped in the profile).
    'document_roles' => [
        'transfer_source'      => 'Transfer Source Account',
        'transfer_destination' => 'Transfer Destination Account',
    ],
];
