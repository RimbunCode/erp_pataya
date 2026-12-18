<?php

return [
    'title'           => 'Company Settings',
    'company_details' => [
        'title'               => 'Company Details',
        'name'                => 'Company Name',
        'short_name'          => 'Short Name',
        'email'               => 'Email',
        'phone'               => 'Phone',
        'street'              => 'Street',
        'city'                => 'City',
        'state'               => 'State',
        'zip_code'            => 'Zip Code',
        'country'             => 'Country',
        'country.placeholder' => 'Select a country',
        'bank_name'           => 'Bank Name',
        'bank_account_name'   => 'Bank Account Name',
        'bank_account_number' => 'Bank Account Number',
        'logo'                => 'Company Logo',
    ],
    'preferences' => [
        'title'                        => 'Preferences',
        'default_currency'             => 'Default Currency',
        'default_currency.placeholder' => 'Select a default currency',
        'timezone'                     => 'Timezone',
        'timezone.placeholder'         => 'Select a timezone',
    ],
    'email_setup' => [
        'title'                => 'Email Setup',
        'protocol'             => 'Protocol',
        'protocol.placeholder' => 'Select a protocol',
        'encryption'           => 'Encryption',
        'host'                 => 'Host',
        'port'                 => 'Port',
        'username'             => 'Username',
        'password'             => 'Password',
        'password_hint'        => 'Leave blank to keep the saved password.',
        'from_address'         => 'From Address',
        'from_name'            => 'Form Name',
    ],

    'errors' => [
        'currency_locked' => 'The base currency cannot be changed because the ledger already contains journals. Changing it would mix amounts in different currencies.',
        'timezone_locked' => 'The company time zone cannot be changed because posted journals or closed fiscal periods exist. Changing it would shift journal days and the boundaries of closed periods.',
    ],
];
