# Supply-chain review: full workflow before the single migration pass

**Date:** 2026-10-15 · **Author:** supply-chain-architect (review only) · **For:** pm → database-engineer / crm-workflow-expert / laravel-fullstack-dev

Inputs read: `CLAUDE.md`, `PROGRESS.md`, `config/crm.php`, `database/seeders/RolePermissionSeeder.php`, `database/migrations/*` (only users + phone/telegram, Spatie, sessions/cache/jobs, Sanctum tokens), `app/Models/User.php` (the only model).

Labels used: **[Decision]** = a business rule only the user can set (collected in section 4). **[Default]** = my recommendation, which the team can adopt unless the user objects. **[Change]** = an argued change to something CLAUDE.md records.

---

## 1. As-is vs gaps

Today **nothing in the business flow is built**. There are roles/permissions, the `/crm` shell and section routes (empty-state lists), and Telegram login. So "as-is" here means the *designed* flow in CLAUDE.md. The gaps are in that design.

### Ranked by business impact

| # | Area | Gap / risk | Impact |
|---|------|-----------|--------|
| 1 | Inventory / 1C | **Stock write path is undefined.** CLAUDE.md says 1C is master for stock, but the purchase-manager scope says "goods receipt updates stock" and technical-service "uses spare parts from stock". If the CRM edits `stock_quantity` directly, the next 1C sync overwrites it (or worse, double-counts). There are also no **reservations** (stock promised to an accepted order but not yet shipped), so two managers can sell the same last printer. | Overselling, wrong stock, broken 1C reconciliation |
| 2 | Procure-to-pay | No purchase order, goods receipt or supplier-invoice documents, no **three-way match** (comparing PO ↔ what was actually received ↔ what the supplier billed before paying), and no **segregation of duties** (the person who orders goods should not be the one who approves paying for them). | Paying for goods never received, or at the wrong price |
| 3 | Naming collision | CLAUDE.md "Invoice" = the **supplier** invoice from the OCR bot. But the sidebar "Client Invoicing" and finance's `invoices.*` permissions mean the **client** invoice (bill we issue, "счёт на оплату"). These are two different documents with opposite money direction. | Wrong people approve or pay; the schema gets muddled |
| 4 | After-sales | No **serial-number / equipment registry**. Without it there is no service history per device, no warranty check ("did we sell this unit and when?"), no pre-sale prep record, and no way to claim warranty from the supplier. | Free repairs that should be paid, or the reverse; no warranty recovery |
| 5 | Order-to-cash | Document lines have no **price snapshot / price source**, and documents have no **human-readable number**. ULIDs are unreadable on the phone with a client or on a printed invoice, and 1C has its own numbers. | Disputes over "which price", and operational friction |
| 6 | Order ↔ purchasing link | No link from an order line to the PO line bought for it (**back-to-back purchasing**: buying from the supplier only because a client ordered). Edge case: an order is cancelled after its goods were purchased. The goods must land in free stock, not vanish. | Dead stock nobody owns |
| 7 | Ownership | The sales-manager "own records" scope needs an owner column on companies and on documents. None are designed. | The scope can't be built |
| 8 | Payments | Partial payments, and one bank payment covering several invoices, need an **allocation** table. Payments usually arrive from 1C bank statements. | Wrong "paid" state |
| 9 | Returns | Client returns / RMA (return merchandise authorization) and supplier warranty returns are not designed. `refunds.*` permissions exist with nothing behind them. | Lower impact in the first months, can wait |

### Flow by flow (short)

- **Procure-to-pay:** nothing exists. Proposed: demand (order line short of stock / low stock / manual) → PO `draft` → approval → `sent` → goods receipt(s) → supplier invoice (OCR or manual) → match → approved for payment → finance pays. **No separate "purchase request" document in the first pass** [Default]. A draft PO plays that role.
- **Order-to-cash:** offer → order → deliveries → client invoice → payment allocation. The status sets are fine. "Partially delivered" and "paid" are **derived flags**, not new order statuses (this keeps the 4-status rule intact).
- **Inventory/1C:** 1C owns the physical balance (`on_hand`). The CRM owns **reservations** and **authors the documents that move stock** (receipt, delivery, parts write-off). It pushes them to 1C, 1C posts them, and the next stock sync brings back the new `on_hand`. The CRM never edits `on_hand` itself. See Decision 4.
- **After-sales:** one `service_tickets` document with a `type` (repair intake / on-site visit / pre-sale prep), lines for parts and labour, and links to the equipment registry. Paid repairs produce a client invoice.

