<?php

/*
| Client invoices (S11 Part A): the list, the invoice page, the order and delivery panels.
*/

return [

    'draft_label' => 'Draft',
    'overdue_badge' => 'Overdue · :days',
    'overdue_short' => 'Overdue',
    'bar_label' => 'Invoice draft commands',
    'notes_hint' => 'Internal: never printed and never sent to 1C.',

    'basis' => [
        'services' => 'Services',
        'service_ticket' => 'Service ticket',
    ],

    'due' => [
        'on_invoice_date' => 'On the invoice date',
        'days' => '{1} :count day|[2,*] :count days',
        'overdue_days' => '{1} :count day overdue|[2,*] :count days overdue',
        'recomputed_hint' => 'Unless you change it, it is recomputed for the issue day.',
        'basis' => [
            'order' => 'Order terms: :days',
            'company' => 'Client terms: :days',
            'manual' => 'Date picked by hand',
        ],
    ],

    'fields' => [
        'client' => 'Client',
        'tax_id' => 'STIR',
        'order' => 'Order',
        'basis' => 'Basis',
        'completed' => 'Completed: :date',
        'issued' => 'Issued',
        'due_date' => 'Due date',
        'due_short' => 'due :date',
        'total' => 'Total',
        'paid' => 'Paid',
        'remaining' => 'Remaining',
        'cancel_reason' => 'Cancel reason',
    ],

    'sections' => [
        'details' => 'Details',
        'due' => 'Due date',
        'payment' => 'Payment',
        'bank' => 'Bank details',
        'notes' => 'Internal note',
    ],

    'payment' => [
        'none' => 'No payment allocated yet.',
        'payment' => 'Payment',
        'removed' => 'removed',
        'credit_hint' => 'The client has :amount soʻm of unallocated credit (:payment).',
    ],

    'lines' => [
        'product' => 'Product',
        'qty' => 'Qty',
        'price' => 'Price (incl. VAT)',
        'vat' => 'VAT',
        'vat_short' => 'VAT :rate%',
        'amount' => 'Amount',
        'services' => 'Services',
        'tick_label' => 'Add to the invoice: :name',
        'tick_hint' => 'Unticked services can go on a later delivery’s invoice.',
        'locked_chip' => 'Last delivery',
        'locked_hint' => 'This delivery completes the order: every service not invoiced yet goes on this invoice and can’t be removed.',
        'locked_services_invoice' => 'Services invoice: every service line not invoiced yet is included.',
    ],

    'actions' => [
        'create' => 'Create invoice',
        'remaining_services' => 'Invoice remaining services',
        'issue' => 'Issue…',
        'issue_hint' => 'The number is given on issue',
        'save' => 'Save',
        'delete' => 'Delete draft…',
        'cancel' => 'Cancel invoice…',
        'edit_draft' => 'Edit draft',
        'open' => 'Open',
    ],

    'issue' => [
        'title' => 'Issue this invoice?',
        'body' => 'It gets its number and is sent to 1C. Lines and the due date can’t change afterwards.',
        'confirm' => 'Issue',
        'lines' => 'Lines',
        'blocked_note' => 'The client is blocked — the invoice is issued anyway (it isn’t a new sale).',
        'zero_note' => 'The total is 0 soʻm — it becomes “Paid” at once.',
        'services_added' => '{1} The order is complete: :count service line not invoiced yet is added.|[2,*] The order is complete: :count service lines not invoiced yet are added.',
        'changed' => 'The invoice changed: check the new numbers.',
        'flash' => ':number issued',
    ],

    'delete' => [
        'title' => 'Delete this draft?',
        'body_delivery' => ':delivery can be invoiced again.',
        'body_services' => 'The service lines can be invoiced again.',
        'confirm' => 'Delete',
        'flash' => 'Invoice draft deleted.',
    ],

    'cancel' => [
        'title' => 'Cancel :number?',
        'body' => ':basis and the service lines are freed. Invoicing them again gives a new number.',
        'reason' => 'Reason',
        'confirm' => 'Cancel invoice',
        'remove_hint' => 'On the payment page: ⋮ → Remove allocation.',
        'flash' => 'Invoice cancelled.',
        'flash_1c' => 'Invoice cancelled. Cancel it in 1C by hand.',
    ],

    'guard' => [
        'title' => 'Unsaved changes',
        'body' => 'Changes to the due date, services or note aren’t saved.',
        'confirm' => 'Discard changes',
    ],

    'flash' => [
        'created' => 'Invoice draft created.',
        'saved' => 'Draft saved.',
    ],

    'errors' => [
        'gone' => 'This invoice no longer exists.',
        'delivery_not_completed' => 'The delivery isn’t completed yet.',
        'nothing_accepted' => 'Nothing was accepted — no invoice needed.',
        'delivery_billed' => ':delivery is already on :number.',
        'services_already_billed' => 'The services are already on :number.',
        'no_services_to_bill' => 'There are no service lines to invoice.',
        'due_date_required' => 'Enter the due date.',
        'due_before_today' => 'The due date can’t be before today.',
        'service_taken' => 'This service line is on another invoice. Reload the page.',
        'no_lines' => 'The invoice has no lines.',
        'save_first' => 'Fix the errors and save first.',
        'cancel_has_allocations' => 'Remove the payment allocations first: :payments.',
        'due_passed_pick_again' => 'The due date picked by hand (:date) has passed. Pick a new date and save.',
    ],

    'one_c' => [
        'awaiting_delivery' => 'Waiting for the delivery in 1C',
        'not_sent_draft' => 'Sent to 1C once issued.',
        'not_sent' => 'Not sent',
        'cancel_by_hand_title' => 'Cancel it in 1C by hand.',
        'cancel_by_hand_body' => 'Cancel invoice :number in 1C: the CRM doesn’t send cancellations.',
        'cancel_by_hand_note' => 'Cancel it in 1C by hand: the CRM doesn’t send cancellations.',
    ],

    'list' => [
        'title' => 'Client invoices',
        'search' => 'Number, 1C number, client, STIR, order, delivery',
        'all' => 'All',
        'empty_title' => 'No invoices yet',
        'empty_hint' => 'An invoice is created from a completed delivery or a completed services order.',
        'no_match' => 'Nothing found',
        'clear_filters' => 'Clear filters',
        'quick_view_label' => 'Invoice',
    ],

    'filters' => [
        'to_bill' => 'To be invoiced',
        'overdue' => 'Overdue',
        '1c_problem' => '1C problem',
        '1c_waiting' => 'Waiting for 1C',
        'e_rejected' => 'E-document rejected',
    ],

    'columns' => [
        'number' => 'Number',
        'client' => 'Client',
        'basis' => 'Order / basis',
        'due' => 'Due',
        'total' => 'Total',
        'remaining' => 'Remaining',
        'status' => 'Status',
        'one_c' => '1C',
    ],

    'queue' => [
        'empty' => 'Nothing to invoice.',
        'service_only' => 'Services order',
        'remaining' => 'Remaining services',
        'estimate_short' => 'About',
        'lines' => '{1} :count line|[2,*] :count lines',
        'kinds' => [
            'delivery' => 'Delivery',
            'service_only' => 'Services order',
            'remaining' => 'Remaining services',
            'service_ticket' => 'Service ticket',
        ],
        'columns' => [
            'basis' => 'Basis',
            'client' => 'Client',
            'order' => 'Order',
            'completed' => 'Completed',
            'estimate' => 'Estimate',
            'action' => '',
        ],
    ],

    'order' => [
        'section' => 'Invoices',
        'total' => 'Order total',
        'invoiced' => 'Invoiced (:count)',
        'paid' => 'Paid',
        'unbilled' => 'Not yet invoiced',
        'accepted_lines' => '{1} :count line accepted|[2,*] :count lines accepted',
        'none_yet' => 'No invoice yet',
        'pending' => 'Can be invoiced once completed',
        'nothing_accepted' => 'Nothing accepted — no invoice needed',
        'service_unbilled' => 'Not invoiced',
        'services_locked_next' => 'They go on the invoice of the delivery that completes the order.',
        'service_only_wait' => 'Can be invoiced after “Mark as completed”',
        'outside_crm' => 'Delivered before S10: invoiced outside the CRM (in 1C).',
    ],

    'delivery' => [
        'section' => 'Invoice',
        'none' => 'Not yet',
    ],

];
