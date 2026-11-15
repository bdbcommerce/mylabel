# S11 Client invoices, payments, refunds: business review (2026-11-12)

Scope: roadmap S11 decisions (user, 2026-11-12, binding), checked against the schema, models and services as built after S10.
Tags: **[Default]** fits the user's decisions, no question needed. **[Decision]** needs the user (options + recommended default).
Terms: *allocation* = the part of a payment applied to one invoice. *Exposure* = what the client owes us or will owe for goods/services already committed. *Credit* (unallocated credit) = money received from the client that isn't applied to any invoice yet.

---

## 0. As built today

| Piece | State | Files |
|---|---|---|
| `client_invoices` | table + model + enum, no screens/service. `number` **NOT NULL unique** (but the number is taken on issue). No `delivery_id`, no push retry fields | `database/migrations/2026_10_15_172439_create_client_invoices_table.php`, `app/Models/ClientInvoice.php`, `app/Enums/ClientInvoiceStatus.php` |
| `client_invoice_items` | has `order_item_id` (nullOnDelete), `service_ticket_item_id`; no `delivery_item_id` | `..._172440_create_client_invoice_items_table.php` |
| `payments` | table + model; `company_id` NOT NULL; no status from 1C, no purpose/basis fields | `..._172443_create_payments_table.php`, `app/Models/Payment.php` |
| `payment_allocations` | morph to client/supplier invoices; only `amount`; no actor, source, removal | `..._172444_create_payment_allocations_table.php` |
| `refunds` | **no table, model, enum, sequence prefix or morph alias** | only permissions + "soon" sidebar item (`config/crm.php:113`) |
| 1C payments import | creates payments as `confirmed` always; never cancels; no matching; overwrites `company_id`/`amount` on re-import; unknown company → record fails | `app/Services/OneC/Handlers/PaymentsImporter.php` |
| Inbound cursor | advances past failed records (`InboundImporter::nextCursor()` takes max over all fetched rows) | `app/Services/OneC/Handlers/InboundImporter.php:171` |
| Order accept | `OrderPolicy::accept` needs `orders.manage`; `OrderWorkflow::accept` locks order + products, **no company lock, no credit check** | `app/Policies/OrderPolicy.php:43`, `app/Services/Documents/OrderWorkflow.php:270` |
| Order cancel | already refused while a non-cancelled client invoice exists | `app/Models/Order.php:116` |
| Reduce lines | floor = accepted + pending; **service lines have floor 0** (never on deliveries) | `OrderWorkflow.php:497` |
| Company archive | open-documents check has no invoices, credit, refunds or unbilled deliveries | `app/Services/Companies/CompanyManager.php:398` |
| Permissions | `client-invoices.view/manage`, `payments.view/manage`, `refunds.view/manage`; manage = finance + admin; view: sales-manager, operator, technical-service (invoices only) | `database/seeders/RolePermissionSeeder.php` |
| Sequences | prefixes `INV`, `PAY` exist; no `refund` | `app/Models/DocumentSequence.php:36-41` |

---

## 1. Findings ranked by business impact

| # | Finding | Impact | Tag |
|---|---|---|---|
| 1 | "Accepted-not-invoiced" must include **delivered** orders, or goods delivered but not billed escape the credit check (§4) | Credit block leaks | Default |
| 2 | No company lock on accept: two orders for one client accepted at once both pass the limit (§4.3) | Credit block leaks | Default |
| 3 | 1C payment for a company not yet in the CRM fails and the cursor moves past it: the payment is **lost** for good (§5 E3) | Unrecorded money, client wrongly blocked | Decision D6 |
| 4 | 1C cancel / amount change / payer change on an allocated payment isn't handled; importer silently overwrites `amount` and `company_id` (§2.2) | Invoices shown paid that aren't; cross-company allocations | Default |
| 5 | Refund SoD: the same finance user can edit a client's bank account and refund credit to it (§7) | Fraud path | Decision D5 |
| 6 | Service lines can be reduced after they were billed (floor 0) → billed > ordered (§5 E1) | Over-billing, wrong exposure | Default |
| 7 | Services can end up never billable (last delivery invoiced with services unticked, "Close remaining", fully refused last delivery) (§2.1) | Lost revenue | Decision D3 |
| 8 | Due-date basis: decision says company terms, but every order has its own `payment_terms_days` (editable, "0 = prepayment") (§2.1) | Wrong overdue → wrong blocks | Decision D1 |
| 9 | Overdue rule with empty credit limit not stated (§4.1) | Many clients unblocked or blocked | Decision D2 |
| 10 | "Accept anyway" needs a **policy** change (finance has no `orders.manage`), no new permission; dual-role self-override gap (§7) | SoD | Default + Decision D4 |
| 11 | Archive check ignores unpaid invoices, credit, requested refunds and unbilled deliveries (§5 E3) | Debt hidden on archived cards | Default |
| 12 | `client_invoices.number` NOT NULL vs number on issue; no `delivery_id`; no "billed once" guard for service lines; no push retry fields (§3) | Build blockers | Default |
| 13 | 1C invoice numbers restart yearly: matching by 1C number alone can hit an old invoice (§5 E7) | Wrong allocation | Default |

