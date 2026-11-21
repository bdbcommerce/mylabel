<?php

return [

    'parse_state' => [
        'queued' => 'Waiting to be read',
        'parsing' => 'Reading',
        'parsed' => 'Read',
        'failed' => 'Couldn’t read',
    ],

    'line_type' => [
        'goods' => 'Goods',
        'expense' => 'Expense',
    ],

    'reject_reasons' => [
        'duplicate' => 'Duplicate invoice',
        'not_an_invoice' => 'Not an invoice',
        'wrong_supplier' => 'Wrong supplier',
        'not_ordered' => 'Not ordered',
        'price' => 'Wrong price',
        'other' => 'Other',
    ],

    'match_state' => [
        'unmatched' => 'Not linked',
        'matched' => 'Matches',
        'price_below' => 'Cheaper (note)',
        'qty_mismatch' => 'Quantity mismatch',
        'price_mismatch' => 'Price mismatch',
        'vat_mismatch' => 'VAT mismatch',
        'expense_mismatch' => 'Expense doesn’t match',
    ],

    'checks' => [
        'parse_failed' => 'The document couldn’t be read automatically',
        'unknown_supplier' => 'Supplier not identified (STIR: :tax_id)',
        'supplier_not_supplier' => ':supplier isn’t marked as a supplier',
        'missing_number' => 'No invoice number',
        'missing_date' => 'No invoice date',
        'no_lines' => 'No lines',
        'foreign_currency' => 'Currency :currency isn’t supported yet',
        'duplicate' => 'Duplicate of invoice :number',
        'totals_mismatch' => 'Lines add up to :lines, the document says :total',
        'line_unlinked' => 'Line :line isn’t linked to a PO line',
        'product_unknown' => 'Line :line: product not confirmed',
        'wrong_supplier_po' => 'Line :line is linked to another supplier’s PO (:po)',
        'po_not_open' => 'Line :line: PO :po is ":status"',
        'prepayment' => 'Prepayment: only an admin approves it',
        'bank_missing' => 'No bank account read from the document',
        'qty_over_received' => 'Line :line: billed :qty, received and not invoiced :open',
        'qty_over_ordered' => 'Line :line: billed :qty, left on the PO :open',
        'price_above' => 'Line :line: :pct above the PO price (expected :expected)',
        'vat_rate' => 'Line :line: VAT :rate, the PO has :po_rate',
        'vat_amount' => 'Line :line: VAT amount :vat, computed :expected',
        'expense_unmatched' => 'Line :line doesn’t match a receipt expense',
        'bank_mismatch' => 'The bank account on the document isn’t on the supplier card',
        'price_below' => 'Line :line: :pct below the PO price',
        'product_unlinked' => 'Line :line isn\'t linked to a product',
        'edited_by_person' => 'Values read from the document were changed by hand: finance approves',
        'price_far_below' => 'Line :line: :pct below the PO price: finance approves',
    ],

    'payments' => [
        'refused' => [
            'incoming' => 'An incoming payment can’t pay a supplier invoice.',
            'linked' => 'This payment pays a refund or an investor payout.',
        ],
    ],

    'errors' => [
        'gone' => 'Invoice not found.',
        'not_a_supplier' => 'This company isn’t a supplier.',
        'currency' => 'The currency code is 3 Latin letters.',
        'line_type' => 'Line :line: wrong type.',
        'po_line_gone' => 'Line :line: PO line not found.',
        'expense_gone' => 'Line :line: receipt expense not found.',
        'product_gone' => 'Line :line: product not found.',
        'qty' => 'Line :line: wrong quantity.',
        'vat_rate' => 'Line :line: wrong VAT rate.',
        'name' => 'Line :line: name missing.',
        'amount' => 'Amounts are whole sums.',
        'date' => 'Wrong date.',
        'reason_required' => 'Pick a reason.',
        'exceptions_comment_required' => 'There are mismatches: write a comment for the approver.',
        'blocked' => 'Can’t be approved: :checks.',
        'not_clean' => 'There are mismatches; only an admin can "Approve anyway": :checks.',
        'nothing_to_override' => 'No mismatches: approve it normally.',
        'own_invoice' => 'You can’t approve an invoice you entered or matched.',
        'reopen_in_1c' => '1C already has it: reject it and cancel it in 1C by hand.',
        'has_allocations' => 'Remove the payment allocations first: :payments.',
        'po_invoiced' => 'The PO is on invoice :number: reject or reopen that invoice first.',
        'link_expense' => 'An expense line isn\'t linked to a product.',
        'bank_confirmation_required' => 'The bank account differs from the card: confirm you phoned the supplier and checked the account.',
    ],

];
