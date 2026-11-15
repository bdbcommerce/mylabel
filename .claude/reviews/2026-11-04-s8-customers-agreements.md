# S8 review: Customers, suppliers, contacts, price agreements

business-analyst, 2026-11-04. Scope: roadmap S8 + "Decisions (user, 2026-11-04)". Review only; nothing here is decided until pm takes the **Decision for the user** items to the user.

Tags: **[Recorded]** = already decided (CLAUDE.md / roadmap), **[Default]** = recommended default the team can adopt unless the user objects, **[Decision]** = Decision for the user (questions in §9).

## 1. What exists today

| Piece | State | Where |
|---|---|---|
| `companies` (client/supplier/transport/other flags, status `active`/`blocked`, soft deletes, price type, payment terms, credit limit, manager, default contact, contract type) | Built schema | `database/migrations/2026_10_15_172410_create_companies_table.php`, `app/Models/Company.php`, `app/Enums/CompanyStatus.php` |
| Addresses, bank accounts | Schema only, no UI | `..._create_company_addresses_table.php`, `..._create_company_bank_accounts_table.php` |
| Contacts = users via `company_user` (role enum, position, `is_primary`, `can_order`, `status` active/pending); one primary company per user (generated column + hooks) | Built | `app/Models/CompanyUser.php`, `..._create_company_user_table.php`, `app/Enums/ContactRole.php` |
| `users.phone` unique (Telegram-verified, `phone_verified_at`), `users.email` unique nullable, `work_phone` free | Built | `database/migrations/0001_01_01_000000_create_users_table.php` |
| Client card: contract type, types card (Buyer/Supplier guards), registration, Telegram contacts | Built (minimal) | `app/Livewire/Crm/Clients/Show.php` |
| 1C company import: writes `external_1c_id, legal_name, short_name, tax_id, vat_code, is_client, is_supplier, phone, email` **and `price_type_id`** when 1C sends a price type; matches by 1C id, then STIR; **restores soft-deleted rows** | Built (not live) | `app/Services/OneC/Handlers/CompaniesImporter.php` |
| Price agreements: ULID, number `PA` via `DocumentSequence`, status enum, `approved_by/_at`, `valid_from`, `valid_to` nullable, 1C columns + `sync_state`; items with `price` (gross) and **`min_qty`** | Schema + resolver only, no UI | `app/Models/PriceAgreement.php`, `..._create_price_agreements_table.php`, `..._create_price_agreement_items_table.php` |
| Resolver: active + date in range; several active → latest `valid_from` + log warning; item with highest `min_qty <= qty` | Built | `app/Services/Pricing/PriceResolver.php:95-145` |
| Permissions: `customers.view/manage` (sales-manager, operator, admin), `suppliers.view/manage` (purchase-manager manage; finance/tech view), `price-agreements.view/manage` (sales-manager manage; finance view) | Built | `database/seeders/RolePermissionSeeder.php:94-175` |

Gaps found in existing code:
- `Clients\Show::saveTypes()` / `setContractType()` check only `customers.manage`, not the S8 edit scope (own or unassigned). A sales manager can change any client today.
- `price_agreement_items.min_qty` + resolver logic is a **quantity tier**, which CLAUDE.md forbids ("No quantity tiers").
- The 1C importer and the CRM both write `is_client`, `is_supplier`, `price_type_id`: last writer wins, silently.
- The importer restores a soft-deleted company, so a CRM "archive" would be undone the next time 1C sends that company.
- `companies.tax_id` is deliberately **not unique** (branches share a STIR, migration comment) vs the S8 decision "duplicate STIR refused".

## 2. Company fields: who owns what

Rule **[Default]**: a field 1C owns is read-only in the CRM once the company has `external_1c_id`, with a hint "Change in 1C". Before it's linked (CRM-created company waiting for create-by-STIR), the CRM may edit it. The CRM never pushes company *updates* to 1C (only create-by-STIR exists, `1c-api.md` §6b).

