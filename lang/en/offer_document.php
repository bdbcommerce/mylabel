<?php

/*
| The customer-facing commercial offer (public link page, print and PDF). Always rendered in the offer's own
| language (offers.language), never the viewer's. Template texts come from Settings → Offer templates.
*/

return [

    'default_title' => 'Commercial offer',
    'date_format' => 'j F Y',
    'number' => 'No.',
    'dated' => 'dated :date',
    'valid_until' => 'Valid until',
    'supplier' => 'Supplier',
    'buyer' => 'Buyer',
    'tin' => 'TIN (STIR)',
    'vat_code' => 'VAT code',
    'bank' => 'Bank',
    'account' => 'Account',
    'mfo' => 'MFO',
    'oked' => 'OKED',
    'contact' => 'Contact person',
    'tel' => 'Tel.',
    'columns' => [
        'n' => '#',
        'image' => 'Image',
        'sku' => 'SKU',
        'name' => 'Description',
        'unit' => 'Unit',
        'qty' => 'Qty',
        'price_excl' => 'Price excl. VAT, UZS',
        'price' => 'Price incl. VAT, UZS',
        'discount' => 'Discount',
        'sum_excl' => 'Amount excl. VAT, UZS',
        'sum' => 'Amount incl. VAT, UZS',
        'vat' => 'incl. VAT',
    ],
    'compact' => [
        'name' => 'Product',
        'qty' => 'Qty',
        'price' => 'Price',
        'discount' => 'Disc.',
        'sum' => 'Total',
        'caption' => 'Prices incl. VAT, UZS',
        'caption_excl' => 'Prices excl. VAT, UZS',
        'caption_price_excl' => 'Price excl. VAT, total incl. VAT, UZS',
        'caption_sum_excl' => 'Price incl. VAT, total excl. VAT, UZS',
        'show_details' => 'Show the full name and SKU',
    ],
    'gross' => 'Amount before discount',
    'discount' => 'Discount',
    'total' => 'Total',
    'vat_line' => 'of which VAT :rate%',
    'currency' => 'UZS',
    'terms' => [
        'payment_terms' => 'Payment terms',
        'delivery' => 'Delivery',
        'warranty' => 'Warranty',
    ],
    'manager' => 'Your manager',
    'page' => 'Page :page of :pages',
    'watermark' => [
        'draft' => 'DRAFT',
        'rejected' => 'REJECTED',
        'expired' => 'EXPIRED',
    ],
    'units' => [
        'pcs' => 'pcs',
        'pack' => 'pack',
        'box' => 'box',
        'set' => 'set',
        'roll' => 'roll',
        'hour' => 'h',
        'kg' => 'kg',
        'm' => 'm',
        'l' => 'l',
    ],

    'page_ui' => [
        'prepared_for' => 'Prepared for :client',
        'summary' => 'Total for this offer',
        'items' => 'Items',
        'days_left' => '{0} last day today|{1} 1 day left|[2,*] :count days left',
        'payment' => 'Payment',
        'accept' => 'Accept offer',
        'accept_short' => 'Accept',
        'pdf' => 'Download PDF',
        'pdf_short' => 'PDF',
        'print' => 'Print',
        'no_payment_here' => 'No payment is made on this page. After you accept, your manager will contact you to place the order and issue the invoice.',
        'manager' => 'Your manager',
        'call' => 'Call your manager',
        'call_short' => 'Call',
        'personal_link' => 'Personal link for the recipient of this offer. Please do not forward it.',
        'products' => 'Products (:count)',
        'staff_banner' => 'You are viewing this as the client. Accepting is only possible for the client; record acceptance in the CRM with “Create order”.',
    ],

    'accept' => [
        'title' => 'Accept offer No. :number',
        'intro' => 'Tell us who is accepting the offer. Your manager will call to arrange the order.',
        'total' => 'Total for this offer · :count items',
        'name' => 'Your name',
        'phone' => 'Phone',
        'phone_hint' => 'For example +998 90 123 45 67',
        'agree' => 'By pressing “Confirm and accept” you agree to the prices and terms of this offer.',
        'cancel' => 'Cancel',
        'confirm' => 'Confirm and accept',
        'confirming' => 'Accepting…',
        'errors' => [
            'name' => 'Enter your name (2–100 characters, with letters).',
            'phone' => 'Enter the full number: +998 XX XXX XX XX.',
        ],
    ],

    'success' => [
        'title' => 'Offer No. :number accepted',
        'body' => 'Thank you, :name! We received your confirmation on :date at :time.',
        'manager' => 'Your manager will contact you during working hours:',
    ],

    'notice' => [
        'accepted_title' => 'This offer has been accepted',
        'accepted_body' => 'Commercial offer No. :number was accepted on :date. If you have questions about the order, contact your manager.',
        'expired_title' => 'This offer has expired',
        'expired_body' => 'Commercial offer No. :number was valid until :date. Prices and availability may have changed — your manager will prepare a new offer for you.',
        'closed_title' => 'This offer is no longer available',
        'closed_body' => 'Commercial offer No. :number was closed on :date. If you still need these items, your manager will prepare a new offer.',
        'closed_body_no_date' => 'Commercial offer No. :number is no longer available online. If you still need these items, your manager will prepare a new offer.',
    ],

    'not_found' => [
        'title' => 'Page not found',
        'body' => 'This link does not work. It may be mistyped or no longer valid. Please ask your manager for a new link.',
    ],

    'og' => [
        'description' => 'For :client · :count items · valid until :date. Open to view, download the PDF or accept.',
        'closed' => 'Commercial offer No. :number · no longer available',
    ],

];
