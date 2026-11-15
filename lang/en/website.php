<?php

/*
| Storefront requests (S4, Phase 3a): the Quote List, "Request details" → a draft offer, and how the CRM shows them.
*/
return [
    'quote_list' => [
        'unknown_product' => 'A product that is no longer available',
        'errors' => [
            'product_unavailable' => 'This product is no longer available.',
            'qty' => 'Enter a quantity from :min to :max.',
            'full' => 'Your list already has :max items. Send this request first, or remove something.',
            'saas_qty' => 'The period of a server is part of its configuration: choose it in the calculator.',
            'line_gone' => 'This item is no longer in your list.',
        ],
    ],

    'request' => [
        'fields' => [
            'name' => 'your name',
            'phone' => 'phone number',
            'company_name' => 'company name',
            'stir' => 'STIR',
            'delivery' => 'delivery',
            'region' => 'region',
            'address' => 'address',
            'contact_preference' => 'how to contact you',
            'note' => 'comment',
            'consent' => 'consent',
        ],
        'errors' => [
            'empty' => 'Your list is empty. Add products first.',
            'all_dropped' => 'These items are no longer available, so there is nothing to send: :names.',
            'phone' => 'Enter the phone number as +998 and 9 digits.',
            'stir' => 'The STIR has 9 digits (a company) or 14 digits (a sole trader). You may leave it empty.',
            'consent' => 'Please agree to the processing of your details.',
            'throttled' => 'Too many requests. Please try again in :minutes min or call us.',
        ],
        // Written for staff, in the CRM default language.
        'unnamed_company' => ':name (from website)',
        'note' => [
            'channel' => 'Website request · IP :ip · language: :language',
            'staff_phone' => 'The phone :phone belongs to a staff account: not attached to this request.',
            'stir_shared' => 'This STIR belongs to :count companies: the oldest one was chosen.',
            'pending_contact' => ':name (:phone, number not verified) is not a confirmed contact of this client yet.',
            'typed_company' => 'Company name typed on the website: :name.',
            'typed_stir' => 'STIR typed on the website: :stir.',
        ],
    ],

    'delivery' => [
        'address' => 'Deliver to an address',
        'pickup' => 'Pick up from the warehouse',
        'agree' => 'Agree with the manager',
    ],

    'contact_preference' => [
        'phone' => 'Phone call',
        'telegram' => 'Telegram',
    ],

    'regions' => [
        'tashkent_city' => 'Tashkent city',
        'tashkent' => 'Tashkent region',
        'andijan' => 'Andijan region',
        'bukhara' => 'Bukhara region',
        'fergana' => 'Fergana region',
        'jizzakh' => 'Jizzakh region',
        'kashkadarya' => 'Kashkadarya region',
        'khorezm' => 'Khorezm region',
        'namangan' => 'Namangan region',
        'navoiy' => 'Navoiy region',
        'samarkand' => 'Samarkand region',
        'surkhandarya' => 'Surkhandarya region',
        'syrdarya' => 'Syrdarya region',
        'karakalpakstan' => 'Republic of Karakalpakstan',
    ],

    'telegram' => [
        'new_request' => "🛒 New website request <b>:offer</b>\n\nClient: :company (:status)\nFrom: :name, :phone\nContact by: :contact\nDelivery: :delivery\nLines: :lines · estimate :total\n\nCheck the prices and send the offer:\n:url",
        'unverified' => 'new, not verified yet',
        'known_client' => 'existing client',
    ],

    'crm' => [
        'registration_source' => [
            'mini_app' => 'Mini App',
            'website' => 'Website',
        ],
        'sync_awaiting_client' => 'Waiting for client verification',
        'sync_awaiting_company' => 'Waiting for the client in 1C',
        'merged_into' => 'Belongs to the existing company :company.',
        'history' => [
            'rejected_client' => 'The client was not verified (registration rejected).',
        ],
        'errors' => [
            'stir_required' => 'Enter the company STIR before approving.',
            'stir_taken' => 'This STIR belongs to :company. Use "Belongs to existing company" instead.',
            'merge_not_new' => 'Only a request that created a new company can be moved to another company.',
            'merge_target' => 'Choose an approved, active client.',
            'verify_first' => 'Verify the client first: approve their registration.',
            'client_locked' => 'The client of this request can only change through its registration.',
            'nothing_to_confirm' => 'This person is already a contact of the client.',
        ],
        'offer' => [
            'source' => 'Source',
            'from_website' => 'From website',
            'unassigned_hint' => 'Website requests with no manager',
            'requester' => 'Sent by',
            'phone_unverified' => 'not verified',
            'contact_preference' => 'Contact by',
            'delivery' => 'Delivery',
            'customer_notes' => "Client's comment",
            'price_needed' => 'Price needed',
            'client_locked' => 'Client not verified yet: it changes only through the registration.',
            'unverified_title' => 'Client not verified yet',
            'open_registration' => 'Open registration',
            'pending_contact' => ':name (:phone) sent this request but is not a confirmed contact yet, so they can\'t receive the offer.',
            'confirm_contact' => 'Confirm as contact',
            'confirm_contact_title' => 'Confirm :name as a contact?',
            'confirm_contact_body' => 'They become a contact of :company and can receive offers. Their phone number was typed on the website and is not verified.',
            'contact_confirmed' => ':name is now a contact of the client.',
        ],
        'registration' => [
            'call_client' => 'Call the client: :phone (no Telegram, nothing is sent automatically).',
            'enter_stir' => 'Company STIR (ask the client)',
            'change_stir' => 'Correct the STIR',
            'save_stir' => 'Save',
            'stir_saved' => 'STIR saved.',
            'drafts' => 'Website requests',
            'no_drafts' => 'No open website requests.',
            'merge_title' => 'Belongs to existing company',
            'merge_hint' => 'If this is really an existing client, move the requests and the person there. The new company is removed.',
            'merge_search' => 'Client name or STIR',
            'merge_none' => 'No approved client found.',
            'merge_confirm_title' => 'Move to :company?',
            'merge_confirm_body' => 'The website requests and the person move to :company; the person becomes its contact. This registration closes as a duplicate.',
            'merge_confirm' => 'Move',
            'merged' => 'Moved to :company.',
        ],
    ],
];
