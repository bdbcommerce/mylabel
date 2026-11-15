# Offers + Orders CRM workflow spec (2026-10-17)

Author: crm-workflow-expert. Status: spec for implementation. No code was written.
Inputs: CLAUDE.md, PROGRESS.md (through the 2026-10-17 "Defaults follow-up" entry), migrations `2026_10_15_1724{10,15,17,18,19,20,21,23,24,25,26,28,29,45,46,51}`, models `Offer`, `OfferItem`, `Order`, `OrderItem`, `StockReservation`, `DocumentStatusHistory`, `DocumentSequence`, `Concerns\HasDocumentRelations`, enums `OfferStatus`, `OrderStatus`, `PriceSource`, `ReservationStatus`, `StatusChangeSource`, `ProductKind`, `CompanyStatus`, `RolePermissionSeeder`, `SampleDataSeeder::addLines()`, PM scope + user answers Q1–Q8 (2026-10-17).

Every rule marked **[Inferred]** is my call, not something the user stated. pm should confirm these with the user before or during the build. Everything else traces back to a user answer, the PM scope or CLAUDE.md.

---

## 0. Ground rules for the implementation

- **One workflow service per document** (`OfferWorkflow`, `OrderWorkflow`, or one `DocumentWorkflow` with per-type transition maps; the implementer decides). It is the only code that writes `status`. Livewire components call it and never set `status` directly.
- Every transition runs in `DB::transaction()`, takes a **row lock on the document** (`lockForUpdate()`) and re-checks the from-status inside the lock. The UI has already checked it, but that doesn't count.
- Every transition writes exactly one `document_status_history` row: `from_status`, `to_status`, `user_id` (null for system), `source` (`StatusChangeSource::User` or `::System`), `comment` (the reason where one is required).
- **Creation also writes a history row** with `from_status = null` (`null → draft` for offers, `null → new` for orders). **[Inferred]**: this follows from "every status change is logged", and it gives the detail page a complete timeline.
- Readable numbers come from `DocumentSequence::next('offer'|'order')`, called **inside** the creation transaction. If the creation rolls back, the sequence increment rolls back with it, so failed saves never leave gaps (see edge case E2).
- **Timezone**: `config/app.php` is `UTC`. All business-date logic (offer "today", `valid_until` comparisons, the expiry schedule, the sequence year) must use **Asia/Tashkent**. Either set `app.timezone` to `Asia/Tashkent` (a config change: pm/user should approve it) or pass the timezone explicitly in each comparison and in the scheduler. **[Inferred]**: the user hasn't been asked. With UTC, an offer would expire at 05:00 Tashkent time and a 1 January 00:30 order would get the previous year's number.
- 1C push is out of scope. The service **must not** touch `sync_state`/`external_1c_*`. Section 6 lists the planned trigger points so the push can hook in later.

---

## 1. Transition tables

Abbreviations: **SM** = sales-manager, **OP** = operator, **AD** = admin, **FIN** = finance. "In scope" means the record passes the visibility scope in §2. A user who holds the permission but is out of scope gets a 404.

### 1.1 Offer (`OfferStatus`: draft, sent, accepted, rejected, expired)