| Field | Owner | Who edits in CRM (within edit scope) |
|---|---|---|
| `legal_name`, `short_name`, `tax_id`, `vat_code`, `phone`, `email` | 1C | Only before 1C link; `customers.manage` (client) or `suppliers.manage` (supplier) |
| `is_client`, `is_supplier` | **Conflict** | **[Decision]** Default: importer may only switch a flag **on**, never off; the CRM types card controls removal (with the existing open-document guards) |
| `price_type_id` | **Conflict** | **[Decision]** Default: CRM-owned; importer fills it only when the CRM value is null. See §7: changing it is a money action |
| `is_transport`, `is_other` | CRM | `customers.manage` or `suppliers.manage` |
| `manager_id` | CRM | Admin reassigns; a sales manager may **Take** an unassigned client (row lock, like leads) **[Default]** |
| `contract_type` | CRM | `customers.manage` + scope [Recorded] |
| `payment_terms_days`, `credit_limit` | CRM | **[Decision]** Default: admin + finance only (they're credit risk, not sales) |
| `status` (active/blocked) | CRM | §5 |
| `default_contact_user_id`, `notes` | CRM | `customers.manage` + scope |
| Addresses | CRM **[Default]** (1C-api §6 marks address as TODO; revisit at S16) | `customers.manage`/`suppliers.manage` + scope |
| Bank accounts | **[Decision]** Default: 1C if 1C sends them, else CRM; changes on a **supplier** bank account only by finance/admin (payment-diversion fraud risk) | |
| Registration fields, `external_1c_id` | System | Nobody |

Edit scope [Recorded, roadmap S8]: sales managers see all clients, edit only `manager_id = me` or unassigned; admin/operator edit all. **[Default]** Apply the same scope to contacts, addresses, contract type and types card (fixes the gap in §1). Purchase managers edit all suppliers (no supplier scope) **[Default]**.

Create company [Recorded]: `customers.manage`, STIR required, approved at once, sales-manager creator = manager, pushed via create-by-STIR, duplicate STIR refused with a link. **[Decision]** branches: Default = refuse the duplicate in the CRM; admin may override with a reason ("branch"), because 1C and the schema already allow shared STIRs. Duplicate check includes soft-deleted companies (show "archived, restore?" instead of creating a second one) **[Default]**.

Change log **[Default]**: money/risk fields (price type, credit limit, payment terms, manager, status, bank accounts, flags) write a row to `document_status_history` on the company (`event` = `field_changed`, old/new in `meta`; needs a `company` morph alias). No new table.

## 3. Contacts

| Action | Rule |
|---|---|
| Add | Name, phone (+998, normalised to digits before the unique check), optional email, `contact_role` (required, default `other`), position, `can_order`, `work_phone`. Creates a user with the `customer`/`supplier` role per company type (`ParticipantRoles`), `phone_verified_at` null **[Default]** |
| Phone/email already exists | Participant user → "This person already exists: link to this company?" (shows their other companies). Staff user → refused (never staff + participant) [Recorded]. Never create a second user **[Default]** |
| Edit personal fields (name, phone, email) | They belong to the person, so they change for **every** company the person is in: show "Also a contact of X". Allowed for anyone who may edit one of their companies **[Default]**. A Telegram-verified phone (`phone_verified_at` set) is read-only in the CRM **[Default]**: it is the login/link identity |
| Edit link fields (role, position, `can_order`) | Per company |
| Primary company | Shown per contact ("primary here" / "primary at X"); change only via `User::makePrimaryCompany()` [Recorded]. **[Default]** any editor of either company may switch it |
| Default contact | Exactly one, must be an active contact (`Company::makeDefaultContact()` already enforces). Detaching it clears the field and asks to pick another **[Default]** |
| Detach | Model delete per link (never bulk `detach()`, which skips the primary-promotion hook) [Recorded gap]. User is **not** deleted; participant role re-synced; Telegram link kept. Existing documents keep their `contact_user_id`. Draft offers / `new` orders addressed to them: warning with count **[Default]** |
| Pending contacts (Mini App joins) | Shown read-only with "Open registration"; decided only in Registrations [Recorded] |
| Unverified number later shared in Telegram | The assistant bot links to the existing user with that phone and sets `phone_verified_at` **[Default]**; mismatched names are not merged automatically |

`can_order` has no effect anywhere yet. **[Default]** keep it, wire it in Mini App/storefront ordering later.

## 4. Supplier and transport flags

- One card for every company; sections appear by type **[Default]**: Client (price type, contract, terms, agreements, offers/orders), Supplier (bank accounts, POs), Transport (deliveries, S10).
- Card access: `customers.view` **or** `suppliers.view`; each role sees only the sections for its permission **[Default]**. Today purchase-manager has no `customers.view`, so it can't open the card at all.
- Supplier list: **[Decision]** Default = `/crm/suppliers`, same list component filtered `is_supplier`, gated `suppliers.view`, placed in Sales group until a Purchasing group exists (S12).
- Removing Supplier/Buyer keeps the existing guards [Recorded]; removing Transport: guard on open deliveries once S10 exists.
- At least one type ticked [Recorded].

## 5. Blocking and archiving

| Action | Who | Effect |
|---|---|---|
| Block (`active` → `blocked`) | **[Decision]** Default: admin + finance (credit stop). Reason required, history row | No new offers/orders, can't send drafts, public link shows closed notice, `new` orders can't be accepted, accepted orders can still be delivered/cancelled (existing `isActiveClient()` guards, review 2026-10-17 E11). Agreements unchanged. Not sent to 1C |
| Unblock | Same roles, comment | Reverses the above; links work again (computed live) |
| Archive (soft delete) | Admin only **[Default]** | Allowed only when no open documents (draft/sent offers, new/accepted orders, open POs, active agreements). Hidden from lists/pickers ("Archived" filter), restorable by admin. No hard delete in the UI |
| 1C sends an archived company | **[Decision]** Default: importer updates fields but does **not** restore; logs it. Today it restores |

`blocked` and archived are separate: blocked = "we don't sell to them now", archived = "gone/duplicate". No new status value needed.

## 6. Price agreements

### 6.1 Content
- Header: client (active approved buyer), number (`PA`, taken at draft creation), `valid_from` (default today), `valid_to`, notes (internal). Currency UZS only [Recorded].
- Lines: product (visible-or-not, any kind incl. services/SaaS), agreed price **incl. VAT**, whole UZS. One line per product per agreement **[Default]**. Show for reference the client's current price-type price and the discount %; **no hard floor** (no cost price in the CRM) **[Default]**; warn above a set discount % **[Decision]** (Default 20%).
- `min_qty`: conflicts with "No quantity tiers". **[Default]** hide it, always null; drop the column and the resolver branch in S8 (pre-production rule allows editing the migration).
- Archived/deleted product on an active agreement: line kept, marked like offers ("product archived"/"no longer available"); never added as new. `products` FK is restrict, so force-deleting a product used in any agreement fails, which is fine.

### 6.2 Statuses and transitions (recorded set kept: `draft/active/expired/cancelled`)

"Submit for activation" is **not** a status (the set is recorded). **[Default]** add `submitted_at`/`submitted_by` on the draft; a "Waiting for activation" badge and admin filter. "Scheduled" (active, `valid_from` in the future) is a derived label, not a status.

| From → to | Who | Guards / effect |
|---|---|---|
| (new) → `draft` | `price-agreements.manage` + edit scope on the client | `manager_id` = client's manager else creator (same rule as offers) |
| `draft` edit | Creator, agreement manager, admin | Any edit clears the submission |
| `draft` → submitted (flag) | Same | ≥1 line, dates valid |
| submitted → back to draft (return) | Activator | Comment required; history `event` (from = to = draft) |
| `draft` → `active` | Activator (**admin**, see §7), not the creator | Under company row lock: no overlap with another active agreement (§6.3); `valid_from` earlier than today is set to today; sets `approved_by/_at` |
| `active` → `expired` | System job | `valid_to < today` |
| `active` → `cancelled` | Activator role | Reason required. Ends it from today |
| `draft` → deleted | Creator/admin | Soft delete, number gap accepted **[Default]**; drafts never become `cancelled` |
| `active` edit | Nobody | To change prices: "Copy to new draft"; activating the copy ends the old one (`valid_to` = new `valid_from` − 1) in the same transaction |

Every status change and the submit/return events go to `document_status_history` [Recorded].

### 6.3 Dates and overlap
- One agreement **in force** per client per day **[Default]** (2026-10-15 review default; resolver already logs a warning when broken). Activation refuses overlap with another active agreement's date range, or offers "End the current one on D−1" (the replacement case).
- `valid_to`: **[Decision]** Default = required, prefilled `valid_from` + 12 months, max 24 months. Open-ended agreements are never reviewed.
- Pricing day = the document's date of re-pricing (today), as built.

### 6.4 Effect on open documents (prices are snapshots, review 2026-10-17 §3.4) [Recorded]
| Document | When an agreement starts/ends/is cancelled |
|---|---|
| Draft offer, `new` order | Non-manual lines re-price on the next save. **[Default]** show "Prices changed: agreement PA-… started/ended" listing changed lines, so it isn't silent |
| Sent offer | Frozen. Customer can still accept at the agreement price after it ended, because the offer is the commitment **[Default]**. Sending an offer whose `valid_until` is past the agreement's `valid_to` shows a warning, no block |
| Accepted/delivered order | Frozen |
| Cancel confirm | Shows counts of the client's draft offers / new orders that will re-price |

### 6.5 Expiry job and notices
- `price-agreements:expire` daily 00:10 (after `offers:expire`), history source system **[Default]**. Pricing is already correct without it (resolver checks dates); the job only fixes the status.
- List filter "Ends within 30 days" **[Default]**; Telegram notice to the manager 14 days before the end **[Decision]**.

### 6.6 1C
1C prices offers/orders from the lines the CRM pushes (prices included), so 1C does not need agreements to post documents. **[Decision]** Default = **not** pushed; leave `external_1c_*`/`sync_state` unused (or drop them). Push only if the user's 1C setup applies agreed prices itself (e.g. 1C "соглашения с клиентами").

### 6.7 Visibility
**[Decision]** Default: whoever can open the client card sees its agreements (consistent with "sales managers see all clients"); `/crm/price-agreements` list unscoped for admin and finance, others see all read-only and manage only in edit scope.

## 7. Segregation of duties

| Money lever | Risk | Recommended rule |
|---|---|---|
| Price agreement activation | Standing discount | New permission `price-agreements.activate`, admin only (57 → 58 after S6) rather than the `admin-only` gate, so a head of sales can get it later **[Default]**. Creator ≠ activator **[Decision]** (see Q3: needs a second admin or only sales-manager drafts) |
| Company price type (Client → Dealer/Integrator) | A larger discount than any agreement, and today any sales manager can change it through registration approval | **[Decision]** Default: changing a company's price type to anything but Client is admin-only (card and registration approve); sales managers request it with a note |
| Credit limit, payment terms | Credit risk | Admin + finance (§2) |
| Supplier bank account | Payment diversion | Finance/admin only; change logged (§2) |
| Block/unblock | Credit stop | Admin + finance (§5) |
| Manual line price on offers | Discount | Unchanged (shown as `manual`) [Recorded] |

## 8. Edge cases

| # | Case | Handling |
|---|---|---|
| E1 | Client manager changes | Existing agreements keep their `manager_id` (same as documents) [Recorded rule]; edit scope on the card follows the new manager |
| E2 | Two managers draft agreements for the same client | Allowed as drafts; overlap check at activation picks it up |
| E3 | Agreement for a blocked/archived client | Can't be created; existing ones keep running (no new documents anyway) |
| E4 | Product VAT rate changes during an agreement | Agreed price is gross and stays; net amount shifts. Accept **[Default]** |
| E5 | Client is both buyer and supplier | One card; supplier sections only for `suppliers.*` holders |
| E6 | Contact is staff in another role | Refused (staff + participant) |
| E7 | Same STIR on a pending Mini App company | Create refused with link to the pending registration |
| E8 | 1C sends a company with a STIR already used by two CRM rows | Importer picks the first unlinked one; log a warning **[Default]** |
| E9 | Activating while the client's other agreement was cancelled the same day | Allowed: cancelled ranges don't count for overlap |
| E10 | Agreement `valid_from` in the future, offer saved today | Not applied until that day (resolver by date) |
| E11 | Last company of a contact removed | User keeps no role (no `/crm` anyway), not deleted |
| E12 | Detaching the only contact of a client with sent offers | Allowed with warning; offer keeps the snapshot contact |

## 9. Questions for the user (one at a time, each with a default)

1. **1C vs CRM on client/supplier flags and price type** — who wins? *Default: 1C may only turn the flags on; price type is CRM-owned, 1C fills it only when empty.*
2. **Price type changes** — may sales managers set Dealer/Integrator prices on a client (card or registration approval)? *Default: no, admin only; sales managers keep Client and ask admin.*
3. **Self-activation** — may the admin who drafted an agreement also activate it? *Default: no (creator ≠ activator); requires sales managers to draft or a second admin. If there is only one admin, allow it but mark "self-activated" in history.*
4. **Agreement end date** — required? *Default: required, prefilled +12 months, max 24.*
5. **Quantity breaks in agreements** (`min_qty`) — remove? *Default: remove (matches "no quantity tiers").*
6. **Send agreements to 1C?** *Default: no; offers/orders already carry the prices.*
7. **Credit limit, payment terms, block/unblock** — who? *Default: admin + finance.*
8. **Duplicate STIR (branches)** — always refuse? *Default: refuse, admin may override with reason "branch".*
9. **Archived company sent again by 1C** — restore? *Default: no, keep archived and log it.*
10. **Supplier bank accounts** — who edits? *Default: finance/admin only, every change logged.*
11. **Supplier list in S8** — include `/crm/suppliers`? *Default: yes, same list filtered, `suppliers.view`.*
12. **Expiry reminder** — Telegram notice to the manager 14 days before an agreement ends? *Default: yes.*
13. **Discount warning** on agreement lines — threshold? *Default: warn above 20% below the client's price-type price, no block.*
