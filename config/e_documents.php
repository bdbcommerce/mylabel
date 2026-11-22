<?php

/*
|--------------------------------------------------------------------------
| E-documents (S13b, read only)
|--------------------------------------------------------------------------
|
| The CRM only READS our outgoing e-faktura / e-act / e-TTN from the operators (it never sends, signs, rejects or
| annuls anything). Every operator is one entry under `drivers`, read by ONE generic driver
| (App\Services\EDocuments\Drivers\ConfiguredEDocumentDriver). When an operator's real API documentation arrives,
| adapt the entry (paths, parameter names, response paths, value maps) — no PHP class is needed, also not for a 4th
| operator: add an entry + its env keys + its key to E_DOCUMENTS_OPERATORS. Check a mapping against the real API with
|
|     php artisan e-documents:probe didox            (one page of the list call, raw + how it maps)
|     php artisan e-documents:probe didox --id=XYZ   (the single-document call)
|
| A mapping that is missing something does not crash: the sync page shows "Mapping incomplete: …" and that operator
| is skipped. Tokens live only in .env: never stored, shown, logged or printed (the probe masks them).
|
| THE ENTRIES BELOW ARE GUESSES (no documentation yet), to be corrected at live setup.
|
| Entry reference:
|   label            name on screens
|   base_url, token, timeout (s), timezone (zone the API's times are in; converted to Asia/Tashkent)
|   auth.style       bearer (Authorization: Bearer <token>) | header (auth.name: <token>) | query (?auth.name=<token>)
|   types            our types this operator has: faktura, act, ttn (Soliq: no e-TTN, it is a separate service)
|   list.path        GET path of "our outgoing documents changed since"
|   list.query       fixed query parameters (e.g. outgoing box only)
|   list.since_param parameter that takes the "changed since" time; list.since_format = PHP date format (null = ISO 8601)
|   list.pagination  page (page_param = 1, 2, … until `next` is empty) | cursor (cursor_param = the value at `next`) | none
|   list.limit_param, list.limit   page size parameter and value (optional); list.max_pages safety cap
|   list.items       dot path of the documents array in the reply ('' = the reply itself is the array)
|   list.next        dot path of the next page number / next cursor (empty or missing = last page)
|   find.path        GET path of one document, {id} = the operator's document id; find.item = dot path of it ('' = root)
|   fields.*         dot paths inside one document, first present wins. Required: id, type, number, status.
|                    Optional: roaming_id (Soliq / tax-office id, cross-operator dedupe), subtype, date, seller_tax_id
|                    (documents of another seller than our STIR are skipped), buyer_tax_id, buyer_name, contract_number,
|                    contract_date, total, sent_at, action_at (client's signature / rejection time), rejection_reason,
|                    corrects (id of the original a corrected one replaces), url (https only), updated_at (cursor).
|   date_format      PHP format of the API's dates / times (null = parse anything Carbon understands)
|   type_map         operator type value (lower-case) → faktura | act | ttn; anything else is skipped
|   subtype_map      operator subtype value → original | corrected | additional (missing = original)
|   status_map       operator status value (lower-case) → waiting | signed | rejected | cancelled | draft (= never
|                    imported). An unknown status is kept raw, stored as waiting and logged as a warning.
*/