| From → To | Who | Guards / validation | Side effects |
|---|---|---|---|
| ∅ → `draft` (create) | `offers.manage` (AD, OP, SM). SM may pick **any** client (Q1). | Company: `is_client = true`, `status = active`, not soft-deleted. Contact (optional) must be linked to that company via `company_user`. | `number = DocumentSequence::next('offer')`. `manager_id` = `companies.manager_id`, or the creator if the company has none (Q1; the company itself stays unassigned). `created_by` = the current user. `source = crm`. `currency = UZS`. `valid_until` defaults to today (Tashkent) + setting `offers.default_validity_days` (14). `price_agreement_id` = the company's active agreement today, if any (§3.4). History `null → draft`. |
| `draft` → `draft` (edit) | `offers.manage` + in scope | Only while `draft` (Q6). Line rules in §3. Changing the company re-resolves `manager_id` (Q1 rule), `price_agreement_id` and every **non-manual** line price, and clears the contact if it doesn't belong to the new company. | Totals recomputed on every save (§4). No history row (not a status change). |
| `draft` → soft-deleted | `offers.manage` + in scope | `status = draft` only. Sent/accepted/rejected/expired offers are never deleted. | `deleted_at` set. The number is **not** reused (gap, see E2). No history row: deletion isn't a status. **[Inferred]** |
| `draft` → `sent` | `offers.manage` + in scope | At least 1 line. Every line `qty > 0`. `valid_until` is set and `>= today`. Company still `active` and not deleted. Every line with a product: the product exists (not hard-deleted). | Lines and header locked from now on (Q6). Totals recomputed one last time. History `draft → sent`. "Sent" means "marked as sent by staff": no email/PDF (out of scope). |
| `sent` → `accepted` | `offers.manage` + in scope (staff records the client's acceptance) | Lock the offer row. `status = sent`. **`valid_until >= today` (Tashkent)**, checked live and not trusted to the expiry job (E7). The offer has no order yet (`orders.offer_id` unique, E1). Company `active`. | In the **same transaction**: offer → `accepted` and history row, then the **order is created** (§1.3). If order creation fails, the whole thing rolls back and the offer stays `sent`. |
| `sent` → `rejected` | `offers.manage` + in scope | `status = sent`. | History `sent → rejected` with an optional comment. **[Inferred]**: I recommend a required reason ("lost to competitor", "price") for sales analytics, but the user didn't ask for one. Default: optional. |
| `sent` → `expired` | **System only** (daily scheduled command) | `status = sent` and `valid_until < today` (Tashkent). | History `sent → expired`, `user_id = null`, `source = system`. Process each offer in its own transaction with a row lock, re-checking the status so it doesn't race a concurrent accept (E1/E7). Schedule: daily at 00:05 Asia/Tashkent, `withoutOverlapping()`. |

Not allowed (Q6): `sent → draft`, editing a sent offer, extending `valid_until` on a sent offer, re-opening rejected/expired/accepted. The answer is always "create a new offer". Duplicate-offer is out of scope, so for now that means re-typing the lines. pm should know this is a UX cost.
Drafts never expire. The job only looks at `sent`. **[Inferred]**

### 1.2 Order (`OrderStatus`: new, accepted, delivered, cancelled)

| From → To | Who | Guards / validation | Side effects |
|---|---|---|---|
| ∅ → `new` (direct create) | `orders.manage` (AD, OP, SM), any client for SM (Q1) | Same company/contact rules as for offers. | `number = DocumentSequence::next('order')`. `manager_id` follows the Q1 rule. `created_by` = the user. `offer_id = null`. `payment_terms_days` copied from `companies.payment_terms_days` (PM scope; no credit-limit check). `delivery_address_id` = the company's default `delivery`-type address if one exists. `price_agreement_id` = the active agreement. History `null → new`. |
| ∅ → `new` (from offer accept) | Same transaction as the offer accept | See §1.3 | See §1.3 |
| `new` → `new` (edit) | `orders.manage` + in scope | Only while `new` (Q5). Line rules in §3. A company change follows the same rule as for offers, **but only for direct orders**. An order made from an offer keeps the offer's company: it can't be changed. **[Inferred]** | Totals recomputed. |
| `new` → `accepted` | `orders.manage` + in scope | Lock the order row. `status = new`. At least 1 line, every `qty > 0`. Company `active`. Every **goods** line (product kind ≠ `service`) has a `product_id`. A line whose product was hard-deleted (`product_id` null) blocks acceptance: remove it or re-add the product. Default warehouse resolvable (§5.1). | **Reservations** (§5). `is_backorder` set per line. Totals recomputed and frozen. History `new → accepted`. **Planned 1C trigger** (§6). |
| `new` → `cancelled` | `orders.cancel` + in scope | `status = new`. **Reason required** (stored in the history `comment`). | History `new → cancelled`. No reservations exist yet, so there is nothing to release. The parent offer stays `accepted` (E9). |
| `accepted` → `cancelled` | `orders.cancel` + in scope | `status = accepted`. Reason required. **No non-cancelled `deliveries` and no non-cancelled `client_invoices`** exist for the order. Those screens are out of scope, but the tables exist and seed data uses them, so the guard is future-proof. **[Inferred]** | Every `active` reservation of the order's lines → `released`. History `accepted → cancelled`. Planned 1C trigger. |
| `accepted` → `delivered` ("Mark as delivered", Q4) | `orders.manage` + in scope **[Inferred: who]**. The delivery role has no `orders.view`, so it can't. Finance can't (view only). | `status = accepted`. Confirmation dialog. If any line `is_backorder = true`, the dialog warns: "Line N was short on stock when accepted. Confirm the goods actually left the warehouse." | Every `active` reservation of the order → `consumed`. `stock_balances` is **not** touched (1C-only writer). History `accepted → delivered`. Planned 1C trigger. See E10 for the stock gap this opens. |
| `delivered` → anything, `cancelled` → anything | Nobody | Terminal. Returns/refunds are out of scope. | — |

**Assign** (`orders.assign`): sets `assigned_user_id`. This is not a status change, so it writes no history row. Allowed in `new` and `accepted`. The assignee must be an active staff user holding `orders.manage`. **[Inferred]**: assignment gives no extra visibility (§2).

### 1.3 Offer accept → order creation (one transaction)

1. Lock the offer (`lockForUpdate`). Re-check `status = sent`, `valid_until >= today`, and that no order exists for it.
2. Offer → `accepted`, history row (`user_id` = the acting user, source `user`).
3. Create the order with status `new`:
   - `number` = `DocumentSequence::next('order')`.
   - `offer_id` = the offer. `company_id`, `contact_user_id`, `price_agreement_id`, `currency` and `notes` are copied from the offer.
   - `manager_id` = **the offer's `manager_id`**. **[Inferred, needs user confirmation]**: a strict reading of "new documents copy the company's manager_id" would re-read `companies.manager_id` here. I recommend copying from the offer so the deal stays with the person who quoted it. The two differ only if the client was reassigned while the offer was out.
   - `created_by` = **the offer's `created_by`**, not the user who clicked accept. **[Inferred]**: this keeps the "created_by = me" scope working. If an operator records acceptance of an SM's offer for a client the SM doesn't manage, the SM would otherwise lose sight of the resulting order. The acting user is still recorded in both history rows.
   - `payment_terms_days` from the company **at acceptance time** (PM: "copied from client"). `delivery_address_id` = the company's default delivery address.
4. Copy every offer line to an order line: `line_no`, `product_id`, `sku`, `name`, `unit`, `qty`, `unit_price`, `discount_pct`, `vat_rate`, `line_total`, `vat_amount` (§4), `price_source` **as-is**, and `offer_item_id` = the source line. **Prices are not re-resolved.** The accepted quote is the commercial commitment (E8).
5. Recompute order totals. They must equal the offer totals. Assert this and throw if they differ.
6. Order history `null → new` (user = acting user, comment "Created from offer OFR-…").
7. The order is now an ordinary `new` order. Per Q5 it stays editable until accepted. Edited lines keep `offer_item_id`. A changed price becomes `price_source = manual` (§3.2).

No reservation happens at this point. Reservation happens only on order `accepted` (PM scope, CLAUDE.md).

---

## 2. Visibility / scope rules

The scope is a query scope on the model (e.g. `visibleTo(User $user)`), applied to the list query, to the route-model lookup for detail/edit, and inside the workflow service. Permission gates decide *which actions*. The scope decides *which records*. An out-of-scope record looked up by ULID returns **404**, not 403, so it doesn't leak that the record exists. **[Inferred]**

| Role | Offers list / detail | Offer create/edit/transition | Orders list / detail | Order create/edit/transition | Client picker |
|---|---|---|---|---|---|
| admin | all | all | all | all, plus assign/cancel | all active clients |
| sales-manager | `manager_id = me OR created_by = me` | same scope (`offers.manage`) | `manager_id = me OR created_by = me` | same scope (`orders.manage`, `orders.cancel`, `orders.assign`) | **all** active clients (Q1) |
| operator | all (Q8) | all (Q8) | all | all, plus assign/cancel | all active clients |
| finance | **none** (no `offers.view`; Offers sidebar item hidden) | none | **all, view only** | none (no buttons rendered, actions gated server-side) | n/a |
| delivery, technical-service, purchase-manager | none | none | none | none | n/a |

Notes:
- Q1 changes the "own records" definition in CLAUDE.md (currently `manager_id` only) to `manager_id = me OR created_by = me` for offers and orders. progress-recorder should update CLAUDE.md once it's built.
- On a detail page a finance user sees the header, lines, totals (incl. VAT breakdown), the status history and the linked offer **number as plain text**, not a link (they can't open offers). Reservation/backorder flags are visible to finance read-only. **[Inferred]**
- On an order's detail page, a link to the parent offer is shown only if the viewer can see that offer (same scope check).
- Soft-deleted (draft) offers are excluded everywhere. There is no trash screen.
- Client picker ("active client" defined): `is_client = true`, `status = active`, `deleted_at IS NULL`. Search by `legal_name`, `short_name`, `tax_id`. Contact picker: users linked through `company_user`, primary contact preselected.
- Product picker on lines: `products.status = active` and not soft-deleted. Services (`kind = service`) are allowed.

---

## 3. Line and pricing rules

### 3.1 Price resolution (PM scope: manual > active price agreement > qty tier > client price type > 1C base)

Run once per line when the product is added, and again when qty or company changes, **unless the line is manual**. The result is snapshotted in `unit_price` with `price_source`. Every price below is **VAT-inclusive** (§4).

1. **Manual** (`PriceSource::Manual`): staff typed a price. Any value `>= 0` is allowed, with no floor or approval (Q7). A manual line is never auto-re-priced. A "reset to automatic price" action clears manual and re-resolves. **[Inferred: the reset action]**
2. **Agreement** (`Agreement`): the company's price agreement with `status = active`, `valid_from <= today <= valid_to` (null `valid_to` = open-ended), and an item for the product where `min_qty IS NULL OR min_qty <= qty`. If several items match, take the one with the highest `min_qty`. The review default is one active agreement per company. If more than one is active anyway, use the latest `valid_from` and log a warning. **[Inferred]**
3. **Tier** (`Tier`): `product_price_tiers` for the product, `min_qty <= qty`, with `price_type_id` = the client's effective price type **or** null (applies to all types). A type-specific tier beats a null one, then the highest `min_qty` wins.
4. **Price type** (`PriceType`): `product_prices` row for (product, client's effective price type). The effective price type is `companies.price_type_id`, or else the `price_types.is_default` row.
5. **Base** (`Base`): `products.base_price`.

**Open question, flag for the user**: with strict precedence, a retail-wide tier (null price type) can produce a *higher* price for a dealer-type client than their own dealer price, because tier beats price type. Recommendation: only accept a tier when it is lower than what steps 4–5 would give. Until the user rules, implement strict precedence as specified and add a test that documents the behaviour.

### 3.2 Line editing

- `qty > 0`, max 3 decimals (schema `decimal(12,3)`). Zero or negative qty is rejected with a validation error (E5). For `unit = pcs`-type units a whole number is required. **[Inferred]**: the safe minimum is to warn when qty isn't a multiple of `products.pack_qty` or is below `min_order_qty`. Warn, don't block. **[Inferred]**
- `unit_price >= 0`. A zero price is allowed (free goods/promo) but must be manual. **[Inferred]**
- `discount_pct`: 0–100, applied to the gross line. It doesn't change `price_source`. Any staff member with edit rights may set it. There is no limit (consistent with Q7).
- Editing `unit_price` sets `price_source = manual` and shows a "manual price" marker on the line (Q7).
- Snapshots (`sku`, `name`, `unit`, `vat_rate`) are taken from the product when the line is added. Re-pricing doesn't refresh `name`/`sku`. **[Inferred]**
- The same product may appear on two lines (e.g. a different discount). Reservation math handles this (§5.2).
- `line_no` is renumbered 1..n on save.

### 3.3 Header

- `price_agreement_id` = the agreement found in step 2 for the company at the last re-price, or null. Informational only: the line `price_source` is the truth.
- Offers: `valid_until` is editable in draft and must be `>= today` to send.
- Orders: `payment_terms_days` is editable while `new` (prefilled from the company). **[Inferred]**

### 3.4 Price agreement lifecycle vs documents

Prices are snapshotted. An agreement that expires, gets cancelled or is edited later never changes existing lines. Re-resolution happens only on an explicit edit of an editable document (draft offer / new order). See E8.

---

## 4. VAT-inclusive calculation (Q2)

### 4.1 What changes

The schema and seed assume **VAT on top**: the `line_total` comment says "Net of VAT". `SampleDataSeeder::addLines()` computes `vat = line_total × rate/100` and `total = subtotal + vat`. Per Q2, **1C prices include VAT**, so on sales documents every price and `line_total` is gross.

New semantics for **sales-side documents** (offers, orders; client invoices must follow when built):

| Column | Meaning (new) |
|---|---|
| `products.base_price`, `compare_at_price`, `product_prices.price`, `product_price_tiers.price`, `price_agreement_items.price` | VAT-inclusive (gross) UZS price. **No column change**, only the comment and the convention change. |
| `*_items.unit_price` | Gross unit price. |
| `*_items.line_total` | **Gross**: `round(qty × unit_price × (1 − discount_pct/100), 2)`. |
| `*_items.vat_amount` (**new**) | VAT contained in the line: `round(line_total × vat_rate / (100 + vat_rate), 2)`. |
| header `total` | `Σ line_total`. This is what the client pays. |
| header `vat_total` | `Σ vat_amount` (sum of the rounded line VAT, **not** recomputed from the total). |
| header `subtotal` | Net: `total − vat_total`. Column name kept, meaning "net amount excluding VAT". |

**Do we need a `prices_include_vat` flag? No. I recommend against it.** The convention is fixed per document type: sales-side documents are always gross, because 1C sales prices are gross. A flag would only be needed if gross and net documents of the *same* type had to coexist. Nothing the user said implies that. It would also double every calculation path and every test.

**Purchase side (POs, supplier invoices) is not covered by Q2.** **[Inferred, needs user confirmation]**: Uzbek supplier e-invoices (ESF) state price without VAT + VAT amount + total, so the purchase side most likely stays **VAT on top** (`line_total` net, `total = subtotal + vat_total`). That makes `line_total` mean different things on sales vs purchase lines. This is acceptable if the migration comments say so explicitly. It's also the one argument for a flag. I still recommend comments over a flag. pm should ask the user: "Are supplier/purchase prices entered with or without VAT?"

### 4.2 Rounding

- Money columns are `decimal(15,2)`. Qty is `decimal(12,3)`.
- **Store 2 decimals** (tiyin precision), round half away from zero, at each **line** for `line_total` and `vat_amount`. Header values are plain sums with no further rounding. This matches 2-decimal VAT amounts on Uzbek e-invoices and 1C. **[Inferred]**: the user hasn't said whether to round to whole sums. With gross prices in whole sums and no discount, `line_total` is whole anyway, and only the VAT amount gets tiyin.
- Do the arithmetic in integer tiyin or with bcmath/`brick/math`-style decimal strings, **not floats** (`round()` on floats already appears in the seeder and factories; it must not go into the service). Don't add a dependency without approval. Integer tiyin math needs no package.
- Display: space thousands separators. Show the decimals only when non-zero (`45 406 000` vs `4 864 928,57`), with the locale decimal separator. **[Inferred]**
- Totals in the UI: show "Total (incl. VAT)", "of which VAT 12%" and "Net". If the lines have mixed rates, show one VAT row per rate. **[Inferred]**

### 4.3 Worked example (client "Dealer", VAT 12% on every line)

| # | Line | qty | unit_price (gross) | disc | line_total = qty×price×(1−d) | vat_amount = lt×12/112 |
|---|---|---|---|---|---|---|
| 1 | HP-CF259A (agreement) | 20 | 1 190 000.00 | 0% | 23 800 000.00 | 2 550 000.00 |
| 2 | EPS-B11B261401 (manual) | 2 | 10 640 000.00 | 5% | 20 216 000.00 | 2 166 000.00 |
| 3 | EPS-C13T00S14A (tier) | 10 | 139 000.00 | 0% | 1 390 000.00 | 148 928.57 (148 928.5714…) |

Header: `total` = 45 406 000.00. `vat_total` = 4 864 928.57. `subtotal` (net) = 40 541 071.43.
(Under the old VAT-on-top logic the same lines would have shown a total of 50 854 720.00, overcharging by 12%. Existing seed data therefore has wrong totals and must be regenerated.)

Line with a 0% VAT product (exempt): `vat_amount = 0`, net = gross.

---

## 5. Reservations

### 5.1 Default warehouse

No "default warehouse" concept exists (`warehouses` has no `is_default`). Minimal solution, no migration: a new setting **`stock.default_warehouse_id`** in `settings`, seeded with the TSH-01 warehouse. If it's unset and exactly one active warehouse exists, use that one. Otherwise the accept transition fails with a clear configuration error. **[Inferred]**

### 5.2 On order `new → accepted`

Inside the accept transaction, for each line in `line_no` order:
- Skip lines whose product has `kind = service` (no reservation, `is_backorder = false`).
- **Lock the `stock_balances` row** (product, default warehouse) `FOR UPDATE`, creating it with `on_hand = 0` if it's missing? **No**: the CRM never writes `stock_balances`. If the row is missing, treat `on_hand = 0` and lock the **product** row instead to serialize. **[Inferred]**
- `available = on_hand − Σ qty of active reservations (product, warehouse)`, also subtracting the qty already reserved for earlier lines **of this same order** (same product on two lines).
- Create a `stock_reservations` row: `qty` = **the full line qty** (PM scope), `status = active`, `warehouse_id` = default, `reservable` = the order item (morph alias), `created_by` = the acting user, `expires_at = null` (reservation expiry is out of scope).
- `is_backorder = (available < qty)`. **Acceptance still proceeds** (PM scope). Backorder lines are reserved for their full qty too, so "available" can go negative. That is intended: it reflects stock already promised.
- The order detail shows, per line: reserved qty, available at acceptance, and the backorder flag. The backorder→PO link is out of scope.

### 5.3 Release / consume

- `accepted → cancelled`: every `active` reservation of the order's items → `released`.
- `accepted → delivered`: every `active` reservation → `consumed`.
- Only these two transitions change reservation status. Re-reserving is out of scope, so `is_backorder` is set once at acceptance and not recalculated when stock arrives. **[Inferred, matches PM out-of-scope "re-reserve"]**

---

## 6. 1C trigger points (for later; nothing is pushed now)

PM scope puts 1C push out of scope. I'm recording the business call so the hook points exist: push an order to 1C **on `accepted`** (create the order in 1C), then on `cancelled` and `delivered` (status update). Offers are **not** pushed. They're a CRM-only commercial document. **[Inferred]**: CLAUDE.md says "orders once placed". If 1C rejects or is down, the CRM status stands and `sync_state` records the failure for retry. The business status is never rolled back because of 1C. The retry/idempotency mechanics belong to laravel-fullstack-dev/database-engineer.

---

## 7. Schema changes (minimal)

Already present, **no change needed**: `offers.created_by`, `orders.created_by`, `orders.offer_id`, `order_items.offer_item_id`, `order_items.is_backorder`, `*_items.price_source`, `orders.payment_terms_days`, `offers.valid_until`, `document_status_history.comment`/`source`, `stock_reservations.*`, `offers/orders.deleted_at` (soft deletes).

Edit the original `create_*` migrations (project convention), then `migrate:fresh --seed`:

1. **`offer_items`, `order_items`**: add `vat_amount decimal(15,2) default 0` after `line_total`. Change the `line_total` comment to "Gross (VAT-inclusive): qty × unit_price × (1 − discount_pct / 100)."
   *Why a column and not computed on the fly:* the per-line rounded VAT has to be frozen (the header `vat_total` is its sum), and invoices/1C/e-invoices print VAT per line. If pm wants an absolute minimum, it could be computed, but then `vat_total` can't be reproduced from stored data alone. I recommend the column.
2. **`offers`, `orders`**: no new columns. Change the comments: `total` = gross, `vat_total` = Σ line VAT, `subtotal` = net (total − vat_total).
3. **`orders.offer_id`**: make it **unique** (nullable unique: multiple NULLs are allowed on MySQL and SQLite). This enforces "one offer → at most one order" and backs up the lock in E1. Model: replace `Offer::orders(): HasMany` with `Offer::order(): HasOne`. Check `SampleDataSeeder` doesn't create two orders per offer.
4. **Price columns** (`products.base_price`, `compare_at_price`, `product_prices.price`, `product_price_tiers.price`, `price_agreement_items.price`): comment only, "VAT-inclusive".
5. **Settings seed**: add `stock.default_warehouse_id`.
6. **`SampleDataSeeder::addLines()`, `OfferItemFactory`, `OrderItemFactory`**: sales documents switch to gross math (`vat = lt × r/(100+r)`, `total = Σ lt`, `subtotal = total − vat_total`). Purchase documents keep VAT-on-top until the user answers the purchase-side question (§4.1). `addLines()` is shared across document types, so it needs a per-type branch.
7. **Not needed**: `prices_include_vat` flag, `accepted_at`/`delivered_at` columns (derivable from history), a warehouse `is_default` column (setting instead), a `cancel_reason` column (history `comment`).

`client_invoice_items` (out of scope screen) should get the same `vat_amount` + gross semantics when client invoicing is built. Changing it in the same migration pass is cheap and keeps the convention uniform. pm decides.

---

## 8. Edge cases

| # | Case | Handling |
|---|---|---|
| E1 | **Concurrent accept** of the same offer (two users, or user + expiry job) | Accept and expiry both `lockForUpdate` the offer row and re-check `status = sent` inside the lock. The second one sees `accepted`/`expired` and fails with "Offer was already accepted/expired by X at T" (read from the latest history row). The `orders.offer_id` unique index is the last line of defence: a duplicate insert rolls back the whole transaction. Same pattern for concurrent order accept/cancel/deliver on the order row. |
| E2 | **Deleting a draft leaves a numbering gap** (OFR-2026-000007 missing) | Accepted. Offer numbers are not fiscal documents. 1C keeps its own numbering (`external_1c_number`). Numbers are only consumed on a *committed* create, so rollbacks don't create gaps. If the user ever needs gapless offer numbers, the alternative is numbering on `sent`, which contradicts the PM scope ("numbering at creation"). Flag only. Orders are never deleted, so order numbers have no deletion gaps. |
| E3 | **Client's manager changes after a document was created** | Existing documents keep their `manager_id` (CLAUDE.md: reassignment affects future documents only). The old manager keeps seeing them. The new manager sees them only if they're the creator. Offer → order on accept copies the **offer's** manager (§1.3 step 3, inferred). Manager reassignment of documents is out of scope. |
| E4 | **Product deactivated (archived/soft-deleted) after being put on a line** | The line snapshot stays valid. Draft offer / new order: the line is kept and shown with an "archived product" warning. Sending/accepting is still allowed (the price was already quoted). Re-pricing such a line keeps the current price (the product isn't pickable, and its 1C price may be gone). Hard-deleted product (`product_id` null): the offer can still be sent/accepted (it's text), but **order acceptance is blocked** for goods lines with no product, because nothing can be reserved. Remove the line or replace the product. **[Inferred]** |
| E5 | **Zero / negative qty** | Validation error on save. `qty > 0`, max 3 decimals. Transitions re-validate as well (defence against stale data). Negative or zero lines are never a way to model returns or discounts. |
| E6 | **Price agreement expires between offer and order** | The offer's snapshotted agreement prices carry over unchanged to the order on accept (§1.3 step 4). The client accepted a valid quote. That holds even though the agreement is no longer active on the order date, as long as the **offer** is still within `valid_until`. For a *direct* order, prices resolve at line entry. If the agreement expires while the order is still `new` and someone edits a line's qty, that line re-resolves to the next rule (tier/price type/base). Untouched lines keep their price. The UI shows a notice when the header's `price_agreement_id` is no longer active. |
| E7 | **Accept when `valid_until` has passed but the expiry job hasn't run yet** | Accept checks `valid_until >= today (Tashkent)` live and refuses: "This offer expired on DD.MM.YYYY." It doesn't flip the status itself. `expired` has one writer, the job, which picks it up on its next run. The list/detail shows a computed "overdue" warning badge for `sent` offers past `valid_until`, so staff aren't confused. **[Inferred]** |
| E8 | **Product price changes in 1C after the offer was sent** | Ignored. The offer is locked and the order copies offer prices. Only editable documents re-price, and only on qty/company change. |
| E9 | **Order created from an offer is later cancelled** | The offer stays `accepted` (terminal, and history is never rewritten). It can't be re-accepted (unique `offer_id`, terminal status). Re-ordering means a new offer or a direct order. The offer detail shows the linked order with its `cancelled` badge. |
| E10 | **"Mark as delivered" consumes the reservation, but 1C doesn't know the goods left** (no 1C push yet) | Between `delivered` and the next 1C stock sync that lowers `on_hand`, the stock is no longer reserved yet still counted on hand, so "available" is overstated and the same units can be sold again. Without a 1C push, `on_hand` only drops if staff post the sale in 1C by hand. **This is a real operational risk. pm must tell the user:** until the 1C push exists, every "Mark as delivered" needs a matching manual sale/realization posted in 1C. |
| E11 | **Company becomes `blocked` or soft-deleted with open documents** | No new offers/orders. Draft offers can't be sent and sent offers can't be accepted (guard). New orders can't be accepted. Already accepted orders can still be delivered or cancelled. **[Inferred]** |
| E12 | **Same product on two lines of one order** | Reservations are computed cumulatively within the order (§5.2), so the second line's backorder flag is correct. |
| E13 | **Offer with only service lines** | Valid. Its order reserves nothing, can't be backordered, and goes straight through accept → delivered. "Delivered" for services means "performed". **[Inferred]** |
| E14 | **Very small / zero totals** | An order with total 0 (all manual zero prices) is allowed. The `qty > 0` rule still applies. **[Inferred]** |
| E15 | **Contact removed from the company after the document was created** | The document keeps `contact_user_id` (historical). The contact picker no longer offers that user. |
| E16 | **Sales-manager loses the role / user deactivated** | `manager_id` and `created_by` stay. The documents are visible to admin and operator. Reassignment is out of scope. |
| E17 | **Year rollover** | `DocumentSequence` restarts per year using the **Tashkent** date (see the §0 timezone note). An offer from 2026 accepted in 2027 gets an `ORD-2027-…` number. |
| E18 | **Editing a `new` order created from an offer** (Q5 allows it) | Allowed. Lines keep `offer_item_id`, and a changed price → `manual`. Added lines have `offer_item_id = null`. Removed lines simply disappear. The offer is unchanged, so the order may legitimately differ from the accepted quote. Show a "differs from offer" hint on the detail page if the totals differ. **[Inferred]** |

---

## 9. Decisions to put to the user (via pm)

1. Order created from an offer: copy the **offer's** `manager_id` and `created_by` (recommended), or re-read the client's current manager?
2. Purchase-side prices (POs, supplier invoices): VAT on top (recommended assumption) or VAT-inclusive like sales?
3. Rounding: keep tiyin (2 decimals, recommended) or round everything to whole sum?
4. Tier vs client price type: strict precedence (tier always wins) or "tier only if cheaper" (recommended)?
5. Reject reason: required or optional (spec default: optional)?
6. App timezone → Asia/Tashkent (recommended) vs explicit timezone in date logic.
7. Awareness, not a choice: until the 1C push exists, every "Mark as delivered" must be mirrored by a manual sale in 1C (E10).

---

## 2026-10-18 — Public offer link & customer accept

Author: crm-workflow-expert. Status: spec addendum for implementation. No code was written. §0–§9 above stay as they are. This section only adds to them.
Inputs: user decisions 2026-10-18 (relayed by pm), CLAUDE.md, `OfferWorkflow`, `OrderWorkflow`, `StatusRecorder`, `StatusChangeSource`, `DocumentHistoryEvent`, `Offer`, `BotApi`, migrations `create_offers_table`, `create_document_status_history_table`, `create_settings_table`, `create_users_table`, `.env` (`QUEUE_CONNECTION=database`, `SESSION_LIFETIME=5256000`), `config/app.php` (timezone already `Asia/Tashkent`).

Rules that come from the user's 2026-10-18 decisions are unmarked. **[Inferred]** marks my own calls.

### A1. New transition: `sent → accepted` via customer link

Add a row to the §1.1 table:

| From → To | Who | Guards / validation | Side effects |
|---|---|---|---|
| `sent` → `accepted` (customer link) | Anyone holding the offer's `public_token`, no login. **Not** a signed-in staff session (see A4.9). | Token resolves to an offer (not soft-deleted). Lock the offer row and re-check inside the lock: `status = sent`, not archived, `valid_until >= today` (Tashkent), no order exists (`Order::withTrashed()`), company is an active client. Customer name and phone pass validation (below). CSRF token is valid. | Same transaction as the staff accept: offer → `accepted` + history row, then `OrderWorkflow::createFromOffer()` creates exactly one `new` order. Nothing is reserved; stock is reserved only when staff accept the order (§5.2). After commit: a queued Telegram notification to the manager (A3). Then a one-time success screen. |

**Implementation shape (for laravel-fullstack-dev):** don't duplicate the guard logic. Run the staff accept and the link accept through one private method that takes an "acceptor" value. For example:
- `accept(Offer, User $actor)` stays as it is for the CRM.
- `acceptByCustomer(Offer, CustomerAcceptance $acceptance)`. `CustomerAcceptance` is a small readonly value object holding `name`, `phone`, `ip` and `userAgent`.
- Both call `performAccept(Offer, ?User, StatusChangeSource, ?array $meta)`.

**`StatusRecorder` has to change:** it currently derives `source` from `$user === null ? System : User`. That would log a customer accept as `system`, which is wrong. Add an optional explicit `?StatusChangeSource $source = null` parameter and an optional `?array $meta = null` parameter to `record()` and `event()`. Keep the current derivation as the default so existing callers don't change.

**Name / phone validation** (the confirmation step, before the POST commits anything):
- `customer_name`: required. Trim it and collapse internal whitespace. 2–100 characters. Must contain at least one letter (`\p{L}`). Strip control characters. Any script is allowed (Latin, Cyrillic, Uzbek `oʻ`/`gʻ`). **[Inferred: limits]**
- `customer_phone`: required. Normalise to digits only, the same storage convention as `users.phone`. If the input has 9 digits, prefix `998`. Accept `998` + 9 digits. Also accept another international number of 10–15 digits when it was typed with a leading `+` (some clients are foreign). Reject everything else. The input mask defaults to `+998`. **[Inferred: format]**
- The confirmation screen repeats the offer number, the client company name and the **total incl. VAT**, and the button reads "Accept offer OFR-…". Name and phone are **not** checked against the offer's contact. Anyone with the link may accept (user decision). They are evidence, not authentication.
- Validation errors re-render the confirmation step with the input kept. A validation failure writes nothing to the DB.

**History rows written on a customer accept:**

| Document | from → to | `user_id` | `source` | `comment` | `meta` (new JSON column, A2.5) |
|---|---|---|---|---|---|
| Offer | `sent → accepted` | null | `customer_link` | null | `{"customer_name": "…", "customer_phone": "998901234567", "ip": "…", "user_agent": "…(max 255)"}` |
| Order | `null → new` | null | `customer_link` | offer number (existing `createFromOffer` convention) | the same `customer_name` / `customer_phone`, so the order timeline shows who accepted. No IP or user agent here. **[Inferred]** |

- Use structured `meta`, not translated text in `comment`. The CRM timeline renders it per viewer language, e.g. "Accepted by the client via link: <name>, +998 90 123 45 67".
- Storing `ip`/`user_agent` is **[Inferred]**. It's useful evidence in a dispute ("we never accepted that"), but it is personal data (see Q3).
- `StatusChangeSource` gets a new case: `CustomerLink = 'customer_link'` (13 characters, fits `string(16)`). Don't reuse `Storefront`, which means a signed-in storefront buyer.

**`OrderWorkflow::createFromOffer()` with a null actor:** change the signature to `createFromOffer(Offer $offer, ?User $actor, StatusChangeSource $source = StatusChangeSource::User, ?array $meta = null)`. Nothing else in the method depends on the actor: `manager_id` and `created_by` already come from the offer, which matches the user decision that the order keeps the offer's `manager_id`/`created_by`. The actor and source only feed the order's history row. The `transactionLevel() === 0` guard stays. A null `created_by` on the offer (its creator's user row was deleted, nullOnDelete) simply carries over as null.

**Idempotency / concurrency:**
1. **Double submit, same browser:** the button disables itself on click (client side). On the server, the second POST waits on the row lock, then sees `accepted`. Response: if this session's flash/session key `offer_accepted.<token-hash>` is set, show the success screen again. Otherwise show the closed notice (A1.4). Either way it's a 200 page, never an error page, and it never creates a second order. **[Inferred]**
2. **Link accept vs CRM accept at the same time:** both go through `performAccept` with `lockForUpdate`. The first to take the lock wins.
   - If the customer loses, they get the closed notice ("This offer was accepted on DD.MM.YYYY"). It doesn't say who accepted it.
   - If staff lose, they get the existing `wrong_status` error. Recommended improvement **[Inferred]**: read the latest history row and say "Accepted by the client via link at HH:MM".
   - The unique `orders.offer_id` index stays as the last line of defence. A duplicate insert rolls back the whole transaction, and the public controller turns that into the closed notice.
3. **Link accept vs nightly `offers:expire`:** already serialised by the same lock. A link accept at 00:04 on the last valid day succeeds. After 00:00 the `valid_until >= today` check fails even if the job hasn't run yet.
4. **Offer becomes overdue (or rejected/accepted by staff, or the company is blocked) between viewing and clicking:** the POST re-checks everything inside the lock. On a guard failure, render the **closed notice**: the offer number, "This offer is no longer available online", the relevant date (valid until / accepted on / rejected on) and the manager's name + phone. No prices, no lines.
   - The accept **does not flip** the status to `expired`. That stays the job's job (E7).
   - The customer never sees the staff-facing `TransitionNotAllowed` message (it's a `crm.*` string). The public controller maps the failure reason to one of three public notices: *accepted*, *closed* (rejected / expired / overdue / company inactive) or *success*. **[Inferred]**

**What the link shows, by state** (decided by the user, restated so the controller has one table):

| Offer state | `GET /offer/{token}` | PDF | Accept |
|---|---|---|---|
| draft (any, incl. archived), soft-deleted, token unknown/malformed | generic 404, identical body | 404 | 404 |
| `sent`, `valid_until >= today`, company active | full offer | yes | yes |
| `sent` but overdue, or company inactive | closed notice (valid-until date + manager contact) | 404 **[Inferred]** | refused → closed notice |
| `accepted` | "Accepted on DD.MM.YYYY" notice + manager contact. A one-time success screen right after the customer's own accept. | 404 **[Inferred]** | → notice |
| `rejected` / `expired` | closed notice with the date + manager contact | 404 **[Inferred]** | → notice |

Once an offer is accepted, the customer can no longer download its PDF from the link. The notice tells them to ask the manager for a copy. **[Inferred]**: this follows from "after accepted the link shows only a short notice, no prices/lines". The CRM can still produce the PDF for any status.

**Fields shown to the customer** (page and PDF, one shared Blade partial so they can't drift apart):
- Shown: number, date (from the `sent` history row's timestamp, not `created_at`, **[Inferred]**), valid until, client company (legal name + STIR), contact name, lines (name, SKU, qty, unit, unit price, discount %, line total), "Total (incl. VAT)", "of which VAT 12%" (one row per rate), the template content (snapshot, A2.3), seller details from Settings, manager name + phone.
- **Never shown:** `price_source` / manual markers, price agreement, history, `created_by`, ULID, any `/crm` URL, stock / backorder / availability, `notes`, `sync_state` / 1C ids.

### A2. Schema changes (edit the original `create_*` migrations, then `migrate:fresh --seed`)

1. **`offers`**:
   - `public_token string(64) nullable unique`. Generated with `Str::random(48)` (CSPRNG, base62, about 285 bits) **inside `send()`'s transaction**. Never regenerated, never cleared. Null for drafts.
     - Stored in plaintext, because "Copy customer link" has to be able to read it back at any time. A hash would stop that. **[Inferred]**
     - The route constraint `[A-Za-z0-9]{48}` rejects malformed tokens before any DB query.
   - `language string(5) not null default 'uz'`. Values come from `config('crm.locales')`. Set on create, editable while draft, locked on send like every other header field. The default on create is the contact's `users.locale`, else the app default. **[Inferred: default]**
   - `offer_template_id foreignId nullable constrained('offer_templates') nullOnDelete`. Editable while draft. If it's null at send time, use the template flagged `is_default`. If there's no template at all, send with no template text. **[Inferred]**
   - `template_snapshot json nullable`, filled on send (A2.3).
2. **`offer_templates`** (new; auto-increment id, it's not a business document):
   - `id`
   - `name string(120)`, internal only, never shown to the customer
   - `intro json nullable`, `terms json nullable`, `footer json nullable`. Each is keyed by locale, e.g. `{"uz": "...", "ru": "...", "en": "..."}`. Plain text with line breaks, **no HTML**: no XSS in the page or PDF, rendered with `e()` + `nl2br`. **[Inferred]**
   - `is_default bool default false` (at most one, enforced in code)
   - `is_active bool default true` (inactive templates are hidden from the picker)
   - `sort_order unsignedSmallInteger default 0`
   - `created_by` / `updated_by` FK users nullOnDelete
   - `timestamps`, `softDeletes`
   - Ships with a model, a factory and a seeder that adds 2 templates (standard, "dealer/tender") with uz/ru/en texts.
   - Permission: managing templates is a Settings task, so `settings.manage` (admin) for now. **[Inferred]**
3. **Snapshot, not live** **[Inferred, see Q1]**. On `draft → sent`, copy into `offers.template_snapshot` the resolved template's `{template_id, name, intro, terms, footer}` for **`offers.language` only**, plus the seller details from Settings (A2.4). The public page and every PDF of a sent / accepted / rejected / expired offer render from the snapshot. Drafts render live (template + Settings) under the DRAFT watermark.
   - Why: a sent offer is locked (Q6). The customer must see the same terms on day 13 that they saw on day 1, and editing or deleting a template mustn't silently rewrite quotes already out.
   - **Manager name/phone stay live** (current `offers.manager_id`), so the customer always reaches whoever owns the deal now.
   - Client company name, STIR and contact are also live. The offer doesn't snapshot them, and that's acceptable for a quote. **[Inferred]**
4. **Settings keys** (one legal entity; `settings.value` is JSON). All are editable on the Settings screen by `settings.manage`. Seed them with realistic sample values:
   - `company.legal_name`, `company.tax_id` (STIR, 9 digits), `company.vat_reg_code` (VAT payer code, nullable), `company.address`, `company.phone`, `company.email`, `company.website` (nullable), `company.bank_name`, `company.bank_account` (20 digits), `company.bank_mfo` (5 digits), `company.oked` (nullable), `company.director_name`, `company.logo_path` (nullable, `storage/app/public`).
   - `offers.public_links_enabled` (bool, default true): a kill switch. When false, every `/offer/*` route returns the generic 404. This is not a revoke feature, just a global emergency stop. **[Inferred]**, cheap and useful if a leak is suspected.
   - Not a setting: rate limits and the token length live in code/config.
5. **`document_status_history`**: add `meta json nullable` after `comment`. It holds the customer's name/phone (+ ip / user agent on the offer row). It's generic, so later sources (1C, bot) can use it too. No dedicated `customer_name`/`customer_phone` columns: this table is shared by every document type, and only this one flow needs them. **[Inferred]**
6. **Enum**: `StatusChangeSource::CustomerLink = 'customer_link'`. `DocumentHistoryEvent`: no change.
7. **Seeder**: every non-draft sample offer gets a `public_token`, a `language` and a `template_snapshot`, so the demo links work. A few sample `accepted` offers should carry a `customer_link` history row with `meta`.
8. **Not needed**: `accepted_at`, `accepted_by_name` / `accepted_by_phone` columns on offers (all in history), a token-revocation column (revoke is out of scope), a view-tracking table (not requested).

### A3. Manager notification

- **Trigger point:** inside `performAccept`, only when `source = customer_link`, dispatch `NotifyManagerOfOfferAccepted` (queued job) with `->afterCommit()`. It is never dispatched for a rolled-back accept, and never for staff accepts: staff did it themselves. **[Inferred]**
- **Queue:** `QUEUE_CONNECTION=database`, so a worker has to run on the server (deploy note, alongside the scheduler cron).
- **Payload:** offer id + order id only, never the public token.
- **Recipient:** the offer's **current** `manager_id`, read when the job runs. If that user has no `telegram_chat_id`, fall back to the offer's `created_by` if it's a different user with Telegram linked. Otherwise nobody: the CRM history row is the record. **[Inferred]**
- **Content, in the recipient's `preferredLocale()`** (`__('telegram.offer_accepted', [...], $locale)`, new key in `lang/{uz,ru,en}/telegram.php`): offer number, company short name, total incl. VAT, customer-typed name + phone, created order number, and an absolute **CRM** order URL (fine to send: it goes to staff and still needs login).
  - `BotApi` sends with `parse_mode = HTML`, so **escape every customer-typed value with `e()`**. Otherwise a name like `<a href=…>` turns into markup in the manager's chat.
- **Failure handling:** `tries = 3`, `backoff = [60, 300, 900]`.
  - Telegram 403 (bot blocked) or 400 "chat not found": don't retry. Log a warning with the user id, not the payload.
  - Final failure: `Log::warning` only.
  - A notification failure never touches the offer or the order. The acceptance is already committed and visible in the CRM.
  - No retry UI and no `integration_logs` entry: that table is for 1C. **[Inferred]**
  - In local without a token, `BotApi` dry-run-logs the message. That's acceptable there.
- Not in scope: email notification, notifying operators / admins. **[Inferred]**: the user only asked for the manager.

### A4. Security checklist

1. **Token entropy and format:** 48 base62 characters from `Str::random()`. The route regex rejects anything else before touching the DB.
2. **No existence leak:** an unknown token, a malformed token, a draft, an archived draft, a soft-deleted offer and a disabled kill switch all return **the same 404 view and status**, with no different headers.
3. **Rate limits** (named limiters, keyed by IP; configure `TrustProxies` so the IP is the real client's):
   - `GET /offer/{token}`: 30/min per IP.
   - `GET /offer/{token}/pdf`: 10/min per IP (dompdf is CPU-heavy).
   - `POST /offer/{token}/accept`: 5 per 10 min per IP **and** 5 per 10 min per token.
   - **404s:** after 20 not-found responses in an hour from one IP, return 429 for every `/offer/*` request from that IP for the rest of the hour (anti-enumeration).
   - Numbers are **[Inferred]**.
4. **Response headers** on every `/offer/*` response (page, notices, PDF, 404):
   - `X-Robots-Tag: noindex, nofollow, noarchive` (plus `<meta name="robots">` in the page)
   - `Referrer-Policy: no-referrer` (plus the `<meta>`)
   - `Cache-Control: no-store, private`
   - `X-Frame-Options: DENY` / CSP `frame-ancestors 'none'`
   - Add `Disallow: /offer/` to `robots.txt`.
5. **No third-party resources** on the public page or in the PDF: no CDN fonts, no analytics, no external images. Use the self-hosted Vite build and a logo from local storage. Links on the page (manager phone `tel:`, email `mailto:`) don't leak a referrer.
6. **Token never in logs or stored text:**
   - Don't put it in history `comment`/`meta`, the Telegram message, `integration_logs` or exception context. Scrub the request URL in any error reporter.
   - The **web server access log will contain the path**. Restrict access to and retention of those logs, or mask `/offer/*` in the log format (a deploy note for pm).
   - The CRM shows the link only behind the "Copy customer link" button, not in page HTML that could end up in screenshots or logs. **[Inferred]**
7. **No internal ids in the public HTML:** build the public page as a **plain controller + Blade form**, not a Livewire component with an `Offer` property. Livewire's snapshot would serialise the model class and ULID into the page. If Livewire is used anyway, only the token goes in a `#[Locked]` property, and nothing model-bound. The PDF's file name is the offer number (`OFR-2026-000123.pdf`). PDF metadata gets no author/creator user name.
8. **CSRF** on the POST (web middleware). The confirmation step is a server-rendered form.
9. **Signed-in staff opening the link** ("Open as customer"): show a banner "You are viewing this as the client" and **hide the Accept button**. Staff accept in the CRM, so they don't create a `customer_link` row by mistake. **[Inferred]**
10. **Two PDF endpoints, two kinds of access:**
    - CRM: `GET /crm/offers/{offer}/pdf` and the print view. Needs auth + `crm.access` + `offers.view` + the `OfferPolicy` visibility scope (out of scope → 404). Available in every status. Drafts carry a DRAFT watermark.
    - **Rejected / expired** CRM PDFs also carry a status watermark, so a stale quote can't be forwarded as if it were valid. **[Inferred]**
    - Public: `GET /offer/{token}/pdf`. Token only, `sent`-and-valid only.
    - Both render the same customer-facing partial, so the CRM PDF never shows notes or price sources either. **[Inferred]**: the CRM PDF is what managers send to clients.
11. **Customer-typed input** (name/phone) is escaped everywhere it's rendered: the CRM timeline, Telegram HTML and any future PDF of the order.
12. **Sessions [Inferred, flag to pm]:** the web middleware gives every anonymous visitor a DB session row, and `SESSION_LIFETIME` is about 10 years, so GC never removes them. Recommendation: on `/offer/*`, use a short session lifetime (for example, override `session.lifetime` to 120 min in a route middleware that runs before `StartSession`). The session only needs to cover CSRF and the one-time success flash.
13. **PDF engine:** `barryvdh/laravel-dompdf` (approved). Use DejaVu Sans (bundled) or another embedded Unicode font, otherwise Cyrillic and Uzbek `oʻ`/`gʻ` (U+02BB) render as `?`. Set `isRemoteEnabled = false`.

### A5. Edge cases

| # | Case | Handling |
|---|---|---|
| L1 | **Offer reassigned to another manager after sending** (`manager_id` changed, or the client's manager changed) | The page and PDF show the **current** `offers.manager_id` name/phone (live). The notification goes to the current manager. The order copies the offer's current `manager_id` at accept time. Manager phone: `users.phone`. If null, use `company.phone` from Settings. **[Inferred]**, see Q4. |
| L2 | **Contact deleted** (`contact_user_id` → null via nullOnDelete) or unlinked from the company | The page omits the contact line and shows the company only. Unlinking doesn't change the offer (E15). The customer accept doesn't need a contact: the typed name/phone are recorded independently. |
| L3 | **Template edited after sending** | Has no effect: the sent offer renders from `template_snapshot`. Drafts pick up the edit. |
| L4 | **Template deleted (soft) or deactivated** | Sent offers are unaffected (snapshot). Drafts that point at it: the FK is nullOnDelete, but soft delete keeps the row, so the draft editor shows "template no longer available, choose another". `send()` refuses a draft whose template is soft-deleted/inactive. **[Inferred]** |
| L5 | **Template has no text for the offer's language** | `send()` refuses: "Template X has no Russian text. Add it or choose another template/language." Fixed UI labels (column headings, "of which VAT") come from `lang/*` and are always complete. No silent fallback to `uz` in a document a client reads. **[Inferred]**, see Q2. Partial translation (intro present, terms missing) is treated the same, per non-empty field of the template. |
| L6 | **Company blocked / soft-deleted after sending** | The link shows the closed notice (manager contact; the word "blocked" is never shown) and accept is refused (existing `ensureClientActive`). If the company is reactivated while the offer is still valid, the link works again: it's computed live. |
| L7 | **Re-sending an offer** | Not possible. `sent` is locked, there's no `sent → draft`, and `send()` locks on `status = draft`. The token is created once on the only `draft → sent`. "Send again" in the business sense means copying the existing link again. |
| L8 | **Token leaked to a third party** | Anyone with the link can view and accept it (user decision). Per-offer revoke is out of scope. Mitigations: the validity window, rate limits, noindex/no-referrer, the global kill switch (A2.4) and a structured accept record (name/phone/IP) for disputes. Staff can still **reject** a wrongly accepted offer's order by cancelling the order (`new → cancelled`, reason required). The offer stays `accepted` (E9). |
| L9 | **Customer accepts, then wants to undo** | There's no customer-side undo. The manager cancels the `new` order in the CRM with a reason. The offer stays `accepted`. |
| L10 | **Customer opens the link after midnight on `valid_until + 1`, before the 00:05 job** | Overdue is computed live, so they see the closed notice. Same result as after the job. |
| L11 | **Offer in `language = ru`, customer's browser is uz** | The document language is the offer's language, always. No language switch on the public page. **[Inferred]**: the manager chose the document language deliberately. |
| L12 | **Price agreement / 1C price / product changed after sending** | Not shown, not re-priced (E6/E8). The page renders the frozen lines. |
| L13 | **Product archived/deleted after sending** | The line renders from its snapshot (`sku`/`name`). Accept is allowed. The order can't be *staff-accepted* while a goods line has no product (E4). The manager sees that in the CRM. |
| L14 | **Customer double-clicks Accept / opens two tabs** | See A1 idempotency. One order, and the second tab gets the accepted notice. |
| L15 | **Manager's Telegram is unlinked between accept and job run** | The job re-reads the recipient when it runs, falls back (A3), or skips. The CRM history is the record either way. |

### A6. CRM-side actions (summary for the Show page)

| Action | Statuses | Permission |
|---|---|---|
| Print (browser print view of the customer partial) | all | `offers.view` + scope |
| Save as PDF | all. Draft → DRAFT watermark. Rejected/expired → status watermark **[Inferred]** | `offers.view` + scope |
| Copy customer link | `sent` only **[Inferred]**. The link exists afterwards, but only shows notices. | `offers.view` + scope |
| Open as customer | `sent` only | `offers.view` + scope |
| Template + language pickers | draft (create/edit form) | `offers.manage` + scope |

### A7. Questions for the user (via pm)

1. **Snapshot vs live:** freeze the template text and our company details on the offer when it's sent (recommended: the client always sees what they were sent), or always show the current template/details? The manager contact stays live either way.
2. **Missing translation:** block sending when the chosen template has no text in the offer's language (recommended), or fall back to Uzbek for the missing parts?
3. **Acceptance evidence:** besides the typed name + phone, also store the IP address and browser of whoever clicked Accept (recommended for disputes; it's personal data)?
4. **Manager phone shown to clients:** use the manager's own mobile (the Telegram-verified `users.phone`, often personal), or add a separate work phone field on users (with fallback to the company phone)? A separate field means one more column on `users`.
