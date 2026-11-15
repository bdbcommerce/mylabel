<?php

/*
| The customer-facing order document (CRM print view and PDF). Always rendered in the order's own language
| (orders.language), never the viewer's. Shared labels (supplier, buyer, columns, units) come from offer_document.
*/

return [

    'title' => 'Order No. :number of :date',
    'contract_line' => 'Contract No. :number of :date',
    'total' => 'Total incl. VAT',
    'payment' => 'Payment',
    'prepayment' => 'On the invoice date',
    'within_days' => '{1} Within 1 day|[2,*] Within :count days',
    'delivery_address' => 'Delivery address',
    'pickup' => 'Pickup from our warehouse',
    'buyer_representative' => 'Buyer’s representative',
    'watermark_cancelled' => 'CANCELLED',

];
