<?php

/*
| The company card's Finance tab (S11 Part B): exposure (review §4.1, display only), invoices, payments, refunds.
*/

return [

    'exposure' => [
        'title' => 'Exposure',
        'owed' => 'Owed (issued, unpaid)',
        'of_which_overdue' => 'of which overdue :amount',
        'unbilled' => 'Not yet invoiced',
        'credit' => 'Unallocated credit',
        'exposure' => 'Exposure',
        'limit' => 'Credit limit',
        'headroom' => 'Headroom',
        'over_by' => 'Over the limit by',
        'terms' => 'Payment terms',
        'no_limit_note' => 'No credit limit: the amount isn’t limited, but an overdue invoice still counts.',
        'edit_terms' => 'Change limit and terms',
    ],

    'overdue' => [
        'title' => 'Overdue invoices',
        'none' => 'Nothing overdue.',
    ],

    'open' => [
        'title' => 'Open invoices',
        'all' => 'All invoices →',
        'of' => 'of :total',
        'none' => 'No open invoices.',
    ],

    'unbilled' => [
        'title' => 'Orders not yet invoiced',
        'none' => 'Everything is invoiced.',
    ],

    'payments' => [
        'title' => 'Unallocated payments',
        'none' => 'No unallocated payments.',
    ],

    'refunds' => [
        'none' => 'No refunds.',
    ],

];