---

## 2. Proposed table list for the single migration pass

### Conventions for all tables [Default]

- **Money:** `decimal(14,2)`. **Quantities:** `decimal(12,3)` (consumables sell by metre/kg/pack, and 1C uses fractional quantities). **Currency:** `char(3)` on documents, default `RUB`.
- **VAT:** `vat_rate decimal(5,2)` per line, never hardcoded. The Russian rate changed in 2026, so the rate on old documents must stay as issued.
- **1C link:** `external_1c_id string(64) nullable unique` on every entity 1C knows. Documents also get `external_1c_number nullable` and a **separate** `sync_state` (`pending` / `synced` / `failed`) plus `synced_at`. Sync state is never mixed into the business `status`.
- **Document header standard** (every ULID document): `id ulid PK`, `number string unique` (human number, see `document_sequences`), `status string(32) indexed`, `company_id FK`, `manager_id FK users nullable` (owner, for the sales-manager scope), `created_by FK users`, `currency`, `subtotal`, `vat_total`, `total` (stored, recomputed from lines on save), `notes text nullable`, `timestamps`, `softDeletes`. Totals are stored, not computed per query, because the list pages sort and filter by total.
- **Document line standard:** `id bigint`, parent FK `cascadeOnDelete`, `line_no`, `product_id FK nullable` (nullOnDelete), **snapshots** `sku`, `name`, `unit`, `qty`, `unit_price`, `discount_pct`, `vat_rate`, `line_total`, plus `price_source enum(base, price_type, agreement, tier, manual)` on sales lines.
- **Statuses:** stored as strings and backed by PHP enums. Tones are listed per status: muted = not started, info = in progress, warn = needs attention, ok = terminal success, bad = terminal failure.

### [Change] Extend the ULID rule to the new document types

CLAUDE.md limits ULIDs to five types. Its stated reason (shareable, not guessable, no volume leak) applies equally to purchase orders, goods receipts, supplier invoices, client invoices, service tickets and payments, since all of them are shared with suppliers, clients or 1C. Proposed: **ULID for every document type in this list, bigint for everything else.** The ambiguous "Invoice" splits into `client_invoices` + `supplier_invoices`, both ULID. → Decision 10.

### A. Parties

