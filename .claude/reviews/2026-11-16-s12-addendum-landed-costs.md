# S12 addendum: receipt approval + landed costs (2026-11-16)

Extends `2026-11-16-s12-purchase-orders-receipts.md` after the user's scope change (roadmap S12, Q13–Q19). Settled decisions are not reopened. **[Default]** = recommended, pm may adopt; **[Decision]** = the user should choose.
Terms: *landed cost* = purchase price + the share of extra costs (freight, customs, insurance) per unit. *Basis* = what an expense is split by. *Accepted qty* = `qty_received` (rejected qty excluded).

## 1. Approval flow (GR statuses stay draft / posted / cancelled)

"Waiting for approval" = draft with `submitted_at` set and `approved_at` null.

| From → To | Trigger | Who | Rules |
|---|---|---|---|
| — → draft | Receive goods | `goods-receipts.manage` (PM, admin) | As review §2.2. |
| draft → draft (waiting) | Submit for approval | `.manage` | Under lock: qty ≤ open qty, serials complete + unique, `received_at` not future. Telegram to every other admin with Telegram; admin badge. |
| waiting → draft | Withdraw | submitter (or admin) | Only before approval; clears `submitted_*`. |
| waiting → draft | Return for changes | `goods-receipts.approve`, comment required | Clears `submitted_*`, stores comment; Telegram to submitter. Expenses already entered stay (admin-only edit). |
| waiting → posted | Approve | `goods-receipts.approve`, not own (below) | Re-checks under lock (PO → lines): open qty, serial uniqueness against equipment, PO still receivable, by-hand splits still add up. Creates equipment rows, writes allocations, re-derives the PO, queues GR then expenses for 1C. Telegram to submitter. |
| draft (not waiting) → deleted | Delete | `.manage` | Withdraw first if waiting. |
| posted → cancelled | Cancel (reason) | admin | Review G20b + expenses marked cancelled; reminder lists the GR and each expense 1C number. |

- **While waiting** the PM edits nothing (qty, serials, notes read-only); to change, withdraw. The admin edits expenses only; wrong qty → Return (keeps "who counted" separate from "who approved"). [Default] Separation of counting and approving is the point of Q13.
- **Own receipt**: "own" = creator or submitter. Another admin approves; a sole active admin may approve, logged `self_approved` + badge. [Default] Same rule as PO D3; a receipt with expenses is now a money document.
- **PO derivation**: status from posted receipts only. Open qty for a new receipt = ordered − posted − draft/waiting receipts' qty (as pending deliveries). PO Cancel / Close / Reopen are refused while a draft or waiting receipt exists. [Default] Stops two parallel receipts over-receiving (D5).
- **Badges / notices**: admin badge "Goods receipts" = waiting count, plus a list chip "Waiting for approval", oldest first, with the age. No expiry. Waiting count is not merged with the PO pending badge. [Default]

## 2. Permission

New **`goods-receipts.approve`**, admin only (58 → 59 permissions; admin 58 → 59; other roles unchanged). [Default] Same pattern as `purchase-orders.approve` and `price-agreements.activate`, and it can be tested and revoked. Needed: `RolePermissionSeeder`, `RolesAndPermissionsTest` counts, CLAUDE.md counts + Admin-only list + Roles (qa-tester). `goods-receipts.manage` now means create / submit / withdraw / delete draft. **Money on receipts** (expenses, landed cost) uses the D2 rule: admin, PM and finance see it. Operator keeps `goods-receipts.view` but sees no money. This is a policy rule shared with POs, so no new permission. [Default]

## 3. Allocation math

| Point | Default | Reason |
|---|---|---|
| Value basis | PO unit price **excl. VAT** × accepted qty | Cost is net for a VAT payer; ratios differ from gross when line VAT rates differ (0% vs 12%). |
| Amount spread | Expense **net** (amount − VAT via `DocumentTotals`); the VAT is shown, not spread | Input VAT is recoverable, so it is not a cost. A 0% expense gives the same result either way. |
| Import VAT at customs | Not entered as an expense; customs duty/fee entered at 0% | It is recoverable and 1C books it from the customs declaration. Hint text on the form. |
| Qty basis | Accepted qty; warning (no block) when the receipt mixes units | Meaningless across pcs/rolls/m, but legal. |
| Weight basis | `products.weight` × accepted qty. **Refused** if any accepted line's product has no weight or weight 0; the message lists the products | A silent fallback would misstate cost. The admin picks another method. |
| By hand | Admin types incl.-VAT shares per accepted line, whole UZS ≥ 0. They must add up exactly to the expense amount; net per share is derived | The admin thinks in invoice amounts. |
| Rounding | Per expense: each line's share is a whole sum, half up. The remainder goes to the line with the largest basis (tie: first line). The sum equals the expense net exactly | House rule "whole sum, half up". |
| Excluded | Rejected qty; lines with 0 accepted get nothing | Not taken into stock. |
| Snapshot | Allocations stored at approval (basis + amount per line), not recomputed | `products.weight` is 1C-owned and may change. |
| Display | Per line: PO net unit price, expenses per unit, **landed unit cost (net)**, line landed total. Unit values rounded to whole sums for display, line totals exact. Label: "Estimate; 1C's cost is authoritative" | Q14: for information only. |

## 4. Edge cases

