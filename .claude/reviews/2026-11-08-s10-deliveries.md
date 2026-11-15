# S10 Deliveries + S10b free-text lines: business review

Date 2026-11-08. Reviewer: business-analyst. Inputs: the S10 decisions (user, 2026-11-08), CLAUDE.md, `.claude/reviews/2026-10-15-supply-chain-review.md` (§2 tables, Decision 8), and the code as it is today.

Labels: **[Decision]** means the user has to choose. **[Default]** is my recommendation, which stands unless pm or the user changes it. **[User]** means the user already decided it on 2026-11-08 and I'm only restating it.

---

## 1. Current state (built vs planned)

| Piece | State | Where |
|---|---|---|
| `deliveries` table | Schema only: ULID, number, status, company/manager/created_by, `order_id` required, `warehouse_id`, `assigned_user_id`, `address_id`, `method`, `planned_at`, `delivered_at`, `tracking_no`, notes, 1C id/number, `sync_state` | `database/migrations/2026_10_15_172430_create_deliveries_table.php` |
| `delivery_items` | `order_item_id`, `qty`, `qty_accepted` (nullable), unique (delivery, order_item) | `..._172431_create_delivery_items_table.php` |
| Enums | `DeliveryStatus`, `DeliveryMethod` (courier/pickup/carrier) | `app/Enums/` |
| Order accept | Takes **one** full-qty reservation per goods line in the default warehouse. Short lines are only flagged `is_backorder`. **Refuses lines with no product** (`line_without_product`). | `app/Services/Documents/OrderWorkflow.php:263-334` |
| Order deliver | `deliver()` moves **all** reservations to `consumed` and sets the order to `delivered` + `sync_state` pending. S10 removes this. | `OrderWorkflow.php:380-394` |
| Order cancel | Refused while a non-cancelled delivery or invoice exists | `app/Models/Order.php:110-121` |
| Orders → 1C | Pushes `accepted` **and `delivered`** | `app/Services/OneC/Handlers/OrdersPusher.php:18-26` |
| Deliveries → 1C | No sync type, no pusher | `app/Enums/OneCSyncType.php` (no delivery case) |
| Permissions | operator `deliveries.view/.manage`; delivery role `deliveries.view/.update-status`; sales-manager none | `database/seeders/RolePermissionSeeder.php:125,149` |
| Attachments | Generic polymorphic table; `kind` is a free string | `..._172447_create_attachments_table.php` |
| Free lines | `offer_items/order_items.product_id` is nullable with a name/unit/price snapshot. But `SalesLineBuilder` refuses a **new** line without a product, and a null product currently means "deleted" (`Product::unavailableReason()`). | `app/Services/Documents/SalesLineBuilder.php:60`, `app/Models/Product.php:139` |

The S10 decisions agree with the 2026-10-15 review: `partial` = the client accepted fewer than were shipped; "delivered" on the order is a derived flag plus an automatic status change; there is no `in_transit` status; the over-delivery guard sits in the service layer. Decision 2 also settles the old open point "is operator's `deliveries.manage` confirmed": it is now confirmed. qa should remove it from CLAUDE.md Open Decisions.

---

## 2. Quantities per order line (definitions)

These are the numbers every screen and every guard uses. All of them are derived from `delivery_items` and nothing new is stored per line. The one exception is the order-level cache in §6.

| Term | Formula |
|---|---|
| ordered | `order_items.qty` |
| in transit (on open deliveries) | Σ `delivery_items.qty` on **pending** deliveries |
| accepted | Σ `qty_accepted` on **delivered + partial** deliveries |
| refused | Σ (`qty` − `qty_accepted`) on delivered + partial deliveries (shown for information only) |
| **left to ship** | ordered − in transit − accepted |

- **Over-delivery guard [Default]:** a new delivery line must satisfy qty ≤ left to ship, and qty > 0. Refused units come back into "left to ship" automatically **[User]**. So re-shipping a refused unit is just a new delivery, with no loop limit. **[Default]** Also show a "shipped N times" hint on a line once it has been refused twice.
- **Accepted qty guard [Default]:** 0 ≤ accepted ≤ shipped for each line. A courier can never record more than was shipped. Decimals are allowed only when the order line's qty has decimals (units like kg or m).
- **Which lines can be shipped [Decision D1]:** service lines (`ProductKind::Service`, SaaS `unit = month`) have nothing physical to ship. If they count in "every line accepted = ordered", **an order with any service line can never auto-complete.** See D1.

