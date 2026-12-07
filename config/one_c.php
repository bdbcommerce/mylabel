<?php

/*
|--------------------------------------------------------------------------
| 1C HTTP-service: connection and endpoint definitions
|--------------------------------------------------------------------------
|
| Mirrors .claude/integrations/1c-api.md. Filling an endpoint in (method + path) is what turns its line on the
| CRM → Integrations → 1C sync page from "Not configured" into a working sync; no code change is needed for that.
|
| Per endpoint:
|   method, path    GET/POST/PUT and the path appended to ONE_C_BASE_URL. Both null = not configured.
|                   A path may hold {external_1c_id} (outbound updates).
|   query           static query parameters sent on every call.
|   pagination      inbound only. style: null (one call) | 'page' (page_param + limit_param, stops on a short page)
|                   | 'cursor' (cursor_param, next value read from next_cursor_path, stops when empty).
|   since_param     inbound only. When set, the last successful run's cursor is sent as ?{since_param}=… ("changed
|                   since"), and the cursor advances to the run's start time (or to the max of cursor_field).
|   records_path    where the list sits in the response (dot notation, e.g. 'data.items'); null = the body itself.
|   fields          inbound: CRM field => 1C field (dot notation). A null value means 1C uses the CRM name itself.
|                   outbound: 1C field => CRM payload key. An empty map sends the CRM payload keys as they are.
|   line_fields     outbound documents: same as fields, for each line (lines_key = the 1C name of the lines list).
|   response_id_path / response_number_path   outbound: where 1C returns its id / number for the new record.
|
*/