---

## 2. Status flows

### 2.1 Client invoice (`ClientInvoiceStatus`: draft, issued, partially_paid, paid, cancelled)

| From → To | Trigger | Who | Rules |
|---|---|---|---|
| — → draft | "Create invoice" on a completed delivery (accepted qty > 0) or a completed service-only order | admin, finance (`client-invoices.manage`) | Under lock: company → order → delivery. Delivery not on another non-cancelled invoice. Lines = accepted lines of the delivery (amounts copied from `delivery_items.line_total/vat_amount`, F12) + ticked unbilled service lines (full order-line amounts). No number yet. [Default] |
| draft → draft (edit) | Edit | admin, finance | Editable: due date (≥ issue date), service-line ticks, notes. Goods lines are read-only (they are the signed delivery). [Default] |
| draft → (deleted) | Delete draft | admin, finance | Soft delete, frees the delivery; no number was taken, nothing in 1C, so no gap. History row on the order. [Default] |
| draft → issued | Issue | admin, finance | Number from `DocumentSequence` `client_invoice` in the same transaction; `issued_at`, due date recomputed unless edited (§D1); snapshots (our bank details, contract, terms); queued for 1C. Total 0 → goes straight to `paid` (nothing to collect, logged). Blocked client: **allowed** (money owed, not a new sale). [Default] |
| issued ↔ partially_paid ↔ paid | **Derived**, never clicked | system, on every allocation add/remove (auto-match, manual, payment cancelled in 1C) | paid_total = Σ active allocations of `confirmed` payments. 0 → issued; 0 < x < total → partially_paid; x = total → paid (whole sums). History row per change, actor = the allocator or system/1C. [Default] |
| issued / partially_paid / paid → cancelled | Cancel | admin, finance | Reason required; refused while any active allocation exists (user decision); frees the delivery and service lines; never sent to 1C; "cancel it in 1C by hand" reminder when `external_1c_id` is set (same as orders). [Default] |
| draft → cancelled | not used | — | Delete instead (no number). [Default] |

**Overdue** (badge + filter, not a status): status issued/partially_paid and Tashkent today > `due_date`. Index `(status, due_date)` already exists. [Default]

**D1 [Decision] Due-date basis.** Roadmap: issue date + *company* payment terms. But `orders.payment_terms_days` is a per-order snapshot that staff may change in the order header, and its comment says "0 = prepayment" (S11 has no prepayment).
- A. Company card terms at issue (as written). B. **The order's terms, falling back to the company's** (what was agreed for this sale). C. Ask each time.
- Recommended: **B**, with order 0 / null = due on issue. Relabel the order field from "prepayment" to "due on delivery" in S11.
- Note for the user: with "due on issue" and no grace, a client with no terms is overdue (and blocked) the day after delivery. Finance should set terms on regular clients before go-live.

**D3 [Decision] Services that can't reach a delivery invoice.** Service lines ride on a delivery invoice (user decision). They're stranded when the last delivery is invoiced with them unticked, when "Close remaining" ends the order with no new delivery, or when the last delivery is fully refused.
- A. **On the invoice for the delivery that completes the order, remaining services are ticked and locked; plus "Invoice remaining services" on an accepted/delivered order that has unbilled service lines and no unbilled delivery left.** B. Lock only (no services-only invoice; Close remaining cases stay unbilled). C. Leave to 1C.
- Recommended: **A**. It's still "each service line billed once, in full".

