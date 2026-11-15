# S4 review: website requests on unverified companies

business-analyst, 2026-10-31. Scope: Quote List submit when no approved company matches by STIR or phone → `pending` company "from website, unverified" + customer-role contact (phone, no email) + numbered draft offer `source = website` (roadmap S4 Decisions).

Terms: **KYC / counterparty check** = confirming a new customer is a real legal entity before trading with it. **STIR** = Uzbek tax id (9 digits legal entity, 14-digit JShShIR for a sole trader).

## 1. What exists today (built)

| Piece | Behaviour that matters here | File |
|---|---|---|
| Pending company | `registration_status = pending`; excluded by `Company::activeClient()` scope and `isActiveClient()` | `app/Models/Company.php:108-130` |
| Offer create / save | `create()` and `update()` both call `activeClient()` → **a draft on a pending company cannot even be saved** | `app/Services/Documents/OfferWorkflow.php:48, 94, 459` |
| Offer send / accept | `ensureClientActive()` refuses both for a pending company | `OfferWorkflow.php:155, 229, 470` |
| Offer header picker | `activeClient()` → pending company not listed / rejected on apply | `app/Livewire/Crm/Offers/Concerns/EditsOfferHeader.php:76, 159` |
| Order create | `activeClient()` | `app/Services/Documents/OrderWorkflow.php:127, 462` |
| Verification queue | `RegistrationReview::approve/reject` (row lock, STIR check + "I checked" tick, manager pick, price type, history, lead convert); `registrations.approve` = admin + sales-manager | `app/Services/Registrations/RegistrationReview.php` |
| Registration row | `user_id` NOT NULL, `tax_id` **NOT NULL**, `telegram_account_id` nullable, no `source` column | `database/migrations/2026_10_21_090004_create_company_registrations_table.php` |
| Review notices | `NotifyRegistrationReviewed` → Telegram message (website contacts have no Telegram) | `RegistrationReview.php:124, 166` |
| Mini App submit | matches existing company by STIR **incl. pending** (approved first) and joins it | `app/Services/Registrations/RegistrationSubmitter.php:59-75` |
| 1C company create | skips non-approved companies; needs STIR | `app/Services/OneC/Handlers/CompanyCreatePusher.php:27, 35` |
| 1C offer push | every change → `markChanged()` → push; payload carries `company_external_id` (null here) + `company_tax_id` (unverified) | `app/Services/OneC/OfferSync.php:78`, `Handlers/DocumentPusher.php:134-135` |
| `users.phone` | **unique**, documented as "Telegram-verified"; assistant bot links a Telegram account to an existing user with that phone | users migration line 19-20, `app/Services/Telegram/AssistantChatHandler.php:104-136` |

## 2. (a) How staff verify the company

| Option | Reuse | SoD | Effort | Verdict |
|---|---|---|---|---|
| Client card | Little: no approve/reject service on the card; new buttons, new rules | Card editors = `customers.manage` (sales-manager, operator) | Medium, duplicates RegistrationReview | No |
| Inside the offer page | None; mixes counterparty check into a sales document; one company may have several website offers | Seller verifies own counterparty | Medium | No |
| **`/crm/registrations` queue** | High: approve/reject, STIR check, manager + price type pick, lock, history, pending badge, reject reasons | Same rule as Mini App (admin + sales-manager) | Low-medium (see changes) | **Recommended default** |

Needed changes for the queue route (implementer):
- `company_registrations`: add `source` (`mini_app` | `website`), make `tax_id` nullable (edit the create migration). Website submit creates one registration row per new pending company, `user_id` = the website contact, `telegram_account_id` null.
- `StirCheck::statusOf()` must handle "no STIR given" (treat as not found → tick required).
- `NotifyRegistrationReviewed` must no-op when there is no Telegram link; quick view shows "Call the client: +998…" instead of the message preview; reject reason still stored.
- Quick view shows source "Website" + link(s) to the draft offer(s); the offer page shows a banner "Client not verified yet" with **Open registration** (same pattern as lead page).
- On approve: website drafts of that company with `manager_id` null get the new company manager (registration approve already sets the company manager).
- On reject: website drafts of that company are soft-deleted (numbers not reused; never reached 1C, see c). **Recommended default.**
- Operator is in the unassigned "From website" queue but has no `registrations.approve`. **Decision for the user**: operator gets `registrations.view` only and hands over (default), or also `registrations.approve`. Note approve requires the manager to be admin/sales-manager, so an operator approver would still pick a sales manager.
- **Decision for the user**: STIR required to approve a website company? **Recommended default: yes** (staff obtains it by phone and enters it in the quick view): 1C company creation and later invoices need it; without it the company never reaches 1C.

## 3. (b) Send or order while pending

**Recommended default: no send, no order until approved** (already enforced by `ensureClientActive()`; keep it). But editing must work, otherwise the manager cannot re-price before verifying:
- Allow `update()` of a **website** draft whose company is pending, with the company locked (client cannot be changed while pending; changing it = verify or "belongs to existing company", see d6).
- Send button disabled with reason "Verify the client first" + fix button → registration quick view. Staff "Create order" from it is impossible anyway (needs `sent`).
- Offer `price_type_id` = Client at creation (company has none yet); approve picks the company price type; manager re-prices by changing the offer's price type (existing "re-price?" confirm).
- Direct orders for a pending company: impossible (picker + `OrderWorkflow::activeClient()`), keep.