return [

    'base_url' => env('ONE_C_BASE_URL'),

    'token' => env('ONE_C_TOKEN'),

    /*
    | How the token is sent: 'bearer' (Authorization: Bearer), 'basic' (token = "login:password"), 'header'
    | (auth_header: token) or 'query' (?auth_query_param=token). TODO from the template.
    */
    'auth_style' => env('ONE_C_AUTH_STYLE', 'bearer'),
    'auth_header' => env('ONE_C_AUTH_HEADER'),
    'auth_query_param' => env('ONE_C_AUTH_QUERY_PARAM'),

    'timeout' => (int) env('ONE_C_TIMEOUT', 30),

    /*
    | Retries for connection errors and 5xx replies, with the pause between tries (ms).
    */
    'retries' => (int) env('ONE_C_RETRIES', 2),
    'retry_sleep_ms' => (int) env('ONE_C_RETRY_SLEEP_MS', 1000),

    /*
    | Format and timezone of dates exchanged with 1C (the "since" cursor, document dates). TODO from the template.
    */
    'date_format' => env('ONE_C_DATE_FORMAT', 'Y-m-d\TH:i:s'),
    'timezone' => env('ONE_C_TIMEZONE', 'Asia/Tashkent'),

    /*
    | Header carrying a per-record idempotency key on outbound calls (e.g. "Idempotency-Key"); null = not sent.
    */
    'idempotency_header' => env('ONE_C_IDEMPOTENCY_HEADER'),

    /*
    | Offers → 1C: seconds to wait after a change before pushing, so a burst of saves sends only the latest version.
    */
    'offers_debounce_seconds' => (int) env('ONE_C_OFFERS_DEBOUNCE_SECONDS', 5),

    'endpoints' => [

        // 1. Price types (1C → CRM)
        'price_types' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'pagination' => ['style' => null, 'page_param' => null, 'limit_param' => null, 'limit' => null, 'cursor_param' => null, 'next_cursor_path' => null],
            'since_param' => null,
            'cursor_field' => null,
            'records_path' => null,
            'fields' => ['external_1c_id' => null, 'code' => null, 'name' => null],
        ],

        // 2. Warehouses / stock names (1C → CRM)
        'warehouses' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'pagination' => ['style' => null, 'page_param' => null, 'limit_param' => null, 'limit' => null, 'cursor_param' => null, 'next_cursor_path' => null],
            'since_param' => null,
            'cursor_field' => null,
            'records_path' => null,
            'fields' => ['external_1c_id' => null, 'code' => null, 'name' => null],
        ],

        // 3. Products (1C → CRM). Only Product::ONE_C_OWNED_COLUMNS are written; 'deleted' truthy = soft delete.
        'products' => [
            // S16 (user 2026-11-16 / 2026-12-06): GET crm/item returns every item at once as { count, data[] } (no paging,
            // no "changed since"), so each run is a full list: items missing from it are archived (missing_stop_pct).
            'method' => 'GET',
            'path' => 'crm/item',
            'query' => [],
            'pagination' => ['style' => null, 'page_param' => null, 'limit_param' => null, 'limit' => null, 'cursor_param' => null, 'next_cursor_path' => null],
            'since_param' => null,
            'cursor_field' => null,
            'records_path' => 'data',
            // The reply's total, checked against the records received (a mismatch archives nothing).
            'count_path' => 'count',
            // CRM field => 1C field (null = the same name). Fields 1C doesn't send (prices, VAT, weight, dimensions) are
            // left untouched; category_id and description are never read (CRM categories and texts only).
            'fields' => [
                'external_1c_id' => 'id', 'sku' => 'code', 'name' => 'name', 'unit' => 'unit', 'barcode' => 'barcode',
                'class_code' => 'mxik', 'package_code' => 'package_code', 'acc_code' => 'acc_code', 'acc_name' => 'acc_name',
                'short_name' => 'short_name', 'main_supplier_external_id' => 'company_id', 'crm' => 'crm',
                'base_price' => null, 'compare_at_price' => null, 'vat_rate' => null, 'supplier_ref' => null,
                'weight' => null, 'length' => null, 'width' => null, 'height' => null, 'deleted' => null,
            ],
            // Only records with crm = 1 are imported; a product whose flag turns off is archived like a missing one.
            'crm_flag' => true,
            // More than this share of the CRM's 1C products missing from one reply: archive nothing, warn (safety stop).
            'missing_stop_pct' => (float) env('ONE_C_PRODUCTS_MISSING_STOP_PCT', 10),
            // 1C unit (lower-case, trailing dot dropped) => CRM unit code (lang crm.units). Unknown units are stored as
            // sent and counted as a warning on the run.
            'unit_map' => [
                'шт' => 'pcs', 'штука' => 'pcs', 'штук' => 'pcs', 'ед' => 'pcs', 'pcs' => 'pcs', 'dona' => 'pcs',
                'рул' => 'roll', 'рулон' => 'roll', 'roll' => 'roll',
                'м' => 'm', 'метр' => 'm', 'пог. м' => 'm', 'm' => 'm',
                'кг' => 'kg', 'килограмм' => 'kg', 'kg' => 'kg',
                'л' => 'l', 'литр' => 'l', 'l' => 'l',
                'упак' => 'pack', 'уп' => 'pack', 'упаковка' => 'pack', 'pack' => 'pack',
                'кор' => 'box', 'коробка' => 'box', 'box' => 'box',
                'компл' => 'set', 'комплект' => 'set', 'к-т' => 'set', 'set' => 'set',
                'час' => 'hour', 'ч' => 'hour', 'hour' => 'hour',
                'мес' => 'month', 'месяц' => 'month', 'month' => 'month',
            ],
        ],

        // 4. Prices (1C → CRM): one row per product × price type, VAT included.
        'prices' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'pagination' => ['style' => null, 'page_param' => null, 'limit_param' => null, 'limit' => null, 'cursor_param' => null, 'next_cursor_path' => null],
            'since_param' => null,
            'cursor_field' => null,
            'records_path' => null,
            'fields' => ['product_external_id' => null, 'price_type_external_id' => null, 'price' => null],
        ],

        // 5. Stock (1C → CRM): on-hand per product × warehouse. The only writer of stock_balances.
        'stock' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'pagination' => ['style' => null, 'page_param' => null, 'limit_param' => null, 'limit' => null, 'cursor_param' => null, 'next_cursor_path' => null],
            'since_param' => null,
            'cursor_field' => null,
            'records_path' => null,
            'fields' => ['product_external_id' => null, 'warehouse_external_id' => null, 'quantity' => null],
        ],

        // 6a. Companies (1C → CRM). Matched by external_1c_id, then by STIR (tax_id).
        'companies' => [
            // S16 method 2 (user 2026-12-06): GET crm/company returns every company at once as { count, data[] } (no
            // paging, no "changed since"). A company missing from a later list is left alone (no archiving).
            'method' => 'GET',
            'path' => 'crm/company',
            'query' => [],
            'pagination' => ['style' => null, 'page_param' => null, 'limit_param' => null, 'limit' => null, 'cursor_param' => null, 'next_cursor_path' => null],
            'since_param' => null,
            'cursor_field' => null,
            'records_path' => 'data',
            'count_path' => 'count',
            // CRM field => 1C field (null = the same name; a field missing under its 1C name is also read under the CRM
            // name). one_time = the contract type (true per order, false annual), written only while the CRM has none.
            // 1C sends no VAT code, e-mail, type marks or price type: those stay null here and are never written.
            'fields' => [
                'external_1c_id' => 'id', 'code' => 'code', 'short_name' => 'name', 'legal_name' => 'fullName',
                'tax_id' => 'stir', 'phone' => 'mob', 'address' => 'address', 'one_time' => 'one_time',
                'vat_code' => null, 'is_client' => null, 'is_supplier' => null, 'email' => null, 'price_type_external_id' => null,
            ],
        ],

        // 6b. Create a company in 1C by STIR (CRM → 1C), per company.
        'company_create' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'response_id_path' => null,
        ],

        // 7. Orders (CRM → 1C): create, then status changes.
        'orders' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
            // 7b: status only ("delivered"); never a realisation: shipments come only from 7d (S10 F11).
            'status' => ['method' => null, 'path' => null, 'fields' => []],
            // 7b': the whole order again after "Reduce quantity" / "Close remaining" on an accepted order (S10 F3).
            // Optional: while empty, such a change goes through 'status' like any other.
            'update' => ['method' => null, 'path' => null],
        ],

        // 7d. Shipments (CRM → 1C, S10): a completed delivery with accepted goods, sent once (idempotency key
        // delivery:{id}) after its order is in 1C; 1C returns its realisation id. Lines carry the accepted qty and
        // its amount incl. VAT. Configured = method + path filled. Until then deliveries simply stay waiting.
        'deliveries' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
        ],

        // 7e. Client invoices (CRM → 1C, S11): an issued invoice, sent once (idempotency key client_invoice:{id}) after
        // its delivery (realisation) or, for a service invoice, its order is in 1C; 1C returns its id and number (used to
        // match payments). Never updated; cancellations are never sent. Configured = method + path filled.
        'client_invoices' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
        ],

        // 7f. Refund requests (CRM → 1C, S11): a requested refund, sent once (idempotency key refund:{id}); 1C returns its
        // request id / number, which its outgoing payment (§9) must reference as the basis document. Cancellations are
        // never sent. Configured = method + path filled.
        'refunds' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
        ],

        // 6c. Offers (CRM → 1C, user 2026-10-20): every change pushes the current version. The first push creates the
        // offer in 1C (method/path here, 1C id read from response_id_path); later pushes use 'update' with that id
        // ({external_1c_id} in the path and external_1c_id in the payload); a deleted draft uses 'delete'.
        // Configured = method + path filled. Until then offers simply stay "Waiting for 1C".
        'offers' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
            'update' => ['method' => null, 'path' => null],
            'delete' => ['method' => null, 'path' => null, 'fields' => []],
        ],

        // 7c. Sales contracts (CRM → 1C, user 2026-10-21): each contract is created in 1C once, when an order issues
        // it (number, date, type annual|per_order, year, client by 1C id / STIR); the 1C id is read from
        // response_id_path. Contracts never change afterwards. Configured = method + path filled. Until then
        // contracts simply stay "Waiting for 1C". Endpoint TODO in .claude/integrations/1c-api.md.
        'sales_contracts' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
        ],

        // 8a. Purchase orders (CRM → 1C, S12 G27): created in 1C on approval with their lines (1C returns its id /
        // number); after a re-approval the whole document again through 'update' (path may hold {external_1c_id}).
        // Idempotency key purchase_order:{id}:v{n}. Statuses, cancel and close are never sent (G28). Configured =
        // method + path filled; until then POs simply stay waiting.
        'purchase_orders' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
            'update' => ['method' => null, 'path' => null],
        ],

        // 8b. Goods receipts (CRM → 1C, S12 G30): sent once when an admin approves the receipt, after its PO is in 1C;
        // idempotency key goods_receipt:{id}; never updated, cancel never sent (C6). Lines carry the accepted qty at the
        // PO price; serials per line. 1C posts it and the stock comes back through the stock sync.
        'goods_receipts' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
        ],

        // 8b'. Receipt expenses (CRM → 1C, S12 addendum §6): each expense its own document ("Поступление доп.
        // расходов"), sent once after its receipt is in 1C; key goods_receipt_expense:{id}. A provider company
        // without a 1C id holds only its own expense. Sent on the "Goods receipts" line. Open 1C questions:
        // .claude/integrations/1c-api.md §8.
        'goods_receipt_expenses' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
            // 1C expense item (статья затрат) per GoodsReceiptExpenseType value, e.g. 'delivery' => '…'. TODO (user).
            'expense_items' => [],
        ],

        // 8c. Supplier invoices (CRM → 1C).
        'supplier_invoices' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
            'status' => ['method' => null, 'path' => null, 'fields' => []],
        ],

        // 7g. Service parts used (CRM → 1C, S14 R6): one document per closed service ticket with goods lines, sent once
        // (idempotency key service_ticket:{id}:parts); each line carries a billable flag (1C: billable = realisation to
        // the client, the rest = write-off to expenses; the accountant confirms at live setup). A client invoice of the
        // ticket that bills parts waits for this document. Configured = method + path filled; until then closed tickets
        // simply stay waiting.
        'service_parts' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'fields' => [],
            'lines_key' => null,
            'line_fields' => [],
            'response_id_path' => null,
            'response_number_path' => null,
        ],

        // 9. Payments (1C → CRM). Allocation to invoices is TODO.
        'payments' => [
            'method' => null,
            'path' => null,
            'query' => [],
            'pagination' => ['style' => null, 'page_param' => null, 'limit_param' => null, 'limit' => null, 'cursor_param' => null, 'next_cursor_path' => null],
            'since_param' => null,
            'cursor_field' => null,
            'records_path' => null,
            'fields' => [
                'external_1c_id' => null, 'external_1c_number' => null, 'company_external_id' => null,
                'direction' => null, 'amount' => null, 'currency' => null, 'exchange_rate' => null, 'paid_at' => null,
                'reference' => null, 'status' => null, 'payer_tax_id' => null, 'payer_name' => null,
                'document_date' => null, 'purpose' => null, 'basis_external_id' => null,
            ],
        ],

    ],

    /*
    | S16 exchange monitoring (App\Services\OneC\ExchangeHealth, /crm/sync-1c, the sidebar badge and the Telegram
    | alerts to admins of one-c:monitor):
    |  - failing_runs: this many failed runs in a row = failing;
    |  - late_factor: no successful run for late_factor × the type's schedule interval = late;
    |  - stuck: a document in the problem state (the per-type rules; "waiting for X in 1C" is never stuck);
    |  - cron_warn_minutes / cron_down_minutes: heartbeat age shown amber / red (down);
    |  - queue_stuck_minutes: the oldest waiting job older than this, or any failed job = queue problem;
    |  - history_runs: runs listed per type; reminder_at: the daily reminder of what is still open;
    |  - heartbeat_url: optional outside watcher pinged once a minute (empty = off).
    */
    'monitoring' => [
        'failing_runs' => 3,
        'late_factor' => 2,
        'cron_warn_minutes' => 3,
        'cron_down_minutes' => 10,
        'queue_stuck_minutes' => 15,
        'history_runs' => 10,
        'reminder_at' => '09:00',
        'heartbeat_url' => env('CRON_HEARTBEAT_URL', ''),
    ],

];
