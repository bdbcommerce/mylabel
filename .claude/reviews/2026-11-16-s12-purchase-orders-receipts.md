# S12 Purchase orders + goods receipts: business review (2026-11-16)

Scope: roadmap S12 (approval threshold, nobody approves their own PO, push to 1C), checked against CLAUDE.md, the October baseline (`2026-10-15-supply-chain-review.md` §2 E, §3) and the schema/code as built after S11b. S13 (supplier invoices, OCR, three-way match) is not designed here; S12 only keeps it possible.
Tags: **[Default]** = my recommendation, fits recorded rules, pm may adopt unless the user objects. **[Decision]** = the user should choose (options + recommended default). Nothing below is a recorded rule unless it cites CLAUDE.md or the October review.
Terms: *PO* = purchase order (our order to a supplier). *Goods receipt (GR)* = the record that goods physically arrived. *Open qty* = ordered − received on posted receipts. *Short-close* = ending a PO although part of it will never arrive (status `closed`). *Three-way match* (S13) = PO price × receipt qty × supplier invoice must agree before finance pays. *SoD* = segregation of duties.

---

## 0. As built today

| Piece | State | Files |
|---|---|---|
| `purchase_orders` | table + model + enum, **no screens, no service, no policy**. ULID, `number` NOT NULL unique, `warehouse_id`, `expected_at`, `approved_by/_at`, `supplier_ref`, `currency` + `exchange_rate` (**NOT NULL default 1**) + `exchange_rate_date`, totals, `notes`, 1C id/number, `sync_state`, `synced_at`. No `submitted_by`, cancel/close fields, `language`, sync retry fields | `database/migrations/2026_10_15_172432_create_purchase_orders_table.php`, `app/Models/PurchaseOrder.php`, `app/Enums/PurchaseOrderStatus.php` |
| `purchase_order_items` | snapshots sku/name/unit, `qty` dec(12,3), `unit_price` dec(15,2), `discount_pct`, `vat_rate`, `line_total`, `vat_amount`, `order_item_id` (back-to-back link, nullable) | `..._172433_create_purchase_order_items_table.php` |
| `goods_receipts` | `purchase_order_id` **required** (restrict), `company_id`, `warehouse_id`, `received_by/_at`, `supplier_delivery_note`, notes, 1C fields. **No money columns at all** | `..._172434_create_goods_receipts_table.php`, `app/Models/GoodsReceipt.php` |
| `goods_receipt_items` | `purchase_order_item_id` **nullable, nullOnDelete**; `product_id` (may differ: `is_substitution`); `qty_received`, `qty_rejected`, `reject_reason` | `..._172435_create_goods_receipt_items_table.php` |
| `equipment` | serial registry; `goods_receipt_item_id`, `condition` new/used/refurbished, `status` in_stock/reserved/sold/client_owned/written_off, `supplier_warranty_until`; unique `(product_id, serial_number)` (soft deletes, **no normalised serial**) | `..._172436_create_equipment_table.php`, `app/Enums/Equipment*.php` |
| 1C pushers | `PurchaseOrdersPusher` (statuses approved…closed), `GoodsReceiptsPusher` (posted) on the generic `DocumentPusher`: first push = create with lines; later = **status endpoint only (no lines)**; key `prefix:{id}:{status}`; **sends `notes`** and line `order_item_id`; any status incl. `cancelled` goes to the status endpoint. Every 5 min. Endpoints unconfigured | `app/Services/OneC/Handlers/{DocumentPusher,PurchaseOrdersPusher,GoodsReceiptsPusher}.php`, `config/one_c.php:243-267` |
| Sequences | prefixes `PO`, `GR` exist (`documents:prepare-sequences` covers them) | `app/Models/DocumentSequence.php:38-39` |
| Mini App | supplier section lists POs of the person's supplier companies in sent / partially_received / received / closed, with total + currency | `app/Http/Controllers/MiniApp/MiniAppController.php:157` |
| Archive guard | a supplier with a PO not in received/closed/cancelled can't be archived | `app/Services/Companies/CompanyManager.php:415` |
| Settings | `purchase_orders.approval_threshold_uzs` = 50 000 000 seeded; **no Settings screen field** | `database/seeders/SampleDataSeeder.php:1091` |
| Stock | `stock_balances` written only by `StockImporter` (checked: other users only read it). `StockAvailability` subtracts shipments 1C hasn't reflected; nothing for receipts | `app/Services/Pricing/StockAvailability.php` |
| Permissions | PO view: sales-manager, operator, finance, technical-service, purchase-manager; PO manage: purchase-manager; approve: admin only. GR view: operator, finance, purchase-manager; GR manage: purchase-manager. Equipment manage: technical-service, purchase-manager | `database/seeders/RolePermissionSeeder.php:101-172` |
| Seeder | sample POs (one foreign currency), receipts with `received_by = created_by = purchaser`, equipment rows created at receipt | `SampleDataSeeder.php:3404-3482` |
| Sidebar | no PO / GR sections; Suppliers sits in Sales "until a Purchasing group exists (S12)" | `config/crm.php:84,103` |