## 4. (c) 1C for a draft on a pending company

**Recommended default: send nothing while the company is pending.**
- At website submit do not call `markChanged()` (leave `sync_state` null) or have `OfferSync::push()` skip offers whose company is not approved. Prefer a single guard in `push()` + `dueQuery()` so later edits during review also wait (offer shows "Waiting for client verification", not a 1C problem; the 24 h problem flag must not fire).
- On approve: queue the company create push (`CompanyCreatePusher` for that company, needs STIR) **then** `markChanged()` each website draft of the company. If 1C is not configured, behaviour is the existing "waiting".
- On reject: soft-delete the draft; `push()` already treats "deleted, never reached 1C" as synced with no call.
- Why: pushing now would send `company_external_id = null` and an unverified STIR, creating a counterparty in 1C (1C is master for companies) from an anonymous web form, and spam would reach 1C.
- Existing gap (not S4-specific): approved companies without STIR (lead "Create company") also push offers with a null 1C company id.

## 5. (d) Edge cases, ranked by impact

| # | Case | Recommended default | Type |
|---|---|---|---|
| 1 | **Phone ownership**: website phone written to `users.phone` (unique, "verified"). A stranger can type someone else's number; later the real owner's assistant-bot share-contact links to that user and inherits the pending link | Store it in `users.phone` (so matching and later Telegram linking work) and add `phone_verified_at` (null for website, set by assistant bot / CRM linking). Show "unverified" on contact | Decision for the user |
| 2 | **Phone or STIR matches an approved client, but the visitor is a stranger**: new contact is added to a real client | New person on a matched company = contact link `ContactStatus::Pending` (not active), not offered as Send recipient until the manager confirms; offer recipient defaults to the company default contact | Decision for the user (amends "new person = new contact") |
| 3 | Same STIR submitted again while its company is pending | Match the pending company too (approved first, then pending, like `RegistrationSubmitter`); add the offer to it, no second company, no second registration (one open registration per company) | Recommended default |
| 4 | Phone matches a contact whose primary company is pending | Reuse that user and that pending company (if no STIR or same STIR). Different STIR → new pending company, user linked as a non-primary contact | Recommended default |
| 5 | Concurrent double submit (double click, two tabs) | Atomic lock on normalised STIR and phone (`Cache::lock` or a lock row) around match-or-create; `lockForUpdate` on a missing row doesn't block inserts | Recommended default |
| 6 | Staff find the request is really an existing client (typo in STIR, other phone) | Registration quick view action "Belongs to existing company…": moves the website drafts + the contact to the chosen approved company, closes the registration as rejected-merged, deletes the empty pending company | Decision for the user (S4 or later; default S4, else duplicates pile up) |
| 7 | Phone belongs to a staff user | Never attach (staff + participant is forbidden, `assignRole` throws); create the pending company and offer with no contact, phone in the internal note, flag "number belongs to staff" | Recommended default |
| 8 | STIR shared by several approved companies (branches; `tax_id` not unique) | Take the oldest approved (as Mini App), internal note "STIR shared by N companies" | Recommended default |
| 9 | STIR matches a rejected company | Re-open it as pending (as `RegistrationSubmitter` does), new registration row | Recommended default |
| 10 | Sole traders: shop validates STIR as 9 digits; companies store 14-digit JShShIR too | Accept 9 or 14 digits | Decision for the user |
| 11 | Mini App registration later arrives for the same STIR | Existing code joins the pending company; approving that join approves the company: website drafts must then follow the approve hooks (manager, 1C). Put the hooks on the company becoming approved, not on the registration source | Recommended default |
| 12 | Draft clean-up while review is pending (archive 30 d, delete 60 d) | Keep clean-up; when the last website draft is deleted and the registration is still pending, leave it (staff reject) | Recommended default |
| 13 | Customer-role assignment on a pending contact | Mini App assigns participant roles only on approve. For consistency assign `customer` on approve, not at submit (no access difference in S4: everyone is a guest) | Decision for the user (roadmap says "customer-role contact") |
| 14 | Badges overlap: website registration counts in Registrations (pending) and "From website" (unassigned) | Accept the overlap; they are different jobs (verify vs price) | Recommended default |
| 15 | Inbound 1C companies with the same STIR as a pending website company | Importer should match on 1C id only and never adopt a pending row; check `CompaniesImporter` | Recommended default |

## 6. Status transitions (website request)

| From → To | Trigger | Who |
|---|---|---|
| — → company `pending` + registration `pending` + offer `draft` | Website submit | System (guest) |
| registration `pending` → `approved`, company → `approved` | Approve | admin, sales-manager (`registrations.approve`) |
| registration `pending` → `rejected`, company → `rejected`, website drafts soft-deleted | Reject | admin, sales-manager |
| offer `draft` → `sent` | Send | in-scope `offers.manage`, only after company approved |
| offer `draft` 1C push | company approved | System |
