<?php

/*
| The customer invoice (CRM print and PDF, S11), always in the invoice's (= the order's) language.
*/

return [

    'title' => 'INVOICE No. :number of :date',
    'due' => 'Due date: :date',
    'basis' => 'Basis',
    'order_line' => 'Order No. :number',
    'delivery_line' => 'Delivery No. :number of :date',
    'services_line' => 'Services: order :number',
    'columns' => [
        'price' => 'Price incl. VAT',
        'vat_rate' => 'VAT rate',
        'vat' => 'VAT amount',
        'sum' => 'Amount incl. VAT',
    ],
    'total_excl' => 'Total excl. VAT',
    'total' => 'Total to pay',
    'director' => 'Director',
    'accountant' => 'Chief accountant',
    'watermark_cancelled' => 'CANCELLED',

];
