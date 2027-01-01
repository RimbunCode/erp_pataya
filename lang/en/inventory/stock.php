<?php

return [
    'title'              => 'Stocks',
    'add'                => 'New Stock',
    'stocks'             => 'Stocks',
    'new'                => 'New Stock',
    'delete'             => 'Delete Stock',
    'delete.description' => 'Are you sure you want to delete this stock?',
    'delete.confirm'     => 'Delete',
    'cancel'             => 'Cancel',
    'stock'              => 'Stock',
    'columns'            => [
        'quantity'           => 'Quantity',
        'rented_quantity'    => 'Rented Quantity',
        'reserved_quantity'  => 'Reserved Quantity',
        'incoming_quantity'  => 'Incoming Quantity',
        'actual_quantity'    => 'Actual Quantity',
        'ready_quantity'     => 'Ready Quantity',
        'projected_quantity' => 'Projected Quantity',
    ],
    'not_in_warehouse' => 'Item :item is not in :warehouse stock',
    'insufficient'     => 'Item :item in :warehouse stock is :available but you need :needed (:ordered)',
];