---

## 3. Status transitions and who may trigger them

### Delivery (`pending`, `partial`, `delivered`, `cancelled`)

| From → to | Trigger | Who | Guard |
|---|---|---|---|
| (none) → pending | Create from an order | admin, operator (`deliveries.manage`) | Order `accepted`; ≥1 line; every qty ≤ left to ship; company not archived. **[Decision D6]** Is a blocked company allowed? |
| pending → pending (event `assigned`) | Assign or change courier | admin, operator | Courier must hold the `delivery` role; required for method `courier` **[User]** |
| pending → pending (event `field_changed`) | Change address, planned date, tracking no., carrier, lines | admin, operator | Pending only; lines re-checked against left to ship |
| pending → delivered | Mark as delivered, all accepted = shipped | courier (assigned only) for `courier`; admin/operator for pickup/carrier **[User]**. **[Default]** admin/operator may also confirm a courier delivery (e.g. the courier's phone died), logged as "confirmed on behalf of". | Pending; accepted entered per line |
| pending → partial | Same command, some accepted < shipped | same | Reason required **[User]**. **[Default]** reason code (damaged / wrong item / client refused / other) + comment. |
| pending → cancelled | Cancel | admin, operator | Pending only, reason required; reservations stay **[User]** |
| delivered/partial → anything | none | nobody | Final. Returns are a future feature **[User]**. |

- **Fully refused delivery** (accepted = 0 on every line): **[Decision D3]**.
- Double tap or two tabs: the transition re-reads the delivery under lock and refuses anything that isn't pending, with the message "Already marked delivered by X at …". Nothing happens twice.

### Order (still the 4 statuses)

| From → to | Trigger | Who |
|---|---|---|
| accepted → delivered (automatic) | The last delivery to finish brings accepted = ordered on every shippable line | system, inside the courier's or operator's transaction. History source = system, meta = delivery number. |
| accepted → delivered (shortfall) | "Close as delivered with shortfall" | admin, operator. Reason required. **[Default]** Refused while any delivery is pending, and refused when nothing was ever accepted (D3). Releases the remaining active reservations. |
| accepted → cancelled | Cancel | as today, only when every delivery is cancelled **[User]** (already enforced in `cancelBlockedReason()`) |

- **Segregation of duties.** A delivery is not a money document, but marking it delivered consumes stock and posts a sale in 1C. With pickup, one operator can create the delivery, hand the goods over and confirm it, with no second person involved. **[Decision D2]**.

---

## 4. Locking and concurrency

**[Default]** Every delivery command takes its locks in one fixed order, the same order `accept()` uses: **order row → delivery row(s) → product rows (by id ascending)**. This covers create, edit lines, cancel, mark delivered and close with shortfall.

| Race | Result with this order |
|---|---|
| Two creates on the same order | Serialised on the order row; the second sees the reduced left to ship |
| Two couriers finishing two deliveries of one order at once | Serialised on the order row; the second one computes the totals and does the auto-transition exactly once. **Never compute "all done" outside the order lock.** |
| Mark delivered vs close with shortfall | Serialised; close re-checks "no pending deliveries" under the lock |
| Mark delivered vs another order's accept on the same product | Both lock the product rows, so stock hints stay consistent |
| Create delivery vs order cancel | Cancel already locks the order row, so the two never interleave |

The guard must live in the service (`DeliveryWorkflow`), not only in the Livewire form. A test should fire two transitions in a row against a stale model and expect the second to be refused.

---

## 5. Reservations and stock

- Today each goods line has one reservation for its full qty. When accepted < ordered the reservation must be **split [Default]**: `consumed` for the accepted qty (a new row, or the existing row reduced), and the rest stays `active` for the next shipment. Refused units therefore stay reserved for this order **[User]**.
- Close with shortfall: the remaining `active` rows on the order's lines become `released`.
- Cancelling a pending delivery: reservations are untouched **[User]**.
- **Backorder lines shipped anyway [User: soft warning].** **[Default]** For "only N in stock", N = 1C on hand − active reservations of **other** documents. This line's own reservation counts as available to it.
  - Risk: if 1C forbids negative stock, the delivery push fails and stays in the 24 h flag. The CRM can't prevent this, so the warning text should say that 1C may refuse.
- **Warehouse [Default]:** a delivery uses the warehouse its reservations are in (`stock.default_warehouse_id`). It is not editable in S10, because multi-warehouse picking would need reservations to move.
- The 1C stock sync brings back the new on hand only after 1C posts the sale. Between the consume and that sync, "available" is understated for a while, because the reservation is gone but on hand has not dropped yet. This is acceptable but should be documented. **[Default]** Accept it, and don't build a "pending in 1C" correction.

---

## 6. Order flags in lists and search

| Flag | Meaning |
|---|---|
| Partly delivered | accepted, ≥1 accepted unit, not complete |
| Refused units | ≥1 partial delivery and refused units still left to ship |
| In delivery | ≥1 pending delivery |
| Delivered with shortfall | delivered via the shortfall close |
| 1C delivery problem | a delivery push flagged after 24 h, or waiting for the order in 1C |

- **[Decision D5]** Should these be derived on the fly or cached on `orders`? Chips and filters need an indexed column once there are thousands of orders.
- Search: the order list search (from 3 characters) should also match **delivery numbers** and tracking numbers. **[Default]** Yes for the deliveries list, and the order list matches delivery numbers too. Top-bar search gets a Deliveries group only for users with `deliveries.view`, using the same scope (couriers have no search box today, which is correct).
- Existing "Backorder" chip: a backorder line that is fully accepted should no longer count. **[Default]** The chip means "backorder and left to ship > 0".

---

## 7. Couriers and the price ban

- The ban has to hold at **every** surface, not just the visible page:

  | Surface | Requirement |
  |---|---|
  | Livewire public properties and snapshot (HTML source) | no prices |
  | Delivery note PDF | no prices (fine per decision 8) |
  | Order page, order PDF and offer link | no access (courier has no `orders.view`; keep it that way) |
  | Telegram notices to the courier | no totals |
  | Top-bar search | none |

  qa should check the page source, not only what is rendered.
- The delivery note is printed with no prices. **[Default]** It includes our Company details, client, address, contact phone, contract line, lines (SKU, name, unit, shipped, an empty Accepted column) and two signature blocks (handed over / received, with name, signature and date). It matches decision 8.
- **1C payload vs the price ban.** The ban is about what the courier sees. The 1C sale still needs money values. **[Decision D7]**.
- Courier scope: assigned deliveries only. Every route (page, PDF, photo upload, mark delivered) returns 404 for an unassigned delivery, matching the 404-out-of-scope rule. When a courier is reassigned, the previous courier loses access at once.
- **[Default]** A courier sees pending deliveries plus their own delivered ones from the last 7 days. Older history is hidden, so phones don't keep client addresses forever.

---

## 8. Pickup and carrier (no courier)

| Point | Recommendation |
|---|---|
| Pickup address | Company details address, printed on the note **[User]** |
| Carrier company | **Schema gap.** `deliveries` has no `carrier_company_id`. **[Default]** Add it (a company with `is_transport`), required for method carrier. Tracking no. stays optional. |
| Who marks delivered | admin/operator **[User]**. For carrier, the confirm dialog asks for the date the client confirmed (`delivered_at`): it can be in the past (not before the delivery was created), never in the future. 1C gets that date. |
| Proof | The signed-note photo is optional **[User]**. See D2 for when it should become required. |
| Courier field | Optional for pickup/carrier **[User]**. **[Default]** It's hidden for carrier, and for pickup it means "who handed it over". |

---

## 9. 1C

- New sync type **Deliveries (CRM → 1C)**, one sale per delivered/partial delivery. Payload: order 1C id, contract, warehouse, `delivered_at` date, accepted qty per line (lines with accepted 0 are left out). Idempotency key `delivery:{id}:v1`; a delivery is final, so there is only ever one version. Retries and the 24 h flag work offer-style **[User]**. CLAUDE.md "14 data types" becomes 15.
- **Conflict with the current code:** `OrdersPusher` pushes the `delivered` status. Decision 11 says orders are pushed on accept only. **[Default]** Remove `delivered` from the pushable and updatable statuses. Neither the automatic delivered transition nor the shortfall close marks the order "Waiting for 1C". The shortfall close shows a "close the rest of the order in 1C by hand" reminder, built the same way as `needsManualOneCCancel()`.
- Delivery while the order has no 1C id: it shows "Waiting for the order in 1C" and is pushed after the order's push succeeds (same chaining as `OfferSync::companyReady()`). No 24 h flag while waiting, consistent with S4.
- The CLAUDE.md warning "each delivery needs a manual sale in 1C" stays true until 1C's HTTP service exists. Keep it on the delivery page, not the order page.

---

## 10. Status history events

Each row below is one `document_status_history` row. When there is an event, from = to.

| Document | Rows |
|---|---|
| Delivery | created (→ pending, meta: method, lines, qty); `assigned` (meta: old/new courier); `field_changed` (address / date / carrier / tracking / lines); pending → delivered/partial (meta: per line shipped/accepted, reason code, photo yes/no, "on behalf of"); pending → cancelled (comment = reason); new event `linked_1c` (exists) |
| Order | **[Default]** new events `delivery_created`, `delivery_completed` (meta: delivery no., partial yes/no), `delivery_cancelled`, so the order timeline tells the story; auto accepted → delivered (source system, meta: last delivery no.); shortfall close accepted → delivered (comment = reason, meta `{shortfall: true, left: {line: qty}}`, released reservations) |

New `DocumentHistoryEvent` cases: `DeliveryCreated`, `DeliveryCompleted`, `DeliveryCancelled`. `Assigned` and `FieldChanged` already exist.

---

## 11. Schema gaps (for laravel-fullstack-dev, editing the create_* migrations)

| Table | Add |
|---|---|
| deliveries | `carrier_company_id` (nullable FK companies), `contact_user_id` or recipient name + phone snapshot, `delivered_by` (who confirmed), `cancelled_at` optional; composite index (order_id, status) |
| delivery_items | `refusal_reason` (code) + optional note per line, or one reason on the delivery (D-level choice in the UI, default: one reason per delivery, codes per line optional) |
| orders | cached flags per D5 |
| attachments | use kind `signed_delivery_note` (already planned in the 2026-10-15 review) |
| document_sequences | `delivery` series; add it to `documents:prepare-sequences` |
| morph map | `delivery`, `delivery_item` aliases |

---

## 12. Other edge cases (ranked)

1. **Order with service lines can't auto-complete** (D1). High.
2. **Fully refused delivery traps the order.** It can't be cancelled (a non-cancelled delivery exists), and closing it with shortfall would mean "delivered" with nothing delivered (D3). High.
3. **Self-confirmed pickup** (D2). Medium.
4. Courier's Livewire snapshot leaking prices (§7). Medium. Test it.
5. Blocked client mid-order (D6). Medium.
6. Order manager changed: the delivery's `manager_id` is copied from the order on create and doesn't follow later changes, consistent with the documents rule. Low.
7. Invoices (S11) are based on **accepted qty**, not shipped. Record this now so S11 doesn't invoice refused units. Finance has no `deliveries.view`. **[Default]** In S10 finance sees deliveries read-only on the order page (like sales managers), and the decision on `deliveries.view` is left to S11.
8. Demo data: every `delivered` order needs consistent deliveries, consumed reservations, and some partial/refused examples, plus one shortfall close. **[User]**.

---

## 13. S10b: free-text lines

The user is being asked what free lines are for: (A) mostly services and one-off charges (delivery fee, installation, setup), (B) physical goods that aren't in the catalog, or (C) both. Most of the design depends on that answer.

### Marker
**[Default]** Add `line_type` enum (`product`, `free`) on `offer_items` and `order_items`, default `product`. Also add `free_kind` (`service` / `goods`) if the answer is C. `Product::unavailableReason()` and the "missing product" checks then apply only to `line_type = product`. This is unambiguous, while "null product = free" would collide with force-deleted products (`product_id` is `nullOnDelete`).

### By topic

| Topic | A: services/charges | B: physical non-catalog goods | Recommendation |
|---|---|---|---|
| 1C push | One agreed 1C "service" item (configured in `config/one_c.php`), with the line name sent as content/comment | 1C has no item, so the sale can't post stock. The user must create the item in 1C first. | **[Decision F1]** |
| Reservations / backorder | none; never short | Can't reserve (no `stock_balances` row) | A: skip. B: is_backorder always true, which creates purchasing demand. |
| Order accept | Must stop refusing these lines (`OrderWorkflow.php:277`) | same | Accept allowed when `line_type = free` |
| Deliveries | Not shipped; excluded from "fully delivered" (same as D1) | Shipped like goods, counts toward completion | follows D1 |
| Couriers / delivery note | Not on the note | On the note | — |
| Customer PDF / public offer page / Mini App | Shown as normal lines; SKU column blank; no product link | same | **[Default]** Shown with no badge to the customer (it's a normal priced line for them) |
| CRM editor | "Add free line" next to the product combobox; name (≤255), unit, qty, price incl. VAT, VAT rate | same | Line badge "Free line" in the CRM only |
| price_source / re-pricing | Never re-priced | same | **[Default]** `price_source = manual`, plus line_type. Agreements and price types never touch it. The "Prices changed" notice skips it. |
| VAT rate | 12% standard; some services are exempt | 12% | **[Decision F3]** |
| Unit | "service", "pcs", "month", "hour", "trip" | "pcs", "m", "kg" | **[Default]** pick from a fixed list that maps to 1C units, not free text |
| Who may add | — | — | **[Decision F2]** (price-control risk) |
| Copy offer → order | Copy marker, name, unit, price, VAT as is | same | — |
| Search | Not in list/top-bar search (they don't search line names today) | same | **[Default]** no line-name search in S10b |
| Discount | Allowed like other lines? | — | **[Default]** no discount field on free lines (type the final price) |

**Price-control risk:** a free line lets a sales manager sell a catalog product under a typed name at any price. That avoids the agreement and price-type rules, the 1C stock, and the reservation. Mitigations:

| Mitigation | Risk addressed |
|---|---|
| Warn when the name matches a catalog SKU or name ("This looks like product X, add it from the catalog") | Disguised catalog sales |
| Log every free line in the document history | Traceability |
| Only allow kind "service" (option A) | Removes the stock side entirely |
| Admin-only | Removes it, at a usability cost |

---

## 14. Decisions for the user (summary)

| # | Question | Options | Recommended default |
|---|---|---|---|
| D1 | Service/SaaS lines on deliveries | (a) excluded from deliveries and from "fully delivered"; (b) included on the note as "service rendered", accepted like goods; (c) per-line tick "needs delivery" | **(a)**: an order with only service lines is fully delivered by its first goods delivery, or by Close with shortfall if it has no goods |
| D2 | Same person creates and confirms a pickup/carrier delivery | (a) allowed, logged; (b) allowed only with the signed-note photo; (c) a different admin/operator must confirm | **(b)**: photo required when the confirmer created the delivery, optional otherwise |
| D3 | Delivery where the client accepted nothing | (a) status `partial` with 0 accepted, no 1C push, units back to left to ship; the order can then be cancelled if no other delivery accepted anything; (b) force cancel instead; (c) treat it as partial and block the order until re-shipped | **(a)**, plus: order cancel is allowed when every non-cancelled delivery has 0 accepted; shortfall close is refused when nothing was accepted |
| D4 | Shortfall close while deliveries are pending | (a) refused until they're delivered/cancelled; (b) auto-cancel the pending ones; (c) allowed, pending ones stay | **(a)** |
| D5 | Order delivery flags | (a) cached columns on `orders` (`delivery_state` none/partly/full, `has_shortfall`, `has_refused`) updated in the same transaction; (b) derived by subquery on each list | **(a)**, indexed with status |
| D6 | Blocked client: new deliveries on already accepted orders | (a) allowed (block stops new documents only, but the goods are already sold); (b) refused; (c) warning only | **(a)** with a warning banner, since the block is about new commitments |
| D7 | Prices in the 1C delivery sale | (a) send unit price + VAT from the order line snapshot; (b) send qty only, 1C prices from its own order | **(a)**: 1C totals match the CRM; couriers never see it |
| D8 | Refusal reason | (a) one reason code + comment per delivery; (b) per line; (c) free text only | **(a)** codes: damaged / wrong item / client refused / not ordered / other |
| F1 | Free line in 1C | (a) one configured 1C "service" item, name in the line comment; (b) staff pick a 1C item per free line before accept; (c) free lines allowed on offers only, converted to a catalog product before the order is accepted | **(a)** if the answer is A; for physical goods **(c)** (1C stays catalog master) |
| F2 | Who may add free lines | (a) anyone with offers/orders manage; (b) same + name-match warning + history log; (c) admin/operator only; (d) sales managers allowed, but Send/Accept needs an admin when a free line exists | **(b)** |
| F3 | VAT on free lines | (a) fixed 12%; (b) choose 12% or 0% (exempt); (c) any rate | **(b)**, default 12% |
| F4 | Physical free goods (option B/C) | (a) not allowed, create the product in 1C first; (b) allowed, always backorder, shipped and counted for delivery | **(a)** |

Settled by the user, restated with no change: decisions 1–11 of 2026-11-08, including no `in_transit`, the 4 order statuses, and no serial numbers until S14.
