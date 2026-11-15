<?php

/*
| The credit block on order accept (S11 Part C): the exposure table, the block box, Accept anyway, Ask finance, the
| company finance strip and the Telegram notices.
*/

return [

    'table' => [
        'owed' => 'Unpaid invoices',
        'owed_sub' => 'Remaining on issued and partly paid invoices',
        'unbilled' => 'Orders not yet invoiced',
        'unbilled_sub' => 'Accepted / delivered, the part not on an issued invoice',
        'this_order' => 'This order',
        'credit' => 'Unallocated credit',
        'credit_sub' => 'Payments not applied to invoices, less requested refunds',
        'exposure' => 'Exposure',
        'limit' => 'Credit limit',
        'no_limit' => 'not set',
        'over_by' => 'Over the limit by',
        'overdue' => 'Overdue',
        'headroom' => 'Headroom',
    ],

    'block' => [
        'title' => 'Accept blocked',
        'over_limit' => 'The credit limit is exceeded by :amount UZS (:exposure / :limit).',
        'no_credit' => 'The client has no credit (limit 0): prepayment must cover the order, :amount UZS short.',
        'overdue' => 'Overdue invoice: :invoice · :days · :amount UZS.',
        'overdue_count' => '{1} :count overdue invoice|[2,*] :count overdue invoices',
        'breakdown' => 'Breakdown',
        'accept_hint' => 'Credit block — see Details',
    ],

    'ask' => [
        'action' => 'Ask finance to approve…',
        'title' => 'Ask finance to approve?',
        'body' => '{0} No finance or admin has Telegram linked. The request is still recorded and shows in the orders list under “Credit approval asked”.|{1} A Telegram message with the order link goes to :count person in finance / admin.|[2,*] A Telegram message with the order link goes to :count people in finance / admin.',
        'comment' => 'Comment (optional)',
        'confirm' => 'Send request',
        'cooldown' => 'You can ask once every 30 minutes.',
        'hint' => 'Finance or an admin approves with “Accept anyway”.',
        'sent' => '{0} Request recorded (nobody has Telegram linked).|[1,*] Request sent to :count people.',
        'asked' => 'Asked :time · ask again from :next',
        'already' => 'Already asked at :time. You can ask again from :next.',
        'by' => ':name asked at :time',
        'nobody' => 'No finance or admin has Telegram linked: the request shows in the orders list under “Credit approval asked”.',
    ],

    'override' => [
        'action' => 'Accept anyway…',
        'title' => 'Accept :number despite the credit block?',
        'body' => 'Only the credit check is skipped: stock and the client’s status are checked as usual.',
        'reason' => 'Reason',
        'confirm' => 'Accept anyway',
        'note' => 'The reason is kept in the order history and the order shows under “Accepted over credit”.',
        'sole_admin' => 'You created / manage this order and are the only admin: it is logged as “self-approved”.',
        'd4' => 'You are this order’s manager or creator: another finance user or an admin overrides the credit block.',
        'hint' => 'Only the credit check is skipped. Reason required.',
        'flash' => 'Order accepted over the credit block.',
        'badge' => 'Accepted over credit',
        'self' => 'self-approved (sole admin)',
    ],

    'errors' => [
        'blocked' => 'Accept blocked by the client’s credit. Ask finance to approve.',
        'changed' => 'The client’s credit position changed. Check the new numbers.',
        'no_longer_blocked' => 'No block any more — the order can be accepted normally.',
        'not_blocked' => 'This order isn’t blocked: it can be accepted normally.',
    ],

    'list' => [
        'asked' => 'Credit approval asked',
        'over_credit' => 'Accepted over credit',
    ],

    'strip' => [
        'ok' => 'New orders are accepted',
        'blocked' => 'New orders are not accepted',
        'reason_overdue' => '{1} overdue invoice (:count, :days)|[2,*] overdue invoices (:count, up to :days)',
        'reason_limit' => 'limit exceeded',
        'no_limit' => 'No limit · only overdue invoices are checked',
        'open_finance' => 'Finance →',
        'owed' => 'Owed',
        'of_which_overdue' => 'of which overdue :amount',
        'unbilled' => 'Not yet invoiced',
        'credit' => 'Unallocated credit',
        'exposure' => 'Exposure',
        'limit_line' => 'limit :limit · :state',
        'free' => 'headroom :amount',
        'over' => ':amount over',
    ],

    'terms_checked' => 'checked on accept',

    'telegram' => [
        'title' => 'Credit approval requested',
        'order' => 'Order: :number',
        'client' => 'Client: :name',
        'total' => 'Order total: :amount UZS',
        'exposure' => 'Exposure: :amount / limit :limit UZS',
        'exposure_over' => 'Exposure: :amount / limit :limit UZS (over by :over)',
        'exposure_no_limit' => 'Exposure: :amount UZS · Limit: not set',
        'overdue' => 'Overdue: :list',
        'overdue_item' => ':number — :amount UZS, :days days',
        'more' => 'and :count more',
        'requested_by' => 'Requested by: :name',
        'comment' => 'Comment: :text',
        'open' => 'Open order',
        'overridden' => ':number accepted: :name overrode the credit block (:client).',
    ],

];