| Table | PK | Purpose / key columns | Owner |
|---|---|---|---|
| `companies` | bigint | A legal entity, client or supplier. `legal_name`, `short_name`, `tax_id` (ИНН, string(12), indexed, **not** unique because branches share an ИНН), `kpp` nullable (КПП, branch code), `ogrn` nullable, `is_client bool`, `is_supplier bool`, `price_type_id FK nullable` (client's default price type), `payment_terms_days int nullable`, `credit_limit decimal nullable`, `manager_id FK users nullable` (account owner, used by the sales-manager scope), `status enum(active, blocked)`, `email`, `phone`, `external_1c_id`, timestamps, softDeletes. Unique `(tax_id, kpp)`. | Requisites: 1C master if the company exists there, otherwise created in the CRM and pushed. Owner/notes: CRM |
| `company_addresses` | bigint | `company_id`, `type enum(legal, billing, delivery)`, `address text`, `city`, `postal_code`, `contact_name`, `contact_phone`, `is_default`. Several delivery addresses per company are common. | CRM |
| `company_bank_accounts` | bigint | `company_id`, `bik`, `account_number`, `corr_account`, `bank_name`, `is_default`. Needed to pay suppliers and to print client invoices. **Can wait** if 1C prints all invoices. | 1C |
| `company_user` | bigint | Contacts. `company_id`, `user_id`, `position nullable`, `is_primary bool`, `can_order bool`. Unique `(company_id, user_id)`. Only participant-role users (customer, supplier). | CRM |

**Telling client from supplier [Default]:** two booleans, `is_client` + `is_supplier`, **both allowed at once**. In office equipment a dealer you buy cartridges from often buys printers from you. A single `type` enum forces duplicate company rows with the same ИНН. A role on the user (customer vs supplier) describes the *person*. The flags describe the *company*. Validation: a supplier-role user may only attach to a company with `is_supplier`. → Decision 1.

**How users attach [Default]:** the `company_user` pivot (one contact can buy for several legal entities of one holding). This costs almost nothing now and avoids a migration later. → Decision 2.

### B. Catalog and pricing

| Table | PK | Purpose / key columns | Owner |
|---|---|---|---|
| `brands` | bigint | `name`, `slug`, `external_1c_id nullable`. Needed: buyers search printers and cartridges by brand (HP, Kyocera, Canon). | CRM (or 1C if it has a manufacturer attribute) |
| `categories` | bigint | `parent_id self-FK nullable`, `name`, `slug unique`, `sort`, `is_active`, SEO fields, `external_1c_id nullable` (maps a 1C product group). | CRM taxonomy. 1C groups are mapped, not mirrored |
| `products` | bigint | **1C-owned:** `external_1c_id`, `sku unique`, `name`, `unit`, `stock_quantity` is **not** stored here (see `stock_balances`), `base_price` (1C base price), `compare_at_price`, `supplier_ref`, `barcode`, `weight`, `length/width/height`. **CRM-owned:** `slug unique`, `category_id`, `brand_id`, `kind enum(equipment, consumable, spare_part, service)`, `is_serialized bool` (true means each unit gets an `equipment` row: printers, scanners, MFPs), `warranty_months int nullable`, `min_order_qty`, `pack_qty` (unit conversion, box of N), `status enum(draft, active, archived)`, SEO fields, `description`, `structured_data json`. Bookkeeping: `source_system`, `synced_at`. | Split per CLAUDE.md |
| `product_compatibility` | bigint | `product_id` (consumable/part) → `compatible_product_id` (printer model). Core to this trade: "which toner fits my Kyocera M2040". Used by the storefront, by sales and by technical service picking parts. | CRM |
| `price_types` | bigint | `code`, `name` (retail, wholesale, dealer, ...), `external_1c_id`. 1C price types ("виды цен"). | 1C |
| `product_prices` | bigint | `product_id`, `price_type_id`, `price`, `synced_at`. Unique `(product_id, price_type_id)`. | 1C |
| `product_price_tiers` | bigint | `product_id`, `price_type_id nullable`, `min_qty`, `price`. Bulk breakpoints. | CRM (unless 1C has them) |
| `product_variants` | — | **Can wait [Default].** In this trade every colour or yield of a cartridge is its own 1C SKU. Variants add a second SKU/stock/price path for little gain. Revisit if 1C really models "характеристики". |  |

**Price resolution order [Default]:** manual override on a line (needs `offers.manage`) > active price agreement line > tier for the qty > the company's price type > base price. The winning source is stored in `price_source` on the line.

### C. Stock

| Table | PK | Purpose / key columns | Owner |
|---|---|---|---|
| `warehouses` | bigint | `code`, `name`, `address`, `is_active`, `external_1c_id`. Seed one. A service-parts warehouse or van stock may follow. | 1C |
| `stock_balances` | bigint | `product_id`, `warehouse_id`, `on_hand decimal`, `synced_at`. Unique `(product_id, warehouse_id)`. **Written only by the 1C stock sync.** | 1C |
| `stock_reservations` | bigint | `product_id`, `warehouse_id`, `qty`, `reservable_type/reservable_id` (morph to `order_items` or `service_ticket_items`; string id), `status enum(active, released, consumed)`, `expires_at nullable`, `created_by`. **Available = on_hand − sum(active reservations).** | CRM |
| `stock_movements` | — | **Not in the first pass [Default].** 1C keeps the ledger (регистр остатков). The CRM documents (receipt, delivery, parts write-off) *are* the movement records and are pushed to 1C. Add a CRM ledger only if 1C turns out not to accept these documents. |  |

**Negative stock:** the CRM can't make 1C's `on_hand` negative because it never writes it. It **can** over-reserve. Rule [Default]: an order line can be accepted beyond available stock (a **backorder**: ordered now, supplied later), flagged "short", and it becomes a demand line for purchasing. → Decision 5.

### D. Sales documents

| Table | PK | Key columns beyond the header/line standard | Statuses (tone) |
|---|---|---|---|
| `leads` | bigint | `name`, `company_name`, `contact_phone/email`, `source enum(site, telegram, phone, email, tender, referral, other)`, `manager_id`, `company_id nullable` (once converted), `status` | new (muted), in_progress (info), converted (ok), lost (bad) |
| `tenders` | bigint | `company_id`, `title`, `platform`, `external_ref`, `deadline_at`, `amount`, `manager_id`, `offer_id nullable`, `status`. `tender_items` can wait. Use offer lines. | preparing (muted), submitted (info), won (ok), lost (bad), cancelled (bad) |
| `offers` / `offer_items` | ULID / bigint | `contact_user_id nullable`, `valid_until`, `source enum(crm, storefront, telegram)`, `price_agreement_id nullable` | draft (muted), sent (info), accepted (ok), rejected (bad), expired (bad) |
| `orders` / `order_items` | ULID / bigint | `offer_id nullable` (direct orders allowed), `contact_user_id`, `assigned_user_id nullable` (operator), `delivery_address_id`, `payment_terms_days`, `price_agreement_id nullable`. Lines add `offer_item_id nullable`, and `qty_delivered` is **derived** from delivery_items, not stored. Derived flags (not statuses): `is_partially_delivered`, `payment_state`. | new (muted), accepted (info), delivered (ok), cancelled (bad) |
| `deliveries` / `delivery_items` | ULID / bigint | `order_id` **required**, `warehouse_id`, `assigned_user_id` (courier, for the delivery-role scope), `address_id`, `planned_at`, `delivered_at`, `method enum(courier, pickup, carrier)`, `tracking_no`, `signed_document attachment`. Items: `order_item_id`, `qty`, `qty_accepted` (what the client signed for). Serials go through `equipment.delivery_item_id`. | pending (muted), partial (warn), delivered (ok), cancelled (bad). See Decision 8 |
| `price_agreements` / `price_agreement_items` | ULID / bigint | `valid_from`, `valid_to nullable`, `approved_by nullable`. Items: `product_id`, `price`, `min_qty nullable`. | draft (muted), active (ok), expired (muted), cancelled (bad). Status set **not in CLAUDE.md yet**, this is my proposal |
| `client_invoices` / `client_invoice_items` | ULID / bigint | Bill to the client. `order_id nullable`, `service_ticket_id nullable` (explicit FKs, not a morph, for integrity), `due_date`, `issued_at`. `paid_total` derived from allocations. Usually mirrors a 1C "счёт" (`external_1c_number`). | draft (muted), issued (info), partially_paid (info), paid (ok), cancelled (bad). "Overdue" is a derived warn flag from `due_date`, not a status |

**Over-delivery guard [Default]:** sum of `delivery_items.qty` per `order_item` ≤ `order_items.qty`. Enforce it in the service layer, inside a transaction with row locks.

### E. Procurement (purchase-manager)

| Table | PK | Key columns | Statuses (tone) |
|---|---|---|---|
| `purchase_orders` / `purchase_order_items` | ULID / bigint | Header: `company_id` (supplier, must be `is_supplier`), `warehouse_id`, `expected_at`, `approved_by nullable`, `approved_at`, `supplier_ref` (their order number). Items: `product_id`, `qty`, `unit_price`, `vat_rate`, **`order_item_id nullable`** (back-to-back link to the client order line), `qty_received` **derived** from receipt items. | draft (muted), pending_approval (warn), approved (info), sent (info), partially_received (info), received (ok), closed (muted: short-closed, the remainder will never come), cancelled (bad) |
| `goods_receipts` / `goods_receipt_items` | ULID / bigint | Header: `purchase_order_id` (required [Default]), `company_id` (supplier), `warehouse_id`, `received_by`, `received_at`, `supplier_delivery_note` (their ТОРГ-12/УПД number). Items: `purchase_order_item_id`, `product_id`, `qty_received`, `qty_rejected` (damaged), `reject_reason`. Serials: `equipment.goods_receipt_item_id`. | draft (muted), posted (ok: confirmed and pushed to 1C), cancelled (bad) |
| `supplier_invoices` / `supplier_invoice_items` | ULID / bigint | Header: `company_id nullable` (the OCR may not identify the supplier yet), `purchase_order_id nullable` (matched later), `supplier_number`, `supplier_date`, totals, `source enum(telegram_ocr, manual, 1c)`, `ocr_payload json nullable`, `ocr_confidence decimal nullable`, `submitted_by` (Telegram sender), `approved_by nullable`, `due_date`. Items: `raw_description` (OCR text), `product_id nullable`, `qty`, `unit_price`, `vat_rate`, `purchase_order_item_id nullable`, `goods_receipt_item_id nullable`, `match_state enum(unmatched, matched, qty_mismatch, price_mismatch)`. | new (muted: OCR result, unverified), needs_review (warn: mismatch or low OCR confidence), matched (info), approved (info: approved for payment), partially_paid (info), paid (ok), rejected (bad) |

**Edge cases these tables cover:**
- **Partial receipt:** several receipts per PO. The PO moves to partially_received, then received, or is `closed` short.
- **Supplier substitution** (supplier ships an equivalent SKU): the receipt line has its own `product_id` that may differ from the PO line. It is flagged and needs purchase-manager confirmation.
- **Price changed between PO and invoice:** caught by the `price_mismatch` match state and must be approved (Decision 7).
- **Cancelled client order with goods already bought:** the PO line keeps its `order_item_id`, the receipt posts into free stock, and the reservation is released. Nothing is cancelled on the supplier side automatically.

### F. Payments

| Table | PK | Key columns | Statuses |
|---|---|---|---|
| `payments` | ULID | `direction enum(incoming, outgoing)`, `company_id`, `amount`, `currency`, `paid_at`, `method enum(bank, cash, card)`, `reference` (payment order no.), `external_1c_id`, `created_by`, `status` | pending (muted), confirmed (ok), cancelled (bad) |
| `payment_allocations` | bigint | `payment_id`, `allocatable_type/id` (morph: client_invoices or supplier_invoices), `amount`. One payment can cover several invoices, and one invoice can be paid in parts. | — |

Source [Default]: imported from 1C bank statements, with manual entry by finance as a fallback.

### G. After-sales / technical service

| Table | PK | Key columns | Statuses (tone) |
|---|---|---|---|
| `equipment` | bigint | Serial-number registry, one row per physical unit. `product_id` (nullable for client equipment not bought from us: then `model_text`), `serial_number` (indexed, unique with `product_id`), `company_id nullable` (current owner; null = our stock), `goods_receipt_item_id nullable`, `delivery_item_id nullable`, `sold_at`, `warranty_until` (to the client), `supplier_warranty_until`, `status enum(in_stock, reserved, sold, client_owned, written_off)`, `counter_reading int nullable` (page counter, matters for printers). | (status is a state, not a document lifecycle: no badges needed) |
| `service_tickets` | ULID | Header standard plus: `type enum(repair, on_site, pre_sale)`, `equipment_id nullable` (required for repair/pre_sale), `company_id nullable` (null for pre_sale), `technician_id FK users nullable`, `reported_fault text`, `diagnosis text nullable`, `billing enum(warranty, paid, contract, internal)`, `estimate_total nullable`, `estimate_approved_at`, `estimate_approved_by_contact nullable`, `scheduled_at` + `site_address_id` (on_site), `completed_at`, `handed_over_at`, `resolution enum(repaired, not_repairable, declined_by_client, replaced) nullable`. | new (muted), diagnosing (info), awaiting_approval (warn: client must approve the estimate), awaiting_parts (warn), in_progress (info), ready (info: ready for handover/pickup), closed (ok, with `resolution`), cancelled (bad) |
| `service_ticket_items` | bigint | `service_ticket_id`, `kind enum(part, labour)`, `product_id` (part or service item), `qty`, `unit_price`, `vat_rate`, `is_billable bool`, `equipment_id nullable` (serialised part used), `written_off_at` (pushed to 1C as a write-off/sale). Parts reserve through `stock_reservations`. | — |
| `service_visits` | — | **Can wait [Default].** One ticket = one visit in the first pass (`scheduled_at` on the ticket). Add the table when repeat visits per ticket become common. |  |
| Supplier warranty claims (RMA) | — | **Can wait.** `equipment.supplier_warranty_until` is captured now so claims can be built later. |  |

**Pre-sale prep:** a `pre_sale` ticket on an in-stock `equipment` row. The unit gets `status=reserved` until the ticket closes, so it can't be shipped untested if prep is mandatory (Decision 9).

### H. Cross-cutting

| Table | PK | Purpose / key columns |
|---|---|---|
| `document_status_history` | bigint | `documentable_type string`, `documentable_id string(36)` (fits ULID and bigint, since leads/tenders are bigint), `from_status nullable`, `to_status`, `user_id nullable` (null = system/1C), `source enum(user, system, 1c, telegram, storefront)`, `comment nullable`, `created_at`. Index `(documentable_type, documentable_id, created_at)`. Append-only, no updates. |
| `document_sequences` | bigint | `document_type`, `period` (year), `prefix`, `last_number`. Unique `(document_type, period)`. Incremented under `lockForUpdate` to produce `ORD-2026-000123`. |
| `attachments` | bigint | `attachable_type/id` (string id), `disk`, `path`, `original_name`, `mime`, `size`, `kind enum(invoice_photo, signed_delivery_note, intake_photo, other)`, `uploaded_by`. Covers OCR photos, signed delivery notes and intake photos. |
| `tasks` | bigint | `title`, `description`, `assignee_id`, `author_id`, `due_at`, `taskable_type/id nullable` (morph, string id), `status`: open (muted), in_progress (info), done (ok), cancelled (bad). |
| `integration_logs` | bigint | `system enum(1c, telegram, ocr)`, `direction enum(inbound, outbound)`, `entity_type`, `entity_id string nullable`, `operation`, `idempotency_key string unique nullable`, `status enum(pending, success, failed, retrying)`, `attempts`, `http_status`, `request json`, `response json`, `error text`, timestamps. Prune bodies after N days. |
| `sync_cursors` | bigint | `system`, `entity` (products, prices, stock, companies, payments), `cursor string`, `last_synced_at`, `last_error nullable`. Unique `(system, entity)`. |
| `settings` | bigint | `key unique`, `value json`, `updated_by`. Holds the PO approval threshold, match tolerances, the VAT default. |

**Deliberately left out of the first pass:** product_variants, stock_movements, purchase_requests, service_visits, supplier RMA, client returns, tender_items, company_bank_accounts (if 1C prints). Client returns, if wanted now, would be `customer_returns` / `customer_return_items` (ULID, linked to order + delivery_item, statuses requested (muted), received (info), approved (info), refunded (ok), rejected (bad)), and `refunds` would be outgoing `payments` against them.

---

## 3. Permission matrix proposal

### New permission resources (added to `PERMISSIONS`)

- `suppliers.view|manage` (companies with `is_supplier`). `customers.*` stays for client companies.
- `purchase-orders.view|manage|approve`
- `goods-receipts.view|manage`
- `supplier-invoices.view|manage|approve`
- `client-invoices.view|manage`: **rename** the current `invoices.*` (finance only holds it today, so it is a safe rename now while no data exists)
- `service-tickets.view|manage|assign`
- `equipment.view|manage`
- `stock.view|reserve`
- `brands.manage`, `price-types.view` (closes the admin-only gap)

### Matrix (✓ = granted; admin has everything)

| Permission | sales-mgr | operator | finance | delivery | tech-service | purchase-mgr |
|---|---|---|---|---|---|---|
| products.view / categories.view | ✓ | ✓ | | | ✓ | ✓ |
| stock.view | ✓ | ✓ | ✓ | | ✓ | ✓ |
| stock.reserve | ✓ | ✓ | | | ✓ (parts) | |
| customers.view | ✓ | ✓ | ✓ | | ✓ | |
| suppliers.view | | | ✓ | | ✓ (view, for warranty) | ✓ |
| suppliers.manage | | | | | | ✓ |
| purchase-orders.view | ✓ (see what's coming for their order) | ✓ | ✓ | | ✓ | ✓ |
| purchase-orders.manage (create/edit/send) | | | | | | ✓ |
| purchase-orders.approve | | | | | | **admin only** |
| goods-receipts.view | | ✓ | ✓ | | | ✓ |
| goods-receipts.manage | | | | | | ✓ (see SoD note) |
| supplier-invoices.view | | | ✓ | | | ✓ |
| supplier-invoices.manage (verify OCR, match) | | | | | | ✓ |
| supplier-invoices.approve (for payment) | | | ✓ | | | |
| payments.manage (incl. paying suppliers) | | | ✓ | | | |
| client-invoices.view | ✓ | ✓ | ✓ | | ✓ | |
| client-invoices.manage | | | ✓ | | | |
| service-tickets.view | ✓ (own clients) | ✓ | ✓ | | ✓ | |
| service-tickets.manage | | ✓ (intake at reception) | | | ✓ | |
| service-tickets.assign | | | | | ✓ (lead tech) | |
| equipment.view | ✓ | ✓ | | | ✓ | ✓ |
| equipment.manage | | | | | ✓ | ✓ (serials at receipt) |
| deliveries.view | ✓ (own orders) | ✓ | | ✓ (assigned) | | |

### Segregation of duties (SoD)

- **PO:** purchase-manager creates and sends. **Approval is admin above the threshold** (Decision 6), and nobody approves their own PO, even an admin who created it. The approver is enforced in the service layer (`approved_by ≠ created_by`), not only by the permission.
- **Supplier invoice:** purchase-manager verifies and matches, **finance approves and pays**. Purchase-manager never gets `payments.manage` or `supplier-invoices.approve`. This is the key control: whoever orders from a supplier must not be able to pay that supplier.
- **Goods receipt by purchase-manager** is a weak point (they ordered it *and* confirm it arrived). In a small team that is acceptable [Default], **provided** the three-way match goes through finance. If a warehouse person exists later, move `goods-receipts.manage` to them.
- **Price agreements:** sales-manager drafts, **admin (or a head of sales) activates** [Default]. A price agreement is a standing discount, which is money.
- **Manual line price below the agreement/price type:** allowed for `offers.manage`, but recorded as `price_source=manual` and shown on the offer. A hard margin floor can wait.
- **finance** keeps `orders.view`. No document-content editing.
- **operator** keeps its set. Its `offers.*` / `deliveries.manage` are still the unconfirmed extrapolation already flagged in CLAUDE.md, not re-raised here.

---

## 4. Decisions for the user

1. **Can one company be both client and supplier?** Recommended default: yes, two flags (`is_client`, `is_supplier`) on one `companies` row.
2. **Can a contact (customer user) belong to more than one company?** Recommended default: yes, through a `company_user` pivot with one primary company. Most contacts will have exactly one.
3. **What makes a record "the sales-manager's own"?** Recommended default: the company's account owner (`companies.manager_id`). New documents inherit it as `manager_id`, and the manager sees documents where `manager_id` = them. Reassigning a client moves future documents only.
4. **Where is a goods receipt entered, and when does stock change?** Recommended default: purchase-manager enters it in the CRM, the CRM pushes it to 1C, and stock changes only when 1C posts it and syncs back (usually minutes). The CRM never edits stock directly. Spare parts used in repairs work the same way (written off in 1C). The alternative is entering receipts in 1C and only viewing them in the CRM.
5. **When is stock reserved, and can we sell more than we have?** Recommended default: reserve when the order is `accepted` (not at offer stage). Allow accepting beyond available stock as a backorder, which flags the line and creates purchasing demand.
6. **Who approves purchase orders?** Recommended default: POs above a threshold amount (set in Settings, e.g. 100,000 RUB) need admin approval. Below that, purchase-manager's own POs are auto-approved. Nobody approves their own PO.
7. **How strict is the supplier-invoice match, and who pays?** Recommended default: quantity must match what was received exactly, and price within ±1% (configurable). Anything outside needs admin approval. Only finance approves for payment and pays.
8. **Delivery statuses.** CLAUDE.md has `pending/partial/delivered/cancelled` for a single delivery. Recommended default: `partial` means "delivered, but the client accepted fewer than shipped" (warn). Proposed change: add `in_transit` (info) between pending and delivered so the delivery role can mark "out with the courier". Needs your yes/no, since status sets are fixed.
9. **Service rules.** Recommended defaults: (a) warranty is checked automatically from `equipment.warranty_until`, and the technician can override with a reason; (b) paid repairs need the client's approval of the estimate before work starts (`awaiting_approval`); (c) pre-sale testing is **mandatory** for used/refurbished units and optional for new; (d) supplier warranty claims (RMA) are deferred.
10. **ULID for new document types.** Recommended default: extend the ULID rule to purchase orders, goods receipts, supplier invoices, client invoices, service tickets and payments, and split the ambiguous "Invoice" into client vs supplier invoices (renaming `invoices.*` to `client-invoices.*`).

**Recommended defaults the team can adopt without asking** (raise only if the user disagrees): single currency RUB with a currency column kept; VAT per line; one warehouse seeded but table present; one active price agreement per company at a time; human-readable numbers `PREFIX-YYYY-NNNNNN`; product variants, stock ledger, purchase requests, returns and service visits deferred.