### 2.2 Payment (`PaymentStatus`: pending, confirmed, cancelled), 1C only

| From → To | Trigger | Effect | Tag |
|---|---|---|---|
| — → pending | 1C sends an unposted document (if 1C exposes it) | Shown in the payments list only; not allocatable, not credit | Default |
| — / pending → confirmed | 1C posted | Auto-match runs **once** (`auto_matched_at`); rest = unallocated credit | Default |
| confirmed → cancelled | 1C marks it deleted / unposted | All active allocations removed (reason "Payment cancelled in 1C", actor system/1C), invoice statuses re-derived, history on payment and each invoice, Telegram notice to finance. If the company's credit turns **negative** (the money was already refunded or allocated elsewhere), the company shows "Negative credit −X" in the queue; finance fixes it by removing allocations. Nothing is auto-cancelled downstream | Default |
| cancelled → confirmed | 1C re-posts | Back to unallocated; **no** auto re-match (finance allocates) | Default |
| confirmed, amount lowered in 1C below allocated | 1C edit | Remove allocations newest first until it fits; flag "Amount changed in 1C" | Default |
| confirmed, payer company changed in 1C | 1C edit | Remove every allocation, move the payment, flag; never keep an allocation across companies | Default |

Manual entry: none (user decision). The payments importer must stop forcing `confirmed` and read a status field (§6).

### 2.3 Refund: proposed new enum `RefundStatus` [Default]

| Status | Tone | Meaning |
|---|---|---|
| `requested` | info | Created by finance/admin from credit; amount held off the company's credit at once; queued to 1C as a refund request (`sync_state` separate, "1C problem" like orders) |
| `paid` | ok | 1C's matching **outgoing** payment imported and linked (`refunds.payment_id`) |
| `cancelled` | bad | Cancelled in the CRM before payment (reason required); held amount returns to credit; "cancel it in 1C by hand" reminder if 1C has the request |

Transitions: requested → paid (system, on import), requested → cancelled (admin, finance). No draft (the form is one step) and no CRM approval step unless D5 says so.

Link to 1C: the push sends the refund ULID + number; 1C returns its request id (`external_1c_id`). 1C's outgoing payment carries that id (or our number) as its basis document; the importer, for `direction = outgoing`, links it to the refund and sets `paid`.
- Paid amount ≠ requested: store `paid_amount`. Less → the difference returns to credit. More → credit goes negative and is flagged. [Default]
- A payment for a **cancelled** refund: money left anyway, so the refund is set back to `paid` with a warning history row. [Default]
- Outgoing client payments with no refund link: an "Unlinked outgoing payment" list for finance; they never touch credit. [Default]

---

## 3. Schema gaps (edit the original `create_*` migrations, then `migrate:fresh --seed`)