---

## 1. Findings ranked by business impact

| # | Finding | Impact | Ref |
|---|---|---|---|
| 1 | Foreign-currency POs need cents (USD 12.50), but every total rule is whole sums. Allowing foreign POs in S12 without cents gives wrong supplier totals and wrong matches in S13 | Wrong money owed to suppliers | G24, D1 |
| 2 | The 1C pusher sends only a status after the first push: a PO changed after approval never reaches 1C with its new lines; the per-status idempotency key makes 1C ignore a second push in the same status | 1C expects goods/prices that differ from the CRM | G27, C3 |
| 3 | Sales managers / operator / technical-service hold `purchase-orders.view` and would see purchase prices (our cost = margin) | Margin leak to clients | G2, D2 |
| 4 | "Nobody approves their own PO" vs a sole admin who creates a big PO | Either an admin can't buy, or the control has a hole | G11, D3 |
| 5 | Over-receipt / damaged goods / receipt cancel after 1C posted: no rules; receipt qty drives PO status and stock | Stock and PO status wrong; suppliers paid for goods refused | G15–G20b |
| 6 | Purchase manager orders **and** confirms arrival (accepted as weak point in October). S13 three-way match is the only control | Fraud path (pay for goods never received) | G18, D4 |
| 7 | Foreign suppliers have no STIR, so the 1C create-by-STIR push can't make them; their POs would wait for 1C forever | POs / receipts never reach 1C | G29 |
| 8 | Receipt lines carry no price; 1C needs a value to post a receipt, S13 needs PO-line price × received qty | 1C refuses / misvalues receipts | G26, G30 |
| 9 | `equipment` unique index counts soft-deleted rows and has no normalised serial (S10 deliveries normalise) | Serial re-entry blocked; "SN-1" vs "sn1" duplicates | G22, C5 |
| 10 | Threshold has no Settings field; empty setting behaviour undefined | Approval silently skipped or always required | G9 |

---

## 2. Status flows

### 2.1 Purchase order (`PurchaseOrderStatus`, fixed set)

