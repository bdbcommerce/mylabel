<?php

/*
| Payments (S11 Part B): from 1C only; the list, the payment page, allocation.
*/

return [

    'negative' => 'negative',

    'direction' => [
        'incoming' => 'Incoming',
        'outgoing' => 'Outgoing',
    ],

    'list' => [
        'title' => 'Payments',
        'search' => 'Number, 1C number, bank ref., payer, STIR, purpose, invoice',
        'all' => 'All',
        'direction' => 'Direction',
        'all_directions' => 'All',
        'empty_title' => 'No payments from 1C yet',
        'empty_hint' => 'Payments are fetched from 1C every 30 minutes.',
        'to_sync' => 'Open 1C sync',
        'queue_empty' => 'The queue is empty: every payment is allocated.',
    ],

    'filters' => [
        'queue' => 'Queue',
        'unallocated' => 'Unallocated',
        'unknown' => 'Unknown payer',
        'review' => 'Needs review',
        'unlinked' => 'Unlinked outgoing',
        'investor' => 'Investor payment?',
    ],

    'columns' => [
        'number' => 'Number',
        'date' => 'Date',
        'payer' => 'Payer',
        'amount' => 'Amount',
        'unallocated' => 'Unallocated',
        'status' => 'Status',
        'flags' => 'Flags',
    ],

    'fields' => [
        'direction' => 'Direction',
        'purpose' => 'Purpose',
        'reference' => 'Bank order no.',
        'amount' => 'Amount',
        'allocated' => 'Allocated',
        'unallocated' => 'Unallocated',
        'unallocated_here' => 'Unallocated from this payment',
        'company_credit' => 'Company credit',
    ],

    'sections' => [
        'details' => '1C data',
        'amounts' => 'Amounts',
    ],

    'alerts' => [
        'unknown' => 'Payer not found in the CRM: :name, STIR :tax_id. Checked again on every sync (last: :time).',
        'search_stir' => 'Search clients by this STIR',
        'create_company' => 'Create a company with this STIR',
        'cancelled' => 'Cancelled in 1C: its allocations were removed and the invoices went back to their previous status. Nothing else was cancelled automatically.',
        'amount_changed' => 'The amount changed in 1C: the newest allocations were removed until it fits. See the history.',
        'payer_changed' => 'The payer changed in 1C: every allocation was removed.',
        'other_company' => 'The payment names an invoice of another company: nothing was allocated. Fix the payer in 1C or allocate by hand.',
        'negative' => 'The company’s credit is negative: remove allocations or settle it in 1C.',
        'foreign' => ':currency payment: not allocated to UZS invoices and not counted as credit. Settle it in 1C.',
        'outgoing_refund' => 'Outgoing payment · paid refund :number.',
        'outgoing_unlinked' => 'Outgoing payment not linked to a refund: it doesn’t touch credit.',
    ],

    'allocations' => [
        'title' => 'Allocations',
        'none' => 'Nothing allocated yet.',
        'show_removed' => 'Show removed',
        'removed_by' => 'Removed by :name: :reason',
        'menu' => 'Allocation actions',
    ],

    'allocate' => [
        'title' => 'Allocate',
        'subtitle' => 'open invoices, oldest due date first',
        'due' => 'due :date',
        'amount_label' => 'Amount to allocate, :number',
        'fill' => 'Fill remaining',
        'oldest_first' => 'Oldest due first',
        'footer' => 'To allocate :amount / :of soʻm',
        'action' => 'Allocate…',
        'fully' => 'This payment is fully allocated.',
        'held' => 'Its money is held by a refund of this company: nothing is left to allocate.',
        'no_open' => 'The company has no issued invoices to allocate to.',
        'confirm_title' => 'Allocate :number?',
        'confirm_body' => 'Each invoice’s new paid amount and status:',
        'confirm' => 'Allocate',
        'new_state' => ':paid / :total → :status',
        'left' => 'Left unallocated',
        'changed' => 'The payment or an invoice changed: check the new numbers.',
        'flash' => 'Payment allocated.',
        'refused' => [
            'outgoing' => 'Outgoing payments are not allocated to invoices.',
            'unknown' => 'It can’t be allocated until the payer is identified.',
            'pending' => 'Not posted in 1C yet: it can be allocated once confirmed.',
            'cancelled' => 'Cancelled in 1C: it can’t be allocated.',
            'foreign' => 'A foreign-currency payment is not allocated to UZS invoices.',
            'investment' => 'This payment is an investment contribution: it is not allocated to invoices.',
            'investor_payment' => 'Flagged “Investor payment?”: link it as a contribution or mark it reviewed first.',
        ],
        'errors' => [
            'nothing' => 'Enter an amount for at least one invoice.',
            'invalid' => 'Enter a whole amount in soʻm, without a minus sign.',
            'row_over' => 'More than remaining (:amount)',
            'fix_rows' => 'Fix the amounts marked in red.',
            'over_payment' => 'This payment has only :amount soʻm left.',
            'over_invoice' => ':number has only :amount soʻm remaining.',
            'other_company' => 'Only invoices of the payer’s company can be paid.',
            'not_open' => ':number is no longer open for payment.',
            'already_removed' => 'This allocation was already removed.',
        ],
    ],

    'remove' => [
        'action' => 'Remove allocation…',
        'title' => 'Remove the allocation to :number?',
        'body' => 'The invoice status is recalculated and the money goes back to the company’s credit. The row stays in the history.',
        'confirm' => 'Remove',
        'flash' => 'Allocation removed.',
    ],

    'removed' => [
        'cancelled' => 'Payment cancelled in 1C',
        'amount_changed' => 'Amount lowered in 1C',
        'payer_changed' => 'Payer changed in 1C',
    ],

    'review' => [
        'action' => 'Mark reviewed',
        'title' => 'Mark as reviewed?',
        'body' => 'The flag “:flag” leaves the queue. This is logged.',
        'flash' => 'Marked as reviewed.',
        'nothing' => 'Nothing to review.',
    ],

    'errors' => [
        'gone' => 'This payment no longer exists.',
        'unknown_status' => 'Unknown payment status ":status"',
    ],

];
