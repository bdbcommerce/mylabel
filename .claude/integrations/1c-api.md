# 1C HTTP-service — endpoint template

Fill in each `TODO` and send it back. The developer builds the sync from this file.
Anything you don't know yet, leave as `TODO` — that line will be built later.

## Connection (goes in `.env`, not here)

```
ONE_C_BASE_URL=https://TODO/hs/TODO
ONE_C_TOKEN=TODO
```

- How is the token sent? (pick one, delete the others)
  - [ ] `Authorization: Bearer <token>`
  - [ ] `Authorization: Basic <base64 login:password>`
  - [ ] Custom header: `TODO-Header-Name: <token>`
  - [ ] Query string: `?TODO=<token>`
- Request/response format: [ ] JSON  [ ] other: TODO
- Encoding / date format (e.g. `2026-10-19T14:30:00`, `20261019`): TODO
- Timezone of dates sent by 1C: TODO (app uses Asia/Tashkent)
- Number format (decimal separator, are sums in so'm or tiyin): TODO
- Max records per request / pagination style (page+limit, cursor, "changed since"): TODO
- Timeout we should use (seconds): TODO
- Test server URL (if different from production): TODO

---

## Template for one endpoint

Copy this block for each endpoint below.

```
Direction:   1C → CRM | CRM → 1C
Method:      GET | POST | PUT
Path:        /TODO            (appended to ONE_C_BASE_URL)
Query:       ?since=TODO&page=TODO&limit=TODO
Request body (for POST/PUT):
{
  "TODO": "TODO"
}
Response example:
{
  "TODO": "TODO"
}
Success code / error format: TODO
Unique key 1C uses for this record (GUID / code): TODO
Notes: TODO
```

---

## 1. Price types (1C → CRM)

Price lists such as Mijoz / Dasturiy integrator / Diler.

```
Method:  TODO
Path:    TODO
Response example:
TODO
```

| 1C field | CRM field | Notes |
|---|---|---|
| TODO | `price_types.external_1c_id` | unique id in 1C |
| TODO | `price_types.code` | |
| TODO | `price_types.name` | |

## 2. Warehouses / stock names (1C → CRM)

```
Method:  TODO
Path:    TODO
Response example:
TODO
```

| 1C field | CRM field | Notes |
|---|---|---|
| TODO | `warehouses.external_1c_id` | |
| TODO | `warehouses.code` | |
| TODO | `warehouses.name` | |

## 3. Products (1C → CRM)

```
Method:  TODO
Path:    TODO
Query:   TODO   (e.g. changed since last sync)
Response example:
TODO
```

| 1C field | CRM field | Notes |
|---|---|---|
| TODO | `products.external_1c_id` | |
| TODO | `products.sku` | |
| TODO | `products.name` | |
| TODO | `products.unit` | pcs / pack / … |
| TODO | `products.barcode` | |
| TODO | `products.vat_rate` | |
| TODO | `products.weight` / dimensions | |
| TODO | category / brand | if 1C sends them |
| TODO | deleted / archived flag | how 1C marks removed items |

## 4. Prices (1C → CRM)

Price of each product in each price type (prices include VAT).

```
Method:  TODO
Path:    TODO
Response example:
TODO
```

| 1C field | CRM field | Notes |
|---|---|---|
| TODO | product id | |
| TODO | price type id | |
| TODO | `product_prices.price` | so'm, VAT included |

## 5. Stock (1C → CRM)

Quantity of each product in each warehouse.

```
Method:  TODO
Path:    TODO
Response example:
TODO
```

| 1C field | CRM field | Notes |
|---|---|---|
| TODO | product id | |
| TODO | warehouse id | |
| TODO | `stock_balances.quantity` | |

## 6. Companies (both ways)

### 6a. Companies 1C → CRM

```
Method:  TODO
Path:    TODO
Response example:
TODO
```

| 1C field | CRM field | Notes |
|---|---|---|
| TODO | `companies.external_1c_id` | |
| TODO | `companies.name` / legal name | |
| TODO | `companies.tax_id` (STIR) | |
| TODO | client / supplier flags | |
| TODO | price type | |
| TODO | manager | how 1C identifies the manager |
| TODO | address, phone, bank details | |

### 6b. Create company in 1C by STIR (CRM → 1C)

The 1C link that creates a company that doesn't exist yet, from its VAT number.

```
Method:  TODO
Path:    TODO
Request body:
{
  "TODO_stir_field": "123456789"
}
Response example (new or existing company):
TODO
What happens if the STIR already exists in 1C: TODO
```

## 6c. Offers (CRM → 1C)

Every change to an offer (save, status change, delete) is queued and sent until 1C confirms.
The first send creates the offer in 1C; 1C returns its id. Every later send includes that id.

### Create offer

```
Method:  TODO
Path:    TODO
Request body:
TODO   (offer number, date, valid until, status, company 1C id, recipient contact, price type,
        language, lines: product 1C id, qty, unit, price, discount, VAT; totals)
Response example (1C offer id / number):
TODO
```

### Update offer (content or status)

```
Method:  TODO
Path:    TODO          (e.g. /offers/{1c_id})
Request body:
TODO   (same as create + the 1C id; status values: draft / sent / accepted / rejected / expired)
Response example:
TODO
```

### Delete / cancel offer (deleted draft)

```
Method:  TODO
Path:    TODO
Request body:
TODO
Response example:
TODO
```

## 7. Orders (CRM → 1C)

### 7a. Create order

```
Method:  TODO
Path:    TODO
Request body:
TODO   (order number, date, company 1C id, price type, sales contract number + date + 1C id,
        lines: product 1C id, qty, price, discount, VAT). The internal note is never sent.
Response example (1C order id / number):
TODO
```

### 7b. Order status change (delivered)

Only "delivered" is sent. Cancellations are NOT sent (user, 2026-10-21): staff cancel the order in 1C by hand,
and the CRM order page reminds them.

**From S10 this is a status-only update.** 1C must NOT create a realisation (sale / stock write-off) from the
order's "delivered" status: goods are written off only by the shipments in §7d, otherwise stock is written off
twice. Exception: an order with services / SaaS only has no shipments ("Mark as completed"), so for such an order
this status stays the trigger for 1C's sale document. Confirm with the 1C developer (S10 review F11).

**The client invoice (§7e) is not a sale** (S11 review §6): it never creates a realisation. Goods are sold by the
shipments (§7d), a service-only order by this status change.

Optional `update` endpoint (`config/one_c.php` → `endpoints.orders.update`, PUT with `{external_1c_id}`): after
"Reduce quantity" / "Close remaining" on an accepted order the whole order (lines, totals, status) is sent again.
While it is empty such a change goes through the status endpoint like any other.

```
Method:  TODO (update)
Path:    TODO (update, e.g. /orders/{external_1c_id})
Request body:
TODO   (same as 7a, plus external_1c_id and status)
```

```
Method:  TODO
Path:    TODO
Request body:
TODO
Response example:
TODO
```

## 7c. Sales contracts (CRM → 1C)

A contract is issued when an order is created: an annual client has one per calendar year (the first order of
the year creates it), a per-order client one per order. Numbers are global across clients and restart at 1 every
1 January; the number is text as printed ("42/2026"). Each new contract is queued and sent until 1C confirms;
1C returns its id. Contracts never change afterwards. Config: `config/one_c.php` → `endpoints.sales_contracts`.

### Create contract

```
Method:  TODO
Path:    TODO
Request body:
TODO   (number as printed, seq, year, date, type annual | per_order, company 1C id, company STIR)
Response example (1C contract id / number):
TODO
```

## 7d. Shipments / realisations (CRM → 1C, S10)

A completed delivery (delivered or partly accepted) with at least one accepted unit is sent **once** as a
realisation ("Реализация товаров и услуг"); it never changes afterwards. A delivery the client refused entirely is
not sent. It is sent only after its order has a 1C id (§7a); until then it shows "Waiting for the order in 1C" and
the run pushes the order first. Idempotency key `delivery:{id}`. Failures show as "1C problem" from the first one;
retries after 1 / 5 / 15 / 60 min, then hourly. 1C may refuse to post a shipment that makes stock negative; it then
stays failed until the goods are received in 1C. Config: `config/one_c.php` → `endpoints.deliveries`
(`fields` / `line_fields` rename keys; `lines_key`; `response_id_path`, `response_number_path`).

Never sent: internal notes, waybill photos, courier instructions. Refused qty and its reason are not sent
(TODO: user decides with the 1C developer whether they go as a comment).

```
Method:  TODO
Path:    TODO
Request body (CRM keys, renamed through fields / line_fields):
  id, number                  delivery ULID and number (DLV-YYYY-NNNNNN)
  date                        when the client signed (one_c.date_format, one_c.timezone)
  order_id, order_number, order_external_id
  company_external_id, company_tax_id
  sales_contract_number, sales_contract_date, sales_contract_external_id
  warehouse_external_id, warehouse_code   (the order's reservation warehouse)
  method                      courier | pickup | transport_company
  tracking_no, recipient_name, currency (UZS)
  lines[]: line_no (order line), product_external_id, sku, unit, qty (accepted), unit_price, discount_pct,
           vat_rate, line_total and vat_amount for the accepted qty (incl. VAT; the shipment completing an order
           line takes the line's remainder, so a line's shipments add up to it exactly). Lines with 0 accepted
           are left out.
Response example (1C realisation id / number):
TODO
```

## 7e. Client invoices (CRM → 1C, S11)

The CRM creates client invoices ("Счёт на оплату"): one per completed delivery, one for a completed service-only
order, or one for an order's remaining services. An invoice is sent **once, on issue**; it never changes afterwards
(no update endpoint). **Cancellations are never sent**: staff cancel the invoice in 1C by hand and the CRM invoice
page reminds them. Idempotency key `client_invoice:{id}`. Prerequisite: a delivery invoice waits until its delivery
is in 1C (§7d realisation id; "Waiting for the delivery in 1C", never flagged) and the run pushes the delivery
first; a service invoice waits for its order (§7a). Failures show as "1C problem" from the first one; retries after
1 / 5 / 15 / 60 min, then hourly (the "Client invoices → 1C" line runs every minute while any is due). The reply's
1C id and number are stored: payments (§9) are matched to invoices by them. Config: `config/one_c.php` →
`endpoints.client_invoices` (`fields` / `line_fields` rename keys; `lines_key`; `response_id_path`,
`response_number_path`). Not configured = invoices stay "Waiting for 1C".

Never sent: the internal note, paid / remaining amounts, the CRM status.

```
Method:  TODO
Path:    TODO
Request body (CRM keys, renamed through fields / line_fields):
  id, number                  invoice ULID and number (INV-YYYY-NNNNNN, taken on issue)
  date                        issue moment (one_c.date_format, one_c.timezone)
  due_date                    YYYY-MM-DD (order terms, else client terms, else the issue date)
  company_external_id, company_tax_id
  sales_contract_number, sales_contract_date, sales_contract_external_id
  order_id, order_number, order_external_id
  delivery_id, delivery_number, delivery_external_id   (the realisation it bills; null for a service invoice)
  currency (UZS), subtotal (excl. VAT), vat_total, total (incl. VAT)
  bank_account                our bank account the client pays to (Company details at issue)
  lines[]: line_no (invoice line), order_line_no, product_external_id, sku, unit, qty, unit_price (incl. VAT),
           discount_pct, vat_rate, line_total (incl. VAT), vat_amount. Goods lines are the delivery's accepted qty
           with the shipment's own amounts (§7d), service lines the full order-line amounts.
Response example (1C invoice id / number):
TODO
```

## 7f. Refund requests (CRM → 1C, S11)

Money back to a client from its unallocated credit (no goods). A refund request is sent **once** when finance
creates it; 1C replies with its request id / number. 1C's outgoing payment that pays it must carry that request id as
its basis document (`basis_external_id`, §9) or the refund number `RFD-YYYY-NNNNNN` in the purpose; the CRM then
marks the refund paid (with the amount 1C actually paid). **Cancellations are never sent**: staff cancel the request in
1C by hand. Idempotency key `refund:{id}`. "1C problem" from the first failure; retries after 1 / 5 / 15 / 60 min,
then hourly (the "Refunds → 1C" line runs every minute while any is due). Config: `config/one_c.php` →
`endpoints.refunds`.

```
Method:  TODO
Path:    TODO
Request body (CRM keys, renamed through fields):
  id, number                  refund ULID and number (RFD-YYYY-NNNNNN)
  date                        when it was requested (one_c.date_format, one_c.timezone)
  company_external_id, company_tax_id
  amount, currency (UZS)
  reason_code                 overpayment | invoice_cancelled | order_cancelled | other
  reason_text
  bank_name, bank_mfo, bank_swift, bank_account, bank_account_holder   (snapshot of the client's account)
Response example (1C request id / number):
TODO
```

## 8. Purchase orders, goods receipts, supplier invoices

For each, fill the endpoint template (direction, method, path, body, response, field table).

### 8a. Purchase orders — direction: CRM → 1C
Create + update endpoints (same structure as orders, §7; update = the whole document again after a re-approval; status is never sent). TODO

### 8b. Goods receipts — direction: CRM → 1C
Sent when posted; stock changes only after 1C posts it and the stock sync brings it back. TODO

#### 8b'. Receipt additional expenses (S12 addendum §6) — open questions
- TODO: does 1C use the CRM's split per receipt line, or spread the expense by its own method?
- TODO: does 1C accept a free-text counterparty (name only, no 1C id / STIR)?
- TODO: 1C expense items (статьи затрат) per expense type (freight, customs duty, customs fee, insurance, other), for `config/one_c.php` `goods_receipt_expenses.expense_items`.

### 8c. Supplier invoices — direction: CRM → 1C
Created in the CRM (purchase manager / Telegram OCR bot), sent to 1C once approved. TODO

## 9. Payments (1C → CRM)

Payment information comes from the 1C server (S11: payments are never entered in the CRM). Polled every 30 min,
"changed since" the stored cursor. **Deleted and unposted documents must still be returned by the "changed since"
query**, or cancellations never reach the CRM. A record that fails is fetched again on the next run (the cursor never
moves past it). Config: `config/one_c.php` → `endpoints.payments` (`fields` maps 1C names to the CRM names below).

```
Method:  TODO
Path:    TODO
Query:   TODO (since = cursor)
Response example:
TODO
```

| 1C field | CRM field | Notes |
|---|---|---|
| TODO | `external_1c_id` | required, stable key |
| TODO | `external_1c_number` | 1C document number |
| TODO | `status` | `posted` → confirmed, `unposted` → pending (cancelled once it had been posted), `deleted` → cancelled; empty = posted |
| TODO | `direction` | `incoming` (client pays us) / `outgoing` (we pay: refunds, suppliers) |
| TODO | `company_external_id` | payer's 1C id; if unknown the CRM tries `payer_tax_id` |
| TODO | `payer_tax_id`, `payer_name` | payer STIR and name; a payer the CRM doesn't know yet is kept with no company, flagged "Unknown payer" and looked up again every run (D6) |
| TODO | `amount`, `currency`, `exchange_rate` | foreign-currency incoming payments are flagged, never matched, not counted as credit |
| TODO | `paid_at`, `document_date` | |
| TODO | `reference` | bank payment order no. |
| TODO | `purpose` | payment purpose text (назначение платежа): matched for CRM invoice numbers `INV-YYYY-NNNNNN`, 1C invoice numbers (same company and year only) and refund numbers `RFD-YYYY-NNNNNN` |
| TODO | `basis_external_id` | 1C id of the basis document: the client invoice (§7e reply id) or the refund request (§7f reply id) |

Matching (CRM side, once per payment): basis id → CRM invoice numbers in the purpose → 1C invoice numbers in the
purpose. Never across companies (an invoice of another company flags the payment instead). Each invoice gets at most
its remaining amount; the rest is the client's unallocated credit. Changes in 1C to a matched payment are never
silently overwritten: a cancel removes its allocations, a lower amount removes the newest allocations until it fits,
a payer change removes them all; each is flagged for finance. An outgoing payment whose basis is a refund request
(or whose purpose names the refund number) marks that refund paid.

---

## Anything else

- Other endpoints 1C offers that we should use: TODO
- Who to contact on the 1C side: TODO