### `client_invoices` [Default]
| Change | Why |
|---|---|
| `number` → **nullable** unique | Number only on issue (NULLs don't collide) |
| `delivery_id` ULID FK nullable, `restrictOnDelete` | Invoice → delivery link (null for service-only / services-only invoices, later service tickets) |
| `active_delivery_id` **virtual generated** = `IF(status <> 'cancelled' AND deleted_at IS NULL, delivery_id, NULL)` + unique index | One active invoice per delivery at DB level (same pattern as `company_user.primary_user_id`); the service also locks the delivery row |
| `order_id` → `restrictOnDelete` (stays nullable for S14) | Orders are never deleted; don't null the link silently |
| `sales_contract_id` FK, `language`, `payment_terms_days` snapshot | Print and due date stay stable |
| `bank_details` JSON snapshot (our bank, MFO, account at issue) | A later change in Company details doesn't rewrite issued invoices |
| `paid_total` decimal(15,2) default 0, kept by the allocation service under lock | Lists, exposure and overdue without summing allocations on every row |
| `issued_by`, `cancelled_at`, `cancelled_by` | Reports; reason stays in history |
| `sync_attempts`, `sync_next_attempt_at` (as on deliveries) | Push retries/back-off |
| index `external_1c_number` (non-unique), index `(order_id, status)`, `(delivery_id)` | Payment matching; order panel |

### `client_invoice_items` [Default]
| Change | Why |
|---|---|
| `delivery_item_id` FK nullable | Goods line ↔ signed delivery line; amounts come from it |
| `order_item_id` → **required for S11 lines** (service enforces; keep nullable for S14) and `restrictOnDelete` | Invoice line → order line |
| `billed_service_order_item_id` nullable + **unique**, set for service lines, cleared when the invoice is cancelled/deleted | Each service line billed once; goods lines repeat across delivery invoices, so a plain unique on `order_item_id` won't do |

### `payments` [Default unless noted]
| Change | Why |
|---|---|
| `company_id` → nullable (**only if D6 = A**) | Hold payments for a payer not yet in the CRM |
| `payer_tax_id`, `payer_name` | Resolve the company later; show in queue |
| `purpose` text (назначение платежа), `basis_external_id` (1C basis document id), `document_date` | Matching inputs |
| `auto_matched_at`, `review_flag` string(32) nullable (`foreign_currency`, `amount_changed`, `payer_changed`, `unknown_company`, `negative_credit`) | Queue badges; match only once |
| `unallocated_amount` decimal kept under lock (or derived) | Queue + credit sums |
| index `(company_id, direction, status)` | Credit query |

### `payment_allocations` [Default]
| Change | Why |
|---|---|
| `source` (`auto`, `manual`), `created_by` nullable | Audit: who applied money |
| `removed_at`, `removed_by`, `removed_reason` (soft removal, row kept) | A money trail must survive "remove allocation"; active = `removed_at IS NULL` |
| index `(payment_id, removed_at)` | Sums |
| Rule: Σ active per payment ≤ payment amount; per invoice ≤ invoice total; same company; client invoice issued/partially_paid; payment incoming + confirmed + UZS | Enforced in the service under lock |

### New `refunds` (ULID, document table) [Default]
`id`, `number` unique (`DocumentSequence` `refund`, prefix e.g. `RFD`, added to `documents:prepare-sequences`), `status`, `company_id` (restrict), `manager_id` (company's manager), `created_by`, `amount`, `paid_amount` nullable, `currency` UZS, `reason_code` + `reason_text`, `company_bank_account_id` FK nullOnDelete **plus snapshot** (bank name, MFO, account, holder, SWIFT/IBAN), `payment_id` nullable unique FK payments, `paid_at`, `cancelled_at`, `cancelled_by`, `external_1c_id` unique, `external_1c_number`, `sync_state`, `synced_at`, `sync_attempts`, `sync_next_attempt_at`, timestamps (no soft delete: cancel only). Indexes `(company_id, status)`, `(manager_id, status)`, `(sync_state, sync_next_attempt_at)`. Morph alias `refund`; factory + seeder.

### Credit per company [Default]
Derived, not stored: **credit = Σ confirmed incoming UZS payments − Σ their active allocations − Σ refunds in `requested` (amount) or `paid` (paid_amount)**. Outgoing payments linked to refunds are not subtracted again. A cached column can come later if lists get slow.

### Credit override record [Default]
History event `credit_override` recorded alongside the accept history row (meta: exposure, limit, overdue invoice numbers + days, reason) and `orders.credit_override_by` / `credit_override_at` nullable (list filter "Accepted over credit"). "Ask finance to approve" = history event `credit_approval_requested` (actor, exposure snapshot). New `DocumentHistoryEvent` cases.

### 1C push / idempotency [Default]
Invoices: key `client_invoice:{id}`, pushed once on issue, never updated. Refunds: key `refund:{id}`. New `OneCSyncType` cases `ClientInvoices`, `Refunds` (outbound, every minute while due, like shipments).

---

## 4. Credit-block exposure formula

### 4.1 Exact definition (all in whole UZS) [Default unless noted]

```
exposure = A + B + C − D
A = Σ (total − paid_total)        client invoices of the company, status issued | partially_paid
B = Σ max(0, order.total − Σ total of its invoices in issued | partially_paid | paid)
                                   orders of the company, status accepted | delivered,
                                   excluding pre-S10 delivered goods orders with no completed delivery (§5 E11)
C = the order being accepted (its total, recomputed under lock)
D = company credit (§3)
blocked if  (limit is set and exposure > limit)  or  (any overdue invoice)
```

| Check | Result |
|---|---|
| Accepted-not-invoiced vs invoiced | B subtracts every **issued-or-later** invoice of the order, A counts only their unpaid part: each sum counted once. Drafts stay in B (not yet in A), deleted/cancelled invoices fall back into B. No double count |
| Delivered orders | "Accepted-not-invoiced" read literally (status accepted) drops orders auto-`delivered` but not yet invoiced: **include `delivered`** (finding 1) |
| Reduced / closed orders | `order.total` is recomputed on reduce, so B shrinks. When closed to exactly the accepted qty, line totals = Σ shipments (`shippedAmounts`), so B → 0 once all deliveries are invoiced |
| Part-delivered | B = undelivered + delivered-not-billed; refused qty stays in B (still ordered). Correct |
| Rounding | Invoice lines copy delivery amounts (F12), so Σ invoices = order total once fully billed; `max(0, …)` per order guards stray ±1 sums |
| Cancelled invoice | Leaves A and the B subtraction → value back in B. Net exposure unchanged. Correct |
| Cancelled orders | Excluded (cancel is refused once anything is invoiced or accepted) |
| The order itself | It is `new` during the check, so not in B; C adds it once. Compute before the status flips |
| Payments `pending` / foreign currency | Not in D |
| Credit larger than debt | Exposure may go negative: fine, no clamp |

**D2 [Decision] Overdue with no credit limit.** Roadmap: "empty limit = no limit check". Does an overdue invoice still block a client with no limit?
- A. **Yes: overdue blocks always; empty limit skips only the amount check.** B. Empty limit = no credit checks at all.
- Recommended: **A** (the reading of "no limit check"; overdue is a separate signal).

### 4.2 Where the check runs [Default]
- In the accept **preview** (reason shown: "Exposure 12 400 000 of limit 10 000 000" and/or "Overdue: INV-2026-000041, 6 days"). Invoice numbers are shown only to users who may open them; others see the count and amounts.
- Again **under lock** in `OrderWorkflow::accept`. The preview signature includes the credit result; if it changed, refuse like `StockChanged` ("Credit position changed").
- Not checked: offers (send, customer accept), deliveries, website requests, invoice issue (user decision).

### 4.3 Locking and races [Default]
- What raises exposure: accepting an order and creating a refund. Everything else is neutral (issue/cancel invoice: B↔A; allocate/remove: A↔D) or lowers it (payment import).
- Lock the **company row** first in: order accept, override accept, refund create/cancel, allocation add/remove, payment cancel handling. Then order → delivery → invoice → payment.
- `OrderWorkflow::accept` today locks order then products; it must lock the company **before** the order. `SalesContracts` already locks the company at order creation, so the order is company → order → products everywhere (no deadlock cycle).
- Exposure is computed inside that lock and the transaction.

---

## 5. Edge cases

| # | Case | Recommended default | Tag |
|---|---|---|---|
| E1 | Delivery billed, then the order reduced | Goods: already safe (floor = accepted + pending ≥ billed). **Service lines: add floor = full qty once billed** (refuse "line 3 is already invoiced on INV-…"); unbilled service lines may still be reduced and then bill the new qty in full | Default (code change in `applyReduction`) |
| E2 | Invoice cancelled after its delivery was billed | Allowed only with no active allocations; delivery and service lines freed; re-billing gets a new number; 1C manual-cancel reminder (1C may now hold two invoices). Order cancel stays refused (the delivery was accepted) | Default |
| E3 | 1C payment for a blocked company | Import and auto-match normally: block stops new documents only | Default |
| E3b | … for an archived company | Import (importer already uses `withTrashed`), match/allocate allowed, "Archived" badge in the queue; refund allowed. **Add to the archive check**: issued/partially_paid invoices, credit ≠ 0, requested refunds, completed deliveries not yet invoiced | Default |
| E3c | … for a company not in the CRM yet (D6) | See D6 | Decision |
| E4 | Payment larger than every open invoice | Auto-match fills the referenced invoice (or oldest due first when it lists several of the same company); remainder = credit, shown on the card and in the queue | Default |
| E5 | Partial allocation then removed | Admin/finance, reason required; soft-removed row; invoice re-derived (paid → partially_paid → issued); amount back to credit; history on payment and invoice. May make the invoice overdue: affects only later accepts | Default |
| E6 | Refund while the same credit is being allocated (race) | Both lock the company row and recompute credit inside the lock; the second one sees the reduced credit and is refused ("Credit is now X") | Default |
| E7 | 1C payment matches an invoice number of another company | Never auto-allocate across companies: payment stays unallocated with "Invoice INV-… belongs to <company>"; finance fixes the payer in 1C. Match priority: 1C basis id = invoice `external_1c_id` → CRM number token in purpose → 1C number in purpose **within the same company, open invoices only, newest year first; more than one hit → queue** (1C numbers restart yearly) | Default |
| E8 | Payment in a foreign currency | Import it, flag `foreign_currency`, never auto-match, not allocatable to UZS invoices, not counted as credit; finance handles it in 1C (sales are UZS only) | Default |
| E9 | VAT rounding on partial invoices vs order total | Copy `delivery_items.line_total/vat_amount` (last shipment of a line takes the remainder, F12) and full order-line amounts for services; header VAT = Σ line VAT, never recomputed from the total. Σ invoices = order total exactly | Default |
| E10 | Service-only orders completed before S11 | Same as new ones: delivered + service-only + unbilled lines → "Create invoice". In B until billed. (Pre-production: seed data only) | Default |
| E11 | `delivered` orders from before S10/S11 with no deliveries | No delivery → nothing to bill in the CRM. Mark them "Billed outside the CRM", exclude from B and from "Create invoice". Detect: delivered, has goods lines, no completed delivery. Seeder: give such orders that look | Default |
| E12 | Delivery billed, then 1C refuses the shipment (stock) | Invoice push waits "Waiting for the delivery in 1C" (it references the realisation); no flag until the delivery itself is fixed | Default |
| E13 | Payment imported while finance is allocating it by hand | Allocation locks company + payment; auto-match runs once only and skips money already allocated | Default |
| E14 | Client paid but sync runs every 30 min, so still blocked | Accept "Accept anyway" by finance; "Sync now" stays admin-only | Default |
| E15 | Two invoices for one service-only order | Impossible: every service line once (unique `billed_service_order_item_id`) | Default |

**D6 [Decision] Payment from a payer 1C knows but the CRM doesn't (yet).** Today the record fails and the cursor moves past it, so the payment is never imported. Companies and payments both sync every 30 min, so a new 1C client's first payment can arrive first.
- A. **Store it with `company_id` null + payer STIR/name, flag "Unknown payer"; each run re-resolves it by 1C id/STIR; finance sees it in the queue.** Adds `payments` to the "company_id nullable" exceptions in CLAUDE.md. B. Keep failing but don't advance the cursor past failed records (retries forever; one bad record stalls everything after it). C. Leave as is.
- Recommended: **A**.

---

## 6. 1C contract additions (`.claude/integrations/1c-api.md`)

| Section | Content |
|---|---|
| **New §7e Client invoices (CRM → 1C)** | Sent once on issue; never updated; cancellation not sent (manual). Body: id, number, date (issue), due_date, company 1C id + STIR, sales contract number/date/1C id, order id/number/1C id, delivery id/number + realisation 1C id (null for service invoices), currency UZS, totals, lines (order line no, product 1C id, sku, unit, qty, unit_price, discount_pct, vat_rate, line_total, vat_amount), our bank account code. Reply: 1C id + 1C number (stored; used for matching). Prerequisite: order (and delivery) in 1C. Idempotency `client_invoice:{id}` |
| **New §7f Refund requests (CRM → 1C)** | Body: id, number, date, company 1C id + STIR, amount, currency, reason, contract, client bank account (bank, MFO, account, holder; SWIFT/IBAN if foreign). Reply: 1C request id/number. Idempotency `refund:{id}`. 1C's outgoing payment must reference the request id or our number |
| **§9 Payments (1C → CRM)**, fill the field table | `external_1c_id`, number, document date, `paid_at`, **status** (posted / unposted / deleted), direction (incoming / outgoing), company 1C id, payer STIR + name, amount, currency, exchange rate, **purpose text**, **basis document** (1C id of the invoice or refund request; type), bank reference (payment order no.), our bank account, contract 1C id. Deleted/unposted documents must still be returned by the "changed since" query, or cancellations never arrive |
| §7b | Say that the client invoice is **not** a sale: realisation stays §7d (goods) / §7b (service-only) |

---

## 7. Segregation of duties and permissions

| Action | Who | Notes |
|---|---|---|
| Create / edit draft / issue / cancel invoice | admin, finance (`client-invoices.manage`) | Finance never creates the sale (no `orders.manage`), so issuing their own bill of a sale someone else made is fine |
| View invoices | sales-manager: via **order scope** (invoice visible iff its order is visible); operator: all; technical-service: all, read-only, order number as text (no `orders.view`); finance/admin all | Add `client_invoices` to `document_visibility` as order-derived. [Default] |
| Payments queue, allocate / remove | admin, finance (`payments.manage`) | Sales managers see allocations on their invoices only (no payment pages). [Default] |
| Refund create / cancel | admin, finance (`refunds.manage`) | See D5 |
| "Accept anyway" | admin, finance | **No new permission** (stays 58): new `OrderPolicy::acceptOverCredit` using `hasAnyRole(['admin','finance'])`, the same pattern as `CompanyPolicy::setCreditTerms`/`block`. It is a policy change, because `accept` requires `orders.manage`, which finance lacks. It still runs the full accept (stock preview, client active); it skips only the credit check; reason required; logged. [Default] |
| "Ask finance to approve" | anyone blocked who may accept | Telegram to finance + admins with Telegram: order number, company, total, exposure vs limit, overdue count, link to the order page (finance and admin can open every order). History event; at most one request per order per 30 min ("Already asked at 14:20"). No staff with Telegram → the button says so; the order list gets a "Credit approval asked" chip for finance/admin. [Default] |

**D4 [Decision] Self-override.** A user may hold several staff roles (e.g. sales-manager + finance), and an admin may accept their own order. They can then override the block on an order they created or manage.
- A. **Refused for the order's creator or manager; a sole admin may, logged `self_override` (same rule as price-agreement activation).** B. Allowed, logged. C. Refused always, no exception.
- Recommended: **A**.

**D5 [Decision] Refund to a freshly changed bank account.** Admin and finance both edit client bank accounts (S8) and create refunds. One person can change the account and refund the client's credit to it. 1C posting the bank payment is the only other check.
- A. **Refuse a refund when its bank account was added or changed by the same user in the last 30 days; another admin/finance must create it. Snapshot the account on the refund.** B. Refunds above a threshold need a second person (new `pending_approval` status). C. No CRM control (rely on 1C).
- Recommended: **A** (cheap, targets the actual fraud path, no new status).

Other SoD notes [Default]:
- Removing an allocation and then refunding the freed credit is the same family of risk. Both are logged with actor and reason; the company History tab shows them. No extra control beyond D5.
- `purchase-manager` still never gets `payments.manage`: outgoing supplier payments (S13) share the table.

---

## 8. Summary of [Decision] items

| ID | Question | Recommended |
|---|---|---|
| D1 | Due date from the order's payment terms or the company's? | Order's terms, falling back to the company's; order 0/null = due on issue (relabel "prepayment") |
| D2 | Does an overdue invoice block a client with no credit limit? | Yes; an empty limit skips only the amount check |
| D3 | Services that can't reach a delivery invoice | Lock remaining services on the order-completing delivery invoice + "Invoice remaining services" when no unbilled delivery is left |
| D4 | Self-override of the credit block by the order's creator/manager | Refused; sole admin may, logged |
| D5 | Refund to a bank account the same user just changed | Refused within 30 days; another admin/finance creates it |
| D6 | 1C payment for a company the CRM doesn't have yet | Store with null company + payer STIR, "Unknown payer" queue, auto-resolve |

Everything else is [Default] and fits the 2026-11-12 decisions. Note for the user (not a re-open): with "due on issue" and no grace, clients with no payment terms are blocked the day after delivery until paid.
