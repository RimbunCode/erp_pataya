<?php

return [
    'issue' => [
        'subject'     => 'Report :report: KPI does not match the table',
        'description' => "Active filter: :filter\nKPI row count: :kpi_rows\nTable row count: :table_rows\nURL: :url",
        'no_filter'   => 'none',

        // Finance report consistency checks (Finance Phase 5).
        'check_subject'     => 'Report :report: consistency check failed',
        'check_description' => "Failed check: :check\nActive filter: :filter\nURL: :url",
    ],

    'notification' => [
        'title'   => 'Report has a problem',
        'message' => 'Ticket :ticket: the KPI of report :report does not match the table contents.',
    ],

    'filter' => [
        'item'         => 'Item',
        'warehouse'    => 'Warehouse',
        'category'     => 'Category',
        'date_from'    => 'Date from',
        'date_to'      => 'Date to',
        'supplier'     => 'Supplier',
        'customer'     => 'Customer',
        'status'       => 'Status',
        'pic'          => 'PIC',
        'asset'        => 'Asset',
        'service_type' => 'Service type',

        // Financial reports (Finance Phase 5).
        'fiscal_period'     => 'Fiscal period',
        'branch'            => 'Branch',
        'currency'          => 'Currency',
        'legacy_unbalanced' => 'Unbalanced legacy journals',
        'excluded'          => 'Excluded',
        'account_id'        => 'Account',
        'party_type'        => 'Party type',
        'party_id'          => 'Party',
        'source_type'       => 'Source document type',
        'source_id'         => 'Source document',
        'only_active'       => 'Account view',
        'only_active_value' => 'Accounts with transactions only',
    ],

    'transaction_type' => [
        'unknown'          => 'Unknown',
        'purchase_receipt' => 'Purchase Receipt',
        'delivery_note'    => 'Delivery Note',
        'stock_entry'      => 'Stock Entry',
        'purchase_invoice' => 'Purchase Invoice (value adjustment)',
    ],

    'stock_mutation' => [
        'title' => 'Stock Mutation',
        'kpi'   => [
            'total_transaction' => 'Total Transactions',
            'total_in'          => 'Total Items In',
            'total_out'         => 'Total Items Out',
        ],
    ],

    'sales' => [
        'title' => 'Sales Report',
        'chart' => 'Sales value per date',
        'kpi'   => [
            'total_transaction' => 'Total Transactions',
            'total_quantity'    => 'Total Quantity',
            'sales_value'       => 'Sales Value',
            'tax_value'         => 'Tax Value',
        ],
        'payment' => [
            'belum_ada'   => 'No invoice yet',
            'belum_lunas' => 'Unpaid',
            'lunas'       => 'Paid',
        ],
        'delivery' => [
            'belum'    => 'Not delivered',
            'sebagian' => 'Partially delivered',
            'terkirim' => 'Delivered',
        ],
    ],

    'purchase' => [
        'title' => 'Purchase Report',
        'chart' => 'Total purchases per date',
        'kpi'   => [
            'total_transaction' => 'Total Transactions',
            'total_quantity'    => 'Total Quantity',
            'purchase_value'    => 'Total Value',
            'tax_value'         => 'Tax Value',
        ],
    ],

    'sales_invoice' => [
        'title' => 'Sales Invoice Report',
        'kpi'   => [
            'total_transaction'  => 'Transactions',
            'total_item'         => 'Items',
            'total_amount'       => 'Total Invoice',
            'tax_value'          => 'VAT Value',
            'outstanding_amount' => 'Outstanding Receivable',
        ],
        'payment' => [
            'lunas'    => 'Paid',
            'sebagian' => 'Partially paid',
            'belum'    => 'Unpaid',
        ],
    ],

    'purchase_invoice' => [
        'title' => 'Purchase Invoice Report',
        'kpi'   => [
            'total_transaction'  => 'Transactions',
            'total_item'         => 'Items',
            'dpp_value'          => 'DPP Value',
            'tax_value'          => 'VAT Value',
            'outstanding_amount' => 'Outstanding Payable',
        ],
        'payment' => [
            'lunas'    => 'Paid',
            'sebagian' => 'Partially paid',
            'belum'    => 'Unpaid',
        ],
    ],

    'work_order' => [
        'title'    => 'Work Order Monitoring',
        'progress' => [
            'berjalan' => 'Running',
            'selesai'  => 'Finished',
        ],
        'kpi' => [
            'total'    => 'Total Jobs',
            'finished' => 'Finished Jobs',
            'running'  => 'Running Jobs',
            'avg_days' => 'Average Duration (days)',
        ],
    ],

    'sparepart_usage' => [
        'title' => 'Sparepart Usage Report',
        'kpi'   => [
            'total_item'     => 'Total Item Types',
            'total_quantity' => 'Total Quantity',
            'total_value'    => 'Total Sparepart Value',
        ],
    ],

    'team_activity' => [
        'title' => 'Team Member Report',
        'kpi'   => [
            'total_activity' => 'Total Activities',
            'total_pic'      => 'PICs Involved',
            'total_work'     => 'Jobs Touched',
        ],
    ],

    'team' => [
        'no_pic' => 'No PIC',
    ],

    'finance' => [
        'total'        => 'Total',
        'balance_type' => [
            'debit'  => 'Debit',
            'credit' => 'Credit',
        ],
        'columns' => [
            'account_number' => 'Account Number',
            'account_name'   => 'Account Name',
            'level'          => 'Level',
            'balance_type'   => 'Normal Balance',
            'opening'        => 'Opening Balance',
            'debit'          => 'Debit',
            'credit'         => 'Credit',
            'closing'        => 'Closing Balance',
            'date'           => 'Date',
            'journal_code'   => 'Journal',
            'source'         => 'Source Document',
            'party'          => 'Party',
            'description'    => 'Description',
            'balance'        => 'Balance',
        ],
        'trial_balance' => [
            'title'   => 'Trial Balance',
            'own_row' => ':name (this account only)',
            'kpi'     => [
                'opening_debit'  => 'Opening Debit Side',
                'opening_credit' => 'Opening Credit Side',
                'debit'          => 'Debit Movement',
                'credit'         => 'Credit Movement',
                'closing_debit'  => 'Closing Debit Side',
                'closing_credit' => 'Closing Credit Side',
            ],
        ],
        'general_ledger' => [
            'title' => 'General Ledger',
            'kpi'   => [
                'total_line' => 'Lines',
                'debit'      => 'Total Debit',
                'credit'     => 'Total Credit',
                'opening'    => 'Opening Balance',
                'closing'    => 'Closing Balance',
            ],
            'opening_row' => 'Opening balance',
            'total_row'   => 'Account total',
        ],
        'check' => [
            'status' => [
                'ok'      => 'passed',
                'failed'  => 'FAILED',
                'skipped' => 'not checked',
            ],
            'difference'  => 'expected :expected, actual :actual',
            'tb_movement' => [
                'name' => 'Debit movement equals credit movement',
            ],
            'tb_closing' => [
                'name' => 'Closing debit side equals credit side',
            ],
            'gl_closing' => [
                'name'    => 'General Ledger closing balance equals Trial Balance',
                'skipped' => 'A party or source document filter is active, so it cannot be compared with the Trial Balance.',
                'failed'  => ':count accounts differ, first is account :account.',
            ],
        ],
        'notice' => [
            'posting_lag'      => ':total journal postings have not reached the ledger (:pending pending, :failed failed). The figures are incomplete.',
            'posting_lag_link' => 'Open posting monitor',

            'posting_lag_undetermined' => 'Some journal postings have not reached the ledger and their branch cannot be determined. The figures may be incomplete.',
            'projection'               => [
                'failed'         => 'The last balance reconciliation found differences. Figures are calculated directly from journals and may be slower.',
                'unknown'        => 'The balance summary has not been verified yet. Figures are calculated directly from journals and may be slower.',
                'stale_timezone' => 'The company time zone changed since the last balance reconciliation. Figures are calculated directly from journals and may be slower.',
            ],
            'missing_journal'   => ':count ledger lines in this range have no journal yet.',
            'legacy_unbalanced' => ':count unbalanced legacy journals fall in this range.',
            'legacy_excluded'   => 'Those journals are excluded from the figures.',
            'no_period'         => ':count journal lines in this range belong to no fiscal period.',
            'no_balance_type'   => 'Accounts without a normal balance are shown as debit: :accounts.',
            'tree'              => 'The account tree is inconsistent. Parent figures follow the recorded parent account.',
            'narrowed'          => 'A party or source document filter is active: opening and running balances only cover matching lines.',
        ],
        'export' => [
            'pdf_too_large' => 'The General Ledger PDF is limited to :limit rows. Narrow the range or account, or download CSV.',
        ],
        'page' => [
            'checks'              => 'Consistency checks',
            'report_issue'        => 'Report this problem',
            'report_issue_done'   => 'Ticket :ticket was created and forwarded to the IT team.',
            'report_issue_failed' => 'Could not create the ticket. Try again.',
            'expand_all'          => 'Expand all',
            'collapse_all'        => 'Collapse all',
            'toggle'              => 'Expand or collapse :name',
            'empty'               => 'No data for this filter.',
            'total_account'       => 'Account total (whole range)',
            'opening'             => 'Opening balance',
            'carried'             => 'Balance brought forward from the previous page',
            'continues'           => 'This account continues on the next page.',
            'filter_source'       => 'Filter by this document',
            'legacy'              => 'Unbalanced legacy journal',
            'own_balance'         => 'Includes this account\'s own balance: opening :opening, debit :debit, credit :credit, closing :closing.',
            'own_ledger'          => 'General Ledger of :name (this account only)',
        ],
    ],

    'group' => 'Reports',

    'export' => [
        'generated_at' => 'Generated at',
        'filter'       => 'Filter',
    ],

    'columns' => [
        'code'                => 'Number',
        'item_code'           => 'Item Code',
        'item_name'           => 'Item Name',
        'warehouse'           => 'Warehouse',
        'unit'                => 'Unit',
        'quantity'            => 'Quantity',
        'unit_price'          => 'Unit Price',
        'stock_value'         => 'Stock Value',
        'transaction_date'    => 'Date',
        'transaction_type'    => 'Transaction Type',
        'quantity_change'     => 'Quantity Change',
        'quantity_after'      => 'Quantity After',
        'customer'            => 'Customer',
        'supplier'            => 'Supplier',
        'sales_value'         => 'Sales Value',
        'purchase_value'      => 'Total Value',
        'tax_value'           => 'Tax',
        'invoice_code'        => 'Invoice',
        'payment'             => 'Payment Status',
        'delivery'            => 'Delivery Status',
        'supplier_invoice'    => 'Supplier Invoice No.',
        'dpp'                 => 'DPP',
        'discount'            => 'Discount',
        'total_amount'        => 'Total Invoice',
        'paid_total'          => 'Total Paid',
        'last_payment_date'   => 'Last Payment Date',
        'outstanding'         => 'Outstanding',
        'note'                => 'Note',
        'sales_order_code'    => 'Related SO',
        'purchase_order_code' => 'Related PO',
        'asset'               => 'Asset',
        'service_type'        => 'Service Type',
        'progress'            => 'Progress',
        'start_date'          => 'Start Date',
        'completion_date'     => 'Completion Date',
        'duration'            => 'Duration (days)',
        'total_value'         => 'Total Value',
        'pic'                 => 'PIC',
        'status'              => 'Status',
        'description'         => 'Description',
    ],

    'stock_balance' => [
        'title' => 'Stock Balance',
        'kpi'   => [
            'total_item'  => 'Total Items On Hand',
            'total_value' => 'Total Stock Value',
        ],
    ],
];
