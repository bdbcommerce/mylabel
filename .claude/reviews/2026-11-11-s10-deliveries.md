# S10 Deliveries: business review (2026-11-11)

Reviewer: business-analyst. Scope: roadmap S10 (`.claude/roadmap.md`), user decisions 1–8 of 2026-11-11 (taken as given).
Sources: `database/migrations/2026_10_15_172430_create_deliveries_table.php`, `..._172431_create_delivery_items_table.php`,
`..._172421_create_stock_reservations_table.php`, `..._172436_create_equipment_table.php`, `..._172411_create_company_addresses_table.php`,
`app/Services/Documents/OrderWorkflow.php`, `app/Models/Order.php`, `app/Services/Pricing/StockAvailability.php`,
`app/Services/OneC/Handlers/OrdersPusher.php`, `.claude/integrations/1c-api.md` §7, `.claude/reviews/2026-10-15-supply-chain-review.md` §2.

Tags: **[USER]** = needs user decision (pm asks, one at a time). **[IMPL]** = recommendation for implementation.

Terms: *open quantity* = what may still be put on a new delivery. *Reservation* = CRM hold on 1C stock for an order line
(`stock_reservations`). *Shipment / realisation* = the 1C document that writes stock off as sold ("Реализация товаров и услуг").

---

## 0. As built today

| Piece | State | Where |
|---|---|---|
| `deliveries`, `delivery_items` tables, model, factory | built (schema only) | migrations above |
| Order accept → full-qty active reservation per goods line in default warehouse | built | `OrderWorkflow::accept()` |
| Mark as delivered → consumes **all** active reservations, pushes order status "delivered" | built, to be removed (decision 6) | `OrderWorkflow::deliver()` |
| Order cancel refused while any non-cancelled delivery or invoice exists | built | `Order::cancelBlockedReason()` |
| Order lines editable only while `new` (lines deleted and recreated on change) | built | `OrderWorkflow::update()` |
| Availability = 1C on_hand − **active** reservations | built | `StockAvailability` |
| Delivery screens, workflow, 1C shipment push, courier scope, PDF | not built | — |
| Permissions: operator `deliveries.view/manage`, delivery `deliveries.view/update-status`; sales manager none | seeded | `RolePermissionSeeder.php:125,149` |

No conflict found between decisions 1–8 and recorded rules, with two exceptions (F3, F4): decision 4 "the line reduced by staff"
needs an order action that doesn't exist (lines are frozen after `new`), and removing "Mark as delivered" (decision 6) leaves
service-only orders with no way to reach `delivered`.

---

## 1. Status flow

### F1. Delivery transition table [IMPL; the first four rows follow decisions 1, 3, 4, 8]