| From → To | Trigger | Who | Rules |
|---|---|---|---|
| — → draft | New PO (two-step like orders: header → lines) | `purchase-orders.manage` (purchase-manager, admin) | Number `PO-YYYY-NNNNNN` taken at creation (like orders; internal number, gaps acceptable). Supplier eligibility G3. [Default] |
| draft → (deleted) | Delete | creator or admin, `.manage` | Only drafts never submitted; soft delete; gap in numbers accepted. [Default] |
| draft → approved | Submit, UZS total ≤ threshold | `.manage` | Auto-approved: `approved_at` set, `approved_by` null (CLAUDE.md). `submitted_by/_at` stored. Queued for 1C. [Rule + Default] |
| draft → pending_approval | Submit, UZS total > threshold | `.manage` | Totals and rate frozen; Telegram to admins; admin sidebar badge. [Default] |
| pending_approval → approved | Approve | `purchase-orders.approve` (admin), never the creator or submitter (G11) | Re-checks supplier eligibility; queued for 1C. [Rule + Default] |
| pending_approval → draft | Return for changes (comment required) | approver | Replaces a `rejected` status (none exists). History event `returned` (exists). Creator notified. [Default] |
| pending_approval → draft | Withdraw | creator | To edit before the admin acts. [Default] |
| approved → sent | Mark as sent (optional PDF download first) | `.manage` | Manual mark; becomes visible in the supplier's Mini App (already built). [Default] |
| approved / sent → draft | Reopen for changes (reason) | `.manage` | Only while no receipt exists (draft or posted). Clears approval; must be submitted again (threshold re-applied). If 1C has it, the next approval pushes an update (G27). Supplier's Mini App hides it meanwhile. [Default] |
| approved / sent → partially_received → received | **Derived** from posted receipts | system | received when every line's posted `qty_received` ≥ ordered; otherwise partially_received when any > 0. A cancelled receipt re-derives (can go back to sent/approved). Posting on an `approved` (not marked sent) PO is allowed; "sent" is implied and logged. [Default] |
| partially_received → closed | Close remaining (reason) | `.manage` | Short-close: open qty will never come. Only with ≥ 1 posted receipt and no draft receipt. [Default] |
| draft / pending_approval / approved / sent → cancelled | Cancel (reason) | `.manage` | Refused once any receipt is posted (use Close) or a draft receipt exists. If sent: reminder "tell the supplier". If 1C has it: "cancel it in 1C by hand" reminder (G28). [Default] |
| received / closed / cancelled | terminal | — | Header note and supplier ref still editable on received/closed (no 1C push for notes). [Default] |

### 2.2 Goods receipt (`GoodsReceiptStatus`: draft, posted, cancelled)

| From → To | Trigger | Who | Rules |
|---|---|---|---|
| — → draft | "Receive goods" on a PO in approved / sent / partially_received | `goods-receipts.manage` (D4) | Lines prefilled with open qty, editable down; number `GR-…` at creation. [Default] |
| draft → (deleted) | Delete | `goods-receipts.manage` | Soft delete. [Default] |
| draft → posted | Post | `goods-receipts.manage` | Under lock PO → lines: qty_received ≤ open qty (G16); serials complete (G21); `received_at` not in the future. Equipment rows created; PO status re-derived; queued for 1C. Not editable afterwards. [Default] |
| posted → cancelled | Cancel (reason) | admin only (reverses stock) | Refused if any of its serials left `in_stock`, or (S13) a supplier invoice line is matched to it. Equipment rows removed; PO re-derived (a `closed` PO stays closed). If 1C has it: "cancel it in 1C by hand" reminder. [Default] |
| draft → cancelled | not used | — | Delete instead. [Default] |

---

## 3. Gaps by area

### A. PO lifecycle

**G1 Who creates and edits.** Purchase manager and admin (`purchase-orders.manage`). Nobody else. [Default] Matches the October matrix.

**G2 Visibility and money on POs. [Decision D2]** Today five roles may view POs. Purchasing is a small shared function, so own-records scope adds little. But PO prices are our cost.
- A. **All viewers see all POs; prices, totals and line amounts only for admin, purchase-manager, finance; others see supplier, lines (product, qty, received), expected date, status** (same idea as "no money on delivery screens"). B. Everyone with view sees prices. C. Drop `purchase-orders.view` from sales-manager/operator/technical-service and show "expected" info only on product/order screens (G31).
- Recommended **A**: sales still learn when goods arrive, cost stays inside. No own-records scope (purchase managers cover for each other). [Default for the scope part]

