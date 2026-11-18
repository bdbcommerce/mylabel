<?php

return [
    'investor' => 'Investor',

    'payout_types' => [
        'profit_share' => 'Profit share',
        'principal_return' => 'Principal return',
        'rollover' => 'Rollover into the next agreement',
    ],

    'principal_terms' => [
        'return_at_end' => 'Returned at the end',
        'roll_over' => 'Rolled into the next agreement',
    ],

    'carry_kinds' => [
        'unsold' => 'Unsold goods',
        'pending_sale' => 'Unpaid sale',
        'adjustment' => 'Adjustment',
    ],

    'carry_statuses' => [
        'open' => 'Open',
        'recognised' => 'Recognised',
        'taken_over' => 'Taken over by the company',
        'written_off' => 'Written off',
    ],

    'writeoff_reasons' => [
        'dead_stock' => 'Dead stock',
        'bad_debt' => 'Bad debt',
        'damaged' => 'Damaged',
        'agreed_takeover' => 'Agreed with the investor',
        'other' => 'Other',
    ],

    'settlement_kinds' => [
        'period' => 'Period settlement',
        'run_off' => 'Run-off settlement',
    ],

    'line_kinds' => ['sale' => 'Sale', 'writeoff' => 'Write-off', 'recovery' => 'Recovery', 'adjustment' => 'Adjustment'],

    'contributions' => [
        'cancelled_in_1c' => 'Payment cancelled in 1C',
        'refused' => [
            'not_incoming' => 'Only an incoming payment can be a contribution.',
            'not_confirmed' => 'The payment is not posted in 1C.',
            'foreign' => 'Sum payments only (U5).',
            'other_company' => 'The payer is not this agreement’s investor.',
            'already_linked' => 'This payment is already linked to :number.',
            'allocated' => 'The payment is allocated to invoices: remove the allocations first.',
            'held_by_refund' => 'A refund request holds part of this payment (credit available: :amount sum).',
            'rollover' => 'A rolled-over amount can’t be unlinked.',
        ],
    ],

    'settlements' => [
        'moved_to' => 'Carry-over moved to :number',
        'reopened' => 'Settlement reopened',
        'errors' => [
            'not_approved' => 'The settlement is not approved yet.',
            'not_latest' => 'Only the chain’s latest approved settlement can be reopened.',
            'paid_out' => 'A payout was requested or paid against this settlement: it can’t be reopened.',
            'carry_used' => 'Its carry-over has already been used: it can’t be reopened.',
            'open_settlement' => 'A settlement is still unapproved: finish it first.',
            'skip_has_sales' => 'Sales or write-offs would be recognised this quarter: settle it instead.',
            'no_renewal' => 'Moving the carry-over needs a renewal.',
            'earlier_open' => 'The settlement of :number must be approved first.',
            'own_confirmation' => 'You can’t approve a settlement you confirmed: another admin approves it.',
        ],
    ],

    'writeoffs' => [
        'errors' => [
            'reason' => 'Choose a reason.',
            'already_proposed' => 'A proposal for this item is already waiting.',
            'not_open' => 'The item is no longer open.',
            'own_proposal' => 'You can’t approve a write-off you proposed.',
        ],
    ],

    'payouts' => [
        'errors' => [
            'type' => 'Choose the payout type.',
            'tax' => 'Tax is a whole amount, not above the payout.',
            'over_cap' => 'The amount is above what is available: :amount.',
            'account' => 'Choose one of the investor’s own bank accounts.',
            'not_approved' => 'The payout is not approved.',
            'payment_not_outgoing' => 'Only a confirmed outgoing payment can be linked.',
            'payment_used' => 'This 1C payment is already linked to another document.',
            'own_request' => 'You can’t approve a payout you requested: another admin approves it.',
        ],
    ],
    'errors' => [
        'gone' => 'Agreement not found: reload the page.',
        'not_an_investor' => 'The company is not an approved investor, or it is archived.',
        'investor_blocked' => 'The investor is blocked: no new agreement can be made.',
        'own_agreement' => 'You can’t activate an agreement you created or submitted: another admin activates it.',
        'period_over' => 'The agreement’s period has already ended.',
        'required' => 'Required.',
        'date' => 'Enter the date as YYYY-MM-DD.',
        'ends_before_starts' => 'The end date can’t be before the start date.',
        'ends_on_too_early' => 'The end date can’t be before today or the start date.',
        'ends_on_overlaps_renewal' => 'The end date runs into the period of renewal :number.',
        'signed_on_future' => 'The signed date can’t be in the future.',
        'profit_share_pct' => 'Share from 0.01 to 100 %, at most 2 decimals.',
        'amount' => 'Enter a whole amount (digits only).',
        'language' => 'Invalid language.',
        'contact' => 'The contact must belong to this company.',
        'principal_terms' => 'Invalid terms.',
        'too_long' => 'At most :max characters.',
        'reason_required' => 'Enter a reason.',
        'dates_required' => 'Enter the agreement’s period first.',
        'already_renewed' => 'This agreement is already renewed as :number.',
        'cancel_has_contributions' => 'Money has come in: the agreement can’t be cancelled.',
        'cancel_has_carry_in' => 'Goods were carried in from the previous agreement: it can’t be cancelled.',
        'cancel_has_receipts' => 'Purchase order :po has goods receipt :receipt: it can’t be cancelled.',
        'delete_has_contributions' => 'Unlink its contributions first.',
        'scan_type' => 'PDF, JPG or PNG only.',
        'scan_size' => 'The file must be at most :mb MB.',
        'flag_has_agreements' => 'An investment agreement is still open: the investor flag can’t be removed.',
        'po_in_other_agreement' => 'This purchase order is already in :number.',
        'po_cancelled' => 'A cancelled purchase order can’t be added.',
        'po_receipt_approved' => 'A goods receipt of :number is approved: the tag can’t change.',
    ],
];