| From → To | Who (permission + scope) | Required | History row (`document_status_history`) |
|---|---|---|---|
| — → `pending` (create) | `deliveries.manage` (admin, operator); order `accepted` | ≥1 line, each 0 < qty ≤ open qty; method; address (courier/carrier) or none (pickup); courier optional at creation | from null, to pending; meta: order number, method, courier id, lines count, `over_stock` lines |
| `pending` → `delivered` | assigned courier (`deliveries.update-status`, assigned-only), or `deliveries.manage` | every line qty_accepted = qty; recipient name (F17 for carrier); photo optional | pending → delivered; meta: recipient, photo attachment id, accepted per line |
| `pending` → `partial` | same as above | any line qty_accepted < qty (≥0); **reason required**; recipient name | pending → partial; comment = reason; meta: per line shipped/accepted, reason code |
| `pending` → `cancelled` | `deliveries.manage` only (courier can't) | reason required | pending → cancelled; comment = reason |
| `pending` → `pending` events | `deliveries.manage` | — | `event` = `assigned` (courier changed, meta old/new), `field_changed` (planned date, address, method, tracking), new event `lines_changed` |
| `delivered`/`partial` → anything | nobody (decision 8: final) | — | — |

- One write path: a `DeliveryWorkflow` service, the only writer of `deliveries.status`, same pattern as `OrderWorkflow` (transaction, row lock, status re-check inside the lock, one history row).
- Lock order: order row → order items → delivery row, everywhere, to avoid deadlocks between create/complete/cancel/order-reduce.
- 1C push success/failure goes to `integration_logs` and `sync_state`, not to status history (same as orders).
- Editing a pending delivery's lines/address/courier: allowed for `deliveries.manage`; the courier may only complete. **[IMPL]**

### F2. Derived order progress and automatic `delivered` [IMPL]

Per order: `n` = goods lines with accepted = ordered, `m` = goods lines (services per F4). Label "Partly delivered n/m" when the order
is `accepted` and at least one delivery is completed (or optionally when any line has accepted > 0). The list filter "Partly delivered"
uses the same rule.

Automatic `accepted → delivered` (system, history source `system`, comment = delivery number) runs at the end of the same
transaction that triggers it, when **all** hold:
1. every goods line: accepted qty = ordered qty (after reduction, F3), and
2. no `pending` delivery on the order, and
3. at least one delivery was completed **or** at least one line was reduced (an order whose lines were all reduced to 0
   without any delivery: see F3, it is not "delivered").

Triggers: completing a delivery, and reducing an order line (F3). Releasing leftover active reservations happens in the same step
(should be 0). Status push of the order to 1C: see F11.

### F3. Reducing an order line after acceptance (decision 4 needs a new action) [USER]

Decision 4 says unaccepted quantity is "shipped again, or the line reduced by staff", but order lines are editable only while `new`
(`OrderWorkflow::update()`), and order cancel is refused once any delivery exists (`Order::cancelBlockedReason()`). So today a
partly delivered order whose remainder the client no longer wants can never be finished.

Recommended action "Reduce quantity" on an accepted order line (and "Close remaining" = reduce every line to accepted + pending):
- new qty ≥ accepted + qty on pending deliveries of that line; 0 allowed only if nothing was accepted; reason required;
- line_total/vat_amount and order totals recomputed with `DocumentTotals` (price unchanged, never re-priced);
- released qty of the reservation goes back to available;
- order marked waiting for 1C (order update), history event `lines_changed` with old/new qty;
- may trigger auto-`delivered` (F2).

Open for the user: who may reduce, and whether an order with all lines reduced to 0 and nothing delivered should be
cancelled instead (recommended: in that case use Cancel, which stays allowed when there are only cancelled deliveries).

### F4. Service and SaaS lines, and service-only orders [USER]

Service lines (`ProductKind::Service`, SaaS, the manual delivery-price line from S4) have no reservation. Removing "Mark as delivered"
leaves a service-only order stuck in `accepted`. Recommended: services are **not** put on deliveries and are excluded from n/m; in a
mixed order they count as done when the goods are; a **service-only** order keeps a "Mark as completed" action (`deliveries.manage`
or `orders.manage`), which sets `delivered` and pushes the order status as today.

---

## 2. Quantities

### F5. Definitions per order line [IMPL]

| Name | Formula |
|---|---|
| ordered | `order_items.qty` (after any reduction, F3) |
| on pending deliveries | Σ `delivery_items.qty` where delivery `pending` |
| accepted | Σ `delivery_items.qty_accepted` where delivery `delivered` or `partial` |
| refused | Σ (`qty` − `qty_accepted`) on completed deliveries: information only, already back in open |
| **open** | ordered − accepted − on pending deliveries |

- A pending delivery's qty **counts against open** (otherwise two pending deliveries can double-ship the same units). Cancelling a pending delivery returns its qty to open.
- New delivery line cap: 0 < qty ≤ open, checked under lock on the order items (supersedes the old review's "Σ qty ≤ ordered", which ignored refusals).
- Completion: 0 ≤ qty_accepted ≤ qty; qty_accepted defaults to qty on the form (courier changes only short lines).
- All derived, nothing stored on `order_items` (as in 2026-10-15 §2).

### F6. Decimal units [IMPL]

- Columns are `decimal(12,3)`. Compare after `round(…, 3)` (or in integer thousandths), never raw floats.
- Piece-like units (pcs, roll, box, pack, set) take whole numbers only, on create and on qty_accepted; metres/kg allow 3 decimals. Use the same unit list as the order editor; if none exists yet, add it to `config/crm.php`.
- Money for a partial quantity: see F12 (last shipment of a line takes the remainder).

---

## 3. Stock and reservations

### F7. Reservation moves [IMPL]

| Event | Reservation effect |
|---|---|
| Delivery created | none (the order line's active reservation stays, the delivery uses it) |
| Delivery cancelled (pending) | none |
| Completed `delivered` | split the line's active reservation: `accepted` qty → new `consumed` row; remainder stays `active` |
| Completed `partial` | same: only the **accepted** qty is consumed; refused qty stays `active` on the order line (the goods came back to the warehouse and will be shipped again) |
| Line reduced (F3) | reduced qty → `released` (split the active row) |
| Order auto-`delivered` | any leftover `active` → `released` (should be 0) |
| Order cancelled | all active → `released` (as today; only possible when no non-cancelled delivery exists) |

Today `closeReservations()` changes whole rows. S10 needs a quantity split (one active row reduced, one consumed/released row
created) so the per-line history stays exact.

### F8. Where CRM stock drifts from 1C [IMPL, ranked]

1. **Completion → 1C posts → next stock sync (15 min).** The reservation is consumed at completion, but 1C on_hand drops only after
   the shipment is posted and synced. In that window availability is **overstated** by the accepted qty, and indefinitely if the push
   fails. Recommended: `StockAvailability` also subtracts consumed delivery reservations whose delivery isn't yet confirmed by 1C, or was
   confirmed after the last successful stock sync (`deliveries.synced_at` vs the stock `sync_cursors` run). Same gap exists today with
   Mark as delivered.
2. **Shipping beyond stock (decision 5).** 1C configurations often refuse to post a realisation that would make stock negative. Expect
   such pushes to fail with "1C problem" until the goods are received in 1C. The warning text should say so.
3. **Refused goods that are damaged.** They never left 1C stock, so 1C still counts them as sellable. No CRM document covers this (no
   RMA, decision 4). Staff must write them off in 1C by hand; show a hint when the reason is "damaged".
4. **Warehouse.** Reservations are always in `stock.default_warehouse_id`. Until multi-warehouse exists, the delivery's `warehouse_id`
   should be fixed to the reservation's warehouse (not editable), so the 1C shipment writes off where the CRM reserved.
5. Orders already marked delivered before S10: untouched (decision 6). Their "manual sale in 1C" warning stays.

---

## 4. 1C posting

### F9. Shipment payload (for `1c-api.md`, new §7d) [IMPL]

Header: delivery ULID + number; idempotency key `delivery:{id}` (one push, completed deliveries never change); order ULID, number and
`external_1c_id`; company `external_1c_id` + STIR; sales contract number + date + 1C id; warehouse 1C code; date = `delivered_at`
(Tashkent date the client signed); method; tracking no; recipient name.
Lines: order line no, product 1C id + sku, unit, **qty_accepted** (lines with 0 omitted), unit price, discount, VAT rate, line amount
and VAT for that qty (F12). Never sent: internal notes, photo, refused qty and reason (or as a comment, user's choice in `1c-api.md`).
A delivery with nothing accepted is not pushed (F16).

### F10. Queue, retries, prerequisites [IMPL]

- Queued like orders: `sync_state` pending on completion; pushed every 5 min; "1C problem" on the **first** failure (decision 6); retries 1/5/15 min then hourly.
- **Prerequisite**: the order must have `external_1c_id`. Until then the delivery waits as "Waiting for the order in 1C" (no problem flag); the scheduled run pushes the order first (same pattern as website offers waiting for the company).
- Long failure: the delivery stays final in the CRM, the order may already be `delivered`; the problem shows on the delivery, the order, the orders list "1C problem" chip and `/crm/sync-1c`. Nothing else is blocked. Stock is protected by F8.1.
- Order cancel: keep the current rule (refused while any non-cancelled delivery exists). Message names the pending delivery so staff cancel it first.
- Order lines: frozen after `new` as today; the only change after acceptance is the F3 reduction (pushed as an order update).

### F11. Order "delivered" status push vs shipments [USER via 1C spec, IMPL here]

Today the order's "delivered" status push (§7b) stands in for the sale. With shipments, 1C must **not** create a realisation from the
order status as well, or stock is written off twice. Recommended: keep §7b as a status-only update and say explicitly in `1c-api.md`
that the realisation comes only from §7d shipments (for service-only orders, F4, §7b stays the trigger). The user confirms this with
the 1C developer when filling in `1c-api.md`.

### F12. Rounding of partial amounts [IMPL]

Amounts per shipment = qty_accepted × unit price × (1 − discount), whole sum, half up; the **last** shipment that completes a line
takes `line_total` − Σ earlier shipment amounts (same for VAT), so the shipments of a line always add up to the order line exactly.
S11 invoices should use the same rule.

---

## 5. Edge cases

| # | Case | Recommendation | Tag |
|---|---|---|---|
| F13 | Order cancelled while a delivery is pending | refused (current rule); cancel the delivery first (reason), then the order | IMPL |
| F14 | Blocked client | block today stops "new documents"; a delivery is one. See decision list | USER |
| F15 | Archived client | can't happen: archive needs no new/accepted orders. Pending company: can't have an accepted order | IMPL (no work) |
| F16 | Client refuses everything (all qty_accepted = 0) | see decision list | USER |
| F17 | Transport company, no recipient name | see decision list | USER |
| F18 | Address deleted | `company_addresses` are hard-deleted and `deliveries.address_id` is `nullOnDelete`, so the delivery note loses its address. **Snapshot** address text, region, contact name and phone onto the delivery at creation (edit the original migration); `address_id` stays as a link only | IMPL |
| F19 | Company deleted | `restrictOnDelete` + soft delete: no issue | IMPL (no work) |
| F20 | Courier reassigned mid-delivery | allowed while `pending` by `deliveries.manage`, history event `assigned`; old courier gets 404 at once; new courier gets a Telegram notice if linked | IMPL |
| F21 | Courier loses the role / leaves | no deactivation concept; deliveries of a user without the delivery role show "Courier has no access" and appear under a "No courier" filter; `deliveries.manage` can complete them | IMPL |
| F22 | Two people complete the same delivery | lock order → delivery row, re-check `pending`; the second gets "Already completed by X at HH:MM", nothing saved | IMPL |
| F23 | Pickup | no courier needed (`assigned_user_id` null); completed by `deliveries.manage` at the desk; recipient name required; optional "power of attorney no." field (see gaps) | IMPL |
| F24 | Backorder lines | may be shipped (decision 5) with the warning; F8.2 1C risk shown | IMPL |
| F25 | Serialized products | see decision list | USER |
| F26 | Courier completes with a bad signal | no offline mode; the form keeps its values and shows the error; second submit is safe (F22) | IMPL |
| F27 | Delivery numbering | `DocumentSequence` type `delivery`, added to `documents:prepare-sequences` | IMPL |

---

## 6. Segregation of duties and visibility

- **F28 [USER] Creator completes own delivery.** A delivery moves stock and becomes a 1C sale, so "create + confirm handover" by one person
  lets someone record a shipment that never happened. In a small team a hard block is impractical, especially for pickup.
- **F29 [IMPL] Courier scope.** `delivery` role: `assigned_user_id = me`, any status (pending first, then completed of the last 30 days);
  out of scope → 404 (as `OrderPolicy`). Courier sees client name, address snapshot, contact phone, courier instructions, lines
  (sku, name, unit, qty), method, planned date. **No prices, totals, internal notes, order link or company card.**
- **F30 [IMPL] Notes split.** One `notes` column can't be both internal and for the courier. Add `courier_instructions` (shown to the
  courier and on the delivery note); `notes` stays internal.
- **F31 [IMPL] Sales managers** (decision 3): on their own orders (existing `HasStaffVisibility` order scope) a read-only "Deliveries"
  panel section: number, status, date, method, courier name, per line shipped/accepted, refusal reason, 1C state. No link, no photo
  (recommended), no `deliveries.view`. Finance and operator see the same section on any order they can open (finance needs accepted
  quantities for S11; decision 3 denies only delivery screens).
- **F32 [IMPL] Photo of the signed waybill.** `attachments` kind `signed_delivery_note`, private disk, served through an authorised
  route (courier who uploaded it, `deliveries.manage`); jpg/png/webp, 5 MB like product photos; one or more (recommend up to 3).
- **F33 [USER] Delivery note content.** Prices on the client-facing note: see decision list. Always shown: our company details, client,
  address, contract "No. N of DD.MM.YYYY", order number, delivery number/date, lines (sku, name, unit, qty shipped, empty "accepted"
  column), courier instructions, signature lines (issued by / received by: name, signature, date). Never: internal notes, price type,
  ids, 1C state.
- Records for CLAUDE.md (via qa-tester): operator `deliveries.manage` is now confirmed by decision 3 (closes the open question).

---

## 7. Gaps not covered by decisions 1–8

Each has a recommended default. Items marked USER are in the decision list for pm.

| # | Gap | Recommended default | Tag |
|---|---|---|---|
| G1 | Who may reduce an order line (F3) | admin + operator; sales manager on own orders too | USER |
| G2 | Service-only orders (F4) | keep "Mark as completed" for orders with no goods lines | USER |
| G3 | Blocked client (F14) | refuse new deliveries; pending ones may still be completed | USER |
| G4 | Everything refused (F16) | `partial` with 0 accepted, reason required, not pushed to 1C | USER |
| G5 | Transport company completion (F17) | completed at handover to the carrier; recipient = carrier driver/office; tracking no. required | USER |
| G6 | Serials (F25) | optional in S10, required from Phase D | USER |
| G7 | Creator completing own delivery (F28) | allowed and logged | USER |
| G8 | Prices on the delivery note (F33) | no prices | USER |
| G9 | Partial reason | one required reason per delivery from a short list (damaged, wrong item, client changed mind, missing from shipment, other) + free text; needs a column | IMPL |
| G10 | Planned date | optional; list sorts by planned date, then created | IMPL |
| G11 | Client notice on dispatch/completion (Telegram/Mini App) | none in S10; Mini App "Deliveries" stays "coming soon" | IMPL (pm may confirm) |
| G12 | Pickup by a client representative | optional "power of attorney no." text field on completion | IMPL (pm may confirm) |
| G13 | Delivery cost | stays a manual service line on the order (S4); not a field on the delivery | IMPL |
| G14 | Invoicing basis (S11) | invoices follow accepted quantities with the F12 rounding rule; decide in the S11 review | defer to S11 |
| G15 | Removing "Mark as delivered" | remove the button and `OrderWorkflow::deliver()` for orders with goods lines; keep the warning about pre-S10 delivered orders | IMPL |