**G3 Which suppliers.** `is_supplier`, `registration_status = approved`, not archived. **Blocked supplier**: no new PO and no submit/approve (block "stops new documents", CLAUDE.md, applied to suppliers by analogy); existing approved/sent POs can still be received. Foreign suppliers allowed (country + registration no.). Edge: a company that is both client and supplier blocked as a client (unpaid invoices) also stops purchasing from it; acceptable, it is one block flag. [Default]

**G4 What lines may hold.** Goods only: products with `external_1c_id`, not archived/deleted, `kind ≠ service`. No free-text lines, no services (freight, customs, installation): 1C can't put them into stock and S13 matches by product. [Default] Alternative: service lines that skip receipt (needs an S13 rule; parked).

**G5 Quantity.** Same rule as deliveries: whole numbers for `config/crm.php` `whole_number_units`, else 3 decimals. `min_order_qty`/`pack_qty` are sales fields; ignored. [Default]

**G6 Price and VAT.** Purchase price typed by the purchaser, incl. VAT (CLAUDE.md). Prefill = last price for the same product, supplier and currency on a non-cancelled PO, else empty (required > 0). VAT rate per line, default the product's `vat_rate`, editable (a non-VAT-payer supplier = 0%); foreign supplier default 0% (import VAT is paid at customs, outside the PO). `discount_pct` column not used in S12 (enter the net price). Totals via `DocumentTotals`. [Default]

**G7 Editing after approval.** Lines, supplier, currency, rate and warehouse editable only in draft. Approved/sent → "Reopen for changes" (§2.1) while nothing is received; re-approval decided by the threshold again. After any receipt: no line edits; less needed → Close remaining; more needed → a new PO. Header-only fields (expected date, supplier ref, internal note) editable until terminal without re-approval. [Default] This closes "total crossing the threshold after approval" by construction.

**G8 Duplicate products on one PO.** Same product again → qty + 1 on the existing line (as offers/orders). One line per product keeps receipts and S13 matching simple. [Default]

### B. Approval

**G9 Threshold value.** Admin edits it in Settings (new field in an existing Settings page; `settings.manage`). Empty or missing setting = **every PO needs approval** (fails closed). 0 = every PO. Compare strictly "above" (equal → auto). [Default]

**G10 Amount compared.** UZS total **incl. VAT** = `total × exchange_rate` of the PO's own rate (the model's doc block already says so). Incl. VAT because that is the cash that leaves. [Default] Alternative: excl. VAT (more usual in accounting policies); say if the company's policy is net.

**G11 Own PO and the sole admin. [Decision D3]** "Own" = `created_by` or `submitted_by`. Normally purchase manager creates, admin approves: no clash. The clash is an admin-created PO above the threshold.
- A. **Another admin must approve; if the creator is the only active admin, they may approve with a logged `self_approved` event and a visible badge** (same as price agreements `self_activated` and credit override D4 `self_override`). B. Never: an admin's large PO always needs a second admin (a second admin account must exist). C. Admin POs bypass approval.
- Recommended **A**, consistent with the two existing precedents.

**G12 Splitting to dodge the threshold.** A purchaser can split one 80 M purchase into two 40 M POs (auto-approved). Recommended: no rule in S12; list filter "Auto-approved" + supplier column so admin can review. Alternative: count the same supplier's auto-approved POs in the last 7 days towards the threshold. [Default]

**G13 Threshold changes while POs wait.** Decided at submit time. Pending stays pending if the threshold is raised (admin approves or returns); approved stays approved if it is lowered. [Default]

