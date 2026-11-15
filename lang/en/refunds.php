<?php

/*
| Refunds (S11 Part B): money back from a client's unallocated credit.
*/

return [

    'list' => [
        'title' => 'Refunds',
        'search' => 'Number, client, STIR, 1C number',
        'empty_title' => 'No refunds yet',
        'empty_hint' => 'A refund is created from a client’s unallocated credit, in the Finance tab of the client card.',
    ],

    'columns' => [
        'number' => 'Number',
        'client' => 'Client',
        'amount' => 'Amount',
        'account' => 'Bank account',
        'reason' => 'Reason',
        'creator' => 'Created by',
        'status' => 'Status',
        'one_c' => '1C',
    ],

    'fields' => [
        'amount' => 'Amount',
        'reason' => 'Reason',
        'text' => 'Comment',
        'account' => 'Bank account',
        'cancelled' => 'Cancelled',
    ],

    'create' => [
        'action' => 'Refund money…',
        'title' => 'Refund money to the client',
        'max' => 'At most :amount soʻm (unallocated credit)',
        'default' => 'default',
        'no_account' => 'The client has no bank account. Add one on the Overview tab first.',
        'note' => 'The account details are saved on the refund as a copy. A refund request goes to 1C; it becomes “Paid” when 1C posts the outgoing payment.',
        'submit' => 'Create refund request',
    ],

    'cancel' => [
        'action' => 'Cancel refund…',
        'title' => 'Cancel :number?',
        'body' => 'The amount goes back to the client’s credit.',
        'confirm' => 'Cancel refund',
        'flash' => 'Refund cancelled.',
        'flash_1c' => 'Refund cancelled. Cancel the request in 1C by hand.',
    ],

    'movement' => [
        'title' => 'Refund',
        'paid' => 'Paid :amount soʻm · :date',
        'snapshot' => 'Copy of the account at the time of the request.',
        'outgoing' => '1C outgoing payment',
    ],

    'alerts' => [
        'cancel_in_1c' => 'Cancel request :number in 1C by hand: the CRM doesn’t send cancellations.',
        'paid_after_cancel' => '1C posted the payment after the refund was cancelled — the refund was set back to “Paid”.',
        'paid_less' => '1C paid :paid (requested :amount). :diff went back to the client’s credit.',
        'paid_more' => '1C paid :paid (requested :amount): the client’s credit went negative.',
    ],

    'flash' => [
        'created' => ':number created · sending to 1C',
    ],

    'errors' => [
        'amount_required' => 'Enter the amount.',
        'reason_required' => 'Choose a reason.',
        'text_required' => 'Describe the reason.',
        'over_credit' => 'At most :amount soʻm.',
        'credit_changed' => 'The credit changed: now :amount soʻm.',
        'account_required' => 'Choose a bank account.',
        'd5' => 'You changed this account on :date (within 30 days) — another finance user or admin must create the refund.',
    ],

];
