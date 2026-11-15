<?php

return [
    'title' => 'Partner API',
    'intro' => 'A price file for :company: the products picked below with this partner\'s prices (price type: :type; an active price agreement wins), in stock or on order, specs and photos. The partner downloads it with their token.',
    'card_hint' => 'Token and product list for the partner price file.',
    'card_generated' => ':date · :count products',
    'open' => 'Open Partner API',
    'suspended' => 'The company is blocked, not approved or not a buyer: its token gets "access suspended" until that changes.',
    'saved' => 'Saved. The file was generated with :count products.',
    'rebuilt' => 'The file was rebuilt with :count products.',

    'file' => [
        'title' => 'Price file',
        'hint' => 'Generated on Save, by "Rebuild now" and every day at 06:00.',
        'generated_at' => 'Last generated',
        'products' => 'Products in the file',
        'skipped' => 'Left out',
        'skipped_count' => '{1} :count product has no price|[2,*] :count products have no price',
        'last_used' => 'Last downloaded',
        'never' => 'Never',
        'rebuild' => 'Rebuild now',
        'rebuilding' => 'Rebuilding…',
        'rebuild_title' => 'Rebuild the price file now?',
        'rebuild_body' => 'The saved product list is used with today\'s prices and stock. Unsaved list changes are not included.',
    ],

    'token' => [
        'title' => 'API token',
        'hint' => 'One token per company. We only keep a fingerprint of it, so it is shown once.',
        'state' => [
            'active' => 'Active',
            'revoked' => 'Revoked',
            'none' => 'No token',
        ],
        'meta' => 'Ends with …:hint · created :date by :name',
        'revoked_at' => 'Revoked :date. Create a new token to give access again.',
        'shown_once' => 'Copy the token now and pass it to the partner securely. It won\'t be shown again.',
        'done' => 'Done, I copied it',
        'create' => 'Create token',
        'create_title' => 'Create an API token?',
        'create_body' => 'The token is shown once. Anyone holding it can download this partner\'s prices.',
        'regenerate' => 'Regenerate',
        'regenerate_title' => 'Regenerate the token?',
        'regenerate_body' => 'The current token stops working at once. The partner will need the new one.',
        'revoke' => 'Revoke',
        'revoke_title' => 'Revoke the token?',
        'revoke_body' => 'The partner loses access at once. You can create a new token later.',
    ],

    'endpoint' => [
        'label' => 'Endpoint (GET)',
        'hint' => 'Header: Authorization: Bearer <token>. At most 1 request a minute.',
    ],

    'products' => [
        'title' => 'Products',
        'hint' => 'Add products one by one. Archived or deleted products stay listed but are left out of the file.',
        'add' => 'Add a product',
        'search_placeholder' => 'Name, SKU or barcode',
        'on_list' => 'On the list',
        'empty' => 'No products yet. Find one above to add it.',
        'unavailable' => [
            'archived' => 'Not active: left out',
            'deleted' => 'No longer available: left out',
        ],
        'no_price' => 'No price: left out',
        'images' => '{0} Add photos|{1} :count photo|[2,*] :count photos',
        'remove' => 'Remove :name',
        'unsaved' => 'Unsaved changes',
        'save' => 'Save and generate',
    ],

    'errors' => [
        'product_unavailable' => 'This product is not active and can\'t be added.',
        'save_first' => 'Save the product list first.',
        'no_token' => 'There is no active token.',
    ],
];
