<?php

return [

    'errors' => [
        'gone' => 'This purchase order no longer exists. Reload the page.',
        'delete_submitted' => 'Only a draft that was never submitted can be deleted. Cancel it instead.',
        'no_lines' => 'Add at least one product before submitting.',
        'price_required' => 'Line :line: enter the purchase price (above 0).',
        'product_gone' => 'Line :line (:name): the product no longer exists in the catalogue or in 1C. Remove the line.',
        'own_po' => 'You created or submitted this purchase order, so another admin must approve it.',
        'has_receipts' => 'Goods have already been received against this purchase order, so it can’t be reopened. Close the remaining quantity or create a new purchase order.',
        'draft_receipt' => 'This purchase order has a draft goods receipt. Post or cancel the receipt first.',
        'nothing_received' => 'Nothing has been received yet. Cancel the purchase order instead.',
        'cancel_received' => 'Goods have already been received against this purchase order. Use “Close remaining” instead.',
        'not_supplier' => 'Choose a company marked as a supplier.',
        'supplier_archived' => 'This supplier is archived.',
        'supplier_pending' => 'This supplier is still waiting for approval.',
        'supplier_blocked' => 'This supplier is blocked: no new purchase orders, submits or approvals.',
        'product_unavailable' => 'This product is archived or no longer exists.',
        'product_service' => '“:name” is a service. Purchase orders hold goods only.',
        'product_not_in_1c' => '“:name” is not in 1C yet, so it can’t be ordered from a supplier.',
        'line_twice' => '“:name” is on the purchase order twice. Keep one line and change its quantity.',
        'bad_qty' => 'Line :line: enter a quantity above 0.',
        'whole_qty' => 'Line :line: “:unit” is counted in whole numbers.',
        'line_too_large' => 'Line :line: the amount is too large.',
        'bad_price' => 'Line :line: enter the price as a positive whole number of sums.',
        'whole_price' => 'Line :line: prices are whole sums, without tiyins.',
        'bad_vat' => 'Line :line: VAT must be between 0 and 100%.',
        'currency' => 'Purchase orders are in sums (UZS) only for now.',
        'language' => 'Choose Uzbek, Russian or English.',
        'bad_date' => 'Enter a valid date.',
    ],

    'settings' => [
        'title' => 'Purchase order approval',
        'intro' => 'Purchase orders above this total (incl. VAT) wait for an admin’s approval; at or below it they are approved automatically.',
        'label' => 'Approval threshold, sums',
        'hint' => 'Whole sums. Empty = every purchase order needs approval. 0 = every purchase order needs approval.',
        'empty' => 'Not set: every purchase order needs approval.',
        'invalid' => 'Enter a whole number of sums (0 or more), or leave it empty.',
    ],

    'telegram' => [
        'open' => 'Open purchase order',
        'approval_title' => '🛒 Purchase order waiting for your approval',
        'number' => 'Number: :number',
        'supplier' => 'Supplier: :name',
        'total' => 'Total incl. VAT: :amount',
        'submitted_by' => 'Submitted by: :name',
        'approved' => '✅ Purchase order <b>:number</b> (:supplier) was approved by :name.',
        'returned' => "↩️ Purchase order <b>:number</b> (:supplier) was returned to draft by :name.\n\nComment: :comment",
    ],
];
