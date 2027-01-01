<?php

return [
    'title'           => 'Manage Customers',
    'add'             => 'Add Customer',
    'basic_info'      => 'Basic Information',
    'customers'       => 'Customers',
    'customer_detail' => 'Customer Details',
    'address'         => 'Customer Address',
    'branches'        => 'Branches',
    'new'             => 'New Customer',
    'errors'          => [
        'branch_in_use' => 'Branch :branch is already used by documents and cannot be removed. Disable it instead.',
    ],
    'columns' => [
        'name'                    => 'Name',
        'phone'                   => 'Phone',
        'email'                   => 'Email',
        'address'                 => 'Address',
        'street'                  => 'Street',
        'city'                    => 'City',
        'province'                => 'Province',
        'zip_code'                => 'Zip Code',
        'country'                 => 'Country',
        'country.placeholder'     => 'Select a country',
        'vat'                     => 'VAT Number',
        'is_internal'             => 'Customer Internal',
        'is_disabled'             => 'Disabled',
        'created_at'              => 'Created at',
        'is_disabled.placeholder' => 'Select a status',
        'is_disabled.options'     => [
            'active'   => 'Active',
            'disabled' => 'Inactive',
        ],
        'branch_name' => 'Branch Name',
    ],
];