**G14 Notices.** Telegram (recipient's language) to every admin with Telegram on pending_approval; to the submitter on approve / return. Admin sidebar badge = pending_approval count. No supplier notice in S12. [Default]

### C. Goods receipts

**G15 Against a PO only, many per PO, partial allowed.** Schema already requires the PO (October default). Goods with no PO → create the PO first (small ones auto-approve). Receipt lines must point to a PO line (`purchase_order_item_id` NOT NULL, see C4). [Default]

**G16 Over-receipt. [Decision D5, low]** Supplier ships 1 010 rolls on a 1 000 PO.
- A. **Refuse above open qty**; the surplus is a new PO (or sent back). B. Tolerance (e.g. +2%) with a warning. C. Allow anything, flag it.
- Recommended **A**: S13 matches qty exactly (recorded rule), so anything over would block payment anyway.

**G17 Rejected / damaged on arrival.** `qty_rejected` = arrived but refused (not taken into stock, not sent to 1C as stock, reason required from a fixed list: damaged / wrong item / not ordered / other). Rejected qty doesn't count as received: it stays open on the PO for a replacement, or is short-closed. Damage found **after** posting = a 1C write-off / supplier claim, outside S12. [Default]

**G18 Who receives and posts. [Decision D4]** Today only purchase manager (+ admin) has `goods-receipts.manage`.
- A. **Purchase manager + admin (as today); the posting user is logged as `received_by`; S13 finance approval is the control.** B. Also operator (front desk / warehouse person) gets `goods-receipts.manage`. C. Strict: the PO's creator may not post a receipt on their own PO.
- Recommended **A** for now; choose B if an operator physically receives goods. C needs two purchasing people.

**G19 Different item received (substitution).** Not in S12: receive only the PO line's product; a substitute → reject the line ("wrong item") and handle with a new PO. Keep `is_substitution` column unused. [Default] Reason: S13 match is per product; 1C stock must be right.

**G20 Warehouse.** PO warehouse = `stock.default_warehouse_id`, receipt inherits it, not editable in S12 (one warehouse in use). Shown read-only. [Default]

**G20a Dates.** `received_at` defaults to now, may be back-dated, never future; warning if > 7 days back (1C period may be closed). [Default]

**G20b Cancel posted receipt.** Admin only, reason; refusals in §2.2; PO status re-derived; equipment rows hard-deleted (so the serial can be entered again, C5); 1C reminder if 1C had it. [Default]

### D. Serial numbers

**G21 Serials at receipt. [Decision D6]** `products.is_serialized` exists.
- A. **Required for serialized products before Post: one serial per unit received (scanner-friendly input, paste a list)**; creates `equipment` rows (`status in_stock`, `goods_receipt_item_id`). B. Optional (like S10 deliveries). C. Not captured in S12.
- Recommended **A**: the receipt is the only moment every unit passes a scanner; S14 warranty check and supplier warranty depend on it. Cost: slower receiving of large printer batches.

**G22 Uniqueness.** Unique per product + **normalised** serial (same normalisation as `delivery_item_serials`); duplicates inside the receipt and against existing equipment refused. Existing unit with that serial in `client_owned`/`sold` (trade-in, return) → refuse with a message; S14 handles. [Default]

**G23 Condition and supplier warranty.** Per receipt line: condition new (default) / used / refurbished. Used/refurbished units get a "pre-sale test required" mark only (S14 builds the ticket; CLAUDE.md `pre_sale_testing_required_for = used`). Optional "supplier warranty, months" per line → `supplier_warranty_until` = received date + months; empty = null (don't reuse the client `warranty_months`; the seeder does, see C7). [Default]

### E. Foreign currency

**G24 Cents. [Decision D1]** CLAUDE.md: only POs may be foreign currency; "cents later".
- A. **S12 supports foreign POs with 2 decimals on unit price, line totals and VAT for non-UZS (columns are already decimal(15,2)); UZS stays whole.** B. S12 UZS-only; foreign POs in a later session (the seeded foreign PO stays demo data).
- Recommended **A** if imports happen today (seed data suggests they do); otherwise B is cheaper.

**G25 Rate.** Manual entry: required when currency ≠ UZS, > 0, `exchange_rate_date` defaults to the PO date, UZS equivalent shown. Frozen at submit (reopen to change). UZS POs: rate null (CLAUDE.md); fix the schema default (C1). Currencies: config list USD, EUR, RUB, CNY. A central-bank feed (cbu.uz) is a later option needing approval. [Default]

**G26 What S13 needs from S12.** Per PO line: product, qty, unit price, VAT rate; PO currency + rate + date; per receipt line: PO line link, qty_received, qty_rejected, received date. The receipt value for 1C = PO line price × received qty in PO currency (sent in the payload, not stored; PO lines are locked once anything is received, G7, so the price can't drift). FX gain/loss belongs to S13 (invoice and payment rates). [Default]

### F. 1C

**G27 PO push.** Push on approved (create, with lines), then on content change after re-approval (update endpoint with the full document, like orders' `update`), idempotency key by version `purchase_order:{id}:v{n}` (like offers). Status changes sent/received are **not** pushed (1C derives receiving from its own receipts). Never sent: internal note, `order_item_id`, user ids. Waits with "Waiting for the supplier in 1C" (never flagged) until the supplier has `external_1c_id`; the run triggers the company create first (like S4 website offers). "1C problem" on the first failure. [Default]

**G28 PO cancel / close in 1C.** House pattern: cancellations are never sent, page reminds "cancel it in 1C by hand". [Default: follow it] Alternative: send closed/cancelled through the status endpoint (a PO isn't fiscal, and 1C's "expected supply" stays clean). Pick one; the current pusher does the alternative by accident (C3).

**G29 Foreign supplier in 1C.** No STIR → create-by-STIR impossible. Rule: a foreign supplier must be linked to its 1C card by hand (admin enters / the companies import brings its `external_1c_id`); until then its POs show "Waiting for the supplier in 1C" with that hint. [Default]

**G30 Receipt push.** Sent once on post (every minute while due, like shipments), key `goods_receipt:{id}`, never updated. Waits for the PO's 1C id ("Waiting for the PO in 1C", never flagged; the run pushes the PO first). Content: number, received date, supplier 1C id, warehouse 1C id, PO 1C id, supplier delivery note no., lines (product 1C id, qty_received, PO price, VAT rate, currency, rate), serials. Never: rejected qty, notes, condition. Cancel never sent (reminder). "1C problem" on the first failure. Rule to state to users: **receipts are entered only in the CRM**, never also in 1C (double stock). [Default]

Fields for the user to add to `.claude/integrations/1c-api.md` §8:

| Doc | Field | Meaning |
|---|---|---|
| PO create/update | number, date, supplier 1C id (or STIR), warehouse 1C id, currency, exchange_rate, exchange_rate_date, expected_at, supplier_ref, lines: product 1C id, qty, unit, unit_price (incl. VAT), vat_rate, line_total | 1C "Заказ поставщику" |
| PO response | 1C id, 1C number | stored |
| PO update | path with `{external_1c_id}` | re-approved changes |
| GR create | number, received_at, supplier 1C id, warehouse 1C id, PO 1C id, supplier_delivery_note, lines: product 1C id, qty, unit_price, vat_rate, currency, rate, serials[] | 1C "Поступление товаров" |
| GR response | 1C id, number; error text if 1C refuses | stored / flagged |
| Both | does 1C accept serial numbers? does it need a contract (договор) with the supplier? | open |

### G. Stock effects

**G31 "On order" information.** Shop: unchanged ("In stock" / "On order" only, no dates; never promise). CRM: product card and order editor stock hint show "Expected: N (PO-…, date)" from approved/sent/partially_received POs' open qty, for users with `purchase-orders.view`; order accept preview shows the same for backorder lines. No effect on availability. [Default] Alternative: park entirely.

**G32 Receipts and available stock.** A posted receipt is **not** added to available stock before 1C's stock sync brings it (conservative; 1C may refuse it). Backorder reservations were already full qty at accept, so nothing to move. Confirmed: no CRM code writes `stock_balances` except `StockImporter`. [Default]

**G33 Back-to-back link** (`purchase_order_items.order_item_id`). Not used in S12 (purchasing demand is deliberately not built); column kept. [Default]

### H. Documents and numbering

**G34 Numbers.** `PO-YYYY-NNNNNN`, `GR-YYYY-NNNNNN` via `DocumentSequence` (prefixes exist), taken at creation. [Default]

**G35 PO print/PDF for the supplier.** Language picked on the header (uz/ru/en, default ru for foreign suppliers, else uz; stored as `language`). Plain layout with Company details + logo (no offer templates), lines with prices and VAT per line, totals in the PO currency, expected date, delivery address = warehouse, supplier ref. No internal note, no contract line (no supplier contracts in the CRM). Watermark when cancelled; draft/pending_approval print watermarked "Not approved". [Default]

**G36 Receipt print.** Simple receiving sheet (no prices) for signature, optional in S12. [Default: build only if cheap]

**G37 History events** (`document_status_history`, `DocumentHistoryEvent`): PO submitted (exists), auto_approved, approved, self_approved (new), returned (exists), reopened (exists), sent, closed, cancelled, lines_changed (exists), receipt_posted / receipt_cancelled (on the PO, with GR number); GR posted, cancelled. [Default]

### I. Roles

**G38 Permission table** (✓ = allowed by permission; notes in brackets are policy rules).

| Action | admin | purchase-mgr | finance | operator | tech-service | sales-mgr |
|---|---|---|---|---|---|---|
| View POs | ✓ | ✓ | ✓ | ✓ (no prices, D2) | ✓ (no prices) | ✓ (no prices) |
| Create / edit draft / delete draft / submit | ✓ | ✓ | | | | |
| Approve / return | ✓ (not own, D3) | | | | | |
| Mark sent / reopen | ✓ | ✓ | | | | |
| Close remaining | ✓ | ✓ | | | | |
| Cancel PO | ✓ | ✓ | | | | |
| View receipts | ✓ | ✓ | ✓ | ✓ | | |
| Create / post receipt | ✓ | ✓ | | (only if D4 = B) | | |
| Cancel posted receipt | ✓ | | | | | |
| Edit threshold | ✓ | | | | | |

Seeder changes needed: none for the recommended defaults. D4 = B would grant the existing `goods-receipts.manage` to operator (operator 23 → 24; total permissions unchanged). "Admin only" receipt cancel and "not own" approval are policy rules. Sales-manager has no `goods-receipts.view`; fine. SoD unchanged: purchase-manager never gets `payments.manage` / `supplier-invoices.approve`. [Default]

**G39 Sidebar.** New group "Purchasing": Suppliers (moved from Sales), Purchase orders, Goods receipts (admin badge: pending approval). [Default]

### J. Scope boundary (out of S12, pm to confirm)

| Item | Why out |
|---|---|
| Supplier Mini App changes (confirm PO, delivery date, notices) | Section already lists POs; interaction is new scope |
| Purchasing demand from backorders / reorder points, back-to-back link UI | Recorded as not built |
| Supplier returns / claims (RMA) | Recorded as not built |
| Landed costs (freight, customs, ГТД), service lines on POs | Needs accounting rules; 1C owns cost |
| Supplier price lists, last-price history beyond prefill | Nice to have |
| Supplier invoices, OCR, three-way match, supplier payments, FX gain/loss | S13 |
| Equipment screens, pre-sale tickets, warranty | S14 |
| Central-bank rate feed | External call, needs approval |
| Multi-warehouse choice | One warehouse in use |

---

## 4. Schema gaps (edit the original `create_*` migrations, then `migrate:fresh --seed`)

| Table | Change | Why |
|---|---|---|
| `purchase_orders` | `exchange_rate` nullable (null for UZS) | CLAUDE.md rule (C1) |
| | `submitted_by`, `submitted_at`, `sent_at`, `closed_at`, `cancelled_at`, `cancelled_by` | Own-PO check, reports |
| | `language` char(2) | PDF |
| | `version` (for push key), `sync_attempts`, `sync_next_attempt_at` | 1C update + retries (as deliveries) |
| | index `(status, created_at)` or `(created_by, status)` | Lists, approval queue |
| `purchase_order_items` | unique `(purchase_order_id, product_id)` | One line per product (G8) |
| `goods_receipt_items` | `purchase_order_item_id` NOT NULL, `restrictOnDelete` | Every receipt line belongs to a PO line (C4) |
| | `condition`, `supplier_warranty_months` (nullable), `reject_reason` → fixed code + text | G17, G23 |
| `goods_receipts` | `posted_at`, `posted_by`, `cancelled_at/_by`, `sync_attempts`, `sync_next_attempt_at` | Audit, retries |
| `equipment` | `serial_normalized` + unique `(product_id, serial_normalized)`; hard delete on receipt cancel | C5 |

---

## 5. Conflicts with CLAUDE.md or the existing schema

- **C1** `purchase_orders.exchange_rate` NOT NULL default 1 (also on `supplier_invoices`), CLAUDE.md says null for UZS. Pick null; the model comment says "1 / null".
- **C2** Whole-sum rule (`DocumentTotals`, "Whole sum, half up") vs foreign POs that the seeder already creates (G24 / D1).
- **C3** `DocumentPusher` as used by `PurchaseOrdersPusher`: (a) sends `notes` and line `order_item_id` (orders/offers exclude notes); (b) after the first push sends only `{id, number, status}`, so line changes never reach 1C; (c) key `purchase_order:{id}:{status}` dedups a second push in the same status; (d) pushes `cancelled` (house pattern: cancellations never sent). Needs its own pusher like orders/deliveries.
- **C4** `goods_receipt_items.purchase_order_item_id` nullable + nullOnDelete contradicts "receipt against a PO" and breaks S13 matching if a PO line is ever deleted.
- **C5** `equipment` unique `(product_id, serial_number)` includes soft-deleted rows and isn't normalised, unlike `delivery_item_serials` (S10).
- **C6** `GoodsReceiptsPusher` has a status endpoint: a posted → cancelled receipt would be sent to 1C (house pattern says never; G30).
- **C7** Seeder sets `supplier_warranty_until` from the product's client `warranty_months` (`SampleDataSeeder.php:3479`); these are different things. Fine as demo data, don't copy into the service.
- **C8** Docs: CLAUDE.md Open Decisions says 1c-api.md §8 is "direction: TODO", but §8 already reads CRM → 1C for all three; `config/one_c.php:243,269` comments still say "direction TODO". Text clean-up only.
- **C9** October review: "Anything outside [the match] needs admin approval"; CLAUDE.md now says only finance approves supplier invoices. S13 topic, noted so S12 doesn't build either.

No conflict found with: PO / GR status sets, ULIDs, one `users` table, 1C as stock master, PO approval rule, SoD rule.

---

## 6. Decisions the user must make (most important first)

1. **D1 Foreign-currency POs in S12** (G24): A support with 2 decimals for non-UZS (recommended if you import now) / B UZS-only in S12.
2. **D2 Who sees purchase prices** (G2): A only admin, purchase manager, finance; others see POs without money (recommended) / B all viewers / C remove PO view from sales, operator, technical service.
3. **D3 Admin's own large PO** (G11): A another admin approves, a sole admin may self-approve with a logged mark (recommended, matches price agreements and credit override) / B always a second admin / C admin POs skip approval.
4. **D4 Who receives goods** (G18): A purchase manager + admin (recommended) / B also operator / C the PO's creator may not post its receipt.
5. **D6 Serial numbers at receipt** (G21): A required for serialized products, creates the equipment register (recommended) / B optional / C not in S12.
6. **D5 Over-receipt** (G16): A refuse above ordered (recommended, S13 matches qty exactly) / B small tolerance / C allow and flag.
7. **G28 PO cancel/close in 1C**: never sent + manual reminder (recommended, house pattern) / send closed and cancelled to 1C.
8. **G10 Threshold basis**: incl. VAT (recommended) / excl. VAT if company policy is net.

Everything else is a [Default] pm can adopt unless the user objects.