- **Several expenses of the same type**: allowed, each with its own method. Warning (no block) when the same provider + document no. already appears on another approved receipt. [Default] Covers two carriers and two customs payments.
- **One freight invoice for two receipts**: enter a share on each receipt (the warning above allows it). Expenses shared across receipts are parked. [Default]
- **Zero accepted qty** (everything rejected): may be approved **without expenses** only. Nothing goes to 1C, as with fully refused S10 deliveries. Freight for refused goods goes into 1C directly. [Default]
- **Basis total 0**: impossible by value (PO price > 0, G6) once something is accepted. Weight: refused as above.
- **Amount**: > 0, whole UZS. VAT rate from the existing VAT list. Type "other" needs text. Document date not in the future.
- **Return after expenses**: a by-hand split whose lines changed must be redone; Approve is refused until it adds up.

## 5. Provider

- Pickable companies: `is_transport`, `is_other` **or `is_supplier`** (the supplier often bills freight itself), approved, not archived. Or free text (customs post, a one-off driver). Exactly one of the two. [Default]
- Blocked provider: allowed with a warning. The expense records a cost already incurred; block stops new sales documents. [Default]
- 1C: a CRM-company provider without `external_1c_id` makes its expense wait: "Waiting for the provider in 1C" (never flagged). The run triggers create-by-STIR first; a foreign provider needs a manual link (as G27/G29). The receipt itself is **not** held. A free-text provider is sent as a name; whether 1C accepts that is a 1C question (below). [Default]

## 6. 1C payload

- **Separate push per expense** (1C "Поступление доп. расходов" / "Приобретение услуг", one counterparty per document). It is not part of the receipt push. [Default] Stock posts even when a provider is missing, failures stay independent, and it matches 1C's one-counterparty documents.
- Order: PO → (provider company create) → GR → expenses. An expense waits for the GR 1C id ("Waiting for the receipt in 1C", never flagged). Sent once, never updated. Key `goods_receipt_expense:{id}`. Every minute while due. "1C problem" on the first failure. Cancel is never sent (reminder). Expenses for CRM receipts are entered **only in the CRM** (no double cost in 1C).
- Fields for `.claude/integrations/1c-api.md` §8:

| Doc | Fields |
|---|---|
| Expense create | CRM id, GR 1C id + number, type code (+ text), provider 1C id / STIR / name, amount incl. VAT, vat_rate, vat_amount, currency UZS, document no. + date, allocation method, lines: GR line ref, product 1C id, basis, amount net |
| Response | 1C id, 1C number; error text |
| Open for the user | Does 1C use our split or its own method? Does it accept a free-text counterparty? 1C expense items (статьи затрат) per type → mapping in `config/one_c.php` |

## 7. Schema (edit original `create_*` migrations)

- `goods_receipts`: `submitted_by`, `submitted_at`, `approved_by`, `approved_at` (these replace the review's `posted_by/_at`), `returned_by`, `returned_at`, `return_comment`, `self_approved` bool. Index `(status, submitted_at)` for the badge.
- `goods_receipt_expenses` (auto-increment; a child row, like items): `goods_receipt_id` (restrict), `type` (`GoodsReceiptExpenseType`), `type_text`, `provider_company_id` (nullable, restrict), `provider_name` (nullable), `amount`, `vat_rate`, `vat_amount`, `allocation_method` (`ExpenseAllocationMethod` value/qty/weight/manual), `document_number`, `document_date`, `cancelled_at`, `created_by`, `updated_by`, `external_1c_id`, `external_1c_number`, `sync_state`, `sync_attempts`, `sync_next_attempt_at`, `synced_at`, timestamps.
- `goods_receipt_expense_allocations`: `goods_receipt_expense_id` (cascade), `goods_receipt_item_id` (restrict), `basis` dec(18,3), `amount` (incl.-VAT share, by-hand input), `net_amount`; unique `(expense, item)`.
- Cancelling an approved receipt **keeps** expense rows with `cancelled_at`, rather than deleting them: they leave the landed cost and show struck through. [Default] Satisfies Q17's "drops" and keeps the audit trail and the 1C numbers for the reminder.
- Factory + seeder: one waiting receipt, approved receipts with expenses by each method, one cancelled.

## 8. History and print

- GR events: `submitted` (exists), `withdrawn` (new), `returned` (exists, comment), approval = the draft → posted status row with expense summary in meta, `self_approved` (new, shared with POs), cancel = status row + dropped expenses in meta. Expense edits before approval aren't logged one by one. On the PO: `receipt_posted` at approval. [Default]
- Receipt print: receiving sheet without money (G36). Expenses and landed cost never printed in S12. [Default]

## 9. Changes to the earlier review

- **§2.2 / G18 (D4)**: replaced by §1 above. The PM no longer posts, and SoD improves (counter ≠ approver).
- **G16**: open qty counts draft and waiting receipts. **G20b**: plus expenses cancelled + expense 1C numbers in the reminder.
- **G30**: GR pushed on **approval**; content unchanged; expenses are a separate push (§6).
- **G26 / S13**: three-way match covers goods only. A supplier invoice that also bills freight needs S13 to match that line to a receipt expense (note for S13).
- **G37**: add `withdrawn`, `self_approved` on GR. **G14**: plus receipt badge/notices (§1).
- **G38**: "Create / post receipt" becomes "Create / submit receipt" (admin, PM). New rows: "Approve receipt + expenses" (admin, `goods-receipts.approve`, not own); "See expenses / landed cost" (admin, PM, finance).
- **§J**: landed costs removed from the out-of-scope list; service lines on POs stay out.

## Decisions the user must make

None blocking; every point above has a safe default. The user should fill in the three 1C questions in §6 (`1c-api.md` §8) before S16 live setup. Until then the CRM sends both the method and its split.