return [

    // The operators in use, comma-separated keys of `drivers` below. Empty = the feature is off.
    'operators' => array_values(array_filter(array_map('trim', explode(',', (string) env('E_DOCUMENTS_OPERATORS', ''))))),

    // Polling stops this many days after the operator's sent date (S13b Q6).
    'tracking_days' => 60,

    // The first discovery reads documents from this date (Y-m-d); empty = today minus tracking_days (review §1).
    'import_from' => env('E_DOCUMENTS_IMPORT_FROM'),

    'drivers' => [

        // Didox (didox.uz). Guess: header `user-key`, page pagination, doctype codes, numeric doc_status.
        'didox' => [
            'label' => 'Didox',
            'base_url' => env('DIDOX_BASE_URL'),
            'token' => env('DIDOX_TOKEN'),
            'timeout' => (int) env('DIDOX_TIMEOUT', 20),
            'timezone' => env('DIDOX_TIMEZONE', 'Asia/Tashkent'),
            'auth' => ['style' => 'header', 'name' => 'user-key'],
            'types' => ['faktura', 'act', 'ttn'],
            'list' => [
                'path' => '/v1/documents/outgoing',
                'query' => [],
                'since_param' => 'updated_from',
                'since_format' => null,
                'pagination' => 'page',
                'page_param' => 'page',
                'cursor_param' => null,
                'limit_param' => null,
                'limit' => null,
                'max_pages' => 50,
                'items' => 'data',
                'next' => 'next_page',
            ],
            'find' => ['path' => '/v1/documents/{id}', 'item' => 'data'],
            'fields' => [
                'id' => ['_id', 'id'],
                'roaming_id' => ['roaming_id', 'roamingId', 'facturaId'],
                'type' => ['doctype', 'document_type'],
                'subtype' => ['factura_type', 'subtype'],
                'number' => ['name', 'doc_number', 'number'],
                'date' => ['doc_date', 'date'],
                'seller_tax_id' => ['ownerTin', 'seller_tin'],
                'buyer_tax_id' => ['partnerTin', 'buyer_tin', 'buyer.tin'],
                'buyer_name' => ['partnerCompany', 'buyer_name', 'buyer.name'],
                'contract_number' => ['contract_number', 'contract.number'],
                'contract_date' => ['contract_date', 'contract.date'],
                'total' => ['total_sum', 'total'],
                'status' => ['doc_status', 'status'],
                'sent_at' => ['created', 'sent_at'],
                'action_at' => ['updated', 'status_changed_at'],
                'rejection_reason' => ['comment', 'rejection_reason'],
                'corrects' => ['old_factura_id', 'corrects'],
                'url' => ['url'],
                'updated_at' => ['updated', 'updated_at'],
            ],
            'date_format' => null,
            'type_map' => ['002' => 'faktura', 'faktura' => 'faktura', '005' => 'act', 'act' => 'act', '041' => 'ttn', 'ttn' => 'ttn'],
            'subtype_map' => ['corrected' => 'corrected', 'исправленный' => 'corrected', 'additional' => 'additional', 'дополнительный' => 'additional'],
            'status_map' => [
                '0' => 'draft', 'draft' => 'draft',
                '1' => 'waiting', '2' => 'waiting', 'sent' => 'waiting',
                '3' => 'signed', 'signed' => 'signed',
                '4' => 'rejected', 'rejected' => 'rejected',
                '5' => 'cancelled', '6' => 'cancelled', 'deleted' => 'cancelled', 'cancelled' => 'cancelled',
            ],
        ],

        // Hippo (hippo.uz). Guess: Bearer token, outbox box parameter, page pagination, word statuses.
        'hippo' => [
            'label' => 'Hippo',
            'base_url' => env('HIPPO_BASE_URL'),
            'token' => env('HIPPO_TOKEN'),
            'timeout' => (int) env('HIPPO_TIMEOUT', 20),
            'timezone' => env('HIPPO_TIMEZONE', 'Asia/Tashkent'),
            'auth' => ['style' => 'bearer', 'name' => null],
            'types' => ['faktura', 'act', 'ttn'],
            'list' => [
                'path' => '/api/v1/documents',
                'query' => ['box' => 'outbox'],
                'since_param' => 'updated_from',
                'since_format' => null,
                'pagination' => 'page',
                'page_param' => 'page',
                'cursor_param' => null,
                'limit_param' => 'per_page',
                'limit' => 100,
                'max_pages' => 50,
                'items' => 'data',
                'next' => 'meta.next_page',
            ],
            'find' => ['path' => '/api/v1/documents/{id}', 'item' => 'data'],
            'fields' => [
                'id' => ['id'],
                'roaming_id' => ['roaming_id'],
                'type' => ['type'],
                'subtype' => ['subtype'],
                'number' => ['number'],
                'date' => ['date'],
                'seller_tax_id' => ['seller.tin'],
                'buyer_tax_id' => ['buyer.tin'],
                'buyer_name' => ['buyer.name'],
                'contract_number' => ['contract.number'],
                'contract_date' => ['contract.date'],
                'total' => ['total'],
                'status' => ['status'],
                'sent_at' => ['sent_at'],
                'action_at' => ['status_changed_at'],
                'rejection_reason' => ['rejection_reason'],
                'corrects' => ['corrects'],
                'url' => ['url'],
                'updated_at' => ['updated_at'],
            ],
            'date_format' => null,
            'type_map' => ['faktura' => 'faktura', 'invoice' => 'faktura', 'act' => 'act', 'waybill' => 'ttn', 'ttn' => 'ttn'],
            'subtype_map' => ['corrected' => 'corrected', 'correction' => 'corrected', 'additional' => 'additional'],
            'status_map' => [
                'draft' => 'draft',
                'sent' => 'waiting', 'pending' => 'waiting', 'waiting' => 'waiting',
                'signed' => 'signed', 'accepted' => 'signed',
                'rejected' => 'rejected',
                'cancelled' => 'cancelled', 'revoked' => 'cancelled', 'deleted' => 'cancelled',
            ],
        ],

        // Soliq e-faktura service (roaming). Guess: Bearer token, numeric statuses, the Soliq id is the roaming id.
        // e-TTN is a separate Soliq service: not read here.
        'soliq' => [
            'label' => 'Soliq (e-faktura)',
            'base_url' => env('SOLIQ_EDOC_BASE_URL'),
            'token' => env('SOLIQ_EDOC_TOKEN'),
            'timeout' => (int) env('SOLIQ_EDOC_TIMEOUT', 20),
            'timezone' => env('SOLIQ_EDOC_TIMEZONE', 'Asia/Tashkent'),
            'auth' => ['style' => 'bearer', 'name' => null],
            'types' => ['faktura', 'act'],
            'list' => [
                'path' => '/api/v1/facturas/outgoing',
                'query' => [],
                'since_param' => 'updated_from',
                'since_format' => null,
                'pagination' => 'page',
                'page_param' => 'page',
                'cursor_param' => null,
                'limit_param' => null,
                'limit' => null,
                'max_pages' => 50,
                'items' => 'data',
                'next' => 'meta.next_page',
            ],
            'find' => ['path' => '/api/v1/facturas/{id}', 'item' => ''],
            'fields' => [
                'id' => ['FacturaId', 'id'],
                'roaming_id' => ['FacturaId'],
                'type' => ['DocumentType', 'type'],
                'subtype' => ['FacturaType'],
                'number' => ['FacturaDoc.FacturaNo'],
                'date' => ['FacturaDoc.FacturaDate'],
                'seller_tax_id' => ['SellerTin'],
                'buyer_tax_id' => ['BuyerTin'],
                'buyer_name' => ['Buyer.Name'],
                'contract_number' => ['ContractDoc.ContractNo'],
                'contract_date' => ['ContractDoc.ContractDate'],
                'total' => ['TotalSum'],
                'status' => ['Status'],
                'sent_at' => ['SentDate'],
                'action_at' => ['StatusDate'],
                'rejection_reason' => ['Notes'],
                'corrects' => ['OldFacturaDoc.OldFacturaId'],
                'url' => [],
                'updated_at' => ['UpdatedDate'],
            ],
            'date_format' => null,
            'type_map' => ['faktura' => 'faktura', 'factura' => 'faktura', 'act' => 'act'],
            'subtype_map' => ['1' => 'corrected', '2' => 'additional'],
            'status_map' => [
                'draft' => 'draft',
                '10' => 'waiting', '15' => 'waiting', 'sent' => 'waiting',
                '30' => 'signed', 'accepted' => 'signed', 'signed' => 'signed',
                '20' => 'rejected', 'rejected' => 'rejected',
                '17' => 'cancelled', '40' => 'cancelled', 'cancelled' => 'cancelled',
            ],
        ],
    ],
];
