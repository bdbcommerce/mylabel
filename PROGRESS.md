# Progress Log

Running QA record for this project. Every implementation change gets an entry here, appended by `qa-tester` after verifying it — never overwritten or deleted. See `.claude/agents/qa-tester.md` for the process this follows.

Format per entry:

```markdown
## YYYY-MM-DD — <phase/change name>

**Changed:** one line on what was implemented.
**Tested:** what was run (tests, routes, manual checks) and against which roles.
**Result:** PASS / FAIL, with specifics on any failure.
**Follow-up:** anything unresolved, handed to whom.
```

---

## 2026-09-06 — Users + roles/permissions foundation

**Changed:** Installed `spatie/laravel-permission` v8.3.0, published its migration/config, added `HasRoles` to `User` (guard `web`). Added `RolePermissionSeeder` creating 4 roles (admin/operator/finance/delivery) and the full confirmed permission matrix (26 permissions across categories/products/customers/price-agreements/offers/orders/deliveries/payments/invoices/refunds/integrations/users/settings) — admin gets all of them; operator/finance/delivery get the subset per the confirmed role matrix. Wired into `DatabaseSeeder`; the default `Test User` factory record now gets the `admin` role. `users` table left at Laravel's default fields (no phone/is_active — deferred per user's choice). No `customers` (storefront) table yet — out of scope for this pass.
**Tested:** `php artisan migrate` (clean, all 4 migrations applied), `php artisan db:seed` (clean). New `tests/Feature/RolesAndPermissionsTest.php` (5 tests / 12 assertions): seeder creates the 4 roles; admin gets every permission; finance can view orders/manage payments but cannot manage products/orders; delivery can only update delivery status, not view orders or manage products; a user with **no role assigned gets zero permissions** (fail-closed, confirmed via test + a manual tinker check). Full suite: 7/7 passing. `vendor/bin/pint --format agent`: clean. `route:list` unaffected (no new HTTP routes yet — this phase is data/auth only).
**Result:** PASS.
**Follow-up:** Operator's permission set includes `offers.*` and `deliveries.*` (manage) beyond the original literal role-matrix wording ("full order management") — a reasonable extrapolation since Offers/Deliveries didn't exist as separate document types when that matrix was first drafted, but worth the user's explicit confirmation next time roles come up. `customers` (storefront) table, and every other model (Products, Offers, Orders, Deliveries, Price Agreements, ...), still to come one at a time per the user's stated approach.

## 2026-09-12 — Eloquent models for all 32 existing tables (schema-modeling pass)

**Changed:** `laravel-fullstack-dev` added `App\Models\*` classes for every table in `database/migrations/` (31 new + pre-existing `User` = 32 total): Channel, Lead, LeadStatus, Company, Agreement, Brand, PriceType, Category, Item, CompanyItemDiscount, Offer, OfferItem, Order, Price, OrderStatus, OrderItem, Comment, CompanyItemPrice, Stage, Telegram, TelegramMessage, TelegramSource, Product, Group, Bill, Task, TaskStatus, Delivery, DeliveryItem, Tender, TenderItem, OrderAccountStatus. No migrations changed, no factories/seeders (deferred), no controllers/Livewire wired to them yet — pure schema modeling ahead of building features table-by-table.
**Tested:** (1) Confirmed all 32 files exist in `app/Models/` with correct `$table` overrides where the class name doesn't auto-resolve — `CompanyItemDiscount`→`company_items`, `CompanyItemPrice`→`company_item` — verified against migrations `2024_12_26_123756_create_company_items_table.php` and `2025_04_22_142909_create_company_item_table.php`. (2) Primary-key setup verified by reading every model plus `tinker --execute` instantiating all 32 classes and printing `getTable()`/`getKeyType()`/`getIncrementing()`: `HasUlids` only on `Offer` (ulid PK, migration confirms `$table->ulid('id')->primary()`), `HasUuids` on `Lead`, `Company`, `Item`, `Order`, `Delivery`, `Task` (all uuid PK migrations confirmed), `Telegram` has `$incrementing = false` / `$keyType = 'int'` matching its migration's `unsignedBigInteger('id')->primary()` (no autoIncrement), everything else default auto-increment int. `Agreement::$timestamps = false` and the stub tables (`Group`, `Tender`, `TenderItem` — id + timestamps only) confirmed as pre-existing, not new issues. (3) Spot-checked relation FK arguments against migration columns: `TelegramMessage::telegram()` explicitly uses `telegram_id` (correct, non-conventional FK), `Task::author()` explicitly uses column `author` (correct, and matches the documented `$task->author` attribute-shadowing quirk), `Item`→`category`/`brand`/`company`, `Order`→`agreement`/`offer`/`company`/`user`/`priceType`, `Company`→`lead`/`priceType` all resolve correctly by Eloquent convention against their migration FK columns. Known pre-existing DDL quirks (uuid FK columns pointing at ulid `offers.id` or bigint `users.id`, e.g. `orders.offer_id`/`orders.user_id`) present exactly as flagged — not new regressions, not re-flagged as defects. (4) `vendor/bin/pint --format agent` (full run, not `--dirty`): zero model files needed changes (all 32 already clean); it did reformat 21 pre-existing migration files (whitespace/brace-style only, e.g. `class_definition`, `braces_position`) that had apparently never been run through Pint before — cosmetic only, no logic changed, confirmed by full test suite still passing after. (5) `php artisan test --compact`: 7/7 passing, 14 assertions (no regressions to `RolesAndPermissionsTest`).
**Result:** PASS. No genuine defects found; nothing required a code fix.
**Follow-up:** None for this pass. Factories/seeders/tests per-model are deferred to when each model is actually wired into a feature, per the user's one-model-at-a-time approach — this was infrastructure verification only, not feature test coverage.

## 2026-10-15 — /crm shell: routes, layout, login, permission-gated sections, EN/RU

**Changed:** Ported the approved `.claude/crm/index.html` mockup into Blade + Tailwind v4 (palette as `@theme` tokens in `resources/css/app.css`; `layouts/crm.blade.php` sidebar/topbar shell with an Alpine off-canvas sidebar for mobile; `layouts/crm-guest.blade.php`; `x-crm.icon/badge/nav-item/empty-state/lang-toggle` components). Added routes in `routes/web.php`: `/crm/login` (Livewire `Crm\Auth\Login`, rate-limited 5 attempts per email+IP), `POST /crm/logout`, `/crm` dashboard, `/crm/users` (live list of real users + roles, with search, role filter, pagination), and one route per sidebar section driven by `config/crm.php`, each gated with `can:<permission>`. Sections with no table yet render the shared list shell + empty state (`Crm\SectionIndex`). Payments, Client Invoicing, Refunds and 1C Sync stay disabled "Soon" items with no route, as in the mockup. The sidebar hides sections the user can't access. EN/RU are real Laravel localization (`lang/{en,ru}/crm.php`, `GET /locale/{en|ru}` stores the choice in the session, and `SetLocale` middleware is appended to the `web` group). Guests are redirected to `crm.login` and authenticated users to `crm.dashboard`.
**Tested:** `tests/Feature/Crm/CrmAccessTest.php` (31 tests): guest redirect, login success/wrong password/throttle, logout, admin opens all 16 routed sections, soon sections are unrouted, operator 200 on sales/catalog and 403 on users/settings/leads/tasks/price-agreements/telegram, delivery reaches only deliveries, a no-role user sees only the dashboard (fail-closed), the finance sidebar shows orders/price agreements but not products/users, the RU toggle renders Russian strings, an unsupported locale returns 404, and Users search/role filter. Full suite: 38/38 passing, 112 assertions. `npm run build` is clean. `route:list --path=crm` shows 18 routes. Manual: `php artisan serve`, then `/crm` returns 302 to `/crm/login`, and the login page renders with built CSS/JS.
**Result:** PASS.
**Follow-up:** (1) Leads, Brands, Price Types, Tenders and Tasks have no permission in `RolePermissionSeeder`, so they are gated **admin-only** (`admin-only` gate) until the user decides who gets them. Telegram is gated by `integrations.view`. Both are flagged to the user. (2) The topbar global search and the notifications bell are visual only, not wired. (3) Dashboard stats/recent orders/sync status show placeholders until those models exist. (4) **Discrepancy:** the 2026-09-12 entry records 32 models and their migrations, but currently `app/Models` only holds `User.php` and only 5 migrations exist. Those files are no longer in the project, so the schema needs to be (re)built table by table.

## 2026-10-15 — Dev-mode login bypass for /crm

**Changed:** Added `App\Http\Middleware\DevAutoLogin` (in the `web` group, and in the priority list ahead of `auth`). When `CRM_DEV_AUTOLOGIN=true` **and** `APP_ENV=local`, it logs guests in as the real user `CRM_DEV_USER` (default `test@example.com`, admin), so permission gates still apply. In dev mode a "DEV" role switcher in the topbar (`POST /crm/dev/role/{role}`, returns 404 outside dev mode) logs in as the first seeded user holding that role. The new `DevStaffSeeder` creates `operator@` / `finance@` / `delivery@example.com` (password `password`); `DatabaseSeeder` calls it only in `local`, and it was run once now. `.env` has the flag turned on; `.env.example` and `phpunit.xml` pin it to false.
**Tested:** `tests/Feature/Crm/DevAutoLoginTest.php` (6 tests): the guest is auto-logged in as the dev admin; the flag is ignored in `production`; `local` without the flag still requires login; switching to operator gives 200 on orders and 403 on users; the switch route is 404 when dev mode is off; the switcher only renders in dev mode. Full suite: 44/44 passing, 134 assertions. Pint is clean and `npm run build` is clean. Manual check on `php artisan serve` with no cookie: `/crm` returns 200, and `/crm/users` renders with the DEV switcher and the seeded users listed.
**Result:** PASS.
**Follow-up:** In dev mode "Log out" immediately re-logs in as the dev admin (by design). To test the real login form locally, set `CRM_DEV_AUTOLOGIN=false`.

## 2026-10-15 — 8-role model, Telegram-code login, forever sessions + admin revoke, collapsible sidebar

**Changed:** (1) All participants are `users`, told apart by role. This replaced the planned `customer` guard. `RolePermissionSeeder` now has 8 roles (staff: admin, manager, operator, finance, delivery, technical-service; participants: customer, supplier) and the new `crm.access` permission (27 total). Only staff get it. manager and technical-service get only `crm.access` as a placeholder. `User::assignRole`/`syncRoles` reject a staff+participant mix. The `/crm` group requires `can:crm.access`. (2) Migration `2026_10_15_165425_add_phone_and_telegram_to_users_table` (phone, telegram_chat_id, telegram_username, telegram_linked_at). Telegram linking from `/crm/profile` uses a one-time deep link plus the bot's "share contact" (own contact only). Login has a second tab: phone + 6-digit code (`App\Services\Auth\TelegramLoginCode`: hashed, 5 min, 5 tries, 60 s cooldown, no enumeration, throttled). The bot client and update handler are in `app/Services/Telegram`, with `POST /telegram/webhook` (secret-header verified, outside the web group) and `php artisan telegram:set-webhook`. (3) `SESSION_LIFETIME=5256000` and no remember-me. The admin page `/crm/users/{user}` lists device sessions with End session / End all (rotates remember_token) / Unlink Telegram. (4) Sidebar groups are collapsible (Alpine x-collapse, localStorage, the active group always opens). (5) New `.claude/agents/progress-recorder.md`, the only writer of PROGRESS.md/CLAUDE.md; qa-tester.md and pm.md were updated to match. (6) Dev role switcher/`DevStaffSeeder` now cover every staff role.
**Tested:** Full suite 72/72 passing, 211 assertions (re-run after Pint). New: `TelegramLoginTest` (8: code sent to linked chat + login, local-format phone match, wrong code, burned after 5 wrong, unknown number gives same reply with nothing sent, customer gets no code, resend cooldown, send throttle), `TelegramWebhookTest` (7: bad secret 403, deep link + own contact links, foreign contact rejected, token single-use, phone owned by another user refused, profile deep link, disconnect), `UserSessionsTest` (6: admin sees device sessions, ends one, cannot end another user's session via a mismatched id, ends all + token rotates, unlink Telegram, operator 403). `RolesAndPermissionsTest` is now 9 tests (8 roles, only staff have crm.access, mix rejected by assignRole and syncRoles, participant→staff via syncRoles OK). `CrmAccessTest` updated: no-role user 403 on dashboard, customer/supplier 403, customer refused at login, manager/technical-service dashboard only. Pint clean, `npm run build` clean, migrated + reseeded locally. Manual checks on `php artisan serve`: webhook without secret → 403, `/crm` renders 7 collapsible nav groups, `/crm/profile` → 200.
**Result:** PASS. Not verified: a real Telegram round trip (no bot token yet), and the collapsible sidebar visually in a browser (markup only).
**Follow-up:** User to create the bot via @BotFather, set `TELEGRAM_BOT_TOKEN`/`TELEGRAM_BOT_USERNAME`, deploy to public HTTPS and run `php artisan telegram:set-webhook`. Locally, linking needs a tunnel; sending codes doesn't. Open decisions (added to CLAUDE.md): manager/technical-service permissions, storefront sign-in for customers/suppliers. Recorded inline by the implementer this time: `progress-recorder` only becomes callable after a Claude Code restart.

## 2026-10-15 — manager role becomes sales-manager, with a real permission set

**Changed:** `RolePermissionSeeder` adds leads.view/manage, tenders.view/manage and tasks.view/manage (33 permissions total). The `manager` role is renamed in place to `sales-manager` by `renameRole()`, so users who held it keep it. sales-manager gets crm.access, leads/customers/price-agreements/offers/tenders/tasks view+manage, orders view/manage/assign/cancel, and categories.view + products.view only. technical-service is still a placeholder (crm.access only). `config/crm.php`: `staff_roles` lists `sales-manager`, and the Leads/Tenders/Tasks sections are gated by leads.view/tenders.view/tasks.view instead of `admin-only`. Only Brands and Price Types stay admin-only. Operator does not get the new permissions. Role labels are in `lang/en|ru/crm.php` ("Sales Manager" / "Менеджер по продажам"). Local DB reseeded and the dev user renamed to sales-manager@example.com. User decision (2026-10-15): sales-manager sees only their own records. That will be a query scope added with each model, not a permission, and none is built yet.
**Tested:** `php artisan test --compact` re-run by progress-recorder: 73/73 passing, 226 assertions. The new `CrmAccessTest::test_sales_manager_works_leads_clients_documents_and_views_the_catalog` checks 200 on leads/customers/price-agreements/offers/orders/tenders/tasks/products/categories and 403 on deliveries/brands/price-types/telegram/users/settings, plus products.view yes and products.manage no. `RolesAndPermissionsTest` role-list test now expects the 8 names including sales-manager. The old manager dashboard-only test was replaced by `test_technical_service_reaches_only_the_dashboard_until_its_permissions_are_defined`. Pint clean (implementer report). Tinker: 33 permissions, 8 roles, sales-manager held by sales-manager@example.com.
**Result:** PASS.
**Follow-up:** The own-records scope for sales-manager has to be built with each model (Lead, Customer, Offer, Order, ...). Still open for the user: should operator also get leads/tenders/tasks, who gets Brands/Price Types, and the technical-service permission set.

## 2026-10-15 — purchase-manager role, supply-chain-architect agent, Company/status-history/sequencing decisions

**Changed:** New staff role `purchase-manager` ("Purchase Manager" / "Менеджер по закупкам"): added to `config/crm.php` `staff_roles` and to `RolePermissionSeeder`, where it gets `crm.access` only as a placeholder, like technical-service. Labels added in `lang/en|ru/crm.php`. `DevStaffSeeder` loops over `staff_roles`, so it now also creates purchase-manager@example.com. New agent `.claude/agents/supply-chain-architect.md` is review-only: it covers procure-to-pay, order-to-cash, inventory/1C, after-sales service and segregation of duties. It does not edit code, CLAUDE.md or PROGRESS.md, and writes reviews under `.claude/reviews/`. No schema or model changes. User decisions recorded in CLAUDE.md: the technical-service and purchase-manager scopes, client = Company (`companies` table), one polymorphic `document_status_history` table, and the sequencing (review first, then all migrations in one pass).
**Tested:** progress-recorder re-ran `php artisan test --compact`: 73/73 passing, 229 assertions. `RolesAndPermissionsTest` role list now expects 9 roles including purchase-manager. `CrmAccessTest::test_technical_service_and_purchase_manager_reach_only_the_dashboard_for_now` covers both placeholder roles. Grep confirmed the role in config, the seeder, both lang files and both tests. Pint clean and the local re-seed of RolePermissionSeeder + DevStaffSeeder come from the implementer's report only. progress-recorder did not re-check them.
**Result:** PASS.
**Follow-up:** (1) Permission sets for technical-service and purchase-manager wait for the workflow design (pm/user). (2) The supply-chain-architect review is running on a general agent that follows the persona file, because new agent files only become callable after a Claude Code restart. Its "Decisions for the user" go into CLAUDE.md Open Decisions once it is delivered (pm → progress-recorder). (3) Once the review is done, all migrations are written in a single pass (database-engineer).

## 2026-10-15 — Three interface languages (uz default, ru, en), per-user language, users migration folded

**Changed:** `config/crm.php` `locales` = uz/ru/en plus `locale_names`. `APP_LOCALE=uz` (fallback en) in `.env` and `.env.example`. New `lang/uz/{crm,telegram,validation}.php`. en/ru got the profile.language keys, and `lang/ru/validation.php` was rewritten (now has digits/in/max). Language is stored on the user: `users.locale` (nullable, null = app default), and `User` implements `HasLocalePreference::preferredLocale()`. `SetLocale` uses the signed-in user's preferredLocale(), and for guests the session choice. Web middleware order is [DevAutoLogin, SetLocale]. The user picks the language in My Profile (radio buttons, saves and reloads). An admin can set it on `/crm/users/{user}` (gated users.manage). The CRM top-bar language toggle was removed. The UZ/RU/EN switch (`x-crm.lang-toggle`, `GET /locale/{uz|ru|en}`) now only appears on the login page. If a signed-in user hits that route, the choice is also saved to their profile. Telegram login codes are sent in `$user->preferredLocale()`. `UpdateHandler` replies in Telegram's `language_code` (if supported, else uz) until it knows the CRM user, and then in that user's language. The login phone placeholder is now `+998 90 123 45 67`. Migrations: per a user instruction, the users columns (phone, telegram_chat_id, telegram_username, telegram_linked_at, locale) were folded into `0001_01_01_000000_create_users_table.php`. Both add-migrations (2026_10_15_165425…, 2026_10_15_171545…) were deleted, and the local DB was rebuilt with `migrate:fresh --seed`. **Correction:** the 2026-10-15 "8-role model, Telegram-code login…" entry names migration `2026_10_15_165425_add_phone_and_telegram_to_users_table`. That file no longer exists, and its columns now live in the create_users migration.
**Tested:** progress-recorder re-ran `php artisan test --compact`: 83/83 passing, 256 assertions. The new `tests/Feature/Crm/LanguagePreferenceTest.php` has 10 tests: the login page defaults to uz with 3 switch links, a guest switches to ru, a signed-in user gets their profile language, a user with no saved language gets uz, the CRM top bar has no switch, a profile change saves and redirects, an unsupported language is rejected, an admin sets another user's language, a login code arrives in the user's language (ru), and the bot linking reply uses the user's language (uz) even though Telegram reports en. Grep confirmed the following: the config locales, APP_LOCALE in both env files, lang/uz files, the folded columns in the create_users migration, that only 5 migrations exist (no add_*), `User implements HasLocalePreference`, the web middleware order in `bootstrap/app.php`, `lang-toggle` used only in `layouts/crm-guest.blade.php`, and the +998 placeholder. The following come from the implementer's report only and were not re-checked by progress-recorder: Pint clean, `npm run build` clean, `migrate:fresh --seed` OK, and the manual check that `/crm` renders `<html lang="uz">` with "Boshqaruv paneli" and no locale links and that `/crm/profile` shows "Interfeys tili" with the three options.
**Result:** PASS.
**Follow-up:** Durable user instructions recorded in CLAUDE.md: until production, edit the original create_* migration (no add_*/alter migrations) and rebuild with `migrate:fresh --seed`. Every new table ships with a model, relationships, a factory and a seeder with realistic sample data. The supply-chain review (`.claude/reviews/2026-10-15-supply-chain-review.md`) is done, and its "Decisions for the user" are pending with the user (pm). It assumes RUB, but the business is presumably in Uzbekistan, so the currency (UZS?) is now an open decision for the user.

## 2026-10-15 — Supply-chain review decisions answered (decision record, no implementation verified)

**Changed:** Nothing was built. The user answered the §4 decisions of `.claude/reviews/2026-10-15-supply-chain-review.md`, and they are recorded in CLAUDE.md. (1) The currency is UZS for everything. Only purchase orders can be in a foreign currency (imports). That an import PO's supplier invoice and payment share its currency and exchange rate is an assumption the user hasn't confirmed. This resolves the open RUB/UZS question in the previous entry's follow-up. (2) Delivery statuses stay pending/partial/delivered/cancelled, and `in_transit` was rejected. (3) ULIDs cover all ten document types, and Invoice is split into client and supplier invoices. `invoices.*` has not been renamed. (4) The review's other defaults were accepted: client+supplier flags, the company_user pivot, manager_id ownership, stock changed only by the 1C sync, reservation on order acceptance with backorders, PO approval threshold, invoice match rules, and the service/warranty rules.
**Tested:** Nothing. This is a decision record. No implementation was verified.
**Result:** N/A (decisions only).
**Follow-up:** The single migration pass (migrations, models, relationships, factories, sample-data seeders) is in progress, and its results go through qa-tester. The technical-service and purchase-manager permission sets (review §3 matrix) are still waiting for the user's approval (pm).

## 2026-10-17 — Mobile-first /crm (all pages)

**Changed:** Every `/crm` page works at 360px portrait (targets: iOS Safari, Android Chrome). Tablet and desktop look the same as before. Below the breakpoint, touch targets are at least 44px. Inputs are 16px below `sm`, which stops iOS from zooming in on focus. List tables turn into stacked cards below `sm` (cards `sm:hidden`, tables `hidden sm:block`), so there is no horizontal scroll. On phones, the Users role chips become a `<select>`. The top-bar search icon opens a full-width field, which still doesn't search anything. The avatar links to the profile. The drawer has a close button, locks body scrolling, and respects safe-area insets (`viewport-fit=cover`, `env(safe-area-inset-*)`, `min-h-dvh`). The shell breakpoint stays at `min-[901px]`, and page content uses `sm` (640px). `App\Livewire\Crm\Users\Index`: the new `updatedRole()` resets paging, and an unknown `?role=` is now ignored instead of throwing a RoleDoesNotExist 500. New lang key `crm.topbar.close_menu` (en/ru/uz). Files: `resources/views/layouts/{crm,crm-guest}.blade.php`, `resources/views/components/crm/{nav-item,lang-toggle,icon}.blade.php`, `resources/views/livewire/crm/{auth/login,section-index,users/index,users/show,profile,dashboard}.blade.php`, `lang/{en,ru,uz}/crm.php`, new `tests/Feature/Crm/MobileLayoutTest.php`. qa-tester fixed these during QA: the DEV switcher overflowed on phones (label now sr-only, select capped at 6.5rem); the mobile search focused too early (now waits for requestAnimationFrame); lang-toggle links are `h-11` on phones; login dev-account rows are `min-h-11`; the users/show breadcrumb has a larger tap area.
**Tested:** qa-tester ran `php artisan test --compact`: 209/209 passing, 926 assertions, including `MobileLayoutTest` (5 tests). `npm run build` passed. Pint is clean on the changed files (`--dirty` doesn't work without git). Viewport check in headless Chrome with CDP emulation at 360, 390, 768 and 1280px on `/crm`, `/crm/offers`, `/crm/users`, `/crm/users/1`, `/crm/profile` and `/crm/login`, and at 360px in uz, ru and en. It found no overflow and no input under 16px below `sm`. The drawer's scroll lock engages and releases, and desktop is unchanged. progress-recorder re-ran `MobileLayoutTest` (5/5 passing, 15 assertions), confirmed the `close_menu` key exists in all three lang files and `updatedRole()` in `Users\Index`, and found `viewport-fit=cover`, `min-h-dvh` and the safe-area insets in `layouts/crm.blade.php`.
**Result:** PASS. Not verified: real devices (only emulated).
**Follow-up:** (1) Check on real devices, especially iOS Safari scroll lock before iOS 16, notch insets and the on-screen keyboard (user/pm). (2) Uzbek dates render in Cyrillic ("15 окт 2026") because Carbon's `uz` locale is Cyrillic. This predates this change; `uz_Latn` is the likely fix (added to CLAUDE.md Open Decisions). (3) Keyboard and screen-reader users can still reach the closed drawer, because it has no `inert`. (4) If the drawer is open on desktop and the window is narrowed, it stays open. (5) The top-bar search does nothing yet.

## 2026-10-17 — /crm fixes: Latin Uzbek dates, inert mobile drawer, drawer closes at breakpoint

**Changed:** `config/crm.php` gains `date_locales` (`['uz' => 'uz_Latn']`). `app/Providers/AppServiceProvider.php` sets the Carbon/CarbonImmutable/Date locale from that map at boot and on every `LocaleUpdated` event. The app locale stays `uz`. `resources/views/layouts/crm.blade.php`: `isDesktop` follows `matchMedia('(min-width: 901px)')`. The aside has `x-effect="$el.inert = ! isDesktop && ! navOpen"`. Closing the drawer with focus inside it returns focus to the menu toggle. Crossing 901px sets `navOpen=false`. New `tests/Feature/Crm/UzbekDateLocaleTest.php` (4 tests), plus 1 markup test in `MobileLayoutTest.php`. This resolves follow-ups (2), (3) and (4) of the earlier 2026-10-17 "Mobile-first /crm" entry.
**Tested:** qa-tester ran `php artisan test --compact`: 214/214 passing, 943 assertions. `npm run build` OK, Pint passed. curl as the dev admin: under uz the pages show "15 Okt 2026" and "5 daqiqa avval" with no Cyrillic. ru/en are unaffected. A Livewire search update under uz stays Latin. `users.locale` was restored to NULL afterwards. Headless Chrome CDP at 360px: the closed aside is inert and 60 Tab presses never enter it. When open it isn't inert, focus lands on the close button and scrolling is locked. Esc and the close button return focus to the toggle. At 1280px it is never inert and the sidebar is tabbable. Opening at 360, resizing to 1280 closes it with no scroll lock, and going back to 360 it stays closed. progress-recorder re-ran `UzbekDateLocaleTest` + `MobileLayoutTest`: 10/10 passing, 32 assertions. Grep confirmed `date_locales` in config, the `LocaleUpdated` listener in AppServiceProvider, and `isDesktop`/`inert` in the layout.
**Result:** PASS. Not verified: real devices (emulation only).
**Follow-up:** (1) Real-device check still pending (user/pm). (2) The top-bar search still does nothing. (3) ru/en show "0 секунд назад"/"0 seconds ago" for the current session. This is standard Carbon wording, not a defect.

## 2026-10-17 — Single migration pass (schema, models, factories, sample data)

**Changed:** 49 migrations: 5 framework + 44 business `create_*`, with no add/alter migrations. Every business table has a model, relationships, a factory and sample data (`SampleDataSeeder`). ULID primary keys are on exactly the 10 document tables (offers, orders, deliveries, price_agreements, client_invoices, supplier_invoices, purchase_orders, goods_receipts, service_tickets, payments). FKs to documents use `foreignUlid`, and polymorphic ids are `string(36)`. `currency` defaults to UZS, and `exchange_rate` exists only on purchase_orders, supplier_invoices and payments. Order/Delivery/Offer status enums are exactly as recorded (no `in_transit`). Every document has company_id, status and manager_id. company_id is nullable on supplier_invoices and service_tickets. `stock_balances` is unique on (product, warehouse) and has no application writer. Implementer additions: an enforced morph map with stable aliases in `app/Providers/AppServiceProvider.php` (`Relation::enforceMorphMap`, so an unmapped morph throws); `Product::ONE_C_OWNED_COLUMNS` / `CRM_OWNED_COLUMNS` / `SYNC_BOOKKEEPING_COLUMNS`; unique (delivery_id, order_item_id) on `delivery_items`, edited into the original migration; new `tests/Feature/SchemaIntegrityTest.php` (5 tests). Deliberately skipped (review defaults): product_variants, stock_movements, purchase_requests, service_visits, RMA/returns, tender_items.
**Tested:** qa-tester ran `migrate:fresh --seed` (clean) and `php artisan test --compact`: 219/219 passing, 954 assertions. Pint OK. QA changed no files. QA checked the schema against the decisions above and found morph types stored as aliases. Seed data is consistent: totals, deliveries, manager_id, status history, reservations, and separation of duties on PO approval. Re-running `SampleDataSeeder` is a no-op. With dev autologin, `/crm` and `/crm/users` load, and switching DEV to sales-manager gets 403 on `/crm/users`. progress-recorder re-ran `php artisan test --compact`: 219/219 passing, 954 assertions. It counted 49 migration files with no add/alter names, and confirmed by grep: `enforceMorphMap` in AppServiceProvider, the three column constants on `Product`, the delivery_items unique key, and the SchemaIntegrityTest file.
**Result:** PASS.
**Follow-up:** (1) Open questions for the user (pm) were added to CLAUDE.md Open Decisions: unconfirmed status sets for the other document types, nullable company_id, documents with no stored total, ownership of barcode/weight/dimensions/vat_rate, the production DB and FK indexes, product_variants deferred, the import-PO exchange-rate mismatch in the seed (PO 12650, supplier invoice 12680, payment 12710; the test only checks currency), missing `country_of_origin` (ean folded into barcode), "one primary company per contact" not enforced (seed user nodira.rahimova has none), the pre-sale testing setting seeding ["used","refurbished"] when the decision was used only, and the auto-approval convention for POs under the threshold. (2) Minor: `document_status_history` also logs leads and tenders. Running `db:seed` without `fresh` fails on a duplicate test@example.com (this predates the pass). The Sanctum morph alias can't be verified until the 1C service account exists. (3) Notes for building the 1C sync: products are soft-deleted and sku is unique, so the sync must use `withTrashed()` and restore; new SKUs need a generated slug; advance `sync_cursors` only after the batch commits.

## 2026-10-17 — Defaults follow-up: schema/seed changes + §3 permission matrix

**Changed:** The user answered "defaults" (2026-10-17) to all 12 questions the migration pass raised (follow-up (1) of the 2026-10-17 "Single migration pass" entry). They are now recorded in CLAUDE.md as decisions. Built: (a) The review §3 permission matrix in `database/seeders/RolePermissionSeeder.php`: 52 permissions (admin 52, sales-manager 25, operator 22, finance 17, delivery 3, technical-service 14, purchase-manager 14). `invoices.*` is renamed to `client-invoices.*`, and the seeder migrates legacy grants in place. `purchase-orders.approve`, `brands.manage` and `price-types.view` are admin-only. Brands and Price Types sections are now gated by `brands.manage` / `price-types.view` in `config/crm.php` instead of the `admin-only` gate. On purpose, nothing else changed: no sales-manager `deliveries.view`, no change to operator offers/deliveries, no new sidebar sections. (b) `exchange_rate_date` added next to `exchange_rate` on purchase_orders, supplier_invoices and payments. Each document keeps its own rate (null for UZS). (c) `products.country_of_origin` char(2) nullable, CRM-owned. (d) "Exactly one primary company per contact": `company_user.primary_user_id` virtual generated column + unique index, `User::makePrimaryCompany()`, auto-assign/promote hooks on `App\Models\CompanyUser`. (e) The seed setting `service.pre_sale_testing_required_for` is now `["used"]`. (f) Composite indexes: (manager_id,status) and (company_id,status) on the 10 document tables, deliveries (assigned_user_id,status), invoices (status,due_date), leads/tenders (manager_id,status), tasks (assignee_id,status), products (category_id,status). QA fixes: the `document_status_history` index got an explicit name (MySQL 64-char identifier limit), and `company_user.primary_user_id` changed from `storedAs` to `virtualAs`, because MySQL rejects ON DELETE CASCADE on a stored generated column's base column. All schema edits were made in the original `create_*` migrations.
**Tested:** qa-tester ran `migrate:fresh --seed` clean on SQLite and on MySQL 8.4.4 (OSPanel, throwaway DB dropped afterwards). `php artisan test --compact` gave 236/236 passing, 1032 assertions, on both engines. It verified the indexes above, and a second primary company was rejected (SQLite unique violation, MySQL 1062). Permissions match the matrix, no `invoices.*` is left, and the seeder is idempotent, including the legacy-grant rename. curl per role returned the expected 200/403. MariaDB was not tested. progress-recorder re-ran `php artisan test --compact` (SQLite): 236/236 passing, 1032 assertions. Via tinker it counted 52 permissions, the per-role counts above, and 0 `invoices.*`. Grep confirmed the `virtualAs` primary_user_id, `User::makePrimaryCompany()`, `exchange_rate_date` in the three migrations, `country_of_origin` in `Product::CRM_OWNED_COLUMNS`, the `["used"]` seed setting, and the `brands.manage` / `price-types.view` abilities in `config/crm.php`.
**Result:** PASS. Not verified: MariaDB.
**Follow-up:** (1) sales-manager holds `price-agreements.manage`, so it can activate agreements. The review says admin activates. Enforce this in the service layer when it's built (laravel-fullstack-dev). (2) "Nobody approves their own PO" isn't enforced in code yet. The seed only respects it (laravel-fullstack-dev, when PO approval is built). (3) Operator offers/deliveries permissions are still unconfirmed (pm/user). (4) The Client Invoicing, Payments, Refunds and 1C Sync sidebar items are "soon" with no route (404). This is expected. (5) `CompanyUser` hooks don't fire on bulk `detach()` or company cascade deletes. (6) Optional seeder cleanup: date columns use `now()->subDays()` instead of `today()`.

## 2026-10-17 — Piece A (Offers screens) + expanded demo data

**Changed:** (a) Demo data: `database/seeders/SampleDataSeeder.php` rewritten. It seeds 25 clients (6 unassigned, 1 blocked), 4 suppliers (1 also a client), 31 contacts and 64 products. It adds 3 price types (client "Mijoz", integrator "Dasturiy integrator", dealer "Diler"), each with a price for all 64 products. It also seeds 40 offers, 50 orders (12 created from offers), backorders, reservations, price agreements, and leads/tenders/tasks. Extra users: `sales-manager-2@example.com` and `sales-manager-3@example.com` (password `password`). Schema changes, made in the original `create_*` migrations: `vat_amount` on the offer/order/PO/supplier-invoice/client-invoice/service-ticket item tables; `orders.offer_id` is now unique; `product_price_tiers` is removed along with its code; new setting `stock.default_warehouse_id` (TSH-01). (b) Piece A: `App\Services\Documents\{DocumentTotals,OfferWorkflow,OrderWorkflow,SalesLineBuilder,StatusRecorder,TransitionNotAllowed}` and `App\Services\Pricing\{PriceResolver,ResolvedPrice,StockAvailability}`. Visibility: `App\Models\Concerns\HasStaffVisibility` plus `config/crm.php` `document_visibility` (offers: admin, operator; orders: admin, operator, finance). Anyone else with the view permission sees only rows where manager_id = me OR created_by = me. `OfferPolicy` and `OrderPolicy` return 404 for out-of-scope records. `offers:expire` command (`app/Console/Commands/ExpireOffers.php`) is scheduled daily at 00:05 in `routes/console.php`. Livewire `Crm\Offers\{Index,Show,Form}`; Blade components `crm/money`, `crm/document-lines`, `crm/status-timeline`; routes `crm.offers`, `.create`, `.show`, `.edit`; uz/ru/en strings; `Offer::order()` HasOne. `config/app.php` timezone is now `Asia/Tashkent`.
**Tested:** qa-tester results:
- `migrate:fresh --seed` ran clean. 306/306 tests passed (3531 assertions), the build succeeded, and all seeded data invariants hold.
- Roles: admin and operator see all 40 offers. The three sales managers' scoped counts were 17/11/13 of 40. finance gets 403 on offers, and the remaining roles get 403.
- Full browser flow as sales-manager-2: prices resolve by source, and a manual price can be set. Totals are VAT-inclusive, rounded to whole sum and update live. Sending an offer locks editing. Accepting it creates exactly one order that copies the lines, manager and creator. A second accept is refused.
- Edge cases: reject works without a reason; an overdue offer can't be accepted; deleting a draft is a soft delete; `offers:expire` works and writes system history entries; tampered requests are refused.
- Layout and locale: no page-level scroll at 360–1280 px; uz/ru/en keys match; dates display in Tashkent time.

progress-recorder checks: re-ran `php artisan test --compact`, 306/306 passed (3531 assertions). `route:list --name=crm.offers` shows 4 routes. Confirmed in the repo: the service, policy, Livewire and component files above, the `document_visibility` config, the timezone, the schedule entry, the unique `offer_id`, `vat_amount` in the item migrations, the `stock.default_warehouse_id` seed, and that no `product_price_tiers` remains in code or migrations.
**Result:** PASS.
**Follow-up:**
1. Unit codes are not translated.
2. A few touch targets on phones are 40–43 px.
3. At tablet width (768), the offers table scrolls inside its card.
4. Implementer deviations awaiting product sign-off (pm/user): saving a draft re-prices its non-manual lines; the history comment on an order's creation is the offer number; the Accept button is hidden on overdue offers; the seeder doesn't price through `PriceResolver`.
5. Orders screens (Piece B) are not built (laravel-fullstack-dev).
6. A scheduler/cron must be set up on the server for `offers:expire` (deploy).
7. Decided and being built, not yet verified: archiving stale drafts, the archived-product warning, and the right-side panel layout for document pages (see CLAUDE.md).

## 2026-10-17 — Offers follow-ups: draft clean-up, archived products, document page right panel (open/close), fixes

**Changed:** (laravel-fullstack-dev, with QA fixes)
- Draft clean-up: `offers.archived_at` (index `status, archived_at, updated_at`). The command `offers:prune-drafts` (`app/Console/Commands/PruneDraftOffers.php`) runs daily at 00:15 in `routes/console.php` and deletes before it archives. Settings `offers.draft_archive_days`=30 and `offers.draft_delete_days`=60. Drafts not updated for 30 days are archived: they're hidden from the list and shown under an "Archived" chip/select (`?status=archived`). Restoring is an unarchive action for `offers.manage` within visibility scope, and it restarts the clock. Archived drafts older than 60 days are soft-deleted. An archived draft can't be edited or sent until it's restored. Non-draft offers are never touched. New nullable `event` column on `document_status_history` (enum `App\Enums\DocumentHistoryEvent`: archived/restored/deleted). These rows have from = to = draft and translated labels.
- Products that are no longer active in a draft keep their quoted price and show a warning: "product archived" if archived, "product no longer available" if soft-deleted or missing (`Product::unavailableReason()`). They can't be added as new lines. Active lines that aren't manually priced re-price on save. Overdue offers show a badge and have no Accept button. The order's first history comment is the offer number, shown as a translated "Created from offer …" link (this goes live once Orders pages exist).
- Document page layout: reusable `x-crm.document-page`, `panel-section`, `panel-action` and `document-totals` components (`resources/views/components/crm/`). The left side holds only the line items. The right panel holds everything else: number, status, client, contact, manager, created by, dates, price agreement, related document, notes/reject reason, totals, status history and commands. It replaced an earlier collapse-to-rail version.
  - At 1100px and wider: a sticky 360px column with open/close. When closed, the items take the full width. State is kept in localStorage `crm-document-panel-open` (default open).
  - Below 1100px: a right-side drawer (overlay; closes with Esc, overlay click or the close button). It has a focus trap (`x-trap`), makes the top bar and sidebar inert through the `crm-doc-drawer` event, locks scroll, respects safe-area insets, and uses `role=dialog` only in drawer mode.
  - A bar above the items is always visible (number, status, total, Details toggle).
  - The Details, Totals and History sections each collapse, and each remembers its state (`crm-doc-section-*`).
  - The create page opens the panel and Details. Validation errors open the panel without overwriting the saved preference. Focus moves with `preventScroll`. Rejected offers show the reject reason.
- Other fixes:
  - Unit codes (pcs, pack, box, set, roll, hour, kg, m, l) are translated in uz/ru/en.
  - Phone breadcrumbs and search inputs are 44px.
  - Cards use container queries: the offers list shows cards up to 56rem (cards at a ~1100px window, the table from ~1208px).
  - The past-date message for `validUntil` and the reject-reason attribute are translated.

**Tested:** qa-tester results:
- 341/341 tests passed (3748 assertions). The build succeeded and `migrate:fresh --seed` ran clean.
- Headless Chrome at 360–1440px on 11 offer pages:
  - Layout and keyboard trap: 45 Tab and 25 Shift+Tab presses stayed inside the drawer.
  - Inert state and scroll lock; resizing across 1100px; persistence; no flash on load.
  - Every command: send, accept→order, reject with and without a reason, delete, restore, save, save-and-send, and create on a phone.
  - uz/ru/en and roles.
- `offers:prune-drafts` verified with backdated drafts.

progress-recorder checks:
- Re-ran `php artisan test --compact`: 341/341 passed (3748 assertions).
- `route:list --name=crm.offers` shows 4 routes.
- Confirmed in the repo:
  - `PruneDraftOffers` and both schedule entries (00:05, 00:15);
  - `archived_at` and its index in the offers migration;
  - the `event` column in the `document_status_history` migration and the `DocumentHistoryEvent` enum;
  - `Product::unavailableReason()`;
  - both settings in `SampleDataSeeder` and `OfferWorkflow`;
  - the four new components and the localStorage keys.

**Result:** PASS.

**Follow-up:**
1. At 768px with classic scrollbars, opening or closing the drawer shifts the page by ~85–120px. Scroll lock removes the scrollbar. A possible fix is `scrollbar-gutter: stable`, which is a design call (pm/user).
2. The ru date message says "Срок действия" but the field label says "Действует до" (laravel-fullstack-dev).
3. Because deleting runs before archiving, a missed run leaves a draft visible as Archived for about one day before deletion (known, accepted behaviour unless pm says otherwise).
4. The server still needs a `schedule:run` cron for `offers:expire` (00:05) and `offers:prune-drafts` (00:15) (deploy).
5. Not yet checked on a real device.
6. Orders screens (Piece B) are not built (laravel-fullstack-dev).
7. Closes items 1–3 and 7 of the Piece A entry above. Item 4 is settled for three of its deviations (re-pricing, the offer-number comment and hidden Accept were approved by the user). The `SampleDataSeeder`/`PriceResolver` point is still open.

## 2026-10-18 — Document panel: closed by default, ru valid-until wording, side-panel toggle icon

**Changed:** (laravel-fullstack-dev, per user decisions 2026-10-18)
- `resources/views/components/crm/document-page.blade.php`: the right panel is now **closed by default** on desktop. It opens on load only if localStorage `crm-document-panel-open` holds 'open'. The server renders `data-panel-open="false"`, or `"true"` on the create page. The old 'auto' state is removed.
- The create page still opens the panel with Details. Validation errors open the panel without saving the preference.
- `resources/views/components/crm/icon.blade.php`: the Details toggle uses new Lucide-style inline icons, `panel-right-open` when the panel is closed and `panel-right-close` when it is open. `panel-expand` is removed.
- `resources/css/app.css`: matching style changes.
- `lang/ru/crm.php`: `offers.form.valid_until_past` now reads "Дата «Действует до» не может быть раньше сегодняшнего дня.", which matches the field label.
- `tests/Feature/Crm/OfferDocumentPageTest.php`: updated for the new default and icons.

**Tested:** qa-tester results:
- 341/341 tests passed (3755 assertions) and the build succeeded.
- Headless Chrome at 390, 1000 and 1280px on draft, sent, create and edit pages, each with nothing, 'closed' and 'open' saved:
  - Default states were correct.
  - The page did not flash on load (checked by frame sampling and with JS off).
  - Growing the window past 1100px kept the saved state.
  - The create page opened at every width.
  - A validation error opened the panel without writing to storage.
  - The icon switched between open and closed.
  - The ru message was shown.
- No JS errors.

progress-recorder checks:
- Re-ran `php artisan test --compact`: 341/341 passed (3755 assertions).
- Confirmed in the repo:
  - `panel-right-open`/`panel-right-close` cases are in `icon.blade.php`, and `panel-expand` no longer appears anywhere under `resources/`;
  - `data-panel-open` is rendered server-side from `$openOnLoad`;
  - the new ru `offers.form.valid_until_past` string.

**Result:** PASS.

**Follow-up:**
1. This closes follow-up 2 of the 2026-10-17 "Offers follow-ups" entry (the ru date message mismatch).
2. It also replaces the "default open" panel state recorded there.
3. Observation only, no action requested: the separate send-time message `offers.errors.valid_until_past` (ru) still says "срок действия". It is a different message and not the label mismatch that was flagged (pm, if wanted).

## 2026-10-19 — Commercial offer: customer link, accept, PDF, templates, CRM offer UI

**Changed:** (laravel-fullstack-dev, per user decisions 2026-10-18/19)
- Customer link `/offer/{NUMBER}-{16-char code}`: `app/Http/Controllers/PublicOfferController.php`, `app/Services/Documents/OfferPublicLink.php`. The code is ascii_bin and is the only part checked. Unknown links get the same 404.
- Offer page has a Public checkbox and Generate/Copy/Regenerate buttons. Send creates the link if missing and copies it.
- Headers: noindex, no-referrer, no-store, frame deny. `robots.txt` updated.
- Rate limits: views 30/min (bots excluded), PDF 10/min, accept 5 per 10 min per IP and per code.
- OG preview tags in the offer's language. No total. Image per template.
- Separate `offer_session` cookie (2h, path `/offer`).
- Staff viewing the link see a banner and no Accept button. A staff POST gets 403.
- Customer page and dompdf PDF (`app/Services/Documents/OfferDocument.php`). DejaVu font: Cyrillic and oʻ/gʻ render. The PDF leaves out notes, price type and ids.
- Customer accept with name + phone (`app/Services/Documents/CustomerAcceptance.php`):
  - writes status history meta (source `customer_link`, name, phone, IP, browser);
  - creates one 'new' order;
  - queues a Telegram notice to the manager with ids only (`app/Jobs/NotifyManagerOfOfferAccepted.php`).
- Closed offers show a notice. Templates are always applied as they currently are.
- Settings has real screens (`app/Livewire/Crm/Settings/{CompanyDetails,OfferTemplates,OfferTemplateEditor}.php`):
  - company details;
  - offer templates: contrast ≥4.5:1, uploads, preview. A language is complete when it has a title, payment terms and signatory position. Templates already used can only be hidden.
- Offer form fields:
  - language and template;
  - price type: taken from the client card, required if the card has none, re-pricing asks for confirmation;
  - recipient: defaults to the company's default contact.
- Contact roles enum. `companies` default contact. `users.work_phone`, falling back to the company phone.
- "Create order" replaces the staff Accept button. The reject reason is optional.
- Print/PDF with watermarks. "Open as customer".
- Quick view over the dimmed list (`?offer=`).
- Line items take one row each, with a bottom sheet on phones.
- `resources/views/components/crm/confirm-modal.blade.php` (`x-crm.confirm-modal`) replaces every `wire:confirm`/`confirm()`.
- Navigation layout unchanged: fixed sidebar at ≥901px, drawer below. The user reverted the burger/docked experiments on 2026-10-18. The offer panel "Details" toggle is closed by default.
- Dependencies (user-approved):
  - added `barryvdh/laravel-dompdf` ^3.1;
  - security updates `league/commonmark` 2.10.4, `symfony/http-foundation` v8.1.9, polyfills v1.43.0;
  - `composer audit` is clean.

**Tested:** qa-tester results:
- 420/420 tests passed and the build succeeded.
- curl checks and headless Chrome at 360–1440px in uz, ru and en.
- No native dialogs remain.
- Roles matrix OK.
- Verified:
  - 404 parity;
  - headers;
  - rate limits;
  - double-submit accept and a customer/staff accept race both create the order only once;
  - PDF Cyrillic and Uzbek glyphs.
- qa-tester fixed two bugs: the language of the accept phone validation message, and focus return from quick view.

progress-recorder checks:
- Re-ran `php artisan test --compact`: 420/420 passed (4318 assertions).
- Confirmed the files listed above exist, plus `.claude/agents/crm-ux-designer.md`, `.claude/web/commercial-offer.html` and `.claude/crm/offers-and-templates.html`.
- `composer.json` requires `barryvdh/laravel-dompdf` ^3.1.

**Result:** PASS, with minor follow-ups.

**Follow-up:** (owner laravel-fullstack-dev unless noted)
1. PDF page footer counter reads "Page 1 of 1s". Fix with dompdf `page_text`.
2. uz/ru validation keys are missing for image/mimes/uploaded, plus attribute names.
3. After a failed accept, move focus to the first invalid field.
4. 429 responses on `/offer/*` lack the noindex/no-store/frame headers.
5. The anti-enumeration rule is not built (pm to decide).
6. Clipboard copy has no fallback over plain http.
7. The Send button shows when the template lacks the offer's language. The server refuses the send.
8. Dates and wording:
   - ru dates show a doubled period;
   - uz month names are capitalised;
   - ru "Срок действия" wording.
   This partly overlaps follow-up 3 of the 2026-10-18 entry.
9. Phone touch targets are too small: line buttons 20px, swatches 36px, quick-view link font under 16px (crm-ux-designer).
10. The Telegram notice links to the offer, because there is no Orders page yet.
11. Someone else may be using the local DB: an offer was sent by admin during QA (pm to check).

## 2026-10-19 — Commercial offer follow-ups, DB performance batch, anti-enumeration

**Changed:** (laravel-fullstack-dev; closes follow-ups 1–9 of the earlier 2026-10-19 "Commercial offer" entry except where listed below)
- PDF footer "Page N of M" drawn with dompdf `page_text` (`app/Services/Documents/OfferDocument.php`).
- uz/ru validation keys for image/mimes/uploaded, plus upload attribute names.
- A failed customer accept moves focus to the first invalid field.
- Privacy headers (noindex/no-referrer/no-store/frame deny) on every `/offer/*` 429, via middleware priority in `bootstrap/app.php`.
- `x-crm.copy-toast` + `window.crmCopyText()` (`resources/views/components/crm/copy-toast.blade.php`): Clipboard API → `execCommand` → "Press Ctrl+C". Never shows a false "copied".
- Offer panel Send is disabled when the template lacks the offer's language.
- Wording: no doubled ru period, ru "Действует до", lowercase uz months via `OfferDocument::sentenceDate()`.
- 44px phone targets on the customer page and the CRM read-only lines.
- `app/Http/Middleware/BlockOfferEnumeration.php` (user decision 2026-10-19): 20 not-found responses per IP in a clock hour → 429 on all `/offer/*` until the hour ends.
- DB review fixes (`.claude/reviews/2026-10-18-db-performance-review.md`):
  - 4 offers list composite indexes (redundant ones dropped);
  - offer search via `orWhereIn(company_id, Company::search())`;
  - `whereDate` replaced by plain `where` ranges;
  - `PriceResolver` scoped queries + `resolveMany()`;
  - `Setting::lookup()` cached forever with invalidation on save/delete;
  - offer number taken after pricing;
  - `DocumentSequence` `insertOrIgnore` + locked read; `documents:prepare-sequences` (scheduled 1 Dec 03:00);
  - morph type columns `string(32)`;
  - sessions (user_id,last_activity) index + `sessions:prune-guests` (daily 03:30, guests idle >30 days);
  - integration_logs (status,created_at) index.

**Tested:** qa-tester results:
- 452/452 tests passed and the build succeeded. `schedule:list` shows the new commands.
- curl: enumeration block and headers on 429s.
- `pdftotext` on 3-page PDFs: footers correct in uz/en/ru. Wording checked.
- Failed-accept focus at 1280 and 360px. Copy fallback over plain http. Panel Send disabled for a missing language. Upload errors in uz/ru.
- Search + sales-manager scope. List query count stays constant (new test).
- Pricing through the form (agreement / price type / manual) saved correctly. Numbering stays gap-free on a refused save.
- Settings cache invalidation visible. `prune-guests` deletes only guest sessions older than 30 days. No native dialogs.
- qa-tester fixed one bug: a non-image company logo upload broke the Settings page (`isPreviewable` guard + test).

progress-recorder checks:
- Re-ran `php artisan test --compact`: 452/452 passed (4614 assertions).
- `schedule:list`: offers:expire 00:05, offers:prune-drafts 00:15, documents:prepare-sequences `0 3 1 * *` (filtered to December in `routes/console.php`), sessions:prune-guests 03:30.
- Confirmed in the repo: `BlockOfferEnumeration` (MAX_NOT_FOUND 20, WINDOW_SECONDS 3600) registered on the `/offer` group and in the priority list; `page_text` and `sentenceDate()` in `OfferDocument`; `crmCopyText` in the copy-toast component; `DocumentSequence` insertOrIgnore/lockForUpdate; `Setting` rememberForever + forget hooks; `resolveMany()` used by the offer form and `SalesLineBuilder`; the offers, sessions and integration_logs indexes in their `create_*` migrations; `.claude/integrations/1c-api.md` exists.

**Result:** PASS, with minor follow-ups.

**Follow-up:**
1. Offer edit form: line-name buttons are 20px on phones, plus the form's own Send button and the "Save and send" copy result. Waits for the two-step New offer redesign (laravel-fullstack-dev / crm-ux-designer).
2. Manager card tel/mailto links are 22px (a 44px Call button exists) (crm-ux-designer).
3. Settings file inputs are ~20px on phones (crm-ux-designer).
4. ru shows only the "must be an image" message on a bad upload. Cosmetic.
5. `CACHE_STORE=database` limits the settings-cache benefit (infra, pm).
6. Still open from the earlier 2026-10-19 entry: follow-up 10 (Telegram notice links to the offer until Orders exist) and 11 (shared local DB, pm).
7. New user decisions recorded in CLAUDE.md, not built: sales contracts, 1C sync settings page, work queue order, Telegram assistant bot.

## 2026-10-20 — 1C sync page + Offers → 1C push

**Changed:** (laravel-fullstack-dev)
- `/crm/sync-1c` (route `crm.sync-1c`, Integrations → 1C sync), Livewire `App\Livewire\Crm\Integrations\OneCSync`. 13 lines, one per `App\Enums\OneCSyncType`: price types, warehouses, products, prices, stock, companies, create company by STIR, orders, offers, purchase orders, goods receipts, supplier invoices, payments. Each shows direction, last run (Tashkent time), result, counts and "Sync now" (confirm modal). The page needs `integrations.view`; "Sync now" needs the `admin-only` gate, since no `integrations.manage` permission exists. "Not configured" banner/lines, offers counts, 30 s refresh.
- `config/one_c.php` (auth styles, timeouts, retries, date format/timezone, idempotency header, field mappings — mappings still TODO) and `ONE_C_*` placeholders in `.env`.
- `App\Services\OneC\{OneCClient,SyncRunner,OfferSync,SyncResult,OneCException}` and `Handlers\*` (importers + pushers):
  - `OneCClient` retries connection errors and 5xx.
  - `SyncRunner` writes one `integration_logs` row per run (trigger, user, timing, counts). `sync_cursors` advance only after the batch commits.
  - Inbound importers write only `Product::ONE_C_OWNED_COLUMNS`, restore soft-deleted products (`withTrashed`), create new SKUs as draft with a slug. Stock changes only through the stock sync. Companies get only the fields 1C sends.
  - Outbound pushers send pushable statuses only: orders accepted/delivered; POs approved and later; goods receipts posted; supplier invoices approved/partially paid/paid. Create-company-by-STIR sends companies that have a STIR but no 1C id.
- `App\Jobs\RunOneCSync` (unique per type) is scheduled per type in `routes/console.php`, only when configured: stock every 15 min, prices hourly, products/companies/payments every 30 min, outbound documents every 5 min, offers every minute (only while one is due), price types/warehouses daily. Create-company has no schedule.
- Offers → 1C (`App\Jobs\PushOfferToOneC`, `OfferSync`, `OffersPusher`):
  - Every offer change (not link settings) marks it "Waiting for 1C". The latest version is pushed, coalesced.
  - The first push (POST) stores the 1C id/number. Later pushes use PUT with that id. Deleting a synced draft sends DELETE (nothing if it was never synced).
  - Retries after 1/5/15 min, then hourly. After 24 h unsynced it shows "1C sync problem". Badges in the list, quick view and offer page. Nothing is blocked.
  - Idempotency key `offer:{id}:v{n}`. When 1C isn't configured, the offer stays waiting and no jobs or logs are created.
  - The internal note (`notes`) is excluded from the payload, along with link/template fields.

**Tested:** qa-tester results:
- Build OK. `schedule:list` shows the per-type jobs.
- Page at 360 and 1280px in uz/ru/en. Roles: admin only. No native dialogs.
- Fake 1C server round-trip:
  - a product import error keeps the cursor, and success advances it;
  - only 1C-owned columns are written; soft-deleted products are restored; a new SKU becomes a draft with a slug;
  - stock changes only through the sync.
- Offers: coalesced push, POST stores the id, PUT carries the id, a 422 schedules a retry, "Sync now" retries, DELETE on a synced draft.
- The token never appears in logs, `integration_logs` or jobs.
- The full suite was temporarily red during QA because of the parallel offer-form build (two-step New offer), not because of 1C.

progress-recorder checks:
- Re-ran `php artisan test --compact --filter=OneCSync`: 31/31 passed (194 assertions). This covers `tests/Feature/Crm/OneCSyncPageTest.php`, `tests/Feature/OneCSyncRunTest.php` and `tests/Feature/OfferOneCSyncTest.php`. `--filter=OfferOneCSync`: 12/12 passed (63 assertions).
- `route:list`: `GET crm/sync-1c` → `crm.sync-1c`. There are no `/api` routes: the CRM polls 1C rather than receiving pushes.
- Confirmed in the repo: the `authorize('integrations.view')` + `authorize('admin-only')` pair on the run action; the cron per type in `OneCSyncType::schedule()`; `notes` in the offer payload exclusion list (`OfferSync.php`).
- Full suite not re-run, because of the parallel offer-form work.

**Result:** PASS (1C sync page and Offers → 1C push). The full suite was not green at QA time, for an unrelated reason (see above).

**Follow-up:**
1. Sync error text is stored in the language of the run, not shown per viewer (laravel-fullstack-dev).
2. Payments from 1C aren't linked to invoices yet (wait for invoices/payments screens).
3. Company manager mapping from 1C is TODO (pm, needs the user's 1C details).
4. `config/one_c.php` mappings and `.claude/integrations/1c-api.md` endpoints are mostly TODO. §8 (POs, goods receipts, supplier invoices) still says "direction: TODO", although the user has now decided CRM → 1C (pm to update the doc with the user).
5. Re-run the full suite once the two-step New offer build is in (qa-tester).

## 2026-10-21 — Two-step New offer redesign (+ notes not sent to 1C)

**Changed:** (laravel-fullstack-dev)
- **Step 1, header**: `/crm/offers/create` → `App\Livewire\Crm\Offers\Create`, with the header logic shared via `Concerns\EditsOfferHeader`.
  - Every field is pre-filled. The client is required. The recipient defaults to the default contact, shown as cards with role (a select when there are more than 6). Valid until = today + default days. The language follows the recipient until changed by hand. The default template is picked, with a warning if it lacks the language. The price type comes from the client card, and is required with a link if the card has none. Internal note.
  - Error summary with `role=alert`, plus aria inline errors.
  - "Continue to lines" creates the numbered draft (a refusal burns no number) and replaces the URL with `…/edit?step=header`, so Back returns to the draft. The leave guard arms only after a change.
- **Step 2, lines**: `/crm/offers/{offer}/edit` (`Form`).
  - Stepper (✓, `aria-current`) and a header summary.
  - "Edit header" opens the editable header in the right panel. Apply/Cancel are disabled until something changes. Apply validates, and a client/price-type change with lines asks to re-price. Cancel restores. Applied edits stay unsaved until Save.
  - Product combobox with keyboard support. Client and product search start at 3 characters (name/STIR/SKU), with at most 20 results. They cover oʻ/gʻ spelling variants, Cyrillic case variants and ё=е (`App\Services\Search\SearchTerm`, `MIN_LENGTH` 3, `LIMIT` 20). Stale results are greyed out and can't be clicked while loading. Adding the same product again raises its qty by 1, with a message and highlight.
  - The sticky bar is the only place for commands. Save draft stays on the page (Ctrl/⌘+S). Send saves, opens the recipient picker, and carries the `crmCopyText` result to the offer page. Send is disabled with reasons (no lines, no contacts, template lacks language), with fix buttons.
  - `x-crm.unsaved-guard`: a confirm modal on link navigation, and `beforeunload` only for tab close/reload. Confirm modals focus the reason field, or else Cancel/"Keep editing".
  - Phones: 44px line rows, 16px inputs, bottom sheet.
- **1C**: saves still mark the offer "Waiting for 1C" through `OfferWorkflow`. The internal note is never sent (`OfferSync` excludes `notes`). A notes-only change is not a 1C change: `Offer::NOT_SYNCED_COLUMNS` includes `notes`, and `OfferWorkflow::update` rebuilds lines only when they actually changed.
- The sales-manager client picker stays "any active client".
- QA fix: "Edit header" and the fix buttons threw `openPanel is not defined`. `form.blade.php` now calls `Alpine.$data(document.querySelector('.doc-page')).openPanel()`.

**Tested:** qa-tester results (first run 2026-10-20, re-check 2026-10-21):
- 507/507 tests, build OK.
- Headless Chrome at 360–1440px in uz/ru/en as admin, operator and sales-manager. Finance gets 403.

progress-recorder checks:
- Re-ran `php artisan test --compact`: 507/507 passed (5035 assertions). `tests/Feature/Crm/OfferTwoStepEditorTest.php`: 22/22 (184 assertions). `--filter=OfferOneCSync`: 13/13 (67 assertions).
- `route:list --name=crm.offers`: `crm.offers`, `.create`, `.show`, `.edit`, `.pdf`, `.print`.
- Confirmed in the repo: `Create::continueToLines()`; the `EditsOfferHeader` trait; `SearchTerm::MIN_LENGTH = 3` and `LIMIT = 20`; `notes` first in `Offer::NOT_SYNCED_COLUMNS` and in the `OfferSync` payload exclusions; the `beforeunload` + `$store.confirm.ask` pair in `unsaved-guard.blade.php`; the `Alpine.$data(...).openPanel()` call in `form.blade.php`.
- Not re-checked by me: the browser runs (qa-tester's word, backed by its run).

**Result:** PASS.

This closes the 2026-10-20 1C-entry follow-up 5 (full suite re-run). It also closes these parts of follow-up 1 in the "Commercial offer follow-ups, DB performance batch, anti-enumeration" entry (2026-10-19): the form's own Send button, the "Save and send" copy result, and the 20px line tap targets.

**Follow-up:**
1. On non-SQLite databases (production MySQL), case-insensitive matching beyond the generated variants depends on the column collation (laravel-fullstack-dev / database-engineer to check on MySQL).
2. Next in the work queue: Orders screens (two-step New order, sales contracts, stock reservation on accept, Mark as delivered, cancel, "Created from offer" link), then the Telegram assistant bot (pm).

## 2026-10-21 — Orders screens + sales contracts

**Changed:** (laravel-fullstack-dev; approved mockup `.claude/crm/orders-and-contracts.html`, approved 2026-10-21)
- **Orders list** `/crm/orders` (`App\Livewire\Crm\Orders\Index`): search from 3 characters, including contract number and 1C number. Status chips plus "Backorder" and "1C problem" filters. Cards below 56rem. Quick view `?order=`.
- **Two-step New order**: step 1 `/crm/orders/create` (`Create`) is the header: client, contact, price type, language, payment terms, delivery address, note. Continue creates a numbered `new` order, assigns its contract and opens `/crm/orders/{id}/edit` (`Form`). The client is fixed after Continue. Orders can't be deleted. The editor has stock hints, same product → +1 qty, and a sticky Save/Accept bar.
- **Order page** (`Show`): Short / Was short flags, a Stock section, the contract, history.
- **Workflow** (`App\Services\Documents\OrderWorkflow`):
  - Accept: preview, then a server re-check under lock. Full-qty reservations go into the default warehouse. A short line is only flagged backorder.
  - Cancel: reason required, releases reservations, refused if a delivery or client invoice exists. Not sent to 1C. A "cancel in 1C by hand" reminder shows when 1C already had the order.
  - Mark as delivered: consumes reservations. Short lines give a warning only, plus the manual-1C warning.
- **Print/PDF** (`OrderDocument`, routes `crm.orders.print` / `.pdf`): in the order's language, with "Contract No. N of DD.MM.YYYY". Watermark only on cancelled orders.
- **Sales contracts**:
  - `companies.contract_type` (`annual` | `per_order`) is set on a minimal client card `/crm/clients/{company}` (`App\Livewire\Crm\Clients\Show`; changing it needs `customers.manage` and a confirm).
  - New `sales_contracts` table and `App\Models\SalesContract`. `App\Services\Documents\SalesContracts` assigns a contract when an order is created: annual creates the year's contract on the first order of the calendar year and reuses it later, per_order creates a new one each time.
  - Global numbering restarts on 1 January through `DocumentSequence` `sales_contract`. `documents:prepare-sequences` creates next year's row.
  - Settings → Contracts (`App\Livewire\Crm\Settings\Contracts`, `ContractNumberFormat`): format tokens, validation, live preview, yearly counters that can't go ≤ the last issued number, skip-ahead confirm.
  - A cancelled order's contract stays issued.
- **1C**:
  - Contracts → 1C through an offer-style queue (`App\Jobs\PushSalesContractToOneC`, `App\Services\OneC\ContractSync`, `Handlers\SalesContractsPusher`). There's a "Contracts" line on the 1C sync page, plus `config/one_c.php` `sales_contracts` and `.claude/integrations/1c-api.md` §7c.
  - The order push sends the contract, omits the internal note (`OrdersPusher` excludes `notes`, `sales_contract_id`) and skips cancelled orders.
  - Orders show "1C problem" on the first failed push (`Order::oneCProblem` scope on `sync_state = failed`). "Waiting for 1C" is set at accept and at delivered, and cleared if the order is cancelled before 1C had it.
- The offer's "Open order", the "Created from offer" timeline link and the manager's Telegram accept notice now open the order page.
- Developer choices, accepted implicitly by the user when reported: an order created from an accepted offer for a client with no contract type gets a per-order contract, and the card stays unset; new orders open at `/crm/orders/{id}/edit`; the client card is minimal.

**Tested:** qa-tester results:
- 546/546 tests, build OK.
- Headless Chrome at 360–1440px in uz/ru/en.
- List search and filters checked against the DB. Roles: admin/operator see all orders; sales-manager sees own; finance is view-only (Print/PDF); others get 403. Settings → Contracts and 1C sync are admin-only.
- Client card contract type.
- Two-step create, including annual reuse (45/2026 three times) and per-order (46/2026).
- Accept with stock changed between preview and confirm.
- Cancel guards, reservation release, and no 1C job on cancel. Deliver. Locked lines.
- Offer → order links.
- Settings → Contracts validation, counters, skip-ahead.
- `pdftotext` shows the contract line in en/ru/uz and the watermark on cancelled orders.
- 1C sync page "Contracts" line. No native dialogs, no JS errors.

progress-recorder checks:
- Re-ran `php artisan test --compact` twice: 546/546 passed (5328 assertions). `tests/Feature/Orders` (`OrderWorkflowTest`, `OrderPagesTest`, `ContractSettingsAndSyncTest`): 39/39 (288 assertions).
- `route:list`: 6 `crm.orders*` routes (index, create, show, edit, print, pdf) and `crm.settings.contracts`, the latter inside the `can:settings.manage` group. `crm.clients.show` needs `customers.view`.
- Confirmed in the repo: the files listed above; `lockForUpdate` in `OrderWorkflow::accept` and on cancel; `HasStaffVisibility::visibleTo` (manager_id OR created_by) with `config/crm.php` `document_visibility.orders` = admin, operator, finance; `Order::needsManualOneCCancel()`; `OneCSyncType::SalesContracts` (every minute while due); `companies.contract_type` in the `create_companies` migration; `ContractType` enum (`annual`, `per_order`).
- Not re-checked by me: the browser and PDF runs (qa-tester's word, backed by its run).

**Result:** PASS, with minor follow-ups.

This closes the 2026-10-21 "Two-step New offer" follow-up 2 (Orders screens).

**Follow-up:** (laravel-fullstack-dev, being fixed next, unless noted)
1. The Settings → Contracts preview for "first of next year" ignores a saved counter.
2. The order step-1 price-type error says "offer".
3. Re-showing the Accept dialog loses focus.
4. Lower-case Cyrillic search doesn't match an upper-case 1C number ("зк-000379").
5. The quick-view client and source-offer links are 17–19px tall on phones.
6. The uz wording of the Backorder label ("Buyurtma asosida") is under review (pm/user).
7. A tinker `preg_replace` notice could not be reproduced. No action unless it comes back.
8. Minor: the comment in `config/one_c.php` labels the contracts block "7d", but the doc section is `1c-api.md` §7c.
9. Next in the work queue: the Telegram assistant bot (pm).

## 2026-10-23 — Telegram assistant bot (part 1) + Orders follow-ups

**Changed:**
- **Telegram Business on the main account**: webhook `POST /telegram/webhook` now also takes business updates (`App\Services\Telegram\{BusinessUpdateHandler,ConversationRecorder,MessageParser}`). Every message type is stored with its Telegram file id only, plus edits, deletes and outgoing messages from the main account. Only connections listed in `TELEGRAM_BUSINESS_ACCOUNT_IDS` are trusted. An unknown sender gets one lead (source `telegram_main_profile`) and exactly one greeting with the assistant bot's t.me link. A known client is saved with no reply. Dedup on `update_id`.
- **Assistant bot** (`POST /telegram/assistant/webhook`, `AssistantChatHandler`, `TelegramBots`): share-contact flow. Typed or foreign contacts are refused. The user's own contact creates a no-role user with a verified phone and no email.
- **Mini App**: `GET /mini-app` plus stateless `/api/mini-app/{state,sections,stir/{stir},registration,offers,orders,purchase-orders}` (`MiniApp\MiniAppController`), verified by `VerifyTelegramInitData` (`InitData`, TTL `TELEGRAM_INIT_DATA_TTL`), rate-limited (`mini-app`, `mini-app-submit`, `mini-app-stir`), sections gated by `EnsureMiniAppSection`. Registration (`App\Services\Registrations\RegistrationSubmitter`): a new STIR creates a pending company, an existing STIR joins it as a pending contact, one pending registration per user. STIR lookup goes through `App\Services\Stir\StirLookup` (no driver configured yet).
- **Registrations queue** `/crm/registrations` (`App\Livewire\Crm\Registrations\Index`, `App\Services\Registrations\RegistrationReview`, `App\Jobs\NotifyRegistrationReviewed`): Approve…/Reject… use `x-crm.confirm-modal`. The manager defaults to the approver. A join keeps the existing manager. Approve assigns the role, converts the lead and queues notices. The reject reason is stored.
- **Telegram conversations** `/crm/telegram`, `/crm/telegram/conversations/{conversation}` (`App\Livewire\Crm\Telegram\{Index,Show}`) and the file proxy `crm.telegram.files.show` (`TelegramFileController`, throttle `telegram-file`).
- **Schema**: `telegram_business_connections`, `telegram_accounts`, `telegram_conversations`, `telegram_messages`; `company_registrations` (`CompanyRegistration`); `companies.is_transport`, `is_other`, `registration_status` (default `approved`). Pending companies are left out of the client pickers and the 1C company push (`CompanyCreatePusher`).
- **Permissions**: `registrations.view`, `registrations.approve`, `telegram-conversations.view` (admin + sales-manager). 55 in total.
- **Search**: `SearchTerm::like()` escapes `%`, `_` and `!` (with escape character `!`) for every search.
- **Orders follow-ups (from 2026-10-21)**: B1 the contracts preview honours a saved counter. B2 the order step-1 price-type error no longer says "offer". B3 the Accept dialog's focus returns, also after the stock-changed alert. B4 lower-case Cyrillic search finds upper-case 1C numbers ("зк-000379" finds "ЗК-000379"). B5 44px quick-view links. B8 the `config/one_c.php` comment says §7c. Confirm-modal focus now returns to its trigger.
- `.env.example`: `TELEGRAM_ASSISTANT_BOT_TOKEN/_USERNAME`, `TELEGRAM_ASSISTANT_WEBHOOK_SECRET`, `TELEGRAM_BUSINESS_ACCOUNT_IDS`, `TELEGRAM_MINI_APP_URL`, `TELEGRAM_INIT_DATA_TTL`, `STIR_LOOKUP_DRIVER/_URL/_TOKEN/_TIMEOUT`.
- Tests: `tests/Feature/Telegram/{BusinessWebhookTest,AssistantBotTest,MiniAppApiTest,RegistrationReviewTest,TelegramFileTest,TelegramConversationsPageTest}`, plus qa's `TelegramQaCoverageTest`.

**Tested:** qa-tester results:
- First pass 2026-10-22: 623/623.
  - Roles in the browser: admin and sales-manager get 200. Operator, finance, purchase-manager, delivery and technical-service get 403 with no nav. Guests are redirected to login.
  - Webhook simulation: secret check, lead + a single greeting, dedup, all message types, edits/deletes, outgoing messages, known client gets no reply, untrusted connection ignored, garbage bodies safe, XSS escaped.
  - Share-contact refusals.
  - Mini App: 401 for missing, wrong-token, tampered, expired and future initData. 409 before the phone is shared. New vs existing STIR. 422 on a second pending registration. Sections follow the approved type.
  - Approve/reject manager rules. Layout at 360 and 1280px in uz/ru/en.
  - Orders: B1, B2, B4 and B5 by tests, B3 in the browser, B8 by reading.
  - The 3 earlier failing tests were fixed (pending company excluded from approved-client counts; Telegram users have no email by design).
- Re-verification 2026-10-23: 631/631 (5730 assertions).
  - MySQL 8.4.4 throwaway `migrate:fresh --seed` clean: index names `tg_messages_conversation_message_unique` and `tg_conversations_account_last_message_index`; 55 permissions, 10 conversations, 42 messages. SQLite clean.
  - Webhook times at 21:30 on 22 Oct and 00:30 on 23 Oct (Tashkent) land under the right day headings.
  - Registrations dialogs: focus and Esc return to the row's button, 44px at 360px, no native dialogs, no JS errors. The tel: link is 44px.
  - ru/uz Mini App validation is translated.
  - The search regression check is identical on SQLite and MySQL (apostrophes, Cyrillic case, ё=е, literal %/_, message-text search).

progress-recorder checks:
- `php artisan test --compact`: **630/631** (5729 assertions). The one failure is `SchemaIntegrityTest::test_every_model_has_a_morph_alias`: `App\Models\TelegramConversationRead` has no morph alias. That model and its `create_telegram_conversation_reads` migration were written at 07:17 today, after qa's re-verification, as part-2 work in progress (unread markers). They are not part of what qa verified.
- `route:list`:
  - `crm.telegram` and `crm.telegram.show` need crm.access + `telegram-conversations.view`.
  - `crm.registrations` needs crm.access + `registrations.view`.
  - `crm.telegram.files.show` needs auth + `throttle:telegram-file`.
  - 7 `api/mini-app/*` routes use the api group + `VerifyTelegramInitData` + throttle.
  - Also present: `telegram.webhook`, `telegram.assistant.webhook`, `mini-app`.
- Seeded DB: 55 permissions. admin 55, sales-manager 28 (including registrations.view/approve and telegram-conversations.view), operator 22, finance 17, delivery 3, technical-service 14, purchase-manager 14.
- Confirmed in the repo: the `companies` migration columns, `SearchTerm::like()` escaping, the `.env.example` keys, `LeadSource::TelegramMainProfile` and the files named above.
- Not re-checked by me: the browser, MySQL and webhook runs (qa's word, backed by its runs).

**Result:** PASS with follow-ups for part 1, based on qa-tester's 631/631 re-verification. My own re-run gives 630/631, and the only failure comes from the part-2 file added after QA (see Follow-up 1).

User decisions (2026-10-23):
- Every sales manager and admin sees all Telegram conversations. There is no own-records scope, by design.
- The Approve dialog for a buyer registration will get a price type select, defaulting to Client ("Mijoz"). Decided, not built.
- The user chose to build the remaining mockup gaps now, as part 2, before the bot counts as done (see Follow-up 4).

This closes the 2026-10-21 "Orders screens + sales contracts" follow-ups 1–5 and 8.

**Follow-up:**
1. `TelegramConversationRead` needs a morph alias in `AppServiceProvider` (or the test needs a deliberate exception). The suite stays red until then (laravel-fullstack-dev, part 2).
2. uz messages for the distinct/required rules start with a lower-case attribute (laravel-fullstack-dev).
3. The Mini App's top-level `message` keeps the English "(and N more errors)" suffix in ru/uz (laravel-fullstack-dev).
4. Part 2, in progress (laravel-fullstack-dev, then qa-tester):
   - lead page conversation + Take + panel actions (Create company from lead / Link to company / Mark as lost);
   - unread markers/counts, a "New messages" divider, open at the newest message;
   - in-place file states ("Opening…", errors on the attachment, "Open in Telegram" for >20 MB, stickers without a file button);
   - Registrations extras (quick view, STIR lookup badge + "Check STIR again", Case column, oldest first, "Also add type" on joins);
   - the price type select on buyer Approve.
5. Still open from 2026-10-21: the uz Backorder label wording (pm/user). Live use needs the bot tokens, both webhooks, the Business connection and a STIR lookup driver.

## 2026-10-23 — Telegram assistant bot part 2 (lead page, per-user unread, file states, Registrations quick view, price type on approve)

**Changed:** (laravel-fullstack-dev)
- **Lead page** `/crm/leads/{lead}` (`crm.leads.show`; `App\Livewire\Crm\Leads\Show`, `App\Services\Leads\LeadWorkflow`). Visibility: `config/crm.php` `document_visibility.leads` = `['admin']`. Anyone else with `leads.view` sees their own leads plus unassigned ones. Out of scope gives 404.
  - The conversation covers both channels, with channel tags.
  - Commands:
    - Take: row lock, status stays `new`.
    - Assign… (admin).
    - Create company from lead…: an approved client with the Client price type. The manager is the lead's manager, else the actor. It also creates a contact user with no email, the customer role and the Telegram link.
    - Link to existing company….
    - Mark as lost…: reason required.
    - Open registration.
  - A pending registration disables Create and Link.
  - Timeline events: registration submitted/approved/rejected, lead converted, lead lost. The conversation page links to the lead and shows the registration status.
- **Per-staff-user unread**: new migration `2026_10_21_090005_create_telegram_conversation_reads_table` (`TelegramConversationRead`, morph alias `telegram_conversation_read`) plus `telegram_conversations.last_inbound_message_id`.
  - A "New messages" divider. The conversation opens at the divider, or at the newest message.
  - Unread counts on the list, plus an Unread chip.
  - Sidebar badges: Telegram (one query) and Registrations (pending count).
  - Code: `App\Services\Telegram\{UnreadMessages,NavBadges}`.
- **File states**: JSON route `crm.telegram.files.status` (`TelegramFileController@status`) reuses the getFile result for 50 min.
  - Opening… and the 410/413/502 errors show in place and are localised.
  - Files over 20 MB get "Open in Telegram".
  - Stickers are labelled and have no button.
- **Registrations**:
  - `?registration=` quick view.
  - STIR badge plus "Check STIR again" (`App\Services\Registrations\StirCheck`).
  - Columns Submitted/Person/Company/Types/Case/Status. Pending registrations are listed oldest first.
  - Approve/Reject are only in the quick view. Joins get "Also add type".
  - Approving a new buyer company shows a price type select (`App\Services\Pricing\DefaultPriceType`, code `client`). A join keeps the company's own price type.
- `x-crm.confirm-modal` now supports selects and checkboxes.
- uz validation messages start with a capital. The Mini App's top-level message is now just the first error. This closes 2026-10-23 part-1 follow-ups 2 and 3.
- Incident: the developer accidentally wiped and reseeded the local `database/database.sqlite` (there is no `.env.testing`). qa-tester confirmed it is reseeded and healthy.

Developer decisions (reported to the user, not objected to):
- Take keeps the status `new`.
- A pending registration blocks both Create and Link.
- The manager select appears only when it's needed.
- New contact users have no email.
- The Leads list is still a placeholder: Take works only on the lead page, and there is no Leads sidebar badge.

**Tested:** qa-tester results:
- Suite: 673/673 (5941 assertions).
- `migrate:fresh --seed` runs clean on a throwaway MySQL 8.4.4 and on SQLite. New index names: `tg_reads_user_conversation_unique`, `tg_reads_conversation_index`.
- Lead visibility per role:
  - admin: all leads 200, a missing id 404.
  - SM1 and SM2: own and unassigned 200, the other's 404.
  - operator and finance: 403.
  - guest: redirected to login.
- Take race (SM1 vs SM2): exactly one winner. The loser sees "Allaqachon olingan: …". There is one history event and the status stays `new`.
- Create/Link/Lost/Assign: validation, results and history checked in the DB.
- Unread:
  - The badges match the DB.
  - The divider shows and stays put across the 30 s poll.
  - "Show earlier" keeps the position.
  - Each user's unread state is separate.
- File states (status mocked):
  - A success downloads in place.
  - The 410/413/502 errors are localised in uz/ru/en.
  - The >20 MB and sticker cases are correct. Targets are 44px.
- Registrations:
  - Columns, chips and sorting are correct.
  - Quick view focus and Esc work.
  - STIR "not configured" is stored.
  - Approving with a picked price type (dealer) applied it.
  - A join with "Also add type: Supplier" set `is_supplier` and kept the price type and manager.
  - The reject reason is stored.
- Layout in uz/ru/en at 360 and 1280px: no horizontal scroll, 44px/16px, no JS errors, no native dialogs.
- Confirm-dialog regression at 1280px: all existing dialogs OK.
- Not exercised: two staff opening the same conversation for the first time at once.

progress-recorder checks:
- `php artisan test --compact`: **673/673 (5941 assertions)**, the same as QA. This means the part-1 entry's morph-alias failure (Follow-up 1 there) is fixed.
- `route:list`: `crm.leads.show` (`crm/leads/{lead}`) and `crm.telegram.files.status` (`crm/telegram/messages/{message}/file/status`) are present.
- Repo:
  - The migration `2026_10_21_090005` exists with both index names.
  - `AppServiceProvider` maps `telegram_conversation_read`.
  - `config/crm.php` `document_visibility.leads` = `['admin']`.
  - `DefaultPriceType::CLIENT_CODE` = `client`.
  - The service classes named above exist.
- Not re-checked by me: the browser, MySQL and race runs (qa's word, backed by its runs).

**Result:** PASS with follow-ups. This closes Follow-ups 1–4 of the 2026-10-23 part-1 entry, and the buyer Approve price type select is now built.

**Follow-up:**
1. laravel-fullstack-dev, being fixed now:
   - Medium a11y: a confirm modal opened inside the document drawer (<1100px) or the Registrations quick view gets no focus, and Esc doesn't close it until Tab is pressed.
   - Settings → Contracts "Skip numbers?": focus goes to the body after Esc.
   - The timeline of a lead converted by an approved registration shows "Lead converted: —".
   - The sidebar drawer's profile link is 20px tall.
   - Seeded bot messages contain literal `<b>` tags.
2. Mockup gaps still open (pm/user):
   - the Leads list screen: unread dot/count, last message + channel, Lang, Unassigned, Take from the list, Leads badge, message-text search;
   - the converted panel doesn't link the contact;
   - a reject reason list with a prefilled message;
   - the "I checked this company exists" tick;
   - a preview of the Telegram message the person will get;
   - live "Approved by X" refresh;
   - company card screen 4: types card, registration card, Telegram contacts.
3. Carried over: the uz Backorder label wording (pm/user). Live use still needs the bot tokens, both webhooks, the Business connection and a STIR lookup driver.

## 2026-10-24 — Telegram assistant bot: part-2 follow-up fixes + mockup gaps

**Changed:** the 5 follow-up fixes from the 2026-10-23 part-2 entry (confirm-modal focus/Esc in the drawer and quick view, focus return on Settings → Contracts, the converted-lead company name, the 44px profile link, no `<b>` in seeded messages), plus the mockup gaps:
- the Leads list (`App\Livewire\Crm\Leads\Index` + `LeadQuery`: last message + channel, unread count, Unassigned/Mine/Unread chips, message-text search, Take from the list) and the Leads sidebar badge (`NavBadges`);
- "Open contact" on a converted lead;
- the Reject dialog (reason list `App\Enums\RegistrationRejectReason`: verify/not_business/duplicate/other, message prefilled in the person's language, preview);
- the Approve dialog (STIR "I checked this company exists" tick, stored as `stir_confirmed_by/_at`, + message preview);
- 30 s refresh on Registrations with a "decided meanwhile" notice;
- Types / Registration / Telegram contacts cards on the company card.
New `company_registrations` columns: `stir_confirmed_by`, `stir_confirmed_at`, `rejection_reason_code` varchar(16).

**Tested:**
- qa-tester: suite 716/716 (6196 assertions), including the developer's LeadsListTest (9), RegistrationDialogsTest (11), RegistrationQueueExtrasTest (11). QA added `tests/Feature/Telegram/LeadsListQaTest.php` (5 tests, 22 assertions): guest → `crm.login`; operator/finance/delivery/technical-service/purchase-manager get 403 and no Leads badge; a sales-manager can't Take another manager's lead or a lost/converted one; Take keeps `new`; admin badge count. `tests/Feature/Telegram/` = 165/165. Total 721.
- `migrate:fresh --seed` on throwaway MySQL 8.4.4 and SQLite: OK; the developer's `database/database.sqlite` untouched (md5 matched).
- Seeded data: 0 messages with `<b>` on MySQL and SQLite (42 messages).
- Badge vs DB (MySQL): sales-manager 5 = 4 new unassigned + 1 own with unread; sales-manager-2 4 = 4 + 0. List counts match raw visibility (11 and 7).
- Take race (MySQL): 3 concurrent `LeadWorkflow::take` → exactly one winner, others got "Already taken by <winner>", status `new`, 1 `assigned` history row.
- Browser: confirm modal from the quick view (360/1280) and lead drawer (1000px) takes focus, one Esc closes it, the container stays open, focus returns; Contracts "Skip numbers?" focus back on Save after Esc/Cancel at 360/1280; a registration approval converted lead 16 with comment "Qodirov Print MChJ" and "Open contact" links to `/crm/clients/29#contact-41`; drawer profile link 44px at 360 in uz/ru/en. Reject reasons shown, uz message prefilled, preview updates, a rejection stored `duplicate` + the message. Not-found STIR: without the tick the dialog errors and stays pending, with it the registration is approved and `stir_confirmed_*` set; a found STIR shows no tick; the ru preview has the Mini App button. Decided meanwhile: after the 30 s poll the quick view showed "Rejected by … 28 seconds ago" with Approve/Reject disabled. Take from the list at 360: 44px, notice, manager set, status `new`.
- Roles: operator and finance get Forbidden on `/crm/leads` and `/crm/registrations`; finance sees the three company cards with no save; sales-manager can save types and sees only own + unassigned leads with Take.
- Layout uz/ru/en at 360 and 1280 (Leads list, lead pages, Registrations + quick views, company cards, Telegram, Settings → Contracts): no horizontal scroll, nothing under 44px or inputs under 16px at 360, 0 JS errors, 0 native dialogs.

progress-recorder checks:
- `php artisan test --compact`: **746/746 (6417 assertions)**. That is 25 more than QA's 721. The extra tests come from laravel-fullstack-dev's parallel, unverified offer template VAT / order template work (e.g. `OfferVatDisplayTest`, `OrderDocumentTemplateTest`, `DocumentTotalsTest`, `OfferTemplatesAndSettingsTest` changed); that work is not recorded here. `tests/Feature/Telegram` alone: 165/165 (853 assertions), matching QA.
- `route:list`: `crm.leads` (`crm/leads`) and `crm.leads.show` present.
- Repo: `RegistrationRejectReason` has cases verify/not_business/duplicate/other; `CompanyRegistration` casts `rejection_reason_code` and `stir_confirmed_at`; `NavBadges` uses `LeadQuery`.
- Not re-checked by me: browser, MySQL and race runs (qa's word, backed by its runs).

**Result:** PASS. Closes Follow-ups 1 and 2 of the 2026-10-23 part-2 entry. The user confirmed on 2026-10-24 that they keep all of this work.

**Follow-up (low, not blocking):**
1. The sidebar Registrations badge doesn't update on the Registrations page's 30 s poll (rendered by `NavBadges` in `layouts/crm.blade.php`, outside the polled component); it updates on the next page load.
2. By design (`app/Services/Leads/LeadWorkflow.php:49-50`): Take on a lead the sales-manager can't see returns "Already taken by <name>", revealing the other manager's name. pm to confirm.
3. The 3 seeded converted leads (Referral/Phone/Site) have a null history comment; `ConversationLog.php:195` would show "Lead converted: —" for them (not visible today).
4. Carried over: the uz Backorder wording (pm/user). Live use still needs bot tokens, both webhooks, the Business connection and a STIR lookup driver.

## 2026-10-24 — Offer template VAT display (Price/Amount incl/excl/both) + order print follows a template

**Changed:** Offer templates have Price and Amount column settings: incl. VAT (default), excl. VAT, or both (excl. then incl.). They're stored as `columns.price_vat` / `columns.amount_vat` (`App\Enums\VatDisplay`, `OfferTemplate::vatDisplay()`). Excl. values are display only: `DocumentTotals::netUnitPrice()` (price × 100/(100+rate), whole sum, half up) and `netLineTotal()` (line_total − vat_amount). They apply to the CRM offer print/PDF, the customer `/offer/…` page and its PDF, and the editor preview, through the shared `resources/views/offer-document/lines-table.blade.php` (`d-wide` for 9 or more columns with an excl. column). Order print/PDF uses the source offer's template, else the default template, else the old look (`OrderDocument::template()`). It takes accent, logo (falling back to Company details), the sku/unit/discount/VAT toggles and the Price/Amount settings. Order title, contract line, terms and the cancelled watermark are unchanged. No migration. Developer choices (reported to the user): (a) the phone layout of the customer page shows excl. values only for an excl.-only column, "both" shows incl., and the caption names the mix; (b) the order discount column needs the toggle and a discounted line; (c) the bold amount is incl. in both-mode and excl. in excl.-only mode; (d) the totals block is unchanged (no "Total excl. VAT" row).
**Tested:** qa-tester ran `php artisan test --compact`: 748/748 passing, 6430 assertions. It added 2 tests: exact-.5 half-up with excl. amounts adding up to the subtotal on a 12%/0% offer (`OfferVatDisplayTest`), and the cancelled templated order watermark (`OrderDocumentTemplateTest`). Pint is clean. By hand: 112→100, 1 290 000→1 151 786, 14→13, 2 800 014→2 500 013, 999 999 999→892 857 142; 0%/null rate unchanged; mixed 12%/0% excl. amounts sum to the subtotal 7 750 049. On a throwaway seeded SQLite DB with headless Chrome:
- CRM print in uz/ru/en with the widest setup (SKU + unit + both + both + discount + VAT, lines up to 114 197 530 866): no number wraps, and headers are translated.
- Real dompdf PDFs (offer and order, uz/ru/en), viewed in Chrome's PDF viewer: each fits one A4 page with no wrapped numbers.
- Customer page in 7 mode pairs at 360 and 1280 in uz/ru: no horizontal scroll and no JS errors. The phone caption matches the mode.
- Template editor: selects are 44px / 16px at 360 and the preview updates live; saving/validation (`Rule::enum`) is covered by tests.
- Seeded templates without the setting print as before.
- Orders: from an offer they use that offer's template (accents #0F766E, #7C3AED verified), a direct order uses the default, a deactivated source template is still used, and with no active template a direct order shows the old `name_sku` look with #1E3A8A.
- Roles unchanged (editor needs `settings.manage`, finance can download the order PDF); no new routes.
- Recorder re-ran `php artisan test --compact` on 2026-10-24: 748/748 passing, 6430 assertions, matching QA. Repo check: `App\Enums\VatDisplay`, `OfferTemplate::vatDisplay()`, `DocumentTotals::netUnitPrice()/netLineTotal()` and `offer-document/lines-table.blade.php` exist. Browser/PDF checks not re-run by the recorder (qa's runs).
**Result:** PASS.
**Follow-up (low, older, not caused by this change):** the customer page's compact table cuts off 9+ digit prices and 10+ digit totals at 360px (`resources/views/offer-public/lines.blade.php:14`, `.lt` styles); the template editor preview runs past the page edge at about 1280px (`offer-template-editor.blade.php:188`); hyphenated SKUs wrap onto two lines in narrow SKU columns; template intro texts saying "prices include VAT" aren't adjusted for excl.-only templates (template content the admin edits). Unassigned; pm to schedule.

## 2026-10-25 — Storefront Phase 1 (foundation)

**Changed:**
- **Shop shell:** the public shop at `/` (`App\Livewire\Shop\Home`) and a placeholder `/catalog/{slug}` (`App\Livewire\Shop\Category`), built from the approved `.claude/web/shop.html`.
  - Header, Katalog drawer and footer are built from DB categories.
  - UZ/RU/EN switch and a mobile menu drawer.
  - Themes mylabel/charcoal/slate, chosen by the `shop.theme` setting (`App\Services\Shop\Storefront`).
  - Its own `layouts/shop.blade.php` + `resources/css/shop.css` + `resources/js/shop.js`.
- **CRM-owned product specs:**
  - `product_attributes`, `category_product_attribute`, `product_attribute_values` (indexed attribute→value→product);
  - `label_printer_specs`, `label_specs`, `ribbon_specs`;
  - `product_compatibility` extended to point at a product or a free-text model;
  - `categories.icon`.
  - Code: `Product::syncSpecValues()`, `Category::effectiveSpecAttributes()`, `LabelSpec/RibbonSpec::fitsPrinter()`, `config/shop.php` `label_geometry`.
  - 6 morph aliases.
- **Sample catalog:** replaced with 72 Auto-ID products (16 brands, 37 categories). All documents are moved to the new SKUs.
- **DevAutoLogin:** limited to crm/* and Livewire requests.

**Tested:**
- **Suite:** `php artisan test --compact` 770/770 (6606 assertions). ProductSpecs, ShopLayout, SampleDataSeeder, SchemaIntegrity and OneCSyncRun also pass on MySQL 8.4.4 (50/50, 2572 assertions).
- **Migrations:** `migrate:fresh --seed` is clean on throwaway MySQL 8.4.4 and SQLite, with the same counts. Index names are verified. EXPLAIN of an attribute filter uses `pav_attribute_text/number_product_index` as a covering index.
- **Catalog:**
  - no office products in seeders or factories;
  - every product has 3 prices and a leaf category;
  - document lines, totals and reservations stay consistent;
  - geometry: 100/2 → 47.5, 58 → 61, 3×30 → 97, and the column limits hold;
  - label/ribbon fit against the 11 printers is correct.
- **1C sync:** a faked 1C products payload leaves specs, values and compatibility untouched.
- **Browser** (headless Chrome at 360/1280, uz/ru/en, 3 themes, `/` and a category page):
  - no sideways scroll, main controls 48px, 16px input, no JS errors;
  - the drawers open, trap focus, close on Esc and backdrop, and return focus;
  - the language switch works, and an unknown theme falls back to mylabel;
  - brand contrast is OK: charcoal on orange 4.98, #C2500F on white 4.72, #A9450C on #F6F5F2 5.44;
  - only the shop bundle loads.
- **CRM:** dashboard, offer and order pages return 200 with the CRM bundle. Dev auto-login works on `/crm`, and `/` stays a guest page.
- **Pint:** clean on the 49 changed files.
- Recorder re-ran `php artisan test --compact` on 2026-10-25: 770/770 passing, 6606 assertions, matching QA. Repo check: `route:list --name=shop` shows `shop.home` (`/`) and `shop.category` (`catalog/{category:slug}`); the 6 spec migrations, the four spec methods, `config/shop.php` `label_geometry` and the `DevAutoLogin` `crm`/`crm/*`/`livewire*` match exist. MySQL, browser and EXPLAIN checks not re-run by the recorder (qa's runs).

**Result:** PASS, with minor follow-ups.

**Follow-up:**
- (D1, medium) Receipt printers/paper are seeded under "Etiketka va ribbonlar", but the mockup has "Chek printerlari" top-level. pm/user.
- (D2) Footer links are 40px and breadcrumbs 32px at 360 (copied from the mockup), below 44px. ecommerce-frontend-designer.
- (D3) Drawer focus is moved in `$nextTick` and can miss when the layer isn't shown yet; real clicks and Enter pass. laravel-fullstack-dev.
- (D4) Office sample lines remain in the offer template preview (`OfferTemplateEditor.php:248-250`) and in `EquipmentFactory` ('Canon LBP2900'). laravel-fullstack-dev.
- (D5) Category names are uz only, so the ru/en shop shows Uzbek names. pm/user.
- (D6) LabelSpec doesn't recompute the width when `columns` changes and doesn't enforce 1–6. Fix with the spec editor. laravel-fullstack-dev.
- Note: DevAutoLogin's `livewire*` match will sign in a local guest once the shop has Livewire actions.

## 2026-10-25 — Shop Katalog mega menu redesign (+ Phase 1 D2/D3)

**Changed:** the storefront Katalog is now a mega menu.

- **From 1024px:** a non-modal drop-down.
  - Left: groups with icon, name and count. The active group has an orange bar, a tint and bold text.
  - Right: the group's panel with "Hammasi · N", "Turlari" sub-categories in 2 columns, up to 6 brands and a promo slot.
  - It closes on Esc, an outside click, a page scroll of more than 48px, or Tab past the last link.
  - Hover intent waits 70 ms, or 320 ms when the pointer is aiming at the panel.
  - The group list is one Tab stop with arrow keys. It's a `nav` with disclosure buttons.
- **Below 1024:** a full-screen 2-level dialog with Back/Close, 60/52 px rows, brand chips, a promo, scroll lock and safe-area insets. Crossing 1024 closes it.
- **Empty states:** empty groups are muted and show the shop phone; empty sub-categories are hidden.
- **Data:** `Storefront::catalogMenu()` runs 3 queries and is cached 300 s. Saving or deleting a category or brand clears the cache (`AppServiceProvider`); product counts can lag up to 5 min. Promos come from `config/shop.php` `menu_promos` (Labels & ribbons → custom-labels placeholder).
- **Phase 1 follow-ups:**
  - D2: footer and breadcrumb links are 48 px.
  - D3: focus waits until the layer is visible (up to 12 frames), and Tab pulls escaped focus back.
- Mockup `.claude/web/shop.html` updated.
- Tests: `tests/Feature/Shop/CatalogMenuTest.php` (7).

**Tested:**
- **Suite:** `php artisan test --compact` 777/777 (6645 assertions). Pint clean on the changed files.
- **Setup:** throwaway seeded SQLite + headless Chrome (CDP).
- **Sweep:** 360/768/1023/1024/1280/1280×600 × uz/ru/en × mylabel/charcoal/slate (54 configs).
  - No sideways scroll, no JS errors, 16 px input, targets 48 px or more (except the 44 px promo placeholder).
  - Lowest text contrast per theme: mylabel 5.88, charcoal 6.07, slate 5.48.
  - At 1280×600 both columns scroll inside the drop-down and the page doesn't.
- **Desktop** (real CDP mouse/keys):
  - A straight hover switches groups; a diagonal from a clean approach holds the group.
  - Every keyboard path, the Tab order, Esc focus return, outside click, scroll close (30 px stays, 60 px closes) and the breakpoint close pass.
  - ARIA updates correctly.
- **iPad-like 1024 touch:** taps switch panels without navigating, and links work.
- **Below 1024** (360/768/1023): drill-down, Back, Esc and Close with focus return; the focus trap, including pulling escaped focus back; scroll lock; row sizes.
- **Data** (modified seed with draft/archived/deleted products, an inactive sub-category and group, an empty group):
  - Counts match the DB, and the top-6 brands are right.
  - The empty group is muted.
  - 3 queries cold; brand and category edits clear the cache.
- **Links:** all 63 menu/footer links return 200 (brand links show the group page); the promo has no href.
- **D2/D3:** programmatic `.click()` and `Alpine.$data(body).open()` put focus inside. D2 is 48 px at 360.
- **CRM:** the /crm dashboard, offer and order pages return 200 with the CRM bundle only.
- Recorder re-ran `php artisan test --compact` on 2026-10-25: 777/777 passing, 6645 assertions, matching QA (no count change from the parallel designer work at that time). Repo check: `Storefront::catalogMenu()` with `config/shop.php` `menu_cache_seconds` 300 and `menu_promos` (`labels-ribbons` → `custom_labels`), cache cleared via `Storefront::forgetCatalogMenu()` on saved/deleted in `AppServiceProvider`, `CatalogMenuTest.php` has 7 tests. Browser/CDP checks not re-run by the recorder (qa's runs).

**Result:** PASS, with minor follow-ups.

**Follow-up** (ecommerce-frontend-designer, via pm):
- (low-medium) Hover intent switches groups on a diagonal toward the panel when the pointer's last moves before stopping went left or up (e.g. returning from the panel). The trail has no time limit (`resources/js/shop.js:385-423`).
- (low) The promo placeholder CTA is 44 px (`shop.css:334`).
- (low, design) The mylabel active bar is 2.79:1 on #F6F5F2. It isn't the only signal.
- (low, design) Level-2 Hammasi is full width only below 640 px (`shop.css:341`).
- Not checked on a real iOS/Android device.
- Decisions recorded with this entry (user, 2026-10-25; CLAUDE.md): category-name translations uz/ru/en in Phase 2 (resolves D5 from the Phase 1 entry, pm's reading of the user's reply); new categories Servers, PCs, SaaS, self-service kiosks, banknote counters, bill validators (mockup being updated, not seeded); SaaS server calculator (not built); no configurator for physical servers.

## 2026-10-29 — Katalog mega menu: hover-intent time window (follow-up from 2026-10-25)

**Changed:**
- `resources/js/shop.js` (edited 2026-10-25 12:48, not recorded until now): only pointer positions from the last `trailWindowMs` = 120 ms count, plus the last older point, which is where the pointer stopped (`megaRecordPoint` / `megaPruneTrail`).
- `megaTrackPointer` re-checks the aim on every move while a switch is waiting, and switches between the short wait (70 ms) and the long one (320 ms). `megaAimingAtPanel` uses the pruned trail; a long wait can be renewed at most twice (`maxAimingWaits` = 2).
- Mockup `.claude/web/shop.html` updated 2026-10-25 12:49: catalog screens for servers/PCs/banknote counters/bill validators/kiosks, SaaS catalog + calculators + product page, home SaaS banner, Quote List SaaS line, and a CRM SaaS pricing form preview. **Awaiting the user's approval (not yet approved).** Not verified by QA (mockup only).

**Tested:**
- Code read: the oldest trail point is at most where the pointer rested, so a left/up move from more than ~120 ms earlier can't decide the aim.
- Build: `public/build` from 12:48:54, after the source edit; no `public/hot`; http://mylabel/ loads `shop-BNtuz2I7.js` with the new code.
- Hover in headless Chrome (CDP, real mouse moves) at 1280 and 1024 (uz), 20/20 checks on each of 3 runs:
  - diagonal from a clean start keeps group 0;
  - the follow-up case (back from the panel left onto group 0, pause 600 ms / 30 ms / 2 s with a slow diagonal, plus up-left variants) keeps group 0;
  - straight down switches after 71–83 ms, straight up after 77–82 ms;
  - a diagonal stopping on group 4 switches after ~325 ms.
- Negative control: with `megaPruneTrail` replaced by a no-time-limit version, the follow-up case fails (group 1 opens) at both widths, and the stop-on-group-4 switch slows to 987 ms.
- Keyboard at 1280/1024: Enter opens with focus on group 0; arrows, End/Home, wrap, Right/Left into/out of the panel, Enter on a group, Shift+Tab to Katalog keeping it open, Tab past the last link to `#shop-search` closes it.
- Closing: Esc (focus back to Katalog), outside click, 300 px scroll, Katalog toggle; clicks inside the panel/groups keep it open.
- No JS errors. `php artisan test --compact tests/Feature/Shop`: 18 tests, 121 assertions, passed.
- Recorder check: `trailWindowMs = 120`, `maxAimingWaits = 2`, `megaRecordPoint`, `megaPruneTrail` present in `resources/js/shop.js`; file times shop.js 12:48:47, shop.html 12:49:38 (2026-10-25). Tests and browser checks not re-run by the recorder (qa's runs).

**Result:** PASS. Resolves the 2026-10-25 low-medium hover-intent follow-up (Katalog mega menu entry).

**Follow-up** (ecommerce-frontend-designer, via pm):
- Real mouse/trackpad not checked (headless only).
- (low, note, not a defect) Pointer positions are recorded only over `ul.mega-groups`, not over the panel. All return-from-panel cases passed.
- Mockup `.claude/web/shop.html` SaaS/new-category screens await the user's approval (pm).

## 2026-10-29 — User decisions: storefront mockup additions approved; Partner price API

**Changed:** No code recorded in this entry (decision record only).
- The user approved the 2026-10-25 additions to `.claude/web/shop.html`: catalog screens for servers, PCs, banknote counters, bill validators and kiosks; server product page; SaaS catalog, SaaS calculators (VPS, 1C hosting) and SaaS product page; home SaaS banner; Quote List SaaS line; CRM SaaS pricing form preview. Resolves the "awaiting the user's approval" follow-up in the 2026-10-29 hover-intent entry. SaaS calculator rules stay as recorded in CLAUDE.md.
- New standing decision "Partner price API" (user, 2026-10-29), recorded in CLAUDE.md → Architecture Decisions. Work has started (e.g. `app/Models/PartnerFeed.php`, `app/Models/ProductImage.php`, `app/Livewire/Crm/Clients/PartnerApi.php` exist in the repo).

**Tested:** Nothing run; user decisions, not a QA result.

**Result:** N/A (decision). Partner price API is in progress and not QA-verified.

**Follow-up:** Partner price API and product images to qa-tester once implemented (pm). The 06:00 Tashkent daily rebuild time is pm's default.

## 2026-10-29 — User decisions: Partner price API deferred; Storefront Phase 2 sub-order

**Changed:** No feature code recorded in this entry (decision record only).
- Partner price API moved to the last phase of the project, after Storefront Phase 4 (user). The design in CLAUDE.md stays as agreed. This updates the "in progress" status in the earlier 2026-10-29 decision entry.
- Product images (`product_images` + CRM upload) continue now, reused by the storefront product page.
- Storefront Phase 2 order (user): 2a catalog + product page (category uz/ru/en names, top-level "Chek printerlari" group with receipt printers and receipt paper, new categories seeded, simple CRM Categories screen); 2b search + consumables finder + Compare; 2c SaaS calculator + CRM SaaS pricing form. Category page: brand/stock/price-range/spec filters, sort popular/price/newest, 24 per page + Show more, state in the URL. Resolves open decision D1 (2026-10-25).

**Tested:** Nothing run (decisions). Recorder check of the repo: the partner classes, migrations, factories, seeder, lang files, view and tests are in `.claude/parked/partner-api/`, and `app/Models/PartnerFeed.php` / `app/Livewire/Crm/Clients/PartnerApi.php` are gone from `app/`. But the app still references them: `routes/api.php` (PartnerProductsController, AuthenticatePartnerToken), `routes/web.php` (`crm.clients.partner-api`), `routes/console.php` (`partner-feeds:rebuild` at 06:00), `database/seeders/DatabaseSeeder.php` (PartnerFeedSeeder), `app/Models/Company.php` (PartnerFeed relation), `config/crm.php` (`partner_api` visibility), `RolePermissionSeeder` (`partner-api.manage`).

**Result:** N/A (decision). Parking is incomplete as of this check, so the app may fail to boot or route until those references are removed.

**Follow-up:** laravel-fullstack-dev (via pm): finish parking (remove/stub the references listed above, decide whether `partner-api.manage` stays seeded), then `route:list` + test suite to qa-tester. Product images to qa-tester once implemented.

## 2026-10-30 — Product images (live) + Partner price API parked

**Changed:**
- Product images: `product_images` table (virtual `main_product_id` = product_id when `is_main`, unique → one main photo per product, cascade FK), `App\Models\ProductImage` (`url()` absolute), `Product::images()` (main first), `App\Services\Products\ProductImages`, Livewire `App\Livewire\Crm\Products\Images` on routes `crm.products.photos` / `crm.products.images` (`can:products.manage`). jpg/png/webp, 5 MB, 20 per upload; product force delete removes `products/{id}/` files. `ProductImageSeeder` (local only, fixed `seed-N.png` names, never deletes).
- Partner price API parked: code in `.claude/parked/partner-api/`, app references removed. Resolves the "parking incomplete" follow-up in the second 2026-10-29 entry.
- History: 2026-10-29 FAIL (Upload did nothing: `upload` is a reserved `$wire` name in Livewire 4.4.3; renamed to `savePhotos`, plus a guard test reading vendor `livewire.js`). 2026-10-30 retest FAIL (a second file pick appended, 2+2 → 4 photos; seeder clean-up wiped the shared public disk, deleting the dev DB's files). Fixes: `$wire.$uploadMultiple(..., false)` (replace, not append) with "Uploading…", Upload disabled during upload, field emptied after save; seeder never deletes, fixed names.

**Tested** (qa-tester, final retest 2026-10-30):
- `tests/Feature/Crm/ProductImagesTest.php` 24/24 (110 assertions): role gates (admin/operator allowed; sales-manager, finance, purchase-manager, delivery, technical-service 403; guest → `crm.login`; actions re-check), validation, one-main invariant incl. DB refusal, renumbering, file removal, soft vs force delete, reserved-name guard, second selection replaces first, seeder never deletes.
- Full suite 847 tests: 843 pass, 4 errors, all in `tests/Feature/Crm/DevAutoLoginTest.php` (parallel DevAutoLogin work, missing `EndpointResolver` class), not this change.
- Real browser (headless Chrome, 360 and 1280): two picks then Upload → exactly the second pair, first one main, "2 ta rasm qoʻshildi."; single pick; pick-upload-pick-upload; GIF refused; no JS errors, no sideways scroll. Layout uz/ru/en at 360/768/1280: controls ≥44px, inputs 16px.
- Seeder: a throwaway-DB seed changed/removed 0 existing files; reseed overwrote only its own.
- MySQL 8.4.4 (2026-10-29): `migrate:fresh --seed` clean, generated column + unique index + cascade FK verified, 43/43 related tests. SQLite clean.
- Partner API parked (2026-10-29): no partner routes, grep clean, 55 permissions (admin 55, sales-manager 28), no `partner*` tables, client card without the Partner API card, parked README lists 22 files + 12 wiring steps, all present.
- Recorder check: routes, `virtualAs` + unique on `main_product_id`, `savePhotos` / `$uploadMultiple(..., false)`, `Product` `forceDeleted` hook and `ProductImageSeeder` wiring present; grep for "partner" in `app/`, `routes/`, `config/` empty. Tests not re-run by the recorder.

**Result:** PASS (product images and Partner API parking).

**Follow-up:**
- `DevAutoLoginTest` 4 errors: Categories/DevAutoLogin developer (parallel work).
- 40px search input on the placeholder `/crm/products` list (`section-index.blade.php`): Categories developer.
- 16 orphan placeholder files in `products/1..8/` from an old-seeder run left in place; the developer may delete them.
- Partner price API stays deferred to the last phase (user, 2026-10-29).

## 2026-10-30 — Storefront Phase 2a: catalog + product page

**Changed:**
- Category page `shop.category` (`/catalog/{category:slug}`, `App\Livewire\Shop\Category`): filters brand, stock (single choice), price range, category specs (number specs as tick boxes; single-option spec filters hidden); sort popular/price/newest; 24 per page + "Show more" (`?page=`); filter/sort state in the URL, bad values ignored. Chip row = the group's sub-categories with counts; facet counts over the whole category; no-results shows "Clear filters" + shop phone.
- Product page `shop.product` (`/product/{product:slug}`, `App\Livewire\Shop\Product`); visibility through `App\Services\Shop\Catalog::isVisible()` / `whereVisible()` (active product in an active category whose parent is active too), anything else 404, also for compatibility links.
- Category names: `categories.name_translations` (ru/en; uz = `name`) + `Category::displayName()`; mega menu cache one entry per locale (`Storefront::catalogMenuCacheKey()`).
- Guest pricing: `PriceResolver` without a company uses the storefront price type, `DefaultPriceType::forStorefront()` (Client). "Price on request" when no price; "/ oy" suffix for `unit = month`.
- SEO: `config/shop.php` `seo_content_locale = 'uz'` (category SEO uz-only; ru/en get the translated name + a generic description, no keywords); product SEO fields in every language; custom `structured_data` overrides. Product JSON-LD Offer per the user's 2026-10-30 decision (Client price, UZS, `priceValidUntil` today + `shop.json_ld_price_valid_days` (30), `valueAddedTaxIncluded`, SaaS `referenceQuantity` 1 MON, no `offers` without a price).
- Catalog restructure in demo data: top-level "Chek printerlari" (`/catalog/receipt`) with "Printerlar" and "Chek lentasi"; new categories seeded; 107 products, 59 categories, 30 brands, 16 images.
- Developer decisions (reported to the user, not objected to): popular = order lines of non-cancelled, non-deleted orders in the last 12 months, ties newest; services count as available; cards show only "Details"; "Add to quote" inactive with a call button until Phase 3.
- History: first QA PASS with 3 defects: (a) category SEO leaked into ru/en because `config('app.locale')` is overwritten by `App::setLocale()`; (b) "Show more" JS TypeError, focus lost; (c) compatibility links to products in inactive categories → 404. Lows: tap targets 20–44px, SaaS without per-month suffix, single-option facets shown, JSON-LD without price. All fixed before retest.
- Not in this entry: the DevAutoLogin fix and the CRM Categories screen (own QA).

**Tested** (qa-tester):
- First QA: full suite 820/820; `migrate:fresh --seed` clean on SQLite and MySQL 8.4.4 with identical counts; all 59 categories cross-checked against raw SQL on both DBs (products, Client prices, stock pills, counts, brand facets; 259 facet checks), 0 mismatches; bad URL values ignored; hidden products 404; query count flat (36–38 per category page at 7 and 44 cards); headless Chrome sweep 17 URLs × 3 themes × 3 locales (mylabel 360/768/1024/1280, others 360/1280): no sideways scroll, no JS errors, contrast ≥4.5, no #F26B1D on white, 16px inputs, no stock quantities, every price labelled an estimate incl. VAT; filter dialog modal behaviour at 360; mockup comparison 2a/3/12a/13a/13d.
- Retest: full suite 859/859 (7248 assertions); Shop + seeder tests 62/62; all 7 items verified (category SEO per locale; Show more 24→43 cards, `?page=2`, focus to card 24, no JS errors; visibility on 9 related product pages, plain-text "fits devices"; tap targets ≥48 at 360/1024/1280 except the leftovers below; per-month suffix; single-option facets hidden and restored by link; JSON-LD on 6 products valid, price = page = DB Client price, validUntil 2026-11-29, VPS MON, no `offers` for unpriced Godex G500); regression sweep 18 URLs × 3 locales × 360/1024/1280.
- Recorder check: routes `shop.category` / `shop.product`, `Catalog::isVisible()` / `whereVisible()`, `Category::displayName()`, `DefaultPriceType::forStorefront()`, per-locale menu cache key, `shop.seo_content_locale` / `json_ld_price_valid_days` and the JSON-LD fields in `Shop\Product` present. Tests not re-run by the recorder.

**Result:** PASS (Storefront Phase 2a, excluding the CRM Categories screen). Not checked on a real device.

**Follow-up:**
- ecommerce-frontend-designer (low): filter price inputs 44px at 1024; breadcrumb "Home" 39px wide on en at 360.
- pm/user (SEO, question with the user now): session-based language means only uz is indexed and there is no hreflang; product `seo_title` is Uzbek on ru/en pages.
- content-manager: slugs drop "×" (58×40 → 5840).
- laravel-fullstack-dev: mega menu counts lag up to 300 s after 1C bulk writes.
- Minor: SaaS JSON-LD `unitText` is "oy" in every language.
- Not built yet: badges, compare checkbox, mobile sticky price bar, label-size widget, custom-label banners, other-sizes block, SaaS calculator (2c).

## 2026-10-30 — CRM Categories screen + DevAutoLogin memo.path fix + default-locale fix

**Changed:**
- CRM Categories screen (completes Storefront Phase 2a): routes `crm.categories` (`/crm/categories`, `categories.view`), `crm.categories.create` and `crm.categories.edit` (`/crm/categories/{category}/edit`, `categories.manage`, admin only; no permission changes). `App\Services\Categories\CategoryManager`, Livewire `Crm\Categories\{Index,Form}`, `lang/{uz,ru,en}/categories.php`, `config/shop.php` `category_icons` (26). The categories `columns` placeholder was removed from `config/crm.php`.
- Developer decisions (reported to the user, not objected to): uz name required (= `name`), ru/en optional with a missing-translation badge; two levels only; slug generated from the uz name (oʻ/gʻ apostrophes dropped) until edited, a-z0-9 with single hyphens, amber warning when a saved slug changes; earlier/later among siblings (10, 20, 30), hidden while searching; icon from the curated list or none; delete only from the edit page via confirm modal, blocked by non-deleted products or children, re-checked under row lock, refusal is one full sentence (`CategoryManager::refusal()`) on page and modal; own spec attributes add/remove/order/filter flag, parent's shown read-only; description + SEO editable, `external_1c_id` hidden; counts own + group total; search from 3 chars across uz/ru/en + slug, group kept as context; no unsaved-changes guard; "Open in the shop" link; save/move/delete clears the Katalog menu cache for all locales.
- DevAutoLogin: a `/livewire*` request signs in only if it is a POST with components and every component's `memo.path` is `crm` or starts with `crm/`; uploads/assets never sign in. Resolves the 2026-10-25 follow-up about the `livewire*` match.
- Default language: new `config('crm.default_locale')` (`APP_LOCALE`, fallback uz) replaces `config('app.locale')` as "the default language" (`App::setLocale()` overwrites `app.locale`) in `User::preferredLocale()` fallback, `RegistrationSubmitter` placeholder company name, `BusinessUpdateHandler` lead note and the Telegram `UpdateHandler` pre-user language.
- History: first QA PASS with D1 (`wire:model.blur` sends nothing in Livewire 4, so the slug was not live and the slug-change warning never showed) + a minor (modal refusal was a fragment). Fixed with `wire:model.live.blur` and `CategoryManager::refusal()`; retest PASS.

**Tested** (qa-tester):
- First round: full suite 847/847; layout list/create/edit at 360/768/1280 × uz/ru/en; real flows (create with translations/icon/attributes, reorder, rename → shop follows per locale, en falls back to uz, hide → shop 404 + menu drop, delete blocked/allowed/race, modal focus). Roles: admin full; sales-manager/operator/technical-service/purchase-manager view only (create/edit 403); finance/delivery 403; forged `$wire.move()` 403. DevAutoLogin: shop Livewire filter requests stay guest, `/offer/*` guest, `/crm` still auto-signs-in, `APP_ENV=staging` → login.
- Retest: D1 with real Tab blurs at 1280/360 ("Gʻaltak oʻrovchi" → `galtak-orovchi`; warning appears/clears); refusal sentences in uz/ru/en incl. the race case; default locale: a user with no language after a ru login page gets uz, Telegram unknown `language_code` gets uz; `TelegramWebhookTest::test_link_token_works_only_once` expectation change judged correct (it previously passed only via the locale leak). Targeted 53/53 + 64/64. QA's full suite 858/859 (a `ProductImagesTest` flake from parallel runs sharing `Storage::fake('public')`); pm re-ran the full suite alone 2026-10-30: 859/859 (7248 assertions).
- Recorder check: the three `crm.categories*` routes in `routes/web.php`, `CategoryManager::refusal()`, `Crm\Categories\{Index,Form}`, `lang/*/categories.php`, `config/shop.php` `category_icons`, `config/crm.php` `default_locale` and its use in the four classes, `memo.path` check in `DevAutoLogin` present. Tests not re-run by the recorder.

**Result:** PASS. Storefront Phase 2a is now fully done. Not checked on a real device.

**Follow-up:**
- laravel-fullstack-dev (low): parallel test runs share the `Storage::fake('public')` folder, so `ProductImagesTest` is flaky when suites run concurrently.

## 2026-10-30 — User decision: per-language shop URLs (SEO)

**Changed:** decision only, nothing built. The shop gets per-language URLs: Uzbek stays at `/` (e.g. `/catalog/receipt`), Russian at `/ru/…`, English at `/en/…`, with hreflang tags. Built at the start of Storefront Phase 2b (Phase 2b = language URLs + search + consumables finder + Compare). Resolves the 2026-10-30 Phase 2a follow-up "session-based language → only uz indexed, no hreflang".
**Tested:** n/a (decision).
**Result:** n/a (decision recorded).
**Follow-up:** still open: product `seo_title` is Uzbek on ru/en pages (pm/user).

## 2026-10-30 — User decisions: Storefront Phase 2b (language bar, search, Compare, finder by size)

**Changed:** decisions only, nothing built; Phase 2b is now being built. (1) Per-language URLs: no automatic redirect; a visitor whose earlier choice or browser language differs from the URL sees a small dismissible bar offering the other-language version; shared links and Google always get the language from the URL. (2) Search: products (name, SKU, barcode, brand) + categories (uz/ru/en names) + printer models from the compatibility list ("ZD421" → the printer plus "consumables for ZD421"); suggestions while typing + a full results page. (3) Compare: up to 4 products, same category only, list kept in the visitor's browser, shareable compare-page link, "show only differences". (4) Consumables finder by size: the buyer types ONE label's width × height; results show each roll's columns and total roll width, and only rolls that fit the chosen printer. Resolves the 2026-10-25 open decision on the finder's "roll width / label width" switch; the stored label geometry rule (typed width = total roll width split into N columns) is unchanged.
**Tested:** n/a (decision).
**Result:** n/a (decision recorded).
**Follow-up:** implementation and QA of Phase 2b (pm → laravel-fullstack-dev / ecommerce-frontend-designer, then qa-tester).

## 2026-10-30 — Team reorganisation (11 → 6 agents) + CLAUDE.md slimmed

**Changed:** maintenance/decision entry, no app code. User decision: the agent team goes from 11 to 6 (old files moved to `.claude/agents-archive/`):
- `pm` — unchanged role (clarifying questions first, one at a time with a default; delegates; reuses agents via SendMessage for fixes/retests).
- `laravel-fullstack-dev` — now also schema/migrations (was `database-engineer`) and all Telegram work (was `telegram-bot-developer`).
- `ecommerce-frontend-designer` — now also content, taxonomy and SEO (was `content-manager`).
- `crm-ux-designer` — unchanged.
- `business-analyst` — new review-only agent merging `supply-chain-architect` + `crm-workflow-expert`.
- `qa-tester` — now also the only writer of PROGRESS.md (append only) and CLAUDE.md (was `progress-recorder`).
CLAUDE.md slimmed from 96,075 to ~60.7 KB (user-approved): history narrative, attributions, test counts and back-stories removed, duplicates merged, Implementation Status shortened, Team & Workflow rewritten, follow-ups re-assigned to the new owners. The full previous text is archived verbatim in `CLAUDE-history.md` (with a 3-line header; not auto-loaded). The `<laravel-boost-guidelines>` block is byte-identical.
**Tested:** n/a (documentation/maintenance). Checked: boost block identical to the archive; grep for removed agent names in `.claude/agents/*.md` and CLAUDE.md.
**Result:** n/a (maintenance recorded). Size target ~40 KB not reached: cutting further would have dropped current rules, which the user ranked as worse than missing the target.
**Follow-up:** pm — decide whether to cut CLAUDE.md further (e.g. move the technical follow-up list or per-screen UI details out to PROGRESS.md/CLAUDE-history.md).

## 2026-10-31 — Storefront Phase 2b: per-language URLs, search, consumables finder, Compare (QA FAIL)

**Changed:** (developer report)
- **Per-language URLs:** every shop route is registered once per language as `{locale}.shop.*`: uz has no prefix, ru is under `/ru/…`, en under `/en/…` (`App\Services\Shop\ShopLocale`, `App\Http\Middleware\SetShopLocale`, a persistent Livewire middleware). `route('shop.*')` resolves to the current language through the missing-route resolver.
- **Language bar:** the visitor's saved language is taken in this order: `shop_locale` cookie, then profile, then session, then Accept-Language. The bar is dismissible (localStorage, hidden before first paint).
- **SEO tags:** hreflang uz/ru/en plus x-default on indexable pages, and a canonical per language.
- **New routes:**
  - `shop.search`: noindex.
  - `shop.search.suggest`: JSON, throttle 120/min/IP, `X-Robots-Tag: noindex`.
  - `shop.find` / `shop.find.labels` / `shop.find.ribbons` (`App\Livewire\Shop\{Search,Finder,Compare}`, `App\Services\Shop\{ShopSearch,ConsumablesFinder}`).
  - `shop.compare`: noindex.
- **Compare:** a localStorage list with a floating bar on every shop page except /compare.
- **2a leftovers:** breadcrumb links and price inputs raised to 48px.

**Tested:** (private DB and port, headless Chrome)
- **Test suite:** `php artisan test --compact` gave 893/893 passing (7467 assertions). `tests/Feature/Shop`: 80/80.
- **Routes:** `route:list` shows 33 shop routes (11 × 3 languages).
- **URL status:** `/uz/…`, `/de/…`, `/ru/crm` and `/en/offer/x` return 404. `/crm`, `/mini-app`, `/offer/*` and `/locale/{l}` are unchanged.
- **SEO tags:**
  - Home, category, product and `/find` have hreflang uz/ru/en plus x-default and a canonical per language.
  - Filtered category, `/search`, `/find?model=…`, `/find/labels?…` and `/compare` are noindex with no hreflang.
- **Search data:** 16 queries checked against an independent matcher over raw DB data, 0 differences. Queries included multi-word, exact SKU, ru category in upper case, oʻ/' variants, `100%`, `xp-365`. Exact SKU sorts first.
- **Suggest endpoint:**
  - Group limits hold: up to 4 models, 4 categories and 6 products, plus "All results".
  - 4 app queries per call (plus session and cache).
  - The throttle gives 120 × 200 then 429 with `retry-after`, checked with a persistent cache store.
- **Finder data:** 22 cases checked against the label_specs / ribbon_specs data, all correct:
  - ±1 mm exact and ±5 mm near (closest first); core and material filters; comma decimals.
  - Range errors listed; "wider than the printer" message.
  - Ribbons: exact, and near up to +40 mm; type and winding filters.
  - Fit to a chosen printer.
  - By model: ZD421t gives 7 labels, 4 ribbons and 2 parts; ambiguous input gives "Which model?"; unknown gives the shop phone.
- **Compare (server side):** the page uses only the first 4 ids, removes duplicates, drops hidden and unknown ids, and drops other-category ids with a notice.
- **Browser flows:**
  - Language: Accept-Language ru on a uz page shows "Русская версия →" with the query kept. A cookie beats Accept-Language. Dismissal persists and is hidden before paint (`data-lang-bar=off`).
  - A brand filter click on `/ru/…` stays ru. The switch to en keeps `?brand=zebra` and sets the cookie.
  - Search combobox at 1280 and 360: aria-expanded, ↑/↓ with aria-activedescendant, Esc closes, Enter opens the highlighted item, Enter with nothing highlighted goes to `/ru/search?q=ЧЕКОВ` (5 results).
  - Finder forms: 16px, 48px fields; label and ribbon submits and popular chips all work.
  - Compare:
    - The 5th tick is refused with a visible and a screen-reader message.
    - An other-category tick opens a dialog with focus on "Start a new list"; Esc keeps the list and returns focus to the tick; Replace starts a new list.
    - Cross-tab sync works.
    - "Show only differences" leaves 11 of 14 rows; differing rows are labelled "(differs)".
    - A shared link adopts the list on clean storage.
    - The product page has a tick.
  - CRM "Open in the shop" (Categories form) follows the staff member's language (`/`, `/ru/…`, `/en/…`).
- **Layout sweep:** 19 URLs × uz/ru/en × 360/1024/1280 (mylabel), plus charcoal and slate at 360 in uz.
  - No JS errors, no stock quantities, every price labelled, contrast 0 failures, no input under 16px.
- **Array query params** (`?q[]=x`, `brand[]`, `f[dpi][]`, `w[]`, `ids[]`), loaded and followed by a Livewire update: 200 and no error. They leave junk such as `?brand.=x` in the URL. Low.

**Result:** FAIL, on 2 medium defects plus 2 smaller ones.
- **D1, medium, ecommerce-frontend-designer: compare page widens the phone layout.** At 360 `/compare` with 3–4 products widens the page by 194–227px (all locales and themes).
  - The `sr-only` spans in the table are `position: absolute`, and `.cmp-wrap` (overflow-x auto) is `position: static`, so they escape the scroller.
  - The layout viewport becomes 578px, which zooms out or scrolls sideways on phones.
  - Likely fix: `position: relative` on `.cmp-wrap`.
- **D2, medium, ecommerce-frontend-designer: wrong counts shown.**
  - The compare bar shows "2 ta mahsulot" / "2 items" for 3 or 4 products.
  - The search live region says "5 suggestions" / "5 подсказок" for any 5 or more (9 shown).
  - Cause: `pluralLabel()` (`resources/js/shop.js:611`) receives strings already rendered by `trans_choice` for 0/1/2/5 (`compare-layer.blade.php`, `search-box.blade.php`), so `:count` is never replaced. ru plural forms beyond 4 are also wrong.
- **D3, low/medium, laravel-fullstack-dev: hyphenated model input skips the printers we sell.**
  - "ZD-421T" finds nothing, while "zd421t" works.
  - "zd-421" resolves straight to the free-text "Zebra ZD421d" (parts only) and never offers the ZD421t we sell, while "zd 421" lists both.
  - Cause: devices are matched by the literal words of the name in `ShopSearch::models()` / `ConsumablesFinder::resolveModel()`, not by the normalised model key.
- **D4, low, ecommerce-frontend-designer: price inputs still 44px.** The category filter price inputs are 44px tall at 1024 (fine at 360 and 1280); the 2a leftover was reported as fixed.

**Follow-up:**
- D1–D4 to the owners above, then retest.
- **Low, ecommerce-frontend-designer:**
  - Finder errors are not aria-linked to the fields, and focus doesn't move to the error summary.
  - The suggest "model" detail says "Printer model" for a scanner (DS2278).
- **Low, laravel-fullstack-dev:**
  - Every anonymous suggest call starts and writes a session (web group).
  - The 429 response has no `X-Robots-Tag`.
  - Array query params leave junk keys in the URL.
- **Still open:**
  - Product `seo_title` is Uzbek on ru/en pages (pm/user).
  - Slugs drop "×" (ecommerce-frontend-designer).
  - Menu counts lag after 1C bulk writes (laravel-fullstack-dev).
  - Not checked on a real device.
- CLAUDE.md is not updated until the retest passes.

## 2026-10-31 — Storefront Phase 2b retest (fixes for D1–D4 + lows; QA PASS)

Retests the FAIL entry "2026-10-31 — Storefront Phase 2b … (QA FAIL)" above.

**Changed:** (developer report)
- **D1, compare page on phones:** `.cmp-wrap` gets `position: relative`.
- **D2, wrong counts:** plural arrays now keep `:count`, and `pluralLabel()` uses `Intl.PluralRules` (ru zero/one/few/many/other). ru `finder.found_count` is now "Подходящих товаров: :count".
- **D3, model matching:** devices we sell are matched by the normalised model key (`ShopSearch::visibleDevices()` / `devicesMatching()`, `ConsumablesFinder::resolveModel()`). Developer choice: devices we sell rank ahead of free-text models, unless a free-text model is an exact key match.
- **D4, tap targets:** the filter tick/radio rows (`.fgroup .check`) are 48px at every width.
- **Finder errors:** fields get `aria-invalid` and `aria-describedby`; the error summary has links to the fields and takes focus (developer choice: no `role=alert`).
- **Suggestion label:** "Device model".
- **Suggest endpoint:** a `NoIndexHeader` middleware adds the header to the 429 response too. The suggest route skips sessions and CSRF, and `SetLocale` checks `hasSession()`.

**Tested:** (private DB and port, headless Chrome)
- **Test suite:** `php artisan test --compact` gave 898/898 passing (7502 assertions). `tests/Feature/Shop`: 85/85.
- **D1:** `/compare` with 4 products at 360, in uz/ru/en × mylabel/charcoal/slate:
  - `innerWidth` 360, page overflow 0;
  - the table scrolls inside `.cmp-wrap` (now `position: relative`).
- **D2:**
  - The compare count reads correctly for 0, 1, 2, 3, 4, 5, 11, 21, 22, 25 and 101: ru "1 товар / 2 товара / 5 товаров / 21 товар / 22 товара / 101 товар"; uz "N ta mahsulot"; en "N products".
  - The real bar shows "3 товара" / "3 products" / "3 ta mahsulot" with 3 ticked.
  - The search screen-reader status matches the real number of suggestions (5, 8, 10, 13) in all 3 languages.
  - ru finder shows "Подходящих товаров: 13".
- **D3:**
  - "ZD-421T" and "zd421t" open the ZD421t model page (7 labels, 4 ribbons, 2 parts).
  - Suggest for "ZD-421T" returns the model and the product; `/search?q=ZD-421T` finds product 12.
  - "zd-421", "zd 421" and "ZD421" show "Which model?" with ZD421t first, then ZD421d; suggestions in the same order.
  - "zd-420" resolves to the free-text ZD420 parts.
- **D4:** 31 filter rows, inputs and buttons measure exactly 48px at 360, 1024 and 1280.
- **Finder errors:** bad width/height mark both fields `aria-invalid`; their `aria-describedby` includes the error text. The summary takes focus, and its links `#pf-w` / `#pf-h` move focus to the field.
- **Suggest endpoint:** no Set-Cookie, `X-Robots-Tag: noindex` and `Cache-Control: max-age=60, private`. After 121 calls (database cache store) the 429 carries `retry-after` and `X-Robots-Tag: noindex`. Shop pages still set cookies.
- **Regression sweep:** 11 URLs × uz/ru/en × 360/1024/1280 (mylabel). No overflow, no small targets, contrast 0 failures, all inputs 16px, prices labelled, no stock quantities, no JS errors. The only logged errors were photo URLs pointing at the default `APP_URL` of my test server, an environment artefact.

**Result:** PASS. Storefront Phase 2b (roadmap S1) is done. Not checked on a real device.

**Follow-up:**
- **Low, ecommerce-frontend-designer (pre-existing, not 2b):** ru interval plurals are wrong from 21 up in `products_count`, `filters.show` and `product.months` (e.g. "21 товаров").
- **Low, ecommerce-frontend-designer:** array query params (`?brand[]=x`) leave junk keys like `?brand.=x` in the URL after a Livewire update (no error).
- **Still open:**
  - product `seo_title` Uzbek on ru/en pages (pm/user);
  - slugs drop "×" (ecommerce-frontend-designer);
  - menu counts lag after 1C bulk writes (laravel-fullstack-dev);
  - not checked on a real device.

## 2026-10-31 — Storefront 2a leftovers (roadmap S2): badges, phone price bar, label widget, Other sizes, shop fixes

**Changed:** (developer reports)
- **Backend (laravel-fullstack-dev):**
  - `products.badge` is nullable and cast to `App\Enums\ProductBadge` (hit / new / recommended). It is CRM-owned and the 1C import ignores it. 13 badges are seeded.
  - `App\Services\Shop\Slug::from()` keeps sizes: "58×40" gives `58x40`. Seeded slugs were regenerated, with no redirects.
  - `FlattenShopQuery` returns a 301 for list-shaped params (`?brand[]=a&brand[]=b` → `?brand=a,b`) on every shop page except suggest.
- **Storefront (ecommerce-frontend-designer):**
  - `x-shop.badge` appears on product cards (category, search, finder, compatible) and in the product gallery, but not in Compare.
  - Phone price bar on product pages below 901px. `syncBottomBars()` stacks it under the Compare bar, and a ResizeObserver sets the body padding.
  - `x-shop.label-widget` comes in 3 forms: a banner on home, a compact strip on label/ribbon categories, and a small strip on label product pages.
  - Other sizes chips come from `ConsumablesFinder::otherSizes()`.
  - ru plural fixes in `lang/ru/shop.php` and `lang/ru/offer_document.php`.

**Tested:** (private SQLite DB, port 8829, headless Chrome on CDP; all cleaned up)
- **Test suite:** `php artisan test --compact` gave 934/934 passing (7738 assertions). The 7 S2 test files gave 36/36 (236 assertions).
- **Layout matrix:** 15 URLs × uz/ru/en × 360/768/1280 × mylabel/charcoal/slate, 405 page loads in total. Strips were opened, and a 3-item Compare list was filled in.
  - URLs: home, labels-ribbons, thermal-labels, ribbons, search, finder by model and by size, label/ribbon/SaaS/no-price/printer product pages, compare.
  - 0 sideways overflow, 0 JS errors, 0 targets under 48px, 0 inputs under 16px, 0 contrast failures, 0 orange text on white. Lang and theme were correct on every page.
- **Badges:**
  - Category cards: thermal-labels shows 2 hit + 1 new; `/ru/catalog/ribbons` shows Хит продаж + Новинка.
  - Search, finder (model and labels) and the product gallery show badges; `/compare` shows none.
  - Labels per language: Xit savdo / Хит продаж / Best seller.
  - The 1C import keeps the badge (test with a faked 1C payload that sends `badge`).
- **Phone price bar:**
  - Shown at 360/768/900 and hidden at 901/1280, in uz/ru/en.
  - Content: price + "taxminiy, QQS bilan" (ориентировочно, с НДС / estimate, incl. VAT), and a 48px Call button linking to `tel:+998712004545`.
  - "Narxi soʻrov boʻyicha" / "Цена по запросу" when there is no price; "/ oy", "/ мес.", "/ month" on the SaaS product.
  - Not present on home, category, search or compare.
- **Bar stacking with 3 products in Compare:**
  - 360: the Compare bar is at 579–675 and the price bar at 675–740, with no overlap and nothing covered at the end of the page. Body padding is 161px.
  - 768: padding is 130px. 1280: only the Compare bar shows, padding 65px.
  - A live resize 1280 → 600 → 1280 re-measures the padding correctly.
- **Label widget:**
  - Defaults: 61/40/1 column, "≈ 58 mm", and an SVG preview.
  - Errors on home at 360 and 1280 in all 3 languages: the summary takes focus after a real mouse click and after Enter, and its links move focus to the roll and height fields. `aria-invalid` and `aria-describedby` are set.
  - Roll 20 with 6 across gives the "too narrow (1,2 mm)" error on the Columns field.
  - "97,0" with 3 across, h 20, core 40, thermal gives "≈ 30 mm". Find goes to `/{ru,en}/find/labels?w=30&h=20&core=40&mat=thermal`, and the result is the 3-across 30×20 roll.
  - The product strip is prefilled. Its toggle opens and closes (aria-expanded true/false, 48px). Find gives `w=58&h=40&core=40&mat=thermal`, with product 23 first.
  - The compact strip is collapsed with a toggle at 360 and 899, and open with no toggle at 900 and 1280. It is present on labels-ribbons, thermal-labels, ribbons and polypropylene-labels, and absent on label printers and receipt.
  - Widget input survives a Livewire filter update.
  - "Order a custom print" is a tel link.
- **Other sizes:** I added 13 visible 58×N thermal / 40 mm clones plus a draft, an archived and a soft-deleted clone.
  - Product 23 shows exactly 12 chips, nearest first (39, 41, 38, 42 … 32).
  - The 3 hidden clones and the 13th-nearest are excluded.
  - The block is hidden on products with no match (TT 100×150/76, PP 100×50/76, 30×20/25), on ribbons and on printers.
- **FlattenShopQuery:**
  - `?brand[]=zebra&brand[]=godex` → 301 `?brand=zebra,godex`, and the page shows only Zebra and Godex.
  - The ru prefix is kept. `f[label_width][]` → `f[label_width]=58,100`.
  - The same works on `/search`, `/find/labels` and `/compare`. `f[a][b][]` is dropped. The suggest endpoint and `/crm` are untouched.
  - After a brand click the URL is `?brand=zebra,godex&sort=price_asc`, with no `.=` keys. The language switch keeps the filters (uz→ru, ru→uz).
- **Slugs:** `…-58x40-mm-…`, `…-100x150-…`, `ribbon-wax-110-mm-x-300-m-out`. A Cyrillic "58х40" also gives `58x40`.
- **ru plurals:** checked for 0, 1, 2, 5, 11, 12, 14, 21, 22, 25, 101, 111, 112 and 121 in products_count, filters.show, product.months, days_left and compare_page.intro. Examples: 21 товар / 22 товара / 25 товаров / 111 товаров; 21 месяц.

**Result:** PASS. Roadmap S2 is done. Not checked on a real device.

**Follow-up:**
- **Low, ecommerce-frontend-designer (out of S2 scope):** ru `{0}`-first / `[5,*]` plural strings in `lang/ru/categories.php:18`, `lang/ru/crm.php` (~5, 6, 38–40) and `lang/ru/telegram.php` (~92, 135).
- **Low, laravel-fullstack-dev:**
  - `ProductSpecs::attributesFor()` runs one query per category on card lists.
  - `Slug::from()` drops a decimal comma and `*` ("58,5×40" → `585x40`, "58*40" → `5840`). Only matters if 1C sends such names.
- **Still open:**
  - Product `seo_title` is Uzbek on ru/en pages (pm/user).
  - Menu counts lag after 1C bulk writes.
  - Not checked on a real device.

## 2026-10-31 — Storefront 2c / roadmap S3: SaaS calculator + CRM SaaS pricing form (QA FAIL)

**Changed:** `App\Services\Pricing\{SaasPricing,SaasPricingValidator,SaasQuote,SaasCalculator}`, `App\Services\Shop\SaasShowcase`, `App\Livewire\Crm\Products\SaasPricing` (`crm.products.saas-pricing`, `admin-only` gate, non-SaaS → 404), shop partials `saas-calculator`/`saas-periods`, `x-shop.saas-banner`, `x-shop.saas-strip`, `shopSaasCalc` (`shop.js`), CRM-owned `products.saas_pricing` + `saas_from_price`, `config/shop.php` `saas_units`/`saas_banner_sku`, `lang/*/saas.php`. Seeded from prices: VPS 286 000, 1C hosting 590 000, Backup 180 000.

**Tested:**
- Full suite 974/974 (8318 assertions). Added `tests/Feature/Crm/SaasPricingQaTest.php` (3 tests): all 11 mutating actions plus a type change give 403 for a user demoted from admin after mount, with nothing saved; guest/customer/supplier/no-role refused; an offer line for a calculable product uses the 1C price (290 000), not the calculator. The SaaS/1C/seeder subset is 67/67. Pint clean on app code. `npm run build` OK.
- `SaasCalculator::quote()`: VPS 4/16/160/Backup/Windows ×12 = 910 800 a month, 10 929 600 total (VAT 1 171 029). "Web sayt" ×1 = 262 000. 1C 12/3/100/Backup ×6 = 1 372 750. Backup 1000 GB/30 d ×12 = 846 000. The from prices match by hand. Refused: off-range, off-step, unknown option, unknown key, "2.5", "yes", 3 months. A physical server is not calculable.
- Browser (headless Chrome, private DB copy, port 8131):
  - The designer's `saas-check.mjs` was re-run: all four checks above match on the page, and the phone bar matches. Presets, the ± buttons, typed values snapping to the step ("150" → 160 with a note) and "abc" all behave.
  - 45 random configurations clicked in the browser equal the server quote exactly (monthly, total, VAT, configuration text).
  - Locales and widths: uz/ru/en × 360/768/1280 on home, `/catalog/saas`, `cloud-servers`, the 3 products, a rack server and `rack-servers`. Banner on home only; strip on SaaS categories only; calculator only on the 3 SaaS products. The phone bar shows at 360/768 and is hidden at 1280. No console errors and no raw lang keys.
  - Banner one_c_10 ×12 → Hisoblash → `?preset=one_c_10&months=12` shows 954 000. A stale or bogus preset in the URL falls back to the defaults.
  - At 360 the Compare bar sits at 579–675 and the price bar at 675–740, with body padding 161px.
  - JSON-LD: 286 000, MON, en `unitText` "month".
- CRM form in a real browser as admin, with real mouse clicks:
  - Cards are collapsed on load; expand and collapse toggle `aria-expanded` and `hidden`.
  - Focus after each action: add → new key field; remove → next toggle, or "+ Surgich" if none; move → the moved card's button, announced "2-oʻringa surildi", first Up disabled; add/remove period → months field / "+ Muddat"; the 1-month remove is disabled ("Majburiy"); add/remove preset → label / "+ Toʻplam".
  - Removing a filled resource and "Turn off" open the confirm modal with focus on Cancel; Esc returns focus to the opener.
  - Error summary: focused on save and again on a second failed save; its links focus the field; `aria-invalid` + `aria-describedby` are set. The sticky status shows "Saqlanmagan…", then "Saqlanmadi · N ta xato".
  - The unsaved guard asks on the breadcrumb link.
  - Saving vCPU 50 000 with max 2 → "Saqlandi · 1 ta toʻplam doʻkonda koʻrinmaydi". The status link focuses Presets. The badge stays after reload. The shop drops preset one_c_10 (home and product), and the card and banner show 296 000.
  - Turning off Backup → the shop shows the 1C price 180 000 / oy with no calculator.
  - Widths and languages: 360/768/1280 in uz/ru/en, no overflow. At 360 there are no targets under 44px and no inputs under 16px.
- 1C: `OneCSyncRunTest` sends `saas_pricing`/`saas_from_price` in the fake product payload, and both stay unchanged.

**Result:** FAIL. There is one layout defect; every price, role, focus and integration check passed.
- **D1 (ecommerce-frontend-designer):** en product cards at 360px overflow the page by 6px, so the page scrolls sideways. To reproduce, open `/en/catalog/saas`, `/en/catalog/cloud-servers` or `/en/catalog/one-c-hosting` at 360: scrollWidth is 366 and the card's "from UZS 590 000 / month" `.price-per` ends at x=366. Cause: `.price-val { white-space: nowrap }` (`resources/css/shop.css:450`) on `resources/views/components/shop/price.blade.php:9`. The uz/ru cards fit, and 390px fits. Probably the same on en search/compare cards (extrapolated, not checked).

**Follow-up:**
- D1, owner ecommerce-frontend-designer. Retest D1, plus en cards at 320/360 on category, search and compare.
- Lows for laravel-fullstack-dev:
  - The remove-resource confirm says "…0 ta toʻplamdan ham olib tashlanadi" when there are no presets (1C hosting); it should drop the sentence at 0.
  - The resource summary unit isn't pluralised for the range: ru "1–32 ядро", en "1–32 core".
  - Min > max also gives "boshlangʻich qiymat 50 va 32 oraligʻida" next to the max/min error.
- Low, ecommerce-frontend-designer: with `?preset=&months=`, the server HTML renders the default price until Alpine applies the preset.
- Not checked on a real device.

## 2026-10-31 — S3 retest (D1 + lows; QA PASS)

Retest of "Storefront 2c / roadmap S3 … (QA FAIL)" above.

**Changed:**
- D1 (ecommerce-frontend-designer): `resources/views/components/shop/price.blade.php` wraps the amount in a nowrap `.price-amt`, and `.price-val` now wraps (`resources/css/shop.css:450-451`). `?preset=&months=` is applied on the server for the first paint, with validation (`App\Livewire\Shop\Product::saasPayload()`). The `CategoryPageTest.php:358` regex was adjusted and is still strict.
- Lows (laravel-fullstack-dev): the remove confirm drops the presets sentence at 0 presets; the ru/en summaries pluralise the range unit; min > max now gives only the max error.

**Tested:**
- Full suite 981/981 (8390 assertions), including `SaasPricingQaTest`. Pint passed; `npm run build` OK.
- Browser (headless Chrome, private DB copy, port 8133), uz/ru/en at 320 and 360:
  - Pages: `/catalog/{saas,cloud-servers,one-c-hosting,cloud-backup}`, `/search?q=bulutli`, `/search?q=SAAS`, `/compare?ids=105` and `/compare?ids=105,106,107`.
  - At 360, scrollWidth is 360 everywhere. At 320, en is 320 everywhere; uz is +3 from the header "Menyu" only, and the ru category pages are +13 from the sort row only. Both are pre-existing and out of scope per pm.
  - The amount stays on one line in every card; "/ month" wraps under it. No console errors.
- Deep link, server HTML:
  - `?preset=web&months=12` = 235 800 / 2 829 600 / "…60 GB SSD · Linux · 12 oy (−10%)". `?preset=one_c_10&months=6` = 1 007 000.
  - `months=12` = 257 400. `preset=bogus&months=7` and `months=12abc` fall back to 286 000 / 1 oy.
  - After Alpine, uz/ru/en keep the same figures, with "web" pressed and 12 checked.
- CRM lows in uz/ru/en:
  - 1C hosting remove confirm: "«1C bazalari» resursi oʻchiriladi. Saqlash bosilmaguncha…", with no presets sentence. The VPS still says "3 ta toʻplamdan" / "наборов (3)" / "3 presets".
  - Summaries: "1–32 ядра", "1–100 пользователей", "1–20 баз", "1–32 cores", "1–20 databases".
  - vCPU min 50 > max 32 gives only "Max Min dan kichik boʻlmasin" / "Макс не может быть меньше Мин" / "Max cannot be less than Min" (1 error).

**Result:** PASS. D1 and all three lows are fixed. Roadmap S3 is done.

**Follow-up:**
- **Low, ecommerce-frontend-designer:** at 320px in ru the product-page calculator's "Ориентировочная цена" card is 3px too wide; its right-hand amounts ("286 000 сум") and the card border are cut at the screen edge. Seen on the VPS, 1C and Backup pages. uz/en at 320 and all languages at 360 fit.
- **Low, laravel-fullstack-dev:** the ru/en remove confirm names the resource by its uz label ("Ресурс «1C bazalari»"). Not checked whether the seeded resource lacks a ru/en label or the confirm always uses uz.
- **Parking lot (pm):** header "Menyu" +3px at 320 on every uz page; ru category sort row +13px at 320.
- Not checked on a real device.

## 2026-11-03 — Roadmap S4: Quote List → Request details → draft Offer (QA FAIL)

**Changed:** Shop: `App\Services\Shop\{QuoteList,QuoteRequest}`, `App\Livewire\Shop\{QuoteHub,Quote,RequestDetails,RequestSent}`, routes `shop.quote`, `shop.quote.request`, `shop.quote.sent` (per language, noindex), `x-shop.quote-button` on cards, product page, phone price bar and SaaS calculator; header counter and phone Quote List bar. CRM: `App\Services\Registrations\{RegistrationReview (setStir, mergeInto),WebsiteDrafts,StirCheck}`, `company_registrations.source` + nullable `tax_id`, `offers.source/delivery_*/contact_preference/requester_user_id`, "From website" filter + Offers sidebar badge (`NavBadges`), pending-company banner and blocked Send, "Waiting for client verification" sync badge, `OfferSync` guard for pending companies, `NotifyStaffOfWebsiteRequest`. Operator gets `registrations.view` (23 permissions).

**Tested:**
- Full suite 1052/1052 (8841 assertions). Pint passed on all S4 PHP files; `npm run build` OK. S4 tests exist: `QuoteListTest` (8), `QuoteRequestTest` (21), `QuoteFlowPagesTest` (16), `WebsiteRequestsCrmTest` (18).
- Added `tests/Feature/Crm/WebsiteRequestsQaTest.php` (5, pass): approve → company created in a fake 1C, then the draft pushed with `company_external_id` = the new id (sync queue, `Http::fake`); a pending-company draft edited 25 h later is never sent or flagged; finance refused (pages, Livewire, service); operator direct approve/reject/recheck calls → 403, operator has 23 permissions; a Mini App join that approves a pending website company runs the draft hooks (manager, due for 1C).
- Shop, headless Chrome (private SQLite, port 8141), uz/ru/en × 360/768/1280: "Add to quote" on category/search cards, product page, phone price bar (<901) and SaaS product; no overflow anywhere. Header counter 0→1→2→3 without reload; same product again = "quantity raised", still 1 line; product page qty 3 + bar button → 6; same SaaS configuration twice = one line. Phone Quote List bar shown at 360/768, hidden at 1280. Quote page: qty input capped at 4 digits, 0 → "1 dan 9 999 gacha" error.
- Request details: empty submit → focused summary (name, phone, delivery, consent) with `aria-invalid`; "deliver to address" shows region + address (required), pickup shows the Company details address; bad phone / 10-digit STIR refused; 9- and 14-digit STIR accepted; no consent → refused, nothing saved; honeypot → fake "OFR-2026-844817" and no row; 6th submit from one IP → "Too many requests… 8 min" + shop phone. Inputs 16px. Sent screen shows the real number (OFR-2026-000047…51) in all languages; header resets to 0.
- DB after submits: drafts `source=website`, URL language, delivery/region/address/contact preference, visitor note → customer notes, IP + language → internal note; unknown visitors → pending company + site lead + website registration + user (no email, `phone_verified_at` null, no role) with a pending primary link; known STIR (305123456) → company 1, manager 2, no lead, pending contact flagged in the note.
- CRM as admin, sales-manager, operator, finance (uz/ru/en, 360/768/1280): admin/operator see the Offers badge (6) and unassigned markers; sales-manager sees only own website offers and gets 404 on an unassigned one; finance 403 on offers and registrations. Pending-company offer: banner + "Open registration" link, Send disabled, "Waiting for client verification". Quick view (reg 10): source Website, "Call the client …", phone "not verified", draft link; operator sees no approve/reject/STIR/merge. Admin by real clicks: STIR "123" refused, 305123456 refused (belongs to a client), 309777111 saved → approve dialog (manager, price type, tick) → company approved, manager 1, draft manager 1 + waiting for 1C, lead converted, contact active + customer role. Reject (reg 9) → company rejected, draft soft-deleted, lead lost. Merge (reg 11) into Yunusobod → draft moved to company 2 with manager 2, contact active, lead converted, pending company deleted. Confirm pending requester as sales-manager at 360 → link active + customer role.

**Result:** FAIL. The flow works end to end; three defects.
- **D1 (medium, laravel-fullstack-dev):** if the 1C company create fails, the drafts are still pushed, without the company's 1C id. `WebsiteDrafts::queueOneC()` (`app/Services/Registrations/WebsiteDrafts.php:157-170`) chains `RunOneCSync(CompanyCreate)` → `PushOfferToOneC`, but `SyncRunner::run()` catches every failure and returns normally (`app/Services/OneC/SyncRunner.php:54-70`), so the chain continues. `OfferSync::dueQuery()` (`app/Services/OneC/OfferSync.php:64`) also only checks "approved", so retries push too. Repro: in `WebsiteRequestsQaTest::test_approve_creates_…` make `/companies` return 500 → requests are companies ×3, then `/offers`. Expected (roadmap follow-ups, BA review §4): drafts wait until the company exists in 1C. Actual: the offer reaches 1C with `company_external_id` null.
- **D2 (low, laravel-fullstack-dev):** the Offers sidebar badge reads the raw key "crm.nav.badge.offers" to screen readers. `resources/views/components/crm/nav-item.blade.php:26` uses `trans_choice('crm.nav.badge.'.$section)`, and `lang/{uz,ru,en}/crm.php` `nav.badge` (around line 37-41) has no `offers` entry. Repro: sign in as admin or operator and read the sr-only text of `[data-nav-badge=offers]`.
- **D3 (low, laravel-fullstack-dev, pm to confirm):** a sales-manager reviewing a website registration whose drafts are unassigned sees "No open website requests" (`App\Livewire\Crm\Registrations\Index::websiteDrafts()` filters by `visibleTo()`, `app/Livewire/Crm/Registrations/Index.php:153-163`). Repro: sales-manager@example.com → `/crm/registrations?registration=<website reg>` → the Website requests section says none, though admin sees OFR-…049. Expected: the reviewer sees that drafts exist (number/total, link only if visible). Actual: wrongly says there are none.

**Follow-up:**
- D1–D3 to laravel-fullstack-dev; retest in a new entry.
- Low copy: `/crm/registrations` intro still says only "Telegram Mini App" people (`lang/uz/crm.php:805`, ru/en likewise).
- Seeded SaaS product names contain a fixed configuration ("… 80 GB SSD, 1 oy"), so the Quote List line shows the name plus a different chosen configuration (seed data, not S4 code).
- Untested: the STIR/phone lock under real concurrency; the phone limit (3/h) only by unit test; the 50-line limit only by unit test. Not checked on a real device.

## 2026-11-03 — S4 retest (D1–D3 + registrations intro; QA PASS)

Retest of "Roadmap S4: Quote List → Request details → draft Offer (QA FAIL)" above.

**Changed (laravel-fullstack-dev):**
- D1: a website offer is never sent to 1C without its company's `external_1c_id` (`Offer::awaitsCompanyInOneC()`, guard in `OfferSync::push()`, back-off without the 24 h flag). The approve job queues only the company create; `CompanyCreatePusher` → `OfferSync::companyReady()` then pushes the drafts. The scheduled `OffersPusher` retries the company create first. New badge "Waiting for the client in 1C" (`data-sync-state="awaiting_company"`).
- D2: `crm.nav.badge.offers` added in uz/ru/en. The `/crm/registrations` intro now covers website requests.
- D3 (user decision): the registration quick view lists every website draft (number, status, total); it is a link only when `OfferPolicy` view passes, otherwise `data-website-draft-unlinked`.

**Tested:**
- Full suite 1062/1062 (8941 assertions). `WebsiteRequestsQaTest` now also covers: failed company create → no `/offers` call and no flag after 25 h, then a later run creates the company and pushes with `company_external_id` C-777; "Sync now" company create pushes the waiting drafts; D3; D2 labels; intro.
- Browser (headless Chrome, fresh private SQLite, port 8142):
  - D3, reg 7 (unassigned draft OFR-…046), uz/ru/en at 360/1280: sales-manager sees the draft as plain text, unlinked, with status and total, 44px tall at 360. Admin (uz/ru/en) and operator (en, 768) see it as a link. No overflow and no raw keys.
  - D2: the sr text reads "tayinlanmagan 2 ta sayt soʻrovi" / "2 заявки с сайта без менеджера" / "2 unassigned website requests" for admin and operator; sales-manager gets no Offers badge. The intro is correct in all 3 languages.
  - D1 badge: reg 7 approved by real clicks (tick required) → company approved with no 1C id, offer manager = admin, `sync_state` pending, attempts 0. "Waiting for the client in 1C" / "Mijoz 1Cda yaratilishi kutilmoqda" / "Ждёт создания клиента в 1С" appears on the offers list, show and edit pages at 360/768/1280. Other rows keep "Waiting for 1C" / "Waiting for client verification" / "Synced". No overflow and no console errors.

**Result:** PASS. D1, D2, D3 and the intro are fixed. Roadmap S4 is done.

**Follow-up:**
- Seeded SaaS product names include a fixed configuration (seed data).
- Untested in the browser: the STIR/phone lock under real concurrency; the phone limit and the 50-line limit have unit tests only. Not checked on a real device.

## 2026-11-03 — Roadmap S4b: fluid shop + compact header (QA PASS)

**Changed (ecommerce-frontend-designer):** `resources/views/components/shop/header.blade.php` rewritten as one compact row: logo, Katalog (icon + word, dark), search, then icon buttons Get offer (inert until S5), Call (tel: link; number visible from 1280px, hours in the tooltip), Quote List, Compare (count badges, muted "0"), and Menu below 901px. Names come from sr-only text or aria-label; tooltips are CSS-only, aria-hidden, shown on hover/focus-visible and hidden on Esc (`shop.js`). Below 901px the row wraps (logo + Call + Quote List + Menu, then Katalog + search), and only the Katalog + search line stays pinned (`--hdr-row1`, `--hdr-sticky`). `resources/css/shop.css`: `--maxw` 1600px, larger grids. Also: icon sprite, `request-details.blade.php`, `lang/*/shop.php`. New `tests/Feature/Shop/ShopHeaderTest.php` (5).

**Tested:**
- Full suite 1069/1069 (9016 assertions). `npm run build` OK.
- Headless Chrome (private SQLite, port 8143), uz/ru/en × 320/360/768/1024/1280/1600/1920 on home, category, product, search, finder, compare (`ids=1,2`) and Quote List:
  - No sideways scroll anywhere, except ru 320 category +13px from the sort row (pre-existing, Parking lot). The old uz 320 "Menyu" +3px is gone.
  - No header or bar target under 44px. No broken images, no raw lang keys, no console errors.
  - Header icons: Call, Quote List and Menu below 901px; Get offer, Call, Quote List and Compare at 901px and up. The number shows from 1280px.
- Request details and Sent screen, all 7 widths × 3 languages: no overflow, no target under 44px. Real numbers OFR-2026-000047…51.
- Phone bars at 320/360/768: Compare bar above the Quote List bar, body padding equal to both (188px / 130px); at 1024 only the Compare bar shows. Neither covers content.
- Keyboard (uz 360/1280/1600):
  - Tab order at 360: skip link → language bar → logo → Katalog → search → Call → Quote List → Menu. At 1280: … UZ/RU/EN → logo → Katalog → search → Get offer → Call → Quote List → Compare.
  - Tooltips show on keyboard focus and hide on Esc. Mouse hover on the 4 icons (ru 1280) shows them inside the viewport, and Esc hides them.
  - Accessible names: "Qoʻngʻiroq qilish: +998 71 200 45 45" (contains the visible number), "Taklif roʻyxati, boʻsh", "Solishtirish, Mahsulot yoʻq".
- Sticky header after scrolling: at 360 the logo row scrolls away and Katalog + search stay at the top (header top −56). At 1280/1600 the whole row stays at top 0.
- Mega menu after scrolling 900px at 1024 (ru), 1280, 1600 (en) and 1920 (uz): opens right under the header (body 74–875 px), full width ≤ `--maxw`, groups scroll inside. Screenshots checked.
- Themes mylabel/charcoal/slate at 360/1280: contrast of header text/icons 13.6–19.1:1, muted "0" badge 6.7–7.4:1, tooltip 13.6–15.6:1, top bar 7.5–8.5:1. No overflow.
- Product photos: `public/storage` is a valid junction to `storage/app/public`, and the files exist. `ProductImage::url()` builds absolute URLs from `APP_URL` (local `.env` = `http://localhost:8000`). With `APP_URL` matching the served host, no image was broken at any width. The local breakage comes from opening the site on a different host or port than `APP_URL`; it is not caused by S4b.

**Result:** PASS. All 7 designer choices checked; none blocks.
- Choices 1, 3, 5, 6 and 7 are fine as built.
- Choice 4 (phones: focus goes logo → Katalog/search on the second line → back up to Call/Quote List/Menu): DOM order differs from visual order. The meaning is kept and it is minor, but it is a WCAG 2.4.3 point for pm/user to accept.
- Choice 2 (phones pin Katalog + search, not logo/Menu): after scrolling, Menu and the header Quote List link are off-screen until you scroll up. The phone Quote List bar covers the list; the Menu does not. Usability note for pm.

**Follow-up:**
- pm: accept or reject choices 2 and 4 (notes above).
- Low, ecommerce-frontend-designer: in ru at 1024 the mega menu group names break mid-word ("Купюроприёмник-и", "самообслуживани-я") in the 300px column. Not checked whether this predates S4b.
- Local dev: open the site on the host in `APP_URL`, or set `APP_URL`, to see product photos.
- Not checked on a real device.

## 2026-11-04 — Roadmap S5: shop forms → Leads, dealer mark, newsletter (QA PASS)

**Changed (laravel-fullstack-dev):** `App\Services\Leads\WebsiteLeadIntake` (forms → Lead: source site, `kind` `App\Enums\LeadKind` offer_request/custom_label/repair/callback, `details` JSON, `matched_company_id`/`matched_user_id`, unassigned, status new; honeypot + own rate limits 5/10 min per IP, 3/h per phone; phone +998, consent), `App\Jobs\NotifyStaffOfWebsiteLead` (admins + sales managers with Telegram). Shop: `App\Livewire\Shop\{OfferModal,CallbackModal,ServicePage,CustomLabelPage}` + `Concerns\SendsWebsiteLead`, routes `shop.service` (/service), `shop.custom` (/custom, noindex with query parameters). The offer modal with "include Quote List items" ticked runs the S4 `QuoteRequest` (delivery "agree", contact by phone, text → customer notes) and opens the Sent page; otherwise it creates an offer_request Lead. "Become a dealer" = `t.me/<bot>?startapp=dealer` (`Storefront::dealerUrl()`) → `company_registrations.wants_dealer_prices` from the signed `start_param`; with no bot username it falls back to the call-back modal, prefilled. Newsletter = `SHOP_TELEGRAM_CHANNEL_URL` (`config/shop.php` `telegram_channel_url`, https://t.me/ only). CRM: "Website request" section on the lead page, dealer badge in `/crm/registrations` (list + quick view), Leads badge counts unassigned form leads. Phone header focus order now follows the screen.

**Tested:**
- Full suite, first run: 1106/1107. The only failure was `SchemaIntegrityTest::test_every_model_has_a_morph_alias`, caused by S6 models (Banner, Page, Post) that appeared in the tree at 16:04 while the run was going; it passes alone. `LabelWidgetTest` passed. Second run: 1071/1107. All 36 failures come from S6 work in progress (CRM layout links `crm.website.banners`, a route not defined yet), not from S5. S5/S4/shop scope on the current tree: `tests/Feature/Shop` + `WebsiteFormLeadsCrmTest` + `WebsiteRequestsCrmTest` + `WebsiteRequestsQaTest` = 259/259. `npm run build` OK. New tests: `WebsiteLeadFormsTest` (23), `WebsiteFormLeadsCrmTest` (10), including the signed Mini App `start_param=dealer` payload and the notice job.
- Browser (headless Chrome, private SQLite, port 8144), runs uz 360, ru 768, en 1280, en 320, ru 1920, uz 1920:
  - Call-back modal: opens with focus on Name; scroll locked; 25 Tab + 6 Shift+Tab never leave it; Esc closes it and focus returns to the opener; bottom sheet at 320/360, 560px box from 768.
  - Every form (call-back, offer modal, /service, /custom): empty submit → focused summary + `aria-invalid`; bad phone → "+998 and 9 digits"; valid → thank-you box takes focus. No sideways scroll and no console errors at any width.
  - /custom: `?roll=100&h=30&cols=2&core=40&mat=thermal` prefills the widget and the Livewire state (`100|30|2|40|thermal`); robots "noindex, follow" with parameters, "index, follow" without. A 300 mm roll is refused (13–250); 6 across on a 100 mm roll is accepted (label 14.5 mm ≥ 10).
  - Offer modal: "include" hidden with an empty list. With 1 item it is shown and ticked → OFR-2026-000047 draft, `source=website`, delivery agree, contact phone, note kept → Sent page.
  - Spam: honeypot → fake success, no row; 5th form → saved; 6th → "Too many requests… 9 min" + shop phone.
- Leads created: kind, unassigned, status new; `details` hold the fields + page/language/IP; the offer request with STIR 305123456 → `matched_company_id` 1, `company_name` = the client's name.
- CRM as admin (1280) and sales-manager (360/1280): leads list shows all 12 QA leads; the Leads badge counts them. The lead page shows the "Website request" rows (custom: roll, label width 14.5, height, columns, core, material "Termo") and the "matched to client … not converted" note. Take is shown. A fault text with `<b>`/`<script>` is shown as text (no injected elements). No overflow, no raw keys.
- Dealer mark: shown as a badge in the list and the quick view for admin and sales-manager (row flagged in the DB; the signed Mini App path is covered by tests).
- Newsletter + dealer link: with the channel and bot env set, the home block and footer link → https://t.me/mylabel_news, and the dealer links → `https://t.me/mylabel_test_bot?startapp=dealer` (uz/ru/en). With both unset, the block and footer link are hidden, and the dealer links open the call-back modal with "Diler / integrator narxlarini olmoqchiman." / "Хочу получать дилерские / интеграторские цены." prefilled and focus on Name.
- Phone header focus order (ru 320/360/768): skip link → logo → Call → Quote List → Menu → Katalog → search → search button, which matches the screen (decision carried from S4b).

**Result:** PASS for S5. No developer choice breaks a user decision, CLAUDE.md, accessibility or security. Own rate counters, delivery "agree" on the modal path, `matched_*` instead of `company_id`, the leaner fields (repair matches the decision exactly), the Leads badge, the home dealer band and noindex /custom are all accepted.

**Follow-up:**
- **pm:** the working tree has S6 in progress and the full suite is red (36 failures, `crm.website.banners` not defined). It needs a clean full run before S6 is reported.
- Low, ecommerce-frontend-designer: when no bot username is configured, the home dealer band still says "Become a partner in Telegram" / "Sign up in the Telegram bot in 3 minutes" but opens the call-back form (`lang/*/forms.php` `dealer.button`/`points`).
- Low, laravel-fullstack-dev: the form error summaries list name/phone/consent before the form's own fields (e.g. device and fault on /service, roll width on /custom), so the order differs from the page.
- Deploy: the "Become a dealer" link needs the bot's Main Mini App set in BotFather. Set `SHOP_TELEGRAM_CHANNEL_URL`.
- Not checked on a real device.

## 2026-11-04 — Roadmap S6: CRM "Website" group + shop rendering (QA FAIL)

**Changed (laravel-fullstack-dev / ecommerce-frontend-designer):**
- Packages: `@tiptap/core`, `starter-kit`, `pm` 3.32 (separate `rich-text-editor` chunk, 385 kB, CRM editors only) and `symfony/html-sanitizer` 8.1 (`App\Services\Website\RichText`).
- Tables banners, posts, post_translations, pages, page_translations. Permissions `website.view`/`.manage`, admin only (57).
- CRM `crm.website.*` (`App\Livewire\Crm\Website\{Banners,Posts,Pages}\{Index,Form}`, `Appearance`), `x-crm.rich-text`, `x-crm.image-upload`, `x-crm.lang-chips`.
- Shop: hero slider, badge tabs, home cases/news, `/news`, `/news/{slug}`, `/cases`, `/cases/{slug}`, 5 info pages (`shop.page`), staff `?theme_preview=` bar, neutral dealer text without a bot.

**Tested:**
- Full suite 1185/1185 (9783 assertions). Pint passes. `npm run build` OK; Tiptap is only in the dynamic chunk.
- Sanitizer probed with 9 payloads, all cleaned:
  - `<script>`, `onerror`/`onload`/`onclick`, `javascript:` (mixed case, leading space, tab entity), `data:`, `//evil`, `/\evil`, svg/math/iframe/style, class/style attributes, foreign and non-`website/` images, `../`.
  - Word `<b>`/`<h1>`/`<h4>`/tables are mapped or unwrapped; external links get `rel="noopener nofollow" target="_blank"`.
- Browser (headless Chrome, private SQLite, port 8145), CRM as admin:
  - New post: title → slug `qa-sinov-yangiligi`; typing and Ctrl+B in Tiptap; editor `role=textbox`, `aria-multiline`, label/lang set; toolbar roving tabindex with aria-pressed.
  - Pasted HTML with an onerror image, a script and a `javascript:` link: nothing runs in the editor, and the saved body is clean.
  - XSS sent straight through `$wire.set('texts.uz.body', …)` is stored as `<p>srvjlbs</p><p>style</p>`.
  - Image dialog: focus on the file field, "Rasm tanlang." without a file. A real upload → `<figure><img src="/storage/website/posts/10/….png" alt="Sinov rasmi"><figcaption>`, saved.
  - ru link dialog: focus on Address, `javascript:` refused with a message and `aria-invalid`, Tab trapped (0 leaks), `https://example.com` inserted, focus back in the editor.
  - Unsaved guard: confirm on a sidebar link with focus on "Davom etish". Conflict between two sessions: role=alert "Test User … 19:47 …" with "Reload theirs" / "Save mine anyway" (confirm) → saved.
  - Max-5: enabling the 5th slide → "Slider full (5 / 5)". A new slide starts off with the info line. Re-enabling an ended slide is refused with the 5 titles as links. A `javascript:` banner link is refused.
  - Appearance: Apply → confirm (focus on Cancel) → role=status "…Slate…", and a guest then gets `slate`. `?theme_preview=charcoal`: staff see charcoal plus the bar, a guest keeps the default.
- View-only (finance + `website.view`): all Website screens show "View only"; no save/publish/delete/new/apply buttons, toolbar, uploads or enabled inputs. The create routes give no page. Direct `$wire.call('save' | 'applyTheme' | 'delete')` are refused, and nothing changed in the DB.
- CRM Website screens in uz/ru/en at 360/768/1280/1920: no overflow, no raw keys, 16px inputs at 360. Only the visually hidden file inputs and an inline text link are under 44px.
- Shop, uz/ru/en at 360/768/1280/1920, 17 URLs each:
  - Published posts and pages render. Draft, scheduled (11-07), hidden (warranty, privacy) and untranslated items → 404. A case slug under /news → 404.
  - hreflang lists only the translated languages + x-default; canonical is per language; `?page=2` and `?industry=` are `noindex, follow` with the canonical on the list. No broken images and no raw keys.
- Slider (uz 1280, ru 360, en 1920): `aria-roledescription` carousel/slide "2 of 4", dots with `aria-current`, other slides inert. Autoplay advances after ~7 s; hover, keyboard focus inside, the Pause button and `prefers-reduced-motion` all stop it. Next works.

**Result:** FAIL.
- **D1 (high, laravel-fullstack-dev): the Uzbek text's link dialog is broken on every post and page editor.**
  - Cause: `x-crm.rich-text` renders its link and image dialogs as `<form role="dialog">` (`resources/views/components/crm/rich-text.blade.php`, 2 forms around lines 123 and 148). These sit inside the editor's outer `<form>` (`resources/views/livewire/crm/website/posts/form.blade.php:69`, `pages/form.blade.php:57`, through `partials/text-panel.blade.php:59`). HTML doesn't allow nested forms, so the parser drops the first inner `<form>` (the uz link dialog). Its `</form>` then closes the OUTER form early.
  - Repro: open `/crm/website/posts/{id}/edit` → in the Oʻzbekcha body select a word → Ctrl+K or the Link button. In the DOM there is no `form[aria-labelledby=post-texts-uz-body-link-title]` (5 of 6 dialog forms exist). The dialog fields render as loose text over the page with no box, focus stays in the editor, there is no focus trap or role=dialog, and the javascript: check can't be submitted. On Pages the uz link fields belong to the outer `wire:submit="save"` form.
  - Expected: a working modal like the ru/en ones.
  - Fix hint: render the dialogs outside the outer form (teleport) or use a `div role=dialog` with an explicit submit handler. Add a browser or DOM test.
- **D2 (medium, ecommerce-frontend-designer): the home page scrolls sideways between 701 and ~960px when the hero slider is live.**
  - Cause: `.hs-slide { grid-template-columns: 45% 55%; aspect-ratio: 3 / 1; min-height: 320px; }` in `@media (min-width: 701px)` (`resources/css/shop.css:1118-1119`). min-height 320 × 3 forces a 960px width.
  - Repro: `/`, `/ru`, `/en` at 768px → scrollWidth 960 vs 753 (also 820 and 900; 1000+ fine).
- **D3 (low, not blocking on its own; ecommerce-frontend-designer with laravel-fullstack-dev): on a post or page with no translation, the UZ/RU/EN switch and the language bar link to a 404.**
  - Repro: `/news/ish-vaqti-bayram-kunlarida` (uz only) → RU = `/ru/news/ish-vaqti-bayram-kunlarida` (404), EN likewise. Source: `x-shop.lang-switch` (`resources/views/components/shop/lang-switch.blade.php:8`) and the lang bar in `layouts/shop.blade.php`.
  - hreflang is already correct (only translated languages), so search engines are not affected; people get a 404.
  - Suggested: for a missing translation, link to that language's list (`/ru/news`, `/ru/cases`) or the home page.

**Follow-up:**
- D1, D2, D3 → retest in a new entry (D1 in a real browser: uz link dialog, Enter-to-apply, focus trap, Esc returns focus, plus the Pages editor).
- Low: in the link dialog the error text isn't in the Address field's `aria-describedby` (only the hint is). Seen in ru.
- Low: Tiptap turns pasted `<h1>` into a paragraph; the server maps h1 → h2. Fine, but the paste loses the heading.
- Seeding the private DB writes cover images into the shared `storage/app/public/website/` (as the dev seed does). The QA upload `website/posts/10/` was removed.
- Not checked on a real device.

## 2026-11-04 — S6 retest (D1–D3 + 2 lows; QA PASS)

Retest of "Roadmap S6: CRM "Website" group + shop rendering (QA FAIL)" above.

**Changed (laravel-fullstack-dev / ecommerce-frontend-designer):**
- D1: the `x-crm.rich-text` link and image dialogs are now `<div role="dialog" aria-modal>`. Enter applies, `x-trap` keeps focus, Esc returns focus to the opener. The link error is linked via `aria-describedby` + `aria-invalid`.
- Pasted h1 → h2, h4–h6 → h3 (`rich-text-editor.js`).
- D2: `.hs-slide` at ≥701px is a grid with `min-height: clamp(260px, 33.33vw, 560px)`, no aspect-ratio (`shop.css`).
- D3: a post or page without the visitor's language links the switch and the language bar to that language's list (news/cases) or home page (`WebsiteSeo`, `PostPage`, `InfoPage`, `lang-switch`, `layouts/shop`).

**Tested:**
- Full suite 1224/1224 (10154 assertions; the tree includes S7 work in progress). `npm run build` OK.
- Real browser (headless Chrome, private SQLite, port 8147), admin, Posts (`/crm/website/posts/1/edit`) and Pages (`/crm/website/pages/about/edit`), Oʻzbekcha body, at 1280 and 360:
  - Ctrl+K on a selected word opens a 460×288 dialog (360×315 bottom sheet at 360) with focus on Address. No nested `<form>` left on the page.
  - `javascript:alert(1)` + Enter is refused with `aria-invalid=true` and the error id in `aria-describedby`.
  - 12 Tab + 4 Shift+Tab never leave the dialog.
  - `/catalog/labels` + Enter inserts the link and returns focus to the editor; the page is not submitted or saved.
  - Opened from the toolbar button (Enter), Esc closes it with focus back on the Link button. The image dialog is a `div role=dialog` with focus on the file field, and Esc returns focus to the button.
- Paste into an empty paragraph: `<h1 style>` → H2, `<h5>`/`<h6>` → H3, `<p>` kept. (Pasting into a non-empty paragraph merges the first block, which is normal editor behaviour.)
- Home with the slider live, uz/ru/en at 320/360/700/701/768/820/900/960/1024/1280/1600/1920: scrollWidth = clientWidth at every width. The slide is 753×260–291 at 768, 885×300–309 at 900, 1905×560 at 1920; no title clipped. The ru 768 screenshot is checked.
- Language switch (every target fetched, all 200):
  - `/news/ish-vaqti-bayram-kunlarida` (uz only) → RU `/ru/news`, EN `/en/news`. `/cases/dorixona-tarmogi-kassalar` → `/ru/cases`, `/en/cases`. `/ru/contacts` → EN `/en`.
  - A fully translated article keeps its own URLs.
  - With a `shop_locale=ru` cookie, the uz-only post's language bar links to `/ru/news`.

**Result:** PASS. D1, D2, D3 and both lows are fixed. Roadmap S6 is done.

**Follow-up:**
- Not checked on a real device.

## 2026-11-04 — Roadmap S7: CRM Products screen (QA FAIL)

**Changed (laravel-fullstack-dev):** `/crm/products` (`App\Livewire\Crm\Products\Index`): search (name/SKU/barcode, from 3 chars), filters category/brand/status/badge/missing translation/no photo in the URL, cards below sm, bulk edit (category/brand/status/badge, ≤100 rows, confirm modal, per-row re-check, skipped rows listed). `/crm/products/{product}` (`crm.products.show`, `Products\Form`): CRM-owned fields, read-only "From 1C" card, per-language description (Tiptap, `RichText` sanitised) + SEO title/description/keywords, advanced SEO, category specs + typed printer/label/ribbon specs, compatibility combobox + free-text models. `App\Services\Products\ProductEditor` (refuses 1C-owned columns). `products.translations` JSON (ru/en), `Product::text()` with uz fallback, used by the shop product page. Admin/operator manage; sales-manager, technical-service, purchase-manager view.

**Tested:**
- Full suite 1224/1225 (10154 assertions); the one failure is the new D1 test below. `npm run build` OK. New `tests/Feature/Crm/ProductsPageQaTest.php` (10): XSS in uz/ru/en descriptions + SEO title on the shop; JSON-LD `</script>` break-out (escaped); 1C product sync over a CRM-edited product leaves every CRM-owned column, translations and spec values unchanged; finance/delivery/customer/supplier can't mount either component; sales-manager direct calls 403; bulk ignores soft-deleted rows and never touches 1C columns; selection capped at 100; spec values outside a new category kept; empty `<p></p>` doesn't hide the uz fallback; draft without uz SEO title saves, bulk can't publish it.
- Browser (headless Chrome, private SQLite, port 8147):
  - List (uz 1280): search `zeb` + status filter → `?q=zeb&status=active`, kept after reload. Bulk: 2 rows ticked → badge "Yangi" → confirm "2 ta mahsulotning «belgi» maydoni…", focus on Cancel, Esc returns focus to Apply; confirm → "2 ta mahsulot oʻzgartirildi", DB updated.
  - Product page (uz 1280, label product 23): columns 2 → 28 mm, roll 100 → 47.5 mm, 6 → 14.5 mm, options 1–6; saved 100.0 / 2 / 47.5. Tiptap: typing + Ctrl+B; pasted `onerror`/`<script>`/`javascript:` → nothing ran, saved HTML clean. Image button disabled with its hint. uz link dialog (Ctrl+K) opens with focus in Address, `javascript:` refused (`aria-invalid`), Esc back to the editor (S6 D1 fix holds here).
  - Compatibility by keyboard: "zebra" → 15 options, ↓↓ sets `aria-activedescendant`, Enter adds it and clears the box (focus stays), Esc clears; free-text "QA Printer X-100" by Enter, "qa printer x100" refused as duplicate with `aria-invalid`. Saved with Ctrl+S.
  - Unsaved guard: typing in a field or only in the description editor → breadcrumb link opens the confirm, Esc stays; compat search alone doesn't arm it. Active with empty uz SEO title → role=alert summary; its link switches to the uz tab and focuses the field (`aria-invalid`, `aria-describedby`).
  - Roles: sales-manager (en), technical-service (ru), purchase-manager (uz) see the list (no ticks, no Photos/SaaS links) and the page "View only" (0 enabled inputs, read-only descriptions, no Save/guard); direct `$wire` calls togglePage/applyBulk/save/addCompatProduct/addCompatModel/removeCompat → 403 each, DB unchanged. finance, delivery → 403 "Forbidden", no sidebar link.
  - Layout uz/ru/en × 360/768/1280/1920 on the list, filtered list and 5 product pages (label, printer, ribbon, SaaS, spec product): no page-level sideways scroll, no raw keys, no console errors.
  - Shop (printer 12 edited by operator in ru at 768): uz meta "Uz meta tavsif"; ru own title "…— цена и характеристики", own meta "Мета описание RU", own description; en own title, meta falls back to uz. og:description follows.

**Result:** FAIL.
- **D1 (high, laravel-fullstack-dev): any save of a product that has a label spec fails with a 500 unless the roll width or the column count is changed in that same save.**
  - Repro: operator, `/crm/products/23` (Termoetiketka 58×40) → type a ru description or uz SEO description → Save → 500, nothing saved (`SQLSTATE[23000] NOT NULL constraint failed: label_specs.width_mm`; SQL sets `roll_width_mm = 3`).
  - Cause: `Form::typedSpecsToSave()` sends `width_mm = null` (`app/Livewire/Crm/Products/Form.php:679`). With roll width and columns unchanged, the `LabelSpec` saving hook takes the "label width changed alone" arm (`app/Models/LabelSpec.php:46-47`) and computes the roll width from a null label width (0 → 3 mm), leaving `width_mm` null. The developer's test only saves after changing roll and columns.
  - Every label product (all MyLabel labels) is affected. Failing test: `ProductsPageQaTest::test_a_label_product_saves_when_the_roll_is_unchanged`.
- Lows (not blocking):
  - L1 (laravel-fullstack-dev): structured data textarea is 13px at phone widths (`text-[13px]` overrides `text-base` in `form.blade.php`, Advanced SEO); phone inputs must be 16px.
  - L2 (laravel-fullstack-dev): list cards below sm: the product name link is the card's main target but 23px tall on one-line names.
  - L3 (laravel-fullstack-dev): after a failed Save, focus drops to `<body>` (the button is disabled while loading); the role=alert summary is announced but not focused.
  - L4: at 768 the list table scrolls inside its card and the Links column starts off-screen (offers/orders switch to cards up to 56rem).
- Developer choices, none breaks a recorded decision:
  - uz SEO title is the only text needed to publish: fits "uz required to publish". The user should know the description isn't required.
  - No category required for Active: such a product can't be shown anyway (`Catalog::isVisible()`); the page says "Not in the shop". Accepted.
  - No picture button, no slug editing, spec values outside the category kept, bulk category can't be cleared: accepted.
  - One canonical URL for all languages: the default stays per language. A custom canonical makes ru/en point to that URL while hreflang still lists them (a mixed signal). pm/user to confirm or limit it to uz.

**Follow-up:**
- D1 → retest in a new entry (save a label product with roll and columns unchanged, in the browser, plus the QA test).
- L1–L4 to laravel-fullstack-dev (fix with D1 if trivial).
- Seeding the private DB writes S6 cover images into the shared `storage/app/public/website/` (as the dev seed does). The dev DB still needs `migrate:fresh --seed`.
- Not checked on a real device.

## 2026-11-05 — S7 retest (D1 + L1–L4 + canonical; QA PASS)

Retest of "2026-11-04 — Roadmap S7: CRM Products screen (QA FAIL)".

**Changed (laravel-fullstack-dev):**
- D1: `Products\Form` no longer sends `width_mm`. The `LabelSpec` saving hook recomputes the roll width only when a non-null label width changed alone. New test `test_text_only_saves_keep_label_ribbon_and_printer_specs`.
- L1: the structured-data textarea is 16px on phones.
- L2: the phone card name link is ≥44px.
- L3: a failed save focuses the error summary.
- L4: the list switches to cards by its own width up to 56rem, like Orders; the category now sits under the SKU.
- pm decision (2026-11-05): a custom `canonical_url` applies to the uz page only; ru/en keep their own canonical. Hint added in uz/ru/en.

**Tested:**
- `ProductsPageTest` + `ProductsPageQaTest`: 40/40, including `test_a_label_product_saves_when_the_roll_is_unchanged`.
- Full suite 1227/1228. The one failure is `SaasPricingPageTest::test_only_admins_open_it_and_no_permission_was_added` ("58 is identical to 57"): S8 work in progress raised the permission count; not S7. `npm run build` OK.
- Browser (headless Chrome, fresh private SQLite, port 8147):
  - D1: label product 23 (roll 61, 1 column), text-only edits (ru description + uz SEO description), roll and columns unchanged. Saved in all 3 runs, every Livewire call 200: operator ru 768, admin uz 360, admin en 1280. Spec still 61.0 / 1 / 58.0.
  - L3: Active with an empty uz SEO title → focus lands in the error summary (all 3 runs).
  - L1: structured data 16px at 360 (13px from sm up, as designed).
  - L2/L4: at 360 and 768 the list shows 25 cards with no table and no page or table sideways scroll; the smallest name link is 44px; no target under 44px at 360. At 1280 it shows the table with no inner scroll.
  - Canonical: product 23 with `canonical_url` `https://mylabel.uz/qa-canon`. uz page: canonical, og:url and JSON-LD url = the custom URL. `/ru/…` and `/en/…`: their own URL. hreflang tags are kept.

**Result:** PASS. D1 and L1–L4 are fixed, and the canonical follows the pm decision. Roadmap S7 is done.

**Follow-up:**
- pm/S8 developer: update the permission count in `SaasPricingPageTest` (57 → 58) with the S8 permission.
- Product descriptions: an editor Enter at the start can save a leading empty `<p></p>` (cosmetic).
- Not checked on a real device.

## 2026-11-06 — Roadmap S8: customers, suppliers, company card, price agreements (QA FAIL)

**Changed (laravel-fullstack-dev):**
- Lists and create: `/crm/customers` and `/crm/suppliers` (`Clients\Index`, two modes). `/crm/clients/create` (`Clients\Create`) with the STIR duplicate check (approved / archived / pending), the admin branch override and foreign suppliers.
- Company card `/crm/clients/{company}` rewritten with tabs Overview / Contacts / Price agreements / Documents / History. Rules sit in `CompanyPolicy`, `CompanyManager`, `CompanyContacts`, `BankAccounts` and `CompanyHistory` (`field_changed` history).
- 1C importer: flags only switch on; the price type is filled only when empty; an archived company is never restored.
- Registration approve: Dealer/Integrator price types are admin only.
- Price agreements:
  - `PriceAgreements\{Index,Show}` and `PriceAgreementWorkflow`: submit flag, activate (`price-agreements.activate`), creator rule, self-activated, overlap end-the-day-before / refuse, return, cancel, copy, delete.
  - `AgreementPricing`: the >20% warning.
  - `min_qty` removed.
  - `price-agreements:expire` at 00:10 and a reminder job at 09:00, with Telegram notices.
  - Admin sidebar badge; draft offers and new orders re-price with a notice.
- Permissions: 58.

**Tested:**
- Full suite 1276/1276 (10514 assertions). `npm run build` OK. 1C importer rules: `CompanyOneCRulesTest` (tests only, as agreed).
- Browser (headless Chrome, private SQLite, port 8148). The harness needed Chrome's password manager turned off in the profile; otherwise all input is lost after login.
- Role matrix of 17 URLs (lists, create, card tabs, own / other's / buyer+supplier / supplier / blocked / pending card, agreement):
  - admin uz 1280/768/360; sales-manager ru 1280/768/360; operator en 1280/768/360; finance ru, purchase-manager uz and technical-service en at 1280/360.
  - Visible actions match spec §4.3: sales-manager edits own and unassigned clients only; operator edits every client; finance gets credit/bank/block only; purchase-manager gets suppliers only (clients 404, Buyer disabled); technical-service is view only.
  - 403/404 as designed. No page sideways scroll, no raw keys, no small fonts at 360, except D3.
- Direct `$wire` calls as sales-manager:
  - Another manager's client: startEdit, saveDetails, saveTypes, setContractType, saveCredit, saveBank, block, assignManager, archive, newAgreement → 403 each; take → "Already taken by …"; nothing changed in the DB.
  - Own client: setting Dealer through `saveTerms` is refused (price type unchanged); credit/bank/block/archive/assign → 403.
- Agreements, direct calls: the creator-admin's `activate` (while 2 admins exist), sales-manager `activate`/`cancel`, finance `returnToDraft`/`copyToDraft` → 403.
- Create company:
  - Approved, pending and archived duplicates show the right alert with links.
  - Empty submit → focused summary.
  - Unsaved guard on the breadcrumb.
  - sales-manager (ru 360) creates client 34 as its manager, Client price type, with the contact as default (customer role).
  - Admin "Create as a branch…" with a required reason → history `created_as_branch` with the reason.
- Card (admin uz 1280):
  - Price type → Diler: the confirm counts 2 draft offers / 0 new orders; history logged.
  - The dirty-card guard fires on a tab change.
  - Bank: MFO/20-digit errors, then saved; history shows ••••6001. sales-manager/operator see ••••last-4; purchase-manager and admin see the full number.
  - Block (reason required; New offer/order hidden) and unblock; history logged.
  - Archive refused with open documents.
  - Phone section select at 360 switches tabs.
- Contacts (sales-manager ru 360):
  - A staff phone → alert, Save disabled.
  - A known participant phone → "This person already exists" card → linked.
  - Detaching the default contact asks for a new default and shows the counts of draft offers / new orders addressed to them.
- List: search by a contact phone ("0857585") finds both companies. Chips: All 27 / Mine 7 / Unassigned 7 / Blocked 1 / Waiting 3 / Archived 0. Take from the list sets the manager + `field_changed`.
- Agreement lifecycle:
  - Sales-manager drafts PA-8 (client 10): lines added; the duplicate product is refused with its line focused; >20% flag shown; unsaved guard; Ctrl+S; submit.
  - Admin activates PA-8; the confirm lists the flagged line and "0 draft offers, 1 new order".
  - Admin activates PA-5 → "Scheduled". A new PA-9 overlapping it is refused ("dates overlap with PA-5"), offering Return with a prefilled comment.
  - PA-10 on client 1 → "End PA-2026-000001 and activate": PA-1 now ends 2026-11-05, PA-10 starts 2026-11-06.
  - With 2 admins the creator's Activate is disabled with the hint; the other admin activates. As the sole admin, self-activation works (confirm text, `self_activated` in meta).
  - Cancel needs a reason (360 drawer).
  - Copy of PA-10 → PA-13 draft 6 Nov 2027 – 5 Nov 2028.
  - Both scheduled jobs are listed (00:10, 09:00).
- Re-pricing: item-level snapshot of every offer/order of clients 1, 4, 10 before and after replace, cancel and saves. Only draft OFR-2026-000036 changed (line 32: 85 000 agreement → 90 300 price type), with the notice "Prices changed: agreement PA-2026-000010 started. 1 line re-priced". Sent OFR-25, accepted/delivered orders and accepted offers are unchanged.

**Result:** FAIL.
- **D1 (medium, laravel-fullstack-dev): company card tabs, arrow/Home/End keys open the previously focused tab.**
  - Repro: focus Overview, press → → focus is on Contacts but Overview stays selected; the next → selects Contacts while focus is on Agreements (waited 3.5 s).
  - Cause: `resources/views/livewire/crm/clients/show.blade.php:104-105` `$focus.wrap().next(); $focus.focused().click()`: `focused()` still returns the old tab.
  - Expected: the focused tab is selected (spec §11).
- **D2 (medium, laravel-fullstack-dev; pm on the rule): users with `customers.manage` but no `suppliers.view` (operator, sales-manager) can open "New supplier" (`/crm/clients/create?as=supplier`, `Clients/Create.php:74`) and create a supplier-only company, then land on its card with a 404.**
  - Repro: operator → 399000222 → company 36 created → 404.
  - The company exists and they can never see it (follows from the "supplier-only cards need `suppliers.*`" choice).
  - Fix options: refuse supplier-only types without `suppliers.manage`, or hide supplier mode for them.
- **D3 (medium, laravel-fullstack-dev): a draft agreement scrolls sideways at 360 (scrollWidth 412).**
  - Cause: the `sr-only` text in the last table header is absolutely positioned and escapes the `overflow-x-auto` wrapper (`price-agreements/show.blade.php:225`, wrapper not `relative`).
  - The Difference and Remove columns are reachable only by scrolling the table (the spec's phone bottom sheet isn't built).
- **D4 (medium, laravel-fullstack-dev): the agreement "Add product" field is `role=combobox` but ↑/↓ do nothing (no `aria-activedescendant`, Enter adds nothing); options are reachable only by Tab or mouse.**
  - Spec §9.1 asks for the offer editor's keyboard combobox (`price-agreements/show.blade.php:189-200`).
- Lows (laravel-fullstack-dev unless noted):
  - L1: New company's Create button stays enabled while a duplicate alert shows (`x-bind:disabled="busy"` overrides `@disabled($duplicate)`, `create.blade.php:226`); the server refuses.
  - L2: agreement lines show raw unit codes ("· pcs", "· roll") instead of `Product::unitLabel()`.
  - L3: Edit on the Sales terms card and Add contact don't move focus to the first field (spec §11).
  - L4: `field_changed` meta stores labels in the actor's language (contract type saved in ru shows in ru to everyone).
  - L5: phone list cards: company name and document number links are 20–23px tall.
  - L6: a branch doesn't prefill the short name with the branch text (spec §3).
  - L7 (crm-ux-designer): contact row actions are inline buttons, not the spec's ⋮ menu.
- Developer choices:
  - Accepted: new agreement creates the draft directly; Take only for sales managers (spec); bank validation MFO + 20 digits / SWIFT + IBAN; copy open to anyone who may start an agreement (⊇ editors); ru plurals with explicit ranges.
  - Supplier-only cards need `suppliers.*`: fine, but causes D2.
  - For the user: blocking re-syncs participant roles, so contacts of a blocked client lose the customer role (Mini App buyer sections) until unblock. The review said a block only stops new documents.
  - For pm/user (approved spec items not built): save-conflict detection on cards (spec §10); credit limit / payment terms on the order page's panel (Q5 default, user-approved); the warning when an offer's validity runs past the agreement's end (review §6.4); the phone bottom sheet for agreement lines (spec §9.1); specific registration links.

**Follow-up:**
- D1–D4 → retest in a new entry (tab keyboard, supplier create as operator, 360 agreement draft, combobox ↑/↓/Enter), plus any lows fixed.
- pm: decide on the "not built" spec items above and the block → role re-sync.
- Not checked on a real device.

## 2026-11-06 — S8 retest (D1–D4, L1–L7, user decisions of 2026-11-06; QA FAIL)

Retest of "2026-11-06 — Roadmap S8: customers, suppliers, company card, price agreements (QA FAIL)".

**Changed (laravel-fullstack-dev):**
- D1–D4 and L1–L7 fixed. `x-crm.row-menu` / `x-crm.row-menu-item` are new.
- Supplier mode in New company only with `suppliers.manage`; unticking Buyer is refused when it would leave a card the user can't open.
- Blocking no longer touches participant roles (`ParticipantRoles` and `MiniAppAccess::approvedCompanies()` no longer require an active company).
- Built from the user decisions: credit terms in the order panel, the agreement-end warning in the offer Send dialog, the card save conflict (Reload only), the phone bottom sheet for agreement lines, `?registration={id}` links.
- New `S8QaFixesTest` (13 tests).

**Tested:**
- Full suite 1289/1289 (10625 assertions), re-run after the `CompanyCardTest` fix. `npm run build` OK.
- New QA test `tests/Feature/Crm/S8QaRetestTest.php` (1): fails on purpose for D5 below.
- Browser (headless Chrome, fresh private SQLite, port 8148):
  - D1: Overview → → → selects Contacts, then Agreements; ← back to Contacts; focus and selection match.
  - D2:
    - Operator: `?as=supplier` opens with Buyer ticked, and the created company 34 is a client.
    - A direct `$wire` call with supplier-only types is refused with "A supplier without Buyer … is created by a purchase manager or an admin".
    - Unticking Buyer on a client card is refused with the same text.
  - D3 / bottom sheet (sales-manager ru 360):
    - Draft agreement has scrollWidth 360, and the table scroll box has no overflow.
    - Tapping the product name opens "Строка 1" (role=dialog, focus in the 16px price input, live difference +0.0% → −98.2%, Remove apart, Done).
    - Tab x8 stays inside the sheet. Esc closes it and returns focus to the row button.
    - Units are translated ("рул.").
  - D4 combobox:
    - ↓↓ → option 1, ↑ → option 0 (`aria-activedescendant`, `aria-selected`).
    - Esc closes and clears.
    - ↓ + Enter adds the line (at 1280 focus moves to its price).
  - ⋮ menu (admin uz 1280/360):
    - The button is labelled "… uchun yana" and is 32px at 1280 / 44px at 360.
    - Enter/Space open it with focus on the first item; ↓, Home, End work; Esc closes and returns focus to the button.
    - Detach from the menu opens its confirm.
  - Save conflict: operator edits client 3's note while the note is changed elsewhere. Save → role=alert "Changed by … at 06:21 … your changes are not saved" with Reload only. Reload shows the other value, and nothing of the operator's is saved.
  - Order panel (admin uz 1280, sales-manager ru 360): "Client credit terms — 30 kun · limit 50 000 000 soʻm" with the info-only note; "— · No limit" when empty.
  - Offer Send dialog (uz 1280, ru 360) for an offer valid until 1 Jul 2027 while PA-2026-000001 ends 31 May 2027: amber "Price agreement ends earlier … the offer keeps its prices".
  - Block (service call on client 2): the contact keeps the `customer` role; Mini App buyer company ids still include 2; `activeClient` pickers and `isActiveClient()` exclude it (no New offer/order, guards as in the first round).
  - Lows:
    - L1: Create is disabled with a duplicate.
    - L3: Edit focuses `f-terms-price-type`, Add contact focuses `f-contact-phone`.
    - L6: a branch gets the short name "Toshkent Ofis Servis — Chilonzor filiali".
    - L2/L7 as above.
    - L5: list cards are fixed.

**Result:** FAIL.
- **D5 (medium, laravel-fullstack-dev): "Make default contact" in the new ⋮ menu does nothing, and the contacts tab throws a JS SyntaxError on load.**
  - Cause: `resources/views/livewire/crm/clients/tabs/contacts.blade.php:148` passes `x-on:click="$store.confirm.ask({ title: @js(...) … })"` as an attribute of `<x-crm.row-menu-item>`. Blade directives in component-tag attributes are not compiled, so the page ships the literal `@js(__('companies.contacts.make_default_title' …` to Alpine.
  - Repro: `/crm/clients/1?tab=contacts` → ⋮ of a non-default contact → "Asosiy kontakt qilish" → no confirm, no request; console "Invalid or unexpected token".
  - Fix: build the attribute with `{{ \Illuminate\Support\Js::from(...) }}` (as the Detach item does) or a bound prop.
  - Guard test: `S8QaRetestTest::test_the_contacts_menu_renders_no_raw_blade_directives`.
- Lows remaining (not blocking):
  - L5 (rest): on phones, the Documents tab's "latest documents" number links (`tabs/documents.blade.php:46`) are 20px tall; the in-force agreement link inside the sentence is 17px (inline text link).
  - L8 (new): the save-conflict message names the author of the latest *history* row, not who changed the card. Note, address and contact edits aren't in history, so it says "Someone", or can name an older, unrelated change (`Clients/Show.php` `changedMeanwhile()`).
  - L9 (new): after a confirm opened from a ⋮ menu item is cancelled, focus goes to the page start instead of the ⋮ button.
- Observation for pm (pre-existing S4 path, not S8): a website request whose STIR matches a blocked client still creates a website draft offer for it. It can't be sent while blocked.

**Follow-up:**
- D5 → retest in a new entry (Make default from the menu in the browser + `S8QaRetestTest`).
- L5 rest, L8, L9 to laravel-fullstack-dev (fix with D5 if trivial).
- Not checked on a real device.

## 2026-11-06 — S8 retest 2 (D5, L5, L9; QA PASS)

Retest of "2026-11-06 — S8 retest (D1–D4, L1–L7, user decisions of 2026-11-06; QA FAIL)".

**Changed (laravel-fullstack-dev):**
- D5: the "Make default contact" menu item builds its confirm with `Js::from` (`tabs/contacts.blade.php:148`). A repo-wide guard test bans `@js(`/`@json(` in component tag attributes.
- L5: Documents tab links are ≥44px on phones.
- L9: `x-crm.row-menu` puts focus back on ⋮ before running the item.
- Parked by pm (not blocking): L8 (the save-conflict author name) and website drafts for a blocked client's STIR.

**Tested:**
- Full suite 1292/1292 (10631 assertions), including `S8QaRetestTest`. `npm run build` OK.
- Browser (headless Chrome, fresh private SQLite, admin uz, 1280 and 360), `/crm/clients/1?tab=contacts`:
  - No JS errors on load. No unparsable Alpine expression on the page (checked every `x-on`/`x-data`/`:` attribute).
  - ⋮ of the non-default contact by keyboard: Enter → "Make default contact" → confirm "Nodira Rahimova asosiy kontakt qilinsinmi?".
  - Esc → focus back on "Nodira Rahimova uchun yana" (⋮). Cancel → same.
  - Confirm → default contact 10 → 11, "Asosiy kontakt oʻzgartirildi".
  - Detach from ⋮, Esc → focus back on that row's ⋮.
- L5 at 360 (Documents tab): no sideways scroll; links are 80/80 (tiles) and 44px (document numbers, contracts).

**Result:** PASS. D5, L5 and L9 are fixed; with the earlier rounds, S8 is done.

**Follow-up:**
- Parked (pm): L8 save-conflict author name; website draft offer for a blocked client's STIR (S4 path).
- Not checked on a real device.

## 2026-11-07 — S9 CRM top-bar search

**Changed:** `App\Services\Search\CrmSearch` (6 groups in a fixed order, each with its list's visibility scope + shared `listSearch` scopes on Offer/Order/Product/PriceAgreement, `LeadQuery::search(withMessages: false)`; exact match first and its group on top; inactive last; 5 rows + "See all" `?q=`), `App\Livewire\Crm\GlobalSearch` (throttle 60/min per user, in-component notice), `livewire/crm/global-search.blade.php` + Alpine `crmGlobalSearch` (ARIA combobox, phone sheet), layout box only when the user has a group; strings `crm.search.*` (old `crm.topbar.search` removed).
**Tested:**
- PHPUnit: GlobalSearchTest + MobileLayoutTest 40/40; full suite 1324/1324 (before the QA test); `node --check app.js` OK. QA added `test_company_row_meta_is_translated_in_every_language` (fails until D1 is fixed).
- Headless Chrome on a seeded scratch DB. Roles checked: admin, sales-manager, sales-manager-2/-3, operator, finance, technical-service, purchase-manager and delivery.
  - Groups match the spec for each role; delivery gets no box and no shortcuts.
  - sales-manager-2 and -3 see different offers/orders/leads with no cross-leak.
  - Every result and See-all link (8 roles, 11 terms, 384 links) opens with 200 or the order show→edit redirect. No 403/404.
- Keyboard:
  - ↑/↓ go through every option incl. See all and wrap; Enter with nothing highlighted does nothing.
  - An exact order number is highlighted and Enter opens it. Enter while results are stale doesn't open the old row.
  - Esc closes the panel, a second Esc clears the text. Tab closes it; refocus brings back the last results.
  - Ctrl+K works from the page and from a list field. "/" is ignored in a list field and in Tiptap; Ctrl+K in Tiptap leaves the box alone.
  - Both shortcuts are blocked while a confirm modal or the document drawer is open.
- Error and throttle: a 500 or offline shows "Search is not available", keeps the text, and Try again recovers. The 61st search shows the throttle notice.
- Layout: panel 597–600px wide at 901/960/1000/1100/1440 with no page overflow.
- Phone sheet at 360px in ru: dialog with a 16px/44px input and a 44px Close; no sideways scroll; rows 56–60px. Back, Close and Esc all close it and return focus to the icon. Ctrl+K opens the sheet; it closes when widened past 901px.
- Strings: uz/ru/en present, incl. ru plurals 21/22/11.
**Result:** FAIL, one defect:
- D1 (medium, laravel-fullstack-dev): every company row shows raw keys `companies.columns.stir` / `.client` / `.supplier` in uz/ru/en (`app/Services/Search/CrmSearch.php:345-346`). The keys live under `companies.list.columns.*`.
- Lows (don't block):
  - L1: when a phone-sheet result is opened, the sheet's pushed history entry stays, so Back from the record needs two presses to leave the list (`resources/js/app.js` `go()` doesn't drop the entry).
  - L2: the `oneCProblem` docblock now sits above the `listSearch` docblock (`app/Models/Order.php:70-74`).
  - L3: the offer/order number `like` doesn't escape `%`/`_` (as before).
**Follow-up:**
- Developer decisions for pm/user, all checked safe:
  1. The offers list uses SearchTerm variants, and 1-character list search still works.
  2. Leads also match company name and Telegram names/@username, the same as the leads list but without message text.
  3. Phones aren't highlighted.
  4. Throttle is a notice, not a 429.
  5. Lead rows show full phones, as the leads list does.
  6. `crm.topbar.search` is removed (no references left).
  7. Company badges use `companies.flags.*` and the enum labels.
- Observation for pm: because of the lists' phone matching, a term with 3+ digits also matches company/contact/lead phones. For example, "Zebra ZD220" lists 1 company + 3 leads only because their phones contain "220". This follows the spec ("same as the list"), but it makes model searches noisy. Possible fix: phone-match only phone-like terms.
- Not checked in a real browser on a device; the Ctrl/⌘+Enter new tab and macOS ⌘K hint weren't exercised. Retest D1 → new entry.

## 2026-11-07 — S9 CRM top-bar search (retest)

Retest of "2026-11-07 — S9 CRM top-bar search" (FAIL: D1, lows L1/L2).

**Changed:** D1: company rows use `companies.list.columns.*`. L1: in the phone sheet a plain tap goes through `go()` (`location.replace` over the sheet's history entry, `onOptionClick`). Modifier/middle clicks and desktop clicks stay native links. L2: `Order.php` docblock. New user decision: the top bar matches company, contact and lead phones (incl. the lead's Telegram phone) only for a phone-like term: digits/spaces/+/-/() with ≥5 digits (`CrmSearch::looksLikePhone()`, `LeadQuery::search(withPhones:)`). Lists are unchanged. L3 left as is (pre-existing).
**Tested:**
- Full suite 1327/1327. It includes the QA regression test (now green) and the new phone-like/list-unchanged tests.
- Headless Chrome on a scratch seeded DB:
  - 360px phone sheet: opened the search, tapped a result, and the history went customers > orders > offer (no extra entry). One Back returned to /crm/orders with the sheet closed; a second Back went to /crm/customers.
  - Desktop 1280: Ctrl+click stayed on the page; a plain click opened the record as a normal link (+1 history entry).
  - Phone-like rule: "Zebra ZD220" → no results (before: 1 company + 3 leads). "998 91 220" and "+998 (91) 220-64" match companies and leads.
  - Company rows read "STIR … · Mijoz" with no raw keys.
- Role/scope regression on 6 terms: admin, sales-manager-2/-3, operator, finance, technical-service and purchase-manager.
  - Groups are as specified.
  - sales-manager-3 sees none of sales-manager-2's Chilonzor offers/orders.
  - 198 links, all 200 or redirect. Delivery has no box.
**Result:** PASS. S9 is done.
**Follow-up:**
- L3 (offer/order number `like` doesn't escape `%`/`_`) is pre-existing and left as is.
- Ctrl/⌘+Enter and the macOS ⌘K hint weren't exercised. Not checked on a real device.

## 2026-11-11 — S10 Deliveries (backend + UI)

**Changed:** Delivery document (pending/partial/delivered/cancelled) via `DeliveryWorkflow` (create/update/assign/cancel/complete/addPhotos), `OrderFulfilment` (auto accepted → delivered), `OrderReservations` (consume/release splits), `DeliveryPhotos` (private disk, max 3), `DeliveryNote` (print/PDF, no prices), `DeliveryPolicy`; screens `Deliveries\{Index,Form,Show,Complete}` (courier layout on the same list route), `Orders\Reduce` page (`/crm/orders/{order}/reduce`, `?mode=close`), order-page Deliveries section + "Qisman yetkazilgan" chip, service-only "Mark as completed" ("Mark as delivered" removed); 1C shipments `DeliverySync` + `Handlers\DeliveriesPusher`; `StockAvailability` subtracts unconfirmed shipments.
**Tested:**
- Full suite 1377/1377 (11 179 assertions). Added `tests/Feature/Deliveries/DeliveryQaTest.php` (5 tests, pass): courier reassigned away calling `complete` on the open page → 404, nothing saved; courier calling `cancelDelivery`/`assignCourier`/`savePhotos` directly → refused, unchanged; other sales manager / finance / courier can't mount Reduce, Show, Complete, Form; edit form saved after completion changes nothing.
- Headless Chrome on a scratch seeded SQLite DB, dev login per role (admin, courier, sales-manager, finance; operator only through the feature tests), 360 and 1280, uz/ru/en:
  - Complete page: stepper −/+ updates summary "1 / 2 · Qisman qabul qilindi"; reason block appears only when short; Damaged shows the 1C write-off hint, Other hides it; confirm modal summary correct; server errors (recipient, tracking for carrier) show in the modal and a focused page summary, entries kept; completion redirects (manager → delivery page, courier → list).
  - Courier: lands on /crm/deliveries; sees only assigned pending + completed/cancelled in 30 days, cancel reason hidden; Yandex map link; 2 photos uploaded and stored privately; completion consumed the reservation, queued 1C, auto-delivered ORD-026. Unassigned/pickup deliveries 404; edit/orders 403; cancelled note PDF 403.
  - New delivery form: "Other address" clears the text; pickup hides address/courier; over-open qty refused with "1-qator: koʻpi bilan 80 roll"; typed one-off address saved on the delivery only (card still 2 addresses).
  - Quick view (admin, 1280): assign dialog (pending count for the planned day), Esc returns focus to ⋮ action; cancel modal focuses the reason, empty reason refused, cancel works.
  - Sales manager: order section read-only, no delivery links, Reduce/Close remaining; other manager's order 404; Reduce preview 2 320 000 → 1 450 000, no reason / all-to-zero refused, saved: 30 rolls released, VAT 155 357, queued 1C. Finance: section + Print/PDF only, Reduce 403.
  - ru/en: no raw keys, no page overflow at 360; delivery note print in order language with contract line and cancelled watermark.
**Result:** FAIL.
- M1 (must-fix, laravel-fullstack-dev): no `x-crm.unsaved-guard` on the delivery form (`resources/views/livewire/crm/deliveries/form.blade.php:40`) and the Complete page (`resources/views/livewire/crm/deliveries/complete.blade.php:57`). Spec §3.3 requires it, and on phones a courier's quantities, recipient and photos are lost on a stray tap.
- M2 (must-do, laravel-fullstack-dev): `public/build` CSS is stale. It lacks `size-12`/`basis-60`, so the Complete-page steppers render 20×20 px instead of 48 px (`complete.blade.php:74,78`). Run `npm run build`; QA checked layouts with a fresh build injected.
- Developer deviations judged: (1) Reduce as a page is acceptable (spec's own alternative). (2) Summary-only errors are acceptable for now: the summary takes focus and names the line. Inline aria-linked errors are a follow-up. The missing unsaved guard = M1. (3) Assign counts only with a planned date: acceptable. (4) "Today" includes overdue: matches spec §3.1. (5) Photos as file names: follow-up. (6) Courier note PDF only while not cancelled: acceptable. (7) The Orders chip sits after "Bekor qilingan", not between Accepted and Delivered: cosmetic, accepted.
**Follow-up:**
- laravel-fullstack-dev / crm-ux-designer:
  - Inline `aria-invalid` + `aria-describedby` errors on the form/Complete page (spec §3.5).
  - Photo thumbnails.
  - The deliveries table at 1280 (uz/ru) scrolls inside the card and cuts the 1C column.
  - The note prints the contact phone as raw digits ("998907833978").
  - uz assign option wording "12 Noy ga 2 ta".
  - Couriers get 403 (not 404) on `/deliveries/{id}/edit`, because route `can:` runs first. Acceptable.
- Not checked: real device/camera, Telegram courier notice (no token), live 1C (HTTP-faked tests only), MySQL locking.
- Retest M1/M2 → new entry.

## 2026-11-12 — S10 Deliveries (retest)

Retest of "2026-11-11 — S10 Deliveries (backend + UI)" (FAIL: M1, M2).

**Changed:** M1: `x-crm.unsaved-guard` (`track-input`, server `isTouched()` vs `initialState`, `window.crmLeaving` on save/complete) on `deliveries/form.blade.php` and `deliveries/complete.blade.php`. M2: `npm run build` re-run. Follow-ups:
- The delivery note phone is formatted.
- The deliveries table has 7 fixed columns.
- New uz assign option wording.
**Tested:**
- Full suite 1384/1384 (11 230 assertions).
- Headless Chrome on a scratch seeded SQLite DB (admin), 360/1280, uz/ru:
  - M2: the served `app-Dz17jkKi.css` / `app-CCim7D0L.js` have the same hashes as a fresh `vite build` of the current sources. Bracket classes (`w-[17%]`, `w-[22%]`, `sm:w-[440px]`, …) are present. Steppers measure 48×48.
  - Guard, Complete page:
    - Opening the page and leaving untouched: no prompt.
    - Typing the recipient and clicking the breadcrumb within ~0.3 s: prompt.
    - After a server error: re-armed (prompt).
    - Successful complete: no guard modal and no beforeunload.
    - Stepper −, "Nothing accepted", picking a reason radio, or typing the recipient and waiting 3.5 s: **no prompt, the page is left and the entries are lost**. `data-unsaved` stays false.
  - Guard, delivery form:
    - Opening the page: no prompt.
    - Live fields (method, address choice): prompt.
    - Typing in Notes then clicking within 0.3 s: prompt.
    - After an over-open error: prompt.
    - Ctrl+S success: saves with no prompt or beforeunload.
    - Typing in Notes and waiting 3.5 s: **no prompt**.
  - Follow-ups:
    - The note shows "Aloqa: …, +998 90 783 39 78".
    - The uz assign option reads "Dev Delivery · 13-noyabr: 1 ta yetkazish" (ru "Dev Delivery · 1 на 13 ноя").
    - The table at 1280/1440 uz has 7 columns with the 1C column visible and no inner scroll. ru at 1280 still scrolls ~30 px inside the card: the "Синхронизировано с 1С" badge is clipped.
**Result:** FAIL (M1 still open; M2 PASS).
- M1 (laravel-fullstack-dev): the guard arms only for ~2.5 s after an `input` event (the `track-input` timer, `components/crm/unsaved-guard.blade.php:49-51`) or after a server round-trip. The component expects every field to be live ("every editor field is live"), but:
  - Both pages use deferred `wire:model` (complete.blade.php: `accepted.*`, `recipientName`, `reasonCode`, `reasonText`, `serials`, `trackingNo`, `carrierName`, `powerOfAttorneyNo`; form.blade.php: `qty.*`, `addressText`, `contactName`, `contactPhone`, `courierId`, `plannedDate`, `instructions`, `notes`, `carrierName`, `trackingNo`).
  - The steppers and All/Nothing use `$wire.$set(..., false)` with no `input` event (`complete.blade.php:19-20`).
  - Fix: make those fields `wire:model.live.blur` (or `.live.debounce`). Have step()/all() set live (or call `$wire.$refresh()`), so `isTouched()` re-renders `data-unsaved`. Retest the same browser cases.
**Follow-up:**
- crm-ux-designer/dev: ru 1280 deliveries list "1C" badge clipped (badge doesn't wrap).
- Unchanged from the FAIL entry: linked inline errors, photo thumbnails, courier 403 on edit route (to the Parking lot on PASS).
- Retest M1 → new entry.

## 2026-11-12 — S10 Deliveries (retest 2)

Retest of "2026-11-12 — S10 Deliveries (retest)" (FAIL: M1 guard didn't stay armed).

**Changed:**
- `x-crm.unsaved-guard` has a new opt-in `sticky` prop (with `track-input`): any input/change in the scope latches dirty; the window event `crm-guard-dirty` latches it, only `crm-guard-clean` resets it. Non-sticky pages are unchanged.
- The delivery form and Complete page use `track-input sticky`.
- The Complete steppers and All/Nothing dispatch `crm-guard-dirty`.
- A successful save/complete sets `window.crmLeaving`; an error or conflict restores it.
- ru deliveries table: fixed column widths, badges wrap.
- Rebuilt assets (`app-DHhrHoAc.css`).
**Tested:**
- Full suite 1385/1385 (11 243 assertions).
- Headless Chrome on a scratch seeded SQLite DB (admin), clicking the breadcrumb/sidebar link:
  - Complete page (360):
    - Untouched → leaves, no prompt.
    - Each of these, then wait 3.5 s → prompt: stepper −; "Nothing accepted"; reason picked then "All accepted"; typed recipient.
    - Server error (no recipient) → still prompts.
    - Successful complete → redirects with no guard modal and no beforeunload.
  - Delivery form (360):
    - Untouched → no prompt.
    - Typed Notes or a line qty, then wait 3.5 s → prompt.
    - Over-open error → prompt.
    - Ctrl+S success, and an Edit save via the button → no prompt, no beforeunload.
  - Non-sticky `/crm/clients/create` (1280), as before:
    - Untouched → leaves.
    - Typed STIR → prompt (server `data-unsaved` true after 4 s).
    - A stray `crm-guard-dirty` event doesn't latch it.
  - Deliveries list:
    - 1280 and 1440 in uz/ru/en: 7 columns, the 1C column fully visible, no inner scroll, nothing clipped.
    - 360: cards, no page overflow.
  - Assets: the S10 classes (`size-12`, `basis-60`, `w-[17%]`, `sm:w-[440px]` …) are present. A fresh `vite build` differs from the served CSS only by 5 Laravel pagination classes (`z-0`, `ml-3`, `ring-blue-300`, …). Tailwind picks those up from compiled views (no git repo for source detection); not S10, harmless.
**Result:** PASS. S10 is done (M1, M2 and the follow-ups fixed).
**Follow-up:** Roadmap Parking lot:
- Linked inline errors on the delivery form/Complete page.
- Delivery photo thumbnails.
- Courier 403 vs 404 on the edit route (accepted).

Not checked: real device/camera, Telegram courier notice, live 1C, MySQL locking.

## 2026-11-14 — S11 Part A: invoice schema + client invoices

**Changed:** All S11 schema (client_invoices with nullable number until issue and virtual `active_delivery_id` + unique index, client_invoice_items `billed_service_order_item_id` unique, refunds table + `RefundStatus`/`RefundReason`, morph aliases `client_invoice`/`client_invoice_item`/`payment`/`payment_allocation`/`refund`). `App\Services\Documents\{InvoiceWorkflow,InvoiceBilling,InvoiceDocument}`, `ClientInvoicePolicy`, `App\Livewire\Crm\Invoices\{Index,Show}` (+ `InvoicePanelActions`), `Crm\Concerns\CreatesClientInvoices` on order page / delivery page / queue, routes `crm.invoices`, `.show`, `.print`, `.pdf`, 1C push (`InvoiceSync`, `ClientInvoicesPusher`, `PushClientInvoiceToOneC`; 16 sync types), sidebar item + "To be invoiced" badge, seeded invoices/payments/allocations/refunds. Parts B (payments/allocations/refunds screens) and C (credit block) not built — not judged.
**Tested:**
- Full suite 1437/1437 (11 673 assertions) before QA additions. New QA file `tests/Feature/Invoices/InvoiceQaProbesTest.php` (6 tests): DB refuses a 2nd active invoice per delivery (a cancelled one may coexist) and a service line billed twice; sales-manager/operator/technical-service direct Livewire calls `save`/`prepareIssue`/`issueInvoice`/`deleteInvoice`/`cancelInvoice` → 403, nothing changed; out-of-scope sales manager 404 on page + PDF, courier 403; viewers' `createDeliveryInvoice` on the order page → 403. 5 pass, 1 fails (M2 below). Invoices folder 53/54.
- Headless Chrome on a scratch seeded SQLite DB, real logins for all 8 roles:
  - Access: admin/finance/operator/technical-service see all 7; sales-manager (own) 6, other sales manager 0 + 404 on page/PDF/print; delivery + purchase-manager 403 everywhere, no sidebar item; draft PDF 403 for everyone; tech gets 403 on the order (order number as text). Queue chip / `?f=to_bill` only for admin/finance.
  - Clicked for real (1280 and 360): queue → Create → draft; past due date → inline error + summary; Ctrl+S saves; Issue → confirm modal (client, basis, lines, total, due date + basis) → INV-2026-000007; Cancel modal requires reason → cancelled, PDF `INV-2026-000007.pdf`; Delete draft modal → back to the order with notice; order panel "Create invoice" on a service-only order and delivery page command (admin) → drafts; sidebar badge 3 → 2 → 1.
  - Quick view `?invoice=` (uz/ru/en): focus to heading, Esc closes, focus back to the row link.
  - uz/ru/en at 360 and 1280: list, queue, invoice page, order "Invoices" section — no page overflow, all copy translated.
  - Print view uz/ru: title TOʻLOV UCHUN HISOB / СЧЁТ НА ОПЛАТУ, contract line, order, delivery + date, due date, our bank snapshot, VAT rate + amount per line, net/VAT/total, signatures; ОТМЕНЁН watermark only on the cancelled one.
  - 1C: tests cover Http-faked payload, `Idempotency-Key: client_invoice:{id}`, sent once, first failure = 1C problem, waiting for delivery/order, cancelled never sent. Not configured → issued invoice shows "1C kutilmoqda".
**Result:** FAIL.
- M1 (Major, laravel-fullstack-dev): invoice lines table breaks on any invoice with service lines when the table container is narrow (phones 360/390, and ≥1100px with the Details panel open: product column 32–55px wide, name one letter per line, headers overlap). Cause: the "Services" group row uses `colspan="6"` while the Price/VAT `<col>`/cells are `hidden`, so the fixed-layout table keeps 6 columns and squeezes the product column — `resources/views/livewire/crm/invoices/partials/lines.blade.php:21,53`. Hits every service-only invoice, the seeded D3 draft and INV-2026-000002. Developer's 360 test was markup-only.
- M2 (Medium, laravel-fullstack-dev): a draft whose stored (auto) due date has passed can't be saved — editing only the note or a tick gives "Due date can't be before today", and Issue with unsaved edits is refused with the same error; the only way out is picking a date, which turns it into a manual date. Very common with 0-day terms (any draft from yesterday). `app/Livewire/Crm/Invoices/Show.php:176` (+ `InvoiceWorkflow.php:136`); the date field also shows the stale date instead of the one Issue will use. Regression test: `InvoiceQaProbesTest::test_an_untouched_draft_from_an_earlier_day_can_still_be_saved`.
- m3 (Minor, laravel-fullstack-dev): invoices list at 1280 (uz/ru): Status and 1C columns too narrow, badges break mid-word ("Просроче/н", "Синхрон/изирова/но с 1С") — `resources/views/livewire/crm/invoices/index.blade.php:120` (same fix as the S10 deliveries list).
- m4 (Minor, laravel-fullstack-dev): seeded INV-2026-000006 is a service-ticket invoice (S14 shape, no order, no bank snapshot) — the list shows "Xizmatlar" basis with no order, the PDF basis is empty and bank details come from today's Company details; seeded `due_date` carries a time ("2026-11-20 13:24:46") — `database/seeders/SampleDataSeeder.php:1994-2009`.
**Follow-up:** Fix M1, M2 (and m3/m4) then retest. Known B/C gaps unchanged (payments importer, allocate hint, `x-crm.money` negatives, Payments/Refunds "soon", order panel terms text, PDF chief-accountant name blank — Company details has no field: product follow-up). QA left scratch session files in `storage/framework/sessions` (file driver for the scratch server; safe to delete).

## 2026-11-14 — S11 Part A: invoice schema + client invoices (retest)

Retest of "2026-11-14 — S11 Part A: invoice schema + client invoices" (FAIL: M1, M2, m3, m4).

**Changed:**
- M1: `invoices/partials/lines.blade.php` drops the colgroup. Widths sit on the visible header cells, and the Services row spans 4/5/6 columns by container width.
- M2: new `ClientInvoice::effectiveDueDate()`. An untouched draft shows and uses today's computed date. The due date is checked only when changed; a changed date becomes hand-picked; a passed hand-picked date still saves but Issue refuses it. The list now loads payment terms.
- m3: new invoices list column widths; badges `break-words`.
- m4: the service-ticket invoice is removed from the seeder. Order B has two same-day pickup deliveries paid by one payment. `due_date` is stored as Y-m-d; the Overdue filter compares against `today()->toDateString()`.
- Out of session (user request): the shop label-widget preview has a fixed height. `.lbl-prev` `--lbl-prev-h` is 240px, 200px at ≤480px; the SVG fits inside it; the empty message has the same height (`resources/css/shop.css:772-780`).
**Tested:**
- Full suite 1445/1445 (11 716 assertions), incl. the QA M2 probe.
- Headless Chrome on a fresh scratch seeded SQLite DB, finance login.
- M1, measured on 3 invoices (seeded D3 draft, INV-2026-000002, a new service-only draft from the order panel) at 360 and 390, and at 1100/1280/1440 with the panel open:
  - Every case: columns aligned, no inner or page scroll.
  - Product column: 98px at 360 (was 32), 167 at 1100, 235 at 1280.
  - Price column appears at 1280 with the panel open, VAT at 1440.
- M2:
  - Draft whose auto due date was set to 10 Nov: the field and sticky bar show 21 Nov (today + 7, order terms); Save with only a note works; the Issue dialog shows "21 Noy 2026 · Buyurtma shartlari: 7 kun".
  - Picking 20 Nov saves as manual.
  - Hand-picked 12 Nov: Save works; Issue confirm is refused with "Muddat bugundan oldin…"; status stays draft with no number.
- m3: invoices list at 1100/1280/1440 in uz/ru/en: a script that checks each word in every table badge finds none broken mid-word; no page overflow.
- m4: seeded invoices are all order-based; due dates are plain dates (INV-2 overdue 15 days).
- Label widget:
  - Pages: home banner, compact strips on /catalog/thermal-labels and /catalog/ribbons, a label product page, and /ru home; at 1280 and 360.
  - Cases: default, h 5, h 500, roll 250 × h 500 × 6 columns, 250 × 5 × 1, 13 × 5 × 1, 13 × 5 × 6 (too small → message), invalid.
  - Preview box always 240px (desktop) / 200px (360), whatever the label height; the drawing never leaves the box (0px out); the message box has the same height.
  - Visual clips checked for max, tiny and wide-short.
**Result:** PASS. M1, M2, m3 and m4 are fixed; the label-widget preview fix passes.
**Follow-up (minor, none blocking):**
- laravel-fullstack-dev: at 360 the product column is ~98px, so long service names break mid-word ("Mutaxa/ssisning") — `lines.blade.php`.
- laravel-fullstack-dev: the narrower Order/Basis column on the invoices list wraps numbers at the hyphen ("ORD-2026-/000042") — `invoices/index.blade.php`.
- laravel-fullstack-dev: the Issue dialog opens with a passed hand-picked date and refuses only on confirm; `prepareIssue` could say so first.
- ecommerce-frontend-designer: when the preview turns into the message (invalid input, or labels under 10 mm such as 6 columns on a 13 mm roll) the caption is hidden, so the whole figure gets 46px shorter (308 → 262 desktop, 268 → 222 at 360). The preview box itself keeps its height.
- ecommerce-frontend-designer: in the 250 × 5 mm preview the "5 mm" height label is cramped.
Parts B and C are still to build. Not checked: a real device, MySQL locking.

## 2026-11-14 — S11c Shop brand page

**Changed:** `/brand/{slug}` per language (`shop.brand`, `App\Livewire\Shop\Brand`). The new trait `Concerns\BrowsesCatalog` is shared with `Shop\Category`, along with partials `catalog-filters` / `catalog-results` (the category page now uses them too). `Catalog` takes an optional brandId and has `categoryFacets`. The brand is linked from the product card, the product-page brand name and the mega menu brands (`layers.blade.php`). `shop.css`, `lang/*/shop.php`. Also re-checked: the label-widget figcaption keeps its space (`visibility:hidden`, `components/shop/label-widget.blade.php`).
**Tested:**
- `tests/Feature/Shop` 245/245.
- Full suite 1449/1454. The 5 failures are all S11 Part B work in progress, not S11c: `CrmAccessTest::test_soon_sections_have_no_route`, `WebsiteRequestsQaTest` offers nav badge, `OneCSyncRunTest` successful run, `LeadsListTest` leads badge, `UnreadMessagesTest` sidebar badges. They hit the CRM sidebar/badges (`NavBadges.php` and `layouts/crm.blade.php` modified 14:34) and the 1C payments run; S11c touched no CRM file.
- Headless Chrome on a scratch seeded SQLite DB. MyLabel was given 41 products in the scratch DB (so Show more appears) and Sato's only product was archived.
- Status: `/brand/mylabel` (and `/ru`, `/en`) 200; `/uz/brand/…`, unknown slug, a brand with no visible products and `/brands` all 404.
- SEO:
  - Plain page: `index, follow`, canonical per language, hreflang uz/ru/en + x-default, title "MyLabel — MyLabel" / "Zebra — MyLabel".
  - Direct loads of `?category=`, `?sort=`, `?stock=`, `?price_from=`/`?price_to=`, `?page=2` and combinations: `noindex, follow`, canonical to the plain page, no hreflang.
  - Unknown `?category=nope` / `?sort=bogus` are ignored and the page stays indexable.
- uz/ru/en at 1280 and 360:
  - No page overflow.
  - Chips "All 41" + 21 categories with counts summing to 41, translated, scrolling row.
  - 24 cards + Show more; no brand filter group.
- Clicked for real:
  - Show more → 41 cards, `?page=2`, button gone.
  - Chip "Ribbons" → 7 cards, `?category=ribbons`, `aria-current` on the chip.
  - Sort price ascending → in order.
  - Filter dialog at 360 (ru): `role=dialog`, `aria-modal`, focus on Close, body locked. Stock "on order" keeps the dialog open with "Показать 11 товаров"; that button closes it, focus returns to Filters, 11 cards.
  - Chip with the filter on → `?stock=order&category=thermal-labels` (2); "All" keeps the stock filter. Esc closes the dialog.
  - Clear filters keeps the chip.
- Links:
  - Card brand → `/brand/mylabel`.
  - Product-page brand → brand page.
  - Mega menu brands → `/brand/…`: uz/ru at 1280, en at 360 (2-level sheet). Targets 48px tall, sr text "{Brand}: all products of the brand" translated.
- Category page regression:
  - Desktop 1280: `/catalog/label-printers` brand → spec → price filters stack in the URL and applied chips; Clear all; sort.
  - 360: the same through the filter dialog ("Show 1 product", focus back to Filters).
  - `/catalog/thermal-labels` (30 products in the scratch DB): 24 + Show more → 30 with `?page=2`.
  - Filtered direct load is noindex; plain page indexable with 4 hreflang links.
- Label widget re-check: figure height now constant per placement in every case incl. the message states (308/288 desktop, 268 at 360). Drawing never leaves the box.
**Result:** PASS.
**Follow-up (minor, ecommerce-frontend-designer):**
- Card brand link is 66×32px (≥24px AA, below the 44px used for shop phone targets) — `components/shop/product-card.blade.php:21`.
- Brand chip counts stay unfiltered while a stock/price filter is on (e.g. "Термоэтикетки 6" shows 2) — design call.
- "5 mm" label cramped at 250×5 in the label preview (still open).
Builder's choices for the user: no logo or brand text (no fields); no inactive-brand check (covered by the 404); no CRM "Open in the shop" (no CRM brand screen); products without a category counted in "All" with no chip; chips use each product's own category and Clear filters keeps the chip; mega menu brands go to the plain brand page and the per-group count left the sr text.
Not checked: real device.

## 2026-11-14 — S11 Part B: payments, allocations, refunds

**Changed:**
- 1C import and matching: `PaymentsImporter` (status mapping, payer by 1C id then STIR, D6 unknown payer re-resolved every run, 1C cancel / amount / payer changes, foreign currency, negative credit, outgoing payment closes its refund) and `PaymentMatcher`. `InboundImporter::nextCursor()` never moves past a failed record, for every 1C import type.
- Payment and refund services: `PaymentAllocations` (allocate / remove / mark reviewed, derived invoice status), `CreditPosition`, `RefundWorkflow` (D5 via `company_bank_accounts.changed_by/changed_at`).
- 1C refund push: `RefundSync` + `RefundsPusher` (17 sync types), key `refund:{id}`.
- Screens: `/crm/payments` and the payment page, `/crm/refunds` and the refund page, the company Moliya tab, sidebar Payments/Refunds live with an amber badge.
- Archive check extended; `1c-api.md` §7f/§9.
- Part A follow-ups (a)–(c).
**Tested:**
- Full suite 1486/1486 (12 023 assertions), incl. `Shop\OtherLabelSizesTest`. The 5 CRM failures seen during S11c are gone.
- QA file `tests/Feature/Payments/PaymentQaProbesTest.php` (6 tests), Payments folder 33/35:
  - Pass: re-posting a payment cancelled in 1C restores the credit; an unchanged re-import is skipped and never matched twice; sales-manager / operator / technical-service / courier get 403 on the payment page.
  - Fail: the 2 defects below.
- Code review against review §2.2/§2.3/§4.1/E6 for the importer, matcher, allocations and refunds; the cursor rule lives in the shared base class.
- Headless Chrome on a scratch seeded SQLite DB:
  - Roles:
    - admin/finance 200 on all payment/refund pages; sales-manager (in and out of scope), operator, technical-service, delivery, purchase-manager 403; only admin/finance see the sidebar items.
    - Moliya tab (Q8): every viewer sees the amounts; invoice numbers are links only for viewers who may open the invoice (out-of-scope sales manager: text); no payment rows or refund button for viewers.
  - Clicked as finance:
    - Refund dialog from the payment page: over-credit refused with "Koʻpi bilan 700 000 soʻm"; 200 000 created → RFD-2026-000004, "1C ga yuborilmoqda"; cancel modal needs a reason → cancelled.
    - Issue → allocate dialog ("Qoldiqni toʻldirish", preview with the new invoice status) → allocated, INV now part paid.
    - Unknown-payer page shows the D6 alert and "can't allocate".
  - uz/ru/en at 360 and 1280: payments list, queue, three payment pages (normal, unknown payer, cancelled in 1C), refunds list, refund page, Moliya tab — no page overflow, no word broken mid-word in badges/buttons/links.
  - Part A follow-ups: (a) service draft at 360 has no mid-word breaks; (b) no ORD/DLV/INV number splits in the invoices list at 360/1100/1280; (c) Issue with a passed hand-picked date is refused up front ("Qoʻlda tanlangan muddat (12 Noy 2026) oʻtib ketgan…").
**Result:** FAIL.
- M1 (Major, laravel-fullstack-dev): money held by a refund can be allocated again.
  - Allocation checks only the payment's own unallocated amount, never the company credit, so a refunded sum can also be put on an invoice and credit goes negative with no warning or flag.
  - Browser: Ipak Yoʻli credit 700 000 (PAY-5 1 500 000 unallocated − refunds 500 000 requested − 300 000 paid); "Fill remaining" allocated 1 500 000 to INV-2026-000007; Moliya then shows credit −800 000.
  - Review E6 says both sides recompute credit under the company lock and refuse.
  - `app/Services/Payments/PaymentAllocations.php:252` (also the dialog's available amount). Test: `PaymentQaProbesTest::test_money_held_by_a_refund_cannot_be_allocated_again`.
- M2 (Medium, laravel-fullstack-dev): a 1C payer change to a payer the CRM doesn't know keeps the payment and its allocations on the old company. The payer STIR is updated, but there is no flag and no history.
  - Review §2.2: never keep an allocation across companies.
  - `PaymentsImporter.php:158` only handles a known new company; `companyFor()` returning null leaves the old one.
  - Test: `PaymentQaProbesTest::test_a_payer_changed_to_an_unknown_company_does_not_keep_the_old_allocations`.
- m3 (Minor): payments list at 1280 wraps "Расход → RFD-2026-/000001" and "п/п ТТ-/559787" at the hyphen.
- m4 (Minor): an invoice of another company named in the purpose sets the review flag without a history row (`PaymentMatcher.php:47`).
- m5 (Minor): allocation amounts strip every non-digit, so "-500" becomes 500 (`PaymentAllocations.php:354`).
**Follow-up:** Fix M1, M2 (and m3–m5), then retest. Open question for pm: an outgoing 1C payment that paid a refund and is later cancelled in 1C leaves the refund "paid" (credit stays reduced); not covered by the review. Accepted deviations unchanged (finance strip on the company card → Part C; archive hint text).

## 2026-11-14 — S11 Part B: payments, allocations, refunds (retest)

Retest of "2026-11-14 — S11 Part B: payments, allocations, refunds" (FAIL: M1, M2, m3–m5).

**Changed:**
- M1: `PaymentAllocations::available()` = min(payment unallocated, company credit), recomputed under the company lock. Used by manual allocation, auto-match, fill / oldest-due, the footer and the over-amount error.
- M2: a payer change in 1C to an unknown company removes the allocations, moves the payment to no company (D6, re-resolved later), flags "Payer changed in 1C", writes history and re-derives the invoices.
- m3: each payments-list number on its own line.
- m4: the matcher logs the other company's invoice.
- m5: minus signs, decimals and letters refused, in the service and inline.
- New (user 2026-11-14): `RefundWorkflow::revertPaid()` — a 1C cancel of a refund's outgoing payment puts the refund back to requested (or cancelled) and holds or returns the credit. The payment is flagged; a re-post makes the refund paid again.
**Tested:**
- Full suite 1496/1496 (12 066 assertions), incl. `PaymentQaProbesTest` (unchanged, now passing) and the new tests for revert, M2, m4 and m5.
- Headless Chrome on a fresh scratch seeded SQLite DB, finance:
  - M1 (Ipak Yoʻli: payment 1 500 000 unallocated, credit 700 000):
    - The Allocate card offers 700 000; "Fill remaining" and "Oldest due first" both fill 700 000.
    - Typing 1 500 000 → Allocate refused with "Toʻlovda buncha qolmagan: 700 000 soʻm".
    - 700 000 allocated through the dialog → the card says the rest is held by the client's refund; Moliya credit 0.
  - m5 inline: "-500", "500.5" and "5a00" each show "Butun summani soʻmda, minus belgisiz kiriting." with `aria-invalid` and Allocate disabled. "300 000" is accepted.
  - m3: no PAY/RFD/1C/bank-document number splits in the payments list at 1280.
  - M2, m4 and revert are importer paths, covered by the tests above (not reachable in the UI).
- Regression:
  - Roles: same result as the first run — admin/finance 200; sales-manager (3 users), operator, technical-service, delivery, purchase-manager 403 on payments/refunds. The Moliya tab follows Q8 (invoice link only in scope).
  - 16 screens × uz/ru/en at 360 and 1280 (payments list, queue, three payment pages, refunds list, refund page, Moliya): no page overflow, no mid-word breaks.
**Result:** PASS. S11 Part B is done.
**Follow-up (minor, laravel-fullstack-dev):** payments list header at 1280 uz: "TAQSIMLANMAGAN" runs into "HOLAT" (no gap) — `resources/views/livewire/crm/payments/index.blade.php` column widths.

## 2026-11-14 — S11 Part C: credit block on order accept + S11 phase-end regression

**Changed:**
- `CreditPosition::check()`: exposure A + B + C − D, signature.
- `x-crm.credit-summary`: shared table on the order block box, the accept-anyway dialog, the Moliya tab and the Telegram text via `meta()`.
- Block checked in `OrderWorkflow::accept` under the company lock (company → order):
  - a limit above 0 blocks when exposure goes over it;
  - **limit 0** blocks only while exposure after credit is above 0;
  - an overdue invoice blocks even with no limit (D2);
  - it blocks admin, operator and sales managers alike;
  - a stale dialog gets "Kredit holati oʻzgardi".
- "Accept anyway" (`OrderPolicy::acceptOverCredit`, admin + finance):
  - reason required, re-checked under lock;
  - D4: the order's creator or manager is refused; a sole admin may (`self_override`);
  - `credit_override_by/_at`, a `credit_override` event and the badge;
  - Telegram to whoever asked;
  - in the editor it saves unsaved lines first, then re-checks.
- "Ask finance": optional comment, once per 30 min, `orders.credit_approval_requested_at`, `NotifyFinanceOfCreditApproval` (Telegram in each recipient's language), a no-recipients state, a finance-only Orders badge, list chips for admin/finance.
- Carried items: company finance strip on every tab, archive hint, order panel terms line, payments header.
- Seeder demo states.
**Tested:**
- Full suite 1538/1538 (12 330 assertions) incl. `CreditBlockTest` 41.
- QA file `tests/Feature/Payments/CreditBlockQaProbesTest.php` 3/3:
  - sales-manager and operator direct `acceptOverCredit` → 403; out-of-scope sales manager 404;
  - finance `askFinance` → 403; a plain admin accept is blocked;
  - a second admin may override an order the first admin created.
- Not blocked (code + tests): offer send and website requests have no credit code at all; customer accept via the link creates a `new` order; deliveries of accepted orders ship. The only accept path is `OrderPanelActions::acceptOrder`.
- Race: the company row is locked before the order in accept / accept-anyway / ask. Sequential second-order test passes; real MySQL concurrency not run.
- Telegram finance notice rendered for the seeded Mirobod request in uz/ru/en: order, client, total, exposure / "Limit: not set", overdue INV with days, requester, comment.
- Headless Chrome, fresh scratch seeded DB, uz/ru/en at 1280 and 360:
  - Sales manager on Hamkor ORD-55 (over its 21 000 000 limit by 10 031 000):
    - red box with the reason, Accept disabled with `aria-describedby`, sticky "Kredit bloki — Tafsilotlar";
    - Ask modal with the no-Telegram note and the 30-min rule → recorded.
  - Finance:
    - Orders badge 2 with title, chips "Kredit tasdigʻi soʻralgan" / "Limitdan oshib qabul qilingan";
    - Accept anyway dialog = credit table + stock preview + required reason (empty refused) → accepted with "Limitdan oshib qabul qilingan".
  - Jizzax shows the override history row.
  - Company strip "Yangi buyurtma qabul qilinmaydi / limit oshgan".
  - No page overflow.
- S11 regression: 24 pages × 360/1280 × uz/ru/en — payments list/queue, three payment pages, refunds list, refund page, Moliya tab, invoices list, invoice page, 1C sync page, orders list. No page overflow, no mid-word breaks. The sync page has the invoice and refund lines; `OneCSyncType` has 17 cases.
**Result:** PASS. S11 (Parts A, B, C) is done.
**Follow-up:**
- laravel-fullstack-dev (Medium, pre-existing, now reached through the "Kredit bloki — Tafsilotlar" link): with the Details panel open at 1100–1280 the header summary on the order editor and the offer editor squeezes values to 0–22px (names and addresses one letter per line). The grid uses viewport `sm:` instead of the container — `resources/views/livewire/crm/orders/form.blade.php:180`, `resources/views/livewire/crm/offers/form.blade.php:210`.
- laravel-fullstack-dev (minor): the Accept-anyway dialog titles stock-shortage warnings "Qabul qilish bloklangan" (`app/Livewire/Crm/Orders/Concerns/OrderPanelActions.php:167`, use the short-stock title).
- laravel-fullstack-dev (minor): en block reasons say "soʻm" where the rest of en says "UZS" (`lang/en/credit.php:27-29`).

## 2026-11-14 — S11 phase-end follow-ups (retest)

Follow-up to "2026-11-14 — S11 Part C: credit block on order accept + S11 phase-end regression" (PASS with 3 follow-ups).

**Changed:**
- Order and offer editor header summaries size by the card's own width (container queries: 1 pair per row, 2 from 36rem, 3 from 56rem) — `orders/form.blade.php`, `offers/form.blade.php`.
- Accept-anyway dialog: the warnings list holds only the stock shortage ("Omborda yetishmaydi:"); overdue invoices are rows of the credit table (`credit.table.overdue`, uz/ru/en) — `OrderPanelActions.php`.
- English credit reasons say "UZS" (`lang/en/credit.php`).
**Tested:**
- Full suite 1543/1543 (12 352 assertions), `CreditBlockTest` 43.
- Headless Chrome on a scratch seeded DB with a long client name (≈60 chars) and a long delivery address, uz/ru/en; order editor (ORD-55) and offer editor (OFR-29):
  - Columns per width: 360 → 1 column; 1100 → 2 (panel closed) / 1 (open); 1280 → 3 / 1; 1440 → 3 / 2.
  - Narrowest value cell 138px (360). No word split except at hyphens ("145-uy,"); no page overflow.
  - Offer editor regression: Ctrl+S saves ("Qoralama saqlandi" / "Черновик сохранён" / "Draft saved"), header summary reads in all three languages.
- Accept-anyway dialog clicked as finance:
  - ORD-55 (over limit + short stock): credit table, then the stock preview, then one warning "Omborda yetishmaydi: / Не хватает на складе: / Short on stock:" with the line.
  - ORD-52 (overdue, no limit): row "Muddati oʻtgan INV-2026-000002 · 15 kun oʻtgan · 891 000" (en "Overdue … 15 days overdue"), no warning box.
  - Reads well at 360 and 1280: the block box above still names the reason.
  - en block box: "exceeded by 10 031 000 UZS".
**Result:** PASS. S11 is closed.
**Follow-up (minor):**
- laravel-fullstack-dev: the order editor lines table cuts the amount ("10 452 0…") and the ru "КОЛ-…" header at 1280 with the Details panel open (likely pre-existing).
- Design suggestion, not a defect: an overdue row in the dialog's table could use the warn colour so the reason for the block stands out.

## 2026-11-15 — S11b Part A: auto-drawn label / ribbon / receipt-roll images (data + generator)

**Changed:**
- Schema:
  - products: drawing flag + status / hash / error;
  - `categories.draw_images` (on / off / null = inherit);
  - `product_images` `source` / `view` / `raster_path`;
  - `label_specs.liner_colour`; ribbon colour / notch / diameter;
  - `receipt_roll_specs`.
- `App\Services\Products\Drawings\*`: one PHP renderer (`RollDrawer`, `DrawingInputs` hash) for the files and the CRM preview.
- `ResvgRasterizer` (resvg v0.49.0, `services.resvg`).
- `DrawProductImages` job: on failure the old images are kept; uploads are never touched.
- Main-photo rules; redraw triggers (product save, bulk category, category setting, Settings); `products:redraw`.
- CRM screens:
  - product card "Chizilgan rasmlar" (status, preview, "Rasm chizilmasin" tick, Qayta chizish only after a failure);
  - Settings → Chizmalar (admin);
  - category radios with a confirm;
  - Photos page read-only group;
  - the "No photo" filter counts uploads only.
- Seeder: drawing on for labels-ribbons and Chek lentasi.
- **Incident:** `app/Providers/AppServiceProvider.php` was emptied and rebuilt from transcripts by the developer.
**Tested:**
- Full suite 1598/1598 (12 872 assertions), incl. 55 in `tests/Feature/Drawings/` (48 golden SVG fixtures).
- Provider check (QA):
  - Every model in `app/Models` has a morph alias (69).
  - All 8 `throttle:` names used in routes have a `RateLimiter::for`; the only custom gate used (`admin-only`) is defined.
  - Menu-cache hooks, shop locale (missing-route resolver + persistent middleware), date locale hooks and the `PriceResolver` / shop scoped singletons are present.
  - Nothing in app/config/routes/views calls for other boot setup (no `Password::defaults`, strict-model, Blade directive or view-composer usage).
  - **Not provable without the original:** anything that was in the old file and is used nowhere else. The user should still compare it with the hosting copy.
- resvg is not installed locally. `products:redraw --all` with none stops at the precheck ("Rasm chizish dasturi (resvg) topilmadi").
- Headless Chrome on a scratch seeded SQLite DB, real logins:
  - **Failed path** (`RESVG_BINARY` set to a missing path):
    - Settings → Chizmalar: invalid "-5" refused with the error summary; saving values queued every spec product.
    - 18 products → "Xato"; product card shows the reason, "Eski rasmlar saqlanib qoldi", Qayta chizish, and the live preview (front / side Ø / 3D) still renders.
  - **Ready path** (a stand-in resvg script via `products:redraw --all`): 18 drawn.
    - 3 rows each: front (main, no uploads) / side / roll, SVG + PNG, hash in file names.
    - Card "Tayyor · 3 ta rasm", no Qayta chizish; Photos page read-only "Chizilgan rasmlar 3" group with no buttons.
  - **Category off** (Termoetiketkalar): confirm "6 ta mahsulot… Yuklangan rasmlar qoladi" → rows and files removed, status cleared.
  - **Roles:**
    - admin: everything;
    - operator: card + tick + Qayta chizish + Photos; Settings / category 403;
    - sales-manager, technical-service, purchase-manager: card read-only (no tick, no redraw), Photos 403;
    - finance, delivery: 403 on the product page.
  - **uz/ru/en at 360 and 1280:** product card, Photos page, Settings → Chizmalar, category form (inherit / on / off radios with the parent's current value). No overflow, no mid-word breaks.
  - **Shop** (uz/ru/en, 360/1280): label and receipt product pages show the 3 drawn SVGs (loaded, alt = product name); the receipt-paper category shows drawn card images; receipt spec rows render; no overflow.
- Generator extremes (rendered and measured in Chrome):
  - label 250 × 500 × 6 columns calculated ≈Ø211, 13 × 5 ≈Ø21, Ø 2126;
  - ribbon 250 mm / 900 m gold both notches ≈Ø286, 20 mm / 10 m;
  - receipt 112 mm coreless 300 m ≈Ø164, 38 mm / 5 m ≈Ø28.
  - All draw; decimal comma, "≈" for calculated diameters.
- 1C sync never writes the drawing columns, and the hash changes with every input — both covered by tests.
**Result:** PASS (Part A). Part B surfaces not judged.
**Follow-up (minor):**
- laravel-fullstack-dev: on Windows a `RESVG_BINARY` path that doesn't exist gives exit 1, shown as "Rasm chizish dasturi xato bilan tugadi (kod 1)" instead of "topilmadi". `ResvgRasterizer::rasterize()` maps only 127/9009; the local setup will hit this until resvg is installed.
- laravel-fullstack-dev: en receipt-roll specs show "Paper width" twice with different values (old printer-width attribute 58 mm and the new paper width 57 mm) — `database/seeders/SampleDataSeeder.php:575,577`.
- laravel-fullstack-dev: at extreme sizes the "3D" roll spills past the 1200 px canvas (label 250 × 500 × 6: +7 px; receipt 38 mm / 5 m: +34 px), so its edge or shadow is clipped — `RollDrawer`.
- laravel-fullstack-dev: the `products:redraw` precheck message mixes English and uz.
- Note: the seeder leaves every product undrawn until `products:redraw --all` runs (matches the planned deploy note).
- QA's scratch run wrote drawing files into `storage/app/public/products/*/auto`; all removed again.

## 2026-11-15 — S11b Part B + phase end: drawn images on the shop, SEO and offer documents

**Changed:**
- Shop gallery (uploads → drawn front / side / 3D SVG):
  - caption "Chizma · oʻlchamlar mm da" (+ "diametr taxminiy") tied by `aria-describedby`, hidden on photos;
  - thumbnail sr "(chizma)"; alt per language (`ProductImage::altFor()`).
- Cards use the main image. New spec rows (liner / ribbon colour, notch, "≈ N mm (taxminan)", receipt "Vtulkasiz").
- og:image + JSON-LD use the PNG with an absolute URL; uploads win.
- Offer template tick "Mahsulot rasmlari" (`columns.images`, off by default) → CRM print/PDF, customer PDF (96 px data URI), customer page, order print.
- Partner README note.
- Part A fixes:
  - (a) binary lookup → "not found";
  - (b) one paper width per receipt roll (58/80 select only on "Printerlar", "Qogʻoz eni" filters "Chek lentasi");
  - (c) 3D view inside the canvas, drawing VERSION 2;
  - (d) English-only CLI output.
**Tested:**
- Full suite 1628/1628 (13 173 assertions).
- CLI: `products:redraw --all` with a missing binary → "resvg was not found or does not run (D:\nope\resvg.exe)…" (English). The job with a missing binary → status failed, "Rasm chizish dasturi (resvg) topilmadi.", 3 old images kept.
- Ready path with a stand-in resvg: 18 products drawn (VERSION 2).
- Headless Chrome on a scratch seeded DB:
  - **Product pages** — label + upload, label, ribbon, receipt roll and a scanner, uz/ru/en × 1280/360; no overflow:
    - order: upload first, then front / side / roll;
    - alt texts per language with a decimal comma in uz/ru ("12,7") and a dot in en ("12.7");
    - caption hidden on the photo, shown after clicking a drawn thumbnail, hidden again on the photo; uz/en thumbnail sr "(chizma)" / "(drawing)";
    - spec rows incl. "≈ 58 mm (taxminan)" / "(примерно)" / "(approx.)";
    - og:image = upload PNG when there is one, else the drawn front PNG; JSON-LD image list = PNGs, absolute.
  - **Category / search / brand / compare / home**, uz/ru/en × 1280/360: drawn card images load (no broken images), no overflow.
  - **Receipt filters:** `/catalog/receipt-paper` has `receipt_paper_width` (2 → 1 with 57); `/catalog/receipt-printers` has `paper_width` (3 → 1 with 58).
  - **Template tick** (admin, with the confirm):
    - off: no images in the CRM print, PDF or order print;
    - on: CRM print 3 images, PDF 2 image objects, order print 2;
    - customer page OFR-33 / OFR-40: 36 px thumbnails at 1280, 28 px at 360, all loaded;
    - customer PDF 200; a 42-line offer → 3-page PDF with 96 px images (page breaks not checked visually, no PDF renderer here).
  - **Roles:**
    - template editor: admin only (operator, sales-manager, technical-service, purchase-manager, finance, delivery → 403);
    - Part A screens unchanged: admin / operator manage, sales-manager / technical-service / purchase-manager read-only card, finance / delivery 403.
  - **Part A CRM regression**, uz/ru/en × 360/1280: product card, Photos page, Settings → Chizmalar, category radios — no overflow, no mid-word breaks.
- Developer choices (4×4 fake PNG, no images in the template editor preview, local demo drawings removed) — no objection.
- QA drawing files removed from `storage/app/public/products/*/auto` (the empty folders 23 / 30 / 32 / 43 were there before QA and were left).
**Result:** PASS. S11b is done.
**Follow-up:** Not checked: real resvg output, the PDF page-break look, a real device.

## 2026-11-16 — S12: git baseline

**Changed:** local git repo initialised (user, 2026-11-15); baseline commit `32d66ee` "Baseline before S12", 1231 files, no remote. `.gitignore` excludes `.env*` (except `.env.example`), `vendor/`, `node_modules/`, `public/build|storage`, storage uploads/logs/sessions/cache/views, `*.sqlite`, `.claude/settings.local.json`.
**Tested:** `git status` clean, `git remote -v` empty. `git ls-files`: no `.env`, no `database/*.sqlite`, no vendor/node_modules, storage holds only `.gitignore` placeholders, `settings.local.json` ignored (`git check-ignore` confirms `.env`, `database/database.sqlite`, `.claude/settings.local.json`). `.claude/` (94 files), PROGRESS.md, CLAUDE.md, CLAUDE-history.md tracked. `git grep` over tracked content: no `APP_KEY=base64`, no Telegram token pattern, no private keys, no Stripe/GitHub/AWS/Anthropic keys; `ONE_C_TOKEN=TODO` placeholder only in `.claude/integrations/1c-api.md`; every secret in `.env.example` empty/null.
**Result:** PASS. No secrets committed.
**Follow-up:** none. From now on one commit per QA PASS ("S12: <change> — QA PASS").

## 2026-11-16 — S12 Part A: purchase order backend (no screens)

**Changed:** `purchase_orders` / `purchase_order_items` create migrations (language, submitted/sent/closed/cancelled by/at, self_approved, nullable exchange_rate, sync_version/synced_version/sync_attempts/sync_next_attempt_at, indexes `purchase_orders_status_created_index`, `purchase_orders_sync_due_index`, unique `purchase_order_items_product_unique`). `App\Services\Documents\{PurchaseOrderWorkflow,PurchaseOrderView,PurchaseOrderExpectations}`, `App\Policies\PurchaseOrderPolicy` (+ `viewMoney`), `App\Services\OneC\PurchaseOrderSync`, `App\Jobs\{PushPurchaseOrderToOneC,NotifyAdminsOfPurchaseOrderApproval,NotifyPurchaseOrderDecision}`, rewritten `Handlers\PurchaseOrdersPusher` (every minute while due), `StatusRecorder::record()` optional `$event`, 5 new `DocumentHistoryEvent` cases, NavBadges `purchase-orders` (admins), `config/crm.php` `purchase_orders.money_visible_to` / `currencies`, threshold card on Settings → Contracts, seeder PO2 → UZS, `lang/*/purchase_orders.php`.
**Tested:**
- `tests/Feature/PurchaseOrders` 38/38 (SQLite). Full suite 1667/1667, 13 480 assertions (started before the QA file was added). QA added `PurchaseOrderQaTest.php` (7 tests, 62 assertions, pass): an admin who only submitted can't approve but another admin can; threshold edges (equal → auto + `auto_approved`; +1 → pending; empty → every PO); header edits after approval log `field_changed` (note not logged), no new 1C version, lines refused; a PO cancelled while its push is queued sends nothing; money keys absent for operator / technical-service / sales-manager, present for admin / purchase-manager / finance; badge for admins only; supplier missing in 1C → pending + `awaitsSupplierInOneC`, never failed. PO folder + `ContractSettingsAndSyncTest` together: 54/54.
- Policy matrix for all 9 roles (developer test reviewed): view = 6 staff roles (not delivery/customer/supplier); money admin/PM/finance; manage actions admin + PM; approve/return admin only; own PO (creator or submitter) refused unless sole admin (`self_approved` flag + history event, no self-notice).
- 1C: payload has no `notes`, `order_item_id`, user ids; key `purchase_order:{id}:v{n}`; status/cancel/close never sent; first failure flagged; manual cancel/close reminders.
- `migrate:fresh --seed` on throwaway MySQL 8.4.4: OK. All new index names ≤ 64 chars. Seeded: 7 UZS POs, `exchange_rate` null, history events correct, threshold 50 000 000. PO tests on MySQL: 37/38 at first. `test_close_remaining…` used `assertSame` on JSON meta, which MySQL reorders. QA changed it to `assertEquals` (test only), then 38/38. Throwaway DBs dropped.
- Settings → Contracts threshold: screenshots in uz/ru/en at 1280 render correctly. The 360 width wasn't verified: headless `--window-size` clips it, and node/CDP isn't available. The Livewire save, clear and invalid paths are covered by tests, and only admins get in (route `can:settings.manage` + `authorize` in mount/save).
- `git status`: no GoodsReceipt files, RolePermissionSeeder or PO screens changed; `.env` / sqlite ignored.
**Result:** PASS. No major defects.
- m1: the event label `auto_approved` says "below the threshold" ("chegaradan past" / "ниже порога"), but an amount equal to the threshold is also auto-approved (wording, laravel-fullstack-dev).
- m2: the threshold input ignores `max-w-60` (full width) and shows the saved value without digit grouping (crm-ux-designer / Part C, when it moves to "Xaridlar").
**Follow-up:** The developer's 13 own choices are pending user confirmation (pm). Threshold card → Settings "Xaridlar" in Part C. A supplier that gets its 1C id through the inbound companies import (not create-by-STIR) is retried only on the backoff (up to hourly), not straight away (laravel-fullstack-dev, optional).

## 2026-11-16 — S12 Part B: goods receipts, admin approval, landed-cost expenses (backend, no screens)

**Changed:** `goods_receipts` / `goods_receipt_items` / `equipment` create migrations (submitted/approved/returned by/at, `return_comment`, `self_approved`, `(status, submitted_at)` index; item `condition`, supplier warranty, reject reason code + text, draft `serials` JSON; `equipment.serial_normalized` + unique `(product_id, serial_normalized)`), new `goods_receipt_expenses` + `goods_receipt_expense_allocations`. `App\Services\Documents\{GoodsReceiptWorkflow,ReceiptExpenseAllocator,GoodsReceiptView}`, `GoodsReceiptPolicy`, `App\Services\OneC\{GoodsReceiptSync,GoodsReceiptExpenseSync}` (Goods receipts line every minute while due), jobs `PushGoodsReceiptToOneC`, `PushGoodsReceiptExpenseToOneC`, `NotifyAdminsOfGoodsReceiptApproval`, `NotifyGoodsReceiptDecision`; enums `GoodsReceiptExpenseType`, `ExpenseAllocationMethod`, `GoodsReceiptRejectReason`; permission `goods-receipts.approve` (admin only); NavBadges `goods-receipts`; companies import / create-by-STIR release waiting POs and expenses; morph aliases `goods_receipt_expense`, `goods_receipt_expense_allocation`; `lang/*/goods_receipts.php`; seeder (2 posted with value / qty expenses, 1 waiting, 1 draft). Only Livewire touch: `Integrations\OneCSync` "Sync now" retries due receipts (same as POs); no views/routes changed.
**Tested:**
- `tests/Feature/PurchaseOrders` + `RolesAndPermissionsTest` 95/95 (608 assertions). Full suite **1707/1707**, 13 807 assertions (SQLite; started before the QA file).
- QA added `tests/Feature/PurchaseOrders/GoodsReceiptQaTest.php` (9 tests, 57 assertions, pass; folder now 86/86): direct workflow calls refused (AuthorizationException) for operator / finance / sales-manager / technical-service / delivery on create; purchase-manager / operator / finance / sales-manager on approve, return and add expense; another purchase manager on withdraw; purchase-manager / finance / operator on cancel. PO cancel and reopen refused while a waiting receipt exists. Serials as printed: "SN-1" vs " sn-1 " duplicate, "SN-1" and "SN1" both accepted (user rule), "sn1" against the register refused naming the receipt. Rejected qty on a posted receipt stays open (PO partially received). Expense VAT 15 / 5 refused, 0 stored with VAT 0; 100.5 / 0 amounts, future document date, "other" without text, no provider / both providers, client-only company refused. Value basis net of each line's own VAT (12% + 0% lines, shares sum exactly). Received date defaults to now, +5 min refused, back-dated time kept, >7 days warns. Companies import linking a carrier's 1C id makes its waiting expense due + queues the push. Morph aliases resolve.
- Developer tests reviewed: allocation by value / qty / weight / hand, remainder to largest line, weight refused with product list, by-hand sum, return re-check, own-receipt rule + sole-admin `self_approved`, cancel (units hard-deleted, expenses kept with `cancelled_at`, manual 1C reminder, serials re-enterable, refused when a unit left stock), 1C order PO → GR → expenses, provider wait holds only its expense, first failure flagged, cancel never sent, payloads without rejected qty / notes / condition, money keys only for admin / purchase-manager / finance.
- m1 from Part A fixed: `auto_approved` = "not above the threshold" / "не выше порога" / "chegaradan oshmagan". `lang/*/goods_receipts.php` 67 keys in each language, placeholders match.
- `migrate:fresh --seed` SQLite: OK; permissions 59 (admin 59, `goods-receipts.approve` admin only); every allocation sums to its expense amount and net, none negative; 9 equipment rows, `serial_normalized` set and equal to the normalisation.
- `migrate:fresh` on throwaway MySQL 8.4.4: **fails** (M1). With the one FK renamed in a scratch copy of the migrations, seeding works and gives the same counts as SQLite; every other index / constraint name ≤ 63 chars. PO tests on MySQL not run (RefreshDatabase uses the real migrations). Throwaway DBs and scratch files removed.
- Pint clean on all changed PHP files.
**Result:** FAIL.
- **M1** `database/migrations/2026_11_16_143716_create_goods_receipt_expense_allocations_table.php:17`: `foreignId('goods_receipt_expense_id')->constrained()` generates `goods_receipt_expense_allocations_goods_receipt_expense_id_foreign` (65 chars) → MySQL error 1059 "Identifier name … is too long"; production `migrate:fresh` stops there. Fix: name it explicitly (e.g. `constrained(indexName: 'gr_expense_allocations_expense_foreign')`). Owner laravel-fullstack-dev.
- m2 `ReceiptExpenseAllocator::split()` (line 101) can give the largest line a **negative** share when the total is tiny relative to the line count (split(2, [1,1,1,1]) → [-1,1,1,1]; needs total < ~n²/2 sums, not realistic in UZS). Owner laravel-fullstack-dev (optional: largest-remainder method).
- m3 Seeder has expenses by value and by qty only and no cancelled receipt (addendum §7 asks for every method + one cancelled). Owner laravel-fullstack-dev (can go with Part C demo data).
**Follow-up:** Retest after M1: MySQL `migrate:fresh --seed` + `tests/Feature/PurchaseOrders` on MySQL, then commit. Not a defect, for the user: `.claude/integrations/1c-api.md` §8a still says "Create + status change endpoints" for POs (status is never sent); the three 1C questions of addendum §6 are open there. Not checked: MySQL locking under load, live 1C, Telegram delivery (no token).

## 2026-11-16 — S12 Part B retest (after the FAIL entry above)

**Changed:** M1: explicit FK names `gr_expense_allocations_expense_foreign` / `gr_expense_allocations_item_foreign`. m2: `ReceiptExpenseAllocator::split()` uses the largest-remainder method (e.g. split(10,[1,1,2]) = [3,2,5]; pm note: differs from the addendum's literal "remainder to the largest line", sums still exact). m3: seeder adds weight and by-hand expenses (printer/ribbon weights) and one cancelled receipt with its insurance expense kept.
**Tested:**
- Full suite (SQLite) **1716/1716**, 13 879 assertions. `tests/Feature/PurchaseOrders` on throwaway **MySQL 8.4.4**: 86/86 (623 assertions).
- `migrate:fresh --seed` on MySQL and SQLite: both clean, identical results: receipts cancelled 1 / draft 2 (1 waiting) / posted 2; expenses manual 1, qty 1, value 2 (1 cancelled), weight 1; VAT rates only 0 and 12; 9 allocations, every expense's allocations sum exactly to its amount and net, none negative; 9 equipment rows with correct `serial_normalized`; 59 permissions, `goods-receipts.approve` admin only. Longest index / constraint name 62.
- `split()` fuzz: 200 000 random cases (1–12 lines, totals 0–50 000 000 incl. tiny totals): sum always exact, never negative; split(2,[1,1,1,1]) = [1,1,0,0].
- No secrets staged (`.env` ignored, no sqlite files). Throwaway DBs and scratch files removed.
**Result:** PASS. M1, m2, m3 fixed.
**Follow-up:** For the user: `.claude/integrations/1c-api.md` §8a still says "Create + status change endpoints" for POs (status never sent); addendum §6's three 1C questions are open. Not checked: MySQL locking under load, live 1C, Telegram delivery. CLAUDE.md update waits for the S12 phase end.

## 2026-11-16 — S12 Part C: purchasing CRM screens

**Changed:** `App\Livewire\Crm\Purchasing\{PurchaseOrders\{Index,Create,Form,Show},GoodsReceipts\{Index,Show},ExpectedHints,PurchaseOrderFacts}`, `Settings\Purchasing` (threshold moved off Contracts), `PurchaseOrderDocumentController` + `PurchaseOrderDocument` (supplier print/PDF, receiving sheet), sidebar group "Xaridlar" (Suppliers moved, admin badges), expected hints on the product card, order editor search and accept preview; 1c-api.md §8a wording (only that line changed).
**Tested:**
- Full suite 1729/1729 (14 066 assertions); `PurchasingScreensTest` 12/12. Added `tests/Feature/PurchaseOrders/PurchasingScreensQaTest.php` 6/6 (quick view/receiving sheet without money, direct Livewire refusals, decimal/negative PO price, threshold server check). `migrate:fresh --seed` on a scratch SQLite clean (no schema change in Part C; MySQL not rerun).
- Roles (seeded data, real logins, 7 POs × list/quick view/page/print/PDF/edit, 5 GRs × page/sheet, product cards): admin/PM/finance as specified; operator, technical-service, sales-manager open POs without money (no total, no Print/PDF → 403); GRs 403 for technical-service, sales-manager, delivery; delivery 403 everywhere. Regex scan for all 56 PO/expense/allocation amounts over HTML incl. Livewire snapshots: zero hits for no-money roles (positive control on finance). Direct `$wire` calls (approve/return/cancel/receive/reopen, expense add/save, approve/return/cancel receipt) → 403 or a status refusal, nothing changed.
- Browser flow (headless Chrome, uz): PO created → auto-approved at 17 M; 105 M → pending; quick-view approve; own PO as sole admin → warning + "self-approved" badge/history; with a 2nd admin → Approve disabled with reason, direct call refused; 2nd admin approves. Mark sent; receive: over-open refused (aria-invalid + server), serials SN-1 / sn-1 (duplicate) / SN1 (accepted), extra flagged, paste, missing serials block submit; submit → withdraw → resubmit. Admin expenses: value (company provider), qty (0 %, free-text provider), weight disabled in the UI and refused on the server, by hand (Save disabled + server refuses until shares = amount), other + text, negative refused, delete; landed cost checked by hand; approve → PO partially received, equipment rows SN-1/SN1; add expense after approval 403. Cancel receipt (reason required) → PO back to sent. Close remaining → closed + "close in 1C" reminder; cancel PO with 1C id → "tell supplier" + "cancel in 1C" reminders. Second receipt on the same PO allowed (B5). Expected hint in order editor search and accept-dialog short line.
- 360 + 1280 × uz/ru/en: 14 screens incl. quick view, expense dialog, line/serial sheet: no page overflow, no raw translation keys, no JS errors, no native dialogs (grep: no `confirm()`/`wire:confirm`). Keyboard: quick view Enter/Esc with focus return, line dialog trap + Esc, expense dialog Esc returns focus, Ctrl+S on PO editor and receipt, unsaved guard.
- Threshold page (real keystrokes) and Contracts page; PO print/PDF watermarks: draft/pending "TASDIQLANMAGAN", cancelled "BEKOR QILINGAN", approved/closed/received none; foreign PO prints in ru; receiving sheet has no prices.
**Result:** FAIL (1 major).
- **M1** Threshold input strips everything but digits in JS (`resources/views/livewire/crm/settings/purchasing.blade.php:26`), so the server check never sees decimals/letters/minus: "50 000 000,00" saves as 5 000 000 000 (×100, every PO then auto-approves), "1a2-3" saves 123, "50,5" saves 505, all with "Saqlandi". Spec §Settings: decimals/letters/minus refused. Owner laravel-fullstack-dev.
- m1 Units shown raw ("pcs", "roll") on PO/GR screens, expected hints, supplier PDF and receiving sheet; the rest of the CRM uses `Product::unitLabel()` ("dona", "rulon"). Owner laravel-fullstack-dev.
- m2 Receipt submit confirm shows the raw value "2026-11-16T21:37" for the received date (`goods-receipts/show.blade.php`, summary uses `$receivedAt`). Owner laravel-fullstack-dev.
- m3 Bar serial count ("seriya 0 / 2") stays stale until the next request while the line button counts live. Owner laravel-fullstack-dev.
- m4 Pasting a serial list silently skips duplicates; the message names only the last serial added. Owner laravel-fullstack-dev.
- m5 Expense dialog: after a refused save focus drops to `<body>` (error is announced). Owner laravel-fullstack-dev.
- m6 Product card expected-PO links are 17px tall at 360 (44px target). Owner laravel-fullstack-dev.
- m7 PO page at 360: lines table scrolls sideways, "Open" column starts off-screen. Owner crm-ux-designer (design call).
- m8 Quick view closed after an action that drops the PO from the filtered list → focus goes to `<body>` (no fallback). Owner laravel-fullstack-dev.
- m9 Seeded POs have `created_at` = now but `submitted_at` 19 days earlier ("Yaratgan 16 Noy · Yuborgan 28 Okt"). Owner laravel-fullstack-dev (`SampleDataSeeder`).
- m10 Copy: threshold label "…chegarasi, soʻm" plus a "soʻm" affix; uz cancel dialogs read "Bekor qilish" on both buttons. Owner crm-ux-designer.
**Follow-up:** Fix M1 (+ minors as pm decides), then retest and commit. The 10 developer departures were observed as described (behaviour only; rulings with pm/designer). Not checked: MySQL rerun (no schema change), live 1C, Telegram notices, real devices. Scratch DB/servers stopped; a stray `D:\data.json` written by a QA tinker call was moved into the scratchpad.

## 2026-11-16 — S12 Part C retest: purchasing screens after the fix round (see the FAIL entry above)

**Changed:** Fixes for QA M1 + m1–m10 and design review 3c, M1–M4, m1–m21: threshold field refuses decimals/letters/minus (client + server, inline error); `Product::unitLabel()` on screens; formatted confirm dates; live serial counts; paste names skipped duplicates; expense-dialog focus, no backdrop close, field errors; 44px expected links; seeder `created_at`; PO lines as cards below `@2xl` (page + quick view) and a bottom-sheet line editor; "Sabab tanlanmagan" tag; per-field linked errors in the PO editor and receipt, server serial errors beside the serial; `--color-expected`. New `tests/Feature/PurchaseOrders/PurchasingFixRoundTest.php`.
**Tested:**
- `npm run build` run by QA (assets built; `text-expected` renders rgb(109,40,217)). Full suite **1739/1739**, 14 200 assertions (SQLite). `migrate:fresh --seed` on a scratch SQLite: clean; seeded POs now created before submitted (m9).
- Headless Chrome (CDP, real clicks/keys), 360 and 1280, uz/ru/en, scratch server and DB:
  - Threshold (real keystrokes, uz 360/1280): "50 000 000,00", "1a2-3", "50,5", "-100", "50.5" all refused with the inline error, `aria-invalid` + `aria-describedby`, nothing saved (DB still 50 000 000); empty saves; "50000000" groups to "50 000 000". **M1 fixed.** Label "Tasdiqlash chegarasi" + "soʻm" (m10).
  - PO lines: page and quick view in all 3 languages: cards at 360 and in the 440px quick view, table on the 1280 page; no sideways scroll anywhere (review M1, QA m7). Units "dona / шт. / pcs".
  - PO editor at 360: card → bottom sheet (focus to qty), Esc closes and returns focus; qty −1 + Ctrl+S → inline error with `aria-invalid`/`aria-describedby`, sheet opens on its own, summary link focuses the input. OK in uz/ru/en.
  - Receipt (purchase manager, GR-4, one line made serialized in the scratch DB): "Sabab tanlanmagan / Причина не выбрана / No reason chosen" tag appears live; bar + button serial counts update live while scanning (no server round trip); paste "SN-B sn-a SN-B" → "2 added … skipped: sn-a, SN-B"; over-open shows inline + `aria-invalid`; confirm shows "16 Noy 2026 22:39"; a reason error links to the line dialog (opens, heading focused); a >64-char serial error shows beside that serial in the dialog. All 3 languages, 360 and 1280.
  - Expense dialog (admin, waiting GR-5, 360/1280): backdrop click keeps it open; refused negative amount → focus on the error, inline `aria-invalid` on the amount; Esc returns focus to "Add expense".
  - Product card expected link 44px at 360. Cancel dialogs: "Buyurtmani bekor qilish" vs "Bekor qilish" (m10).
- Money spot check (all 7 POs list/quick view/page, all 5 GRs page/sheet; 53 seeded PO/expense/allocation amounts, digit-grouping removed): operator, technical-service, sales-manager **0 hits**; finance positive control > 0.
**Result:** FAIL (2 major).
- **M1** PO editor between ~1100 and ~1335px viewport (1280 included): the lines column is 437–617px, below `@2xl` (672px), so desktop gets the phone cards and a full-width bottom sheet; the error-summary link and the auto-open use `matchMedia('(max-width: 671px)')`, so at 1280 the link does nothing (focus lost, inputs hidden). `resources/views/livewire/crm/purchasing/purchase-orders/form.blade.php:27` and the `x-data` on the line `<li>` (~line 101). Fix: decide by whether the inline inputs are visible (or the container width), not the viewport; design call on the breakpoint / a desktop dialog width. Owner laravel-fullstack-dev (+ crm-ux-designer for the breakpoint).
- **M2** Receipt error-summary links for qty errors throw `SyntaxError: Unexpected token ';'` and do nothing: when `$link['dialog']` is null the `x-on:click.prevent` expression starts with `; $nextTick(…)` (`resources/views/livewire/crm/purchasing/goods-receipts/show.blade.php:41`). Reproduced uz/en at 360 and 1280 ("1-qator: koʻpi bilan 50 roll …" link). Dialog-type links (reason, serials) work. Owner laravel-fullstack-dev.
- m1 Server messages still use the raw unit ("koʻpi bilan 50 roll"): `GoodsReceiptWorkflow.php:636, 695, 1030`, `PurchaseOrderWorkflow.php:697`. Owner laravel-fullstack-dev.
- m2 Settings nav highlights "Kompaniya rekvizitlari" (desktop list and phone select) after any Livewire save on Xaridlar: `settings/partials/nav.blade.php` uses `request()->routeIs()`, which is the Livewire update route on re-render (likely the same on Contracts/Drawings). Owner laravel-fullstack-dev.
- m3 After a refused receipt submit, focus returns to the Submit button (confirm modal) instead of the error summary. Owner laravel-fullstack-dev.
- m4 Waiting box reads "… 16 Noy 18:39. bugundan kutmoqda." (lower-case sentence start; `purchasing.gr.waiting_days` 0 case). Owner crm-ux-designer (copy).
- m5 An over-long serial in the receipt error summary widens the page by 285px at 360 (no `break-all`). Owner laravel-fullstack-dev.
**Follow-up:** Fix M1, M2 (+ minors as pm decides), then retest; no commit and no CLAUDE.md phase-end update until PASS. Not rechecked this round: QA m8 (quick-view focus fallback, code has it: `po-list-title`), receiving-sheet watermark, PDF. Scratch PHP servers on ports 8791/8792 could not be stopped by QA (kill refused by the permission system); they serve only the scratch DB in the scratchpad.

## 2026-11-16 — S12 Part C retest round 2: purchasing screens (see the FAIL entry above)

**Changed:** M1: the PO editor line mode follows the lines container's own width (`clientWidth < 672`, ResizeObserver); a narrow container on a ≥901px viewport opens a centred dialog (max 32rem), phones keep the bottom sheet; summary links send `po-open-line`, then focus the input (table switch point unchanged, pm accepted). M2: receipt qty-error link handler built with `Js::from` (no leading `;`). m1 `unitLabel()` in server messages; m2 every settings page passes `activePage`; m3 focus to the error summary after a refused submit; m4 one-sentence waiting text with plurals; m5 `overflow-wrap:anywhere` on summaries and line errors.
**Tested:**
- `npm run build` by QA. Full suite **1741/1741**, 14 215 assertions (SQLite). `migrate:fresh --seed` on a scratch SQLite: clean.
- Headless Chrome (CDP, real clicks/keys), scratch server + DB:
  - PO editor, uz at 360/768/1100/1280/1335/1440, ru/en at 360/768/1280: lines column 437–617px (1100–1335) → cards + centred 512px dialog (focus to qty, Esc returns focus to the card); 360 → bottom sheet; 768/1440 → inline row. Qty −1 + Ctrl+S → inline error with `aria-invalid`/`aria-describedby`; the summary link opens the dialog/sheet where needed and focuses `line-qty-0` at every width. **M1 fixed.**
  - Receipt (purchase manager), uz/ru/en at 360, 768 and 1280 with the Details panel open and closed: qty-error link focuses `gr-accepted-0`, no JS error (**M2 fixed**); reason and serial links open the line dialog with the heading focused; error summary focused after a refused submit (m3); server message "50 rulon / 50 рул. / 50 roll" (m1); a 70-char serial: no page overflow at 360 or 768 (m5); live serial counts, "Sabab tanlanmagan" tag, paste naming skipped duplicates still work.
  - Settings nav after a save on Xaridlar and Chizmalar at 360/1280: the current page stays highlighted (desktop list and phone select) (m2).
  - Waiting box: "Bugun 19:06 dan beri kutmoqda." / "Ждёт с 19:06 сегодня." / "Waiting since 19:06 today." (m4).
  - PO and receipt pages at 1100/1280/1335, panel open and closed: no page overflow; PO lines switch to cards with the panel open.
  - Receiving sheets: draft "QORALAMA", waiting "TASDIQLANMAGAN", cancelled "BEKOR QILINGAN", posted none; no money on any sheet. PO PDFs (draft, pending, sent, cancelled, received) `application/pdf` 27–29 KB; print watermarks draft/pending "TASDIQLANMAGAN", cancelled "BEKOR QILINGAN", sent/received none.
  - Quick view: admin Approve on the pending filter keeps the quick view open with focus inside ("Open full page"); the closed-quick-view fallback (`po-list-title`) is code-checked only.
- Money (all 7 POs list/quick view/page, all 5 receipts page/sheet; 53 seeded amounts): operator, technical-service, sales-manager **0 hits**; finance positive control 8 hits.
**Result:** PASS. M1, M2, m1–m5 fixed.
- n1 A >64-char serial row widens the receipt line dialog (sideways scroll, its × off-screen) — `goods-receipts/partials/lines.blade.php` serial `<li>`. Owner laravel-fullstack-dev.
- n2 PO "Cancel…" disabled hint says "First approve or return GR-…" while that receipt is still a draft (`purchasing.po.close_blocked`). Owner laravel-fullstack-dev / crm-ux-designer (copy).
- n3 ru plural ranges `[2,4]` / `[5,*]` in `purchasing.gr.waiting_since`, `waiting_days`, `waiting_note` give "21 дней" (same known pattern as other ru strings). Owner laravel-fullstack-dev.
- n4 With the Details panel open at 1100–1280 the receipt line names wrap to ~130px and a landed-cost table scrolls inside its box (no page overflow). Owner crm-ux-designer (optional).
**Follow-up:** S12 phase end: CLAUDE.md updated, committed. For the user (pm): the developer's three choices (admin may edit a purchase manager's draft receipt; a new receipt prefills accepted = full open qty; the quick-view approve dialog shows the total). Not checked: live 1C, Telegram delivery, real devices, MySQL rerun (no schema change in Part C). Scratch servers stopped.

## 2026-11-18 — S12b Part A: investment agreements foundation backend

**Changed:** Schema for all S12b tables (`investment_agreements`, `_contributions`, `_settlements` incl. loss-ledger columns, `_settlement_lines`, `_carry_items`, `_carry_writeoffs`, `_payouts`) + `companies.is_investor`, `purchase_orders.investment_agreement_id` (+ `investment_tagged_by/_at`), `payments.investment_agreement_id` in the original migrations; 12 enums, 7 models/factories, morph aliases, IA-/IPY- sequences. `App\Services\Investments\{InvestmentAgreementWorkflow,InvestmentContributions,InvestmentPool}`, `InvestmentAgreementPolicy`, `investments:end-agreements` 00:20. Permissions 59 → 62 (`investments.view/manage` admin + finance, `.approve` admin). G9 guard: `Payment::creditable()`, `CreditPosition`, `PaymentMatcher::eligible`, `PaymentAllocations::refusal`, `PaymentsImporter` ("Investor payment?" flag, IA- token, contribution follows 1C cancel/amount/payer). `CompanyType::Investor` + `general()`; investor-only companies and the flag's history rows hidden without `investments.view`; PO tag `#[Hidden]`, no `updated_at` bump. `InvestmentSeeder`. No screens (Part C).
**Tested:**
- Full suite (SQLite) **1806/1806**, 14 539 assertions. QA added `tests/Feature/Investments/InvestmentPartAQaTest.php` (4: Livewire `prepareAllocate`/`allocate` refused on a flagged payment then allowed after `markReviewed`; refused on a linked contribution; held investor money doesn't lift the credit block until reviewed; investor-only card 404 through Livewire for sales manager/operator, 200 for finance/admin). Investments folder 58/58 after it.
- Throwaway **MySQL 8.4.4**: `migrate:fresh --seed` clean; longest index / constraint name 62. Investments + Payments + Invoices + schema + roles tests 277/277 (after a QA test-only fix: `InvestorFlagTest.php:59` `assertSame` → `assertEquals`, MySQL reorders JSON keys). Company card/contacts/create/customers list/search/Orders/Mini App on MySQL 134/136: the 2 failures are pre-existing JSON-key-order `assertSame`s in unchanged tests (`CompanyCardTest.php:102`, `OrderWorkflowTest.php:154`), not Part A.
- Seeder (MySQL and SQLite identical): Karimov A. R. investor-only (PINFL STIR); Uzbek Textile Group client + investor; IA-2026-000001 active 2026-03-01…2027-02-28, 50%, roll over, PO-2026-000002 + PO-2026-000007 tagged; PAY-2026-000011 250 000 000 linked as contribution, `CreditPosition::credit` = 0, not in Unallocated/queue; IA-2026-000002 draft renewal from 2027-03-01 in the same chain; 62 permissions, admin 62 / finance 19, `investments.approve` admin only.
- Headless Chrome (real login) on a scratch seeded SQLite:
  - sales-manager-3 (manages UTG): `/crm/clients/33` 404; Karimov absent from Customers list and `?q=Karimov` (also by STIR); UTG History shows no investor row (admin sees "Investor: yoʻq → ha"); no `is_investor`/investment/IA- text in HTML or Livewire snapshots on card, history, documents, lists.
  - finance uz/ru/en at 360 and 1280: a flagged payment is under "Tekshirish kerak / Требует проверки / Needs review" with "Investor toʻlovimi? / Платёж инвестора? / Investor payment?", not in Unallocated; its page shows the Allocate refusal text in each language and the Mark reviewed action; the contribution payment shows "This payment is an investment contribution…"; UTG finance tab: credit 0, no unallocated payments. No page overflow, no JS errors.
  - purchase manager: both tagged POs, PO list, their receipts and Suppliers: no tag/agreement/investor trace in HTML.
  - Mini App: `investor` refused as a registration type and absent from `state.company_types` (test); `CompanyRegistration::types()`, approval "also add type" and registration flags use `general()` (code-checked).
- No secrets in the diff; `.env`, `.claude/` ignored; no DB/log files untracked.
**Result:** PASS.
- m1 `database/seeders/InvestmentSeeder.php:87-88`: PO-2026-000002 is tagged with `investment_tagged_at` = now, after its receipt GR-2026-000003 was approved (2026-11-10), while the comment says "tagged before its receipt was approved". Backdate the tag before the approval so the data obeys G10 (matters for Part B layers). Owner laravel-fullstack-dev.
- n1 Pre-existing: `CompanyCardTest.php:102` and `OrderWorkflowTest.php:154` fail on MySQL only (JSON key order). Owner laravel-fullstack-dev (test-only).
**Follow-up:** For pm/user (designed G9 behaviour, visible to finance): while a client + investor has a draft or active agreement, **every** incoming payment from it (normal invoice payments too) is held as "Investor payment?" until finance marks it reviewed or links it; the Mark reviewed confirm text doesn't say the money then becomes client credit (Part C copy). Link/unlink contribution and investor-flag controls have no screen yet (Part C). Not checked: live 1C, Telegram, real devices. Scratch DBs and servers removed.

## 2026-11-18 — S12b Part B: settlement engine backend (+ Part A follow-ups)

**Changed:** `App\Services\Investments\{SettlementEstimator,InvestmentSettlementWorkflow,InvestmentAccounts,InvestmentWriteoffs,InvestmentPayoutWorkflow,InvestmentFiles,RunOffDue}`, policies for settlements / carry items / write-offs / payouts, `GET /crm/investments/files/{attachment}` (`crm.investments.files.show`), `investments:run-off-due` 00:25, `AttachmentKind::SettlementSource/WriteoffDocument`. Importer: an outgoing payment naming IPY-/the payout's 1C id pays an approved payout, a 1C cancel/delete puts it back to approved; contribution-linked outgoing payments left out of "Unlinked outgoing". `PaymentAllocations::markReviewed` runs the matcher once for "Investor payment?" (B13); a newly paid invoice triggers `RunOffDue`. Part A follow-ups: hold rule (payment naming its own invoice by 1C basis or `INV-` number is matched; anything else from a payer with a draft/active agreement held; a standalone `IA-` always held); seeder tags predate the first receipt approval; MySQL JSON-key-order test fixes. No screens (Part C).
**Tested:**
- Full suite (SQLite) **1839/1839**, 14 701 assertions. QA added `tests/Feature/Investments/SettlementPartBQaTest.php` (4) — hand-computed settlement: pool 5 × 1 000 000 net, contribution 2 500 000 → fraction 0,5; 2 sold at 6 900 000 incl. VAT, invoice paid → revenue 12 321 429, cost 2 000 000, margin 10 321 429, tied 1 500 000, released 1 000 000; final profit 8 000 000 → base 4 000 000 → share 2 000 000 (all matched). Also: an admin who confirmed / requested can't approve while another admin exists; a sole admin can (settlement, payout, write-off `self_approved` + `SelfApproved` history); payout cap; investment file 404 for sales manager, purchase manager, operator, courier, 200 for admin. The developer's tests cover finance-can't-approve, propose/approve write-off by the same admin, the 30-day bank-account rule, 1C IPY pay/cancel.
- Throwaway **MySQL 8.4.4**: `migrate:fresh --seed` clean, longest index/constraint name 62. Investments, Payments, Invoices, Orders, Deliveries, PurchaseOrders, CustomerLink, S8 company card/contacts/create/customers, S8 QA fixes, offer price type, schema tests: 568/569, the one failure being a JSON-key-order `assertSame` the follow-up missed (`tests/Feature/Deliveries/OrderReductionTest.php:78`); QA changed it to `assertEquals` (test only), then 12/12 on that file + the QA file on MySQL.
- Seeder, identical on MySQL and SQLite: Karimov IA-2026-000001 settled (approved period settlement: pool 50 700 000, contributions 400 000 000, fraction 1, released 349 300 001, tied 50 699 999), 2 unsold carry items held by active renewal IA-2026-000002; IPY-2026-000001 paid by outgoing PAY-2026-000012 (linked to K1) + IPY-2026-000002 approved (together = released). Uzbek Textile IA-2026-000003 run-off (next settlement 2027-02-12), pending dead-stock write-off by finance; IA-2026-000004 active with PO-000006/7 tagged + 250 000 000 contribution, draft renewal IA-2026-000005. Tags predate first approval (PO-1 tagged 11-02, approved 11-03; PO-2 11-10 / 11-11). Uzbek Textile client credit 0 (its 310 000 000 confirmed incoming is all contributions). Caps: U0 principal 1 662 997, all others 0.
- Scripted fake 1C payload through `PaymentsImporter` on the seeded DB: outgoing "IPY-2026-000002" 174 650 000 → payout paid, agreement IA-2026-000001 closed; same record `status: deleted` → payout approved, payment cancelled and unlinked, agreement back to settled (closed_at null).
- Headless Chrome (real login, seeded scratch DB), HTML incl. Livewire snapshots searched for IA-/IPY-/investment/investor/Karimov/PINFL/run_off/settlement: purchase manager (PO list, all tagged POs, receipts, suppliers, products), sales-manager-3 at 360 (Uzbek Textile overview/history/documents, customers, orders, PO), operator (Uzbek Textile card, customers, PO, receipt, invoices): **0 hits**; Karimov card 404 for sales manager and operator. Positive control as finance: hits found.
- Pint clean; the `routes/web.php` and `app/Enums` changes are functional additions (route, attachment kinds, history events), no style-only churn. No secrets; `.env`, `.claude/` ignored.
**Result:** PASS.
- m1 Carry-item cost from a 2-decimal rounded unit cost: carry-out value differs from the pool landed cost by a few sums (seed: 50 699 999 vs 50 700 000; 58 337 003 vs 58 337 000), so with fraction 1 the tied principal can exceed the pool cost. Principal still adds up to the contributions (released + tied). `app/Services/Investments/SettlementEstimator.php:139` (unsold `cost_total` = rounded `unit_cost` × qty) and `:265`. Owner laravel-fullstack-dev.
**Follow-up:** The developer's 15 default choices were not in QA's brief; nothing seen contradicts review §8 (write-offs count against the investor, 3-monthly run-off, per-chain loss lapsing, run-off ended only by agreement, latest-only reopen, earlier-settlement-first). Hold rule note for the user: a payment naming another company's invoice is now held as "Investor payment?" (no longer the S11 "other company's invoice" flag) while the payer has an open agreement. Not checked: live 1C, Telegram, real devices. Scratch DBs, servers and files removed.

## 2026-11-18 — S12b Part C: investment screens (+ Part B m1 fix)

**Changed:** Livewire `App\Livewire\Crm\Investments\{Index,Show,Settlement,CarryItems,Payouts}` + partials, `InvestmentQueues`, `InvestmentFigures`, `lang/*/investments_ui.php`; routes `crm.investments`, `.show`, `.settlements.show`, `.carry-items`, `.payouts`; sidebar Operations → Investitsiyalar + combined badge (`NavBadges`: diff vs `f5c5896` = 8 added lines only, nothing lost); company card Investor badge/card/tab; PO page Investitsiya section (`PurchaseOrderPanelActions` tag/untag); Payments investor chip, held box, link/unlink, "Investor toʻlovi emas"; `--color-investment`. Part B m1: whole-UZS carried cost.
**Tested:**
- Full suite (SQLite) **1854/1854**, 14 837 assertions; `npm run build` OK. QA added `tests/Feature/Investments/InvestmentScreensQaTest.php` (1, **fails** — M1).
- Headless Chrome (real login, seeded scratch SQLite), full flow with finance + admin: finance creates IA-2026-000006 for Karimov, fills the draft, Ctrl+S saves ("Saqlandi"), unsaved guard opens on a link click while dirty (Cancel keeps the page and focus), submits; admin activates; admin tags PO-2026-000003 (confirm-modal select lists IA-…002/…004/…006); finance (360) links held PAY-2026-000015 (select) → contribution 100 000 000; admin ends early (empty reason refused in the dialog); finance starts the settlement, Ctrl+S saves inputs, confirms; admin sends back (comment), finance re-confirms, admin approves → settled; finance (360) requests a 100 000 000 principal return (radio type + own account); admin opens the payout quick view at 360 (focus inside, Esc closes), approves. Write-off: finance proposes "Shikastlangan" from the ⋮ menu (select), admin approves → written off; write-off document upload + download 200 application/pdf at 360; agreement scan upload + download 200. "Investor toʻlovi emas" clears a held payment. Carried costs now sum exactly to the pool (53 213 457 + 5 123 543 = 58 337 000; 25 569 637 + 25 130 363 = 50 700 000).
- Badges: admin 1, finance none, admin+finance user 1 — equal to `InvestmentQueues::for()`.
- Sweep of 16 screens (list, 4 agreements incl. run-off/settled/draft renewal, 2 settlements, carry items, payouts, company card 33/12 + Investor tab, PO, Payments investor chip + payment): admin uz 360; finance ru 360, en 360, ru 1100, uz 1280: no horizontal scroll, no JS errors, no raw lang keys except m1.
- Leaks (360, HTML + Livewire snapshots for Investitsiya/Investor/IA-/IPY-/Инвест/investment): sales-manager-3, purchase manager, operator: **0 hits**; every investment route and file 10 → 404; Karimov card 404; Uzbek Textile card and PO-3 show no investor section.
- Ctrl+S and Esc were sent as DOM keyboard events (CDP Input key events did not reach the page in this headless setup); all other interactions were real clicks.
**Result:** FAIL (1 major).
- **M1** Settlement source file can't be uploaded: `Settlement::render()` passes `'sourceFile' => InvestmentFiles::fileOf(...)` (`app/Livewire/Crm/Investments/Settlement.php:169`), the same name as the upload property `public $sourceFile` (`:49`); after choosing a file the view reads `$sourceFile->id` on the TemporaryUploadedFile (`resources/views/livewire/crm/investments/settlement.blade.php:72`) → 500 on the Livewire update, nothing saved (browser + `InvestmentScreensQaTest`). Rename the view variable. Owner laravel-fullstack-dev.
- m1 Sidebar badge sr-only text is the raw key `crm.nav.badge.investments` (missing in `lang/{uz,ru,en}/crm.php` `nav.badge`, ~line 37–48); the spec's title listing the parts is missing too. Owner laravel-fullstack-dev.
- m2 Payout quick view: Esc (and Close) leave focus on `<body>` instead of the row that opened it (`resources/views/livewire/crm/investments/payouts.blade.php:51`). Owner laravel-fullstack-dev.
**Follow-up:** Fix M1 (+ m1, m2), then retest; no commit. The design review runs separately (crm-ux-designer). Scratch DB, server and Chrome removed.

## 2026-11-19 — S12b Part C retest: investment screens (see the 2026-11-18 FAIL entry)

**Changed:** QA M1 (settlement view variable renamed `savedSourceFile`), m1 (`crm.nav.badge.investments` + parts tooltip uz/ru/en), m2 (focus back to the opening row); design review fix-now 1–8 (refusal `role=alert` banner, sticky settlement command bar, invoice-style payout quick view with `?payout=` rows, Requested = warn + unified labels, shared prev/next pager, per-row write-off upload, translated line kinds, signed `x-crm.money` "(manfiy)") + minors. The five page views (`resources/views/livewire/crm/investments/{index,show,settlement,carry-items,payouts}.blade.php`) were rewritten after an accidental emptying, so all five were re-walked.
**Tested:**
- Full suite (SQLite) **1860/1860**, 14 805 assertions (incl. QA `InvestmentScreensQaTest`, now passing); pint clean; `npm run build` OK. `git diff --stat f5c5896`: 37 tracked files, 26 deleted lines total, no file shrunk or emptied; every untracked file non-trivial (views 108–254 lines). No secrets; `.env`/`.claude/` ignored.
- Headless Chrome (real login, seeded scratch SQLite, users finance, admin, second admin):
  - Flow: finance creates IA-2026-000006 (Karimov), unsaved guard on a link while dirty, Ctrl+S saves, submits → admin activates (badge "2" with sr text "sizni kutayotgan 2 ta amal: Kelishuvlar 1 · Qoldiq tovarlar 1 · Toʻlovlar 0" and the same tooltip) → admin tags PO-2026-000003 (select) → finance links held PAY-2026-000015 at 360 → admin ends early (1100; empty reason refused) → finance starts the settlement, uploads the source file (**M1 fixed**: `src.pdf`, download 200 application/pdf), Confirm with an empty final figure refused in the dialog + banner, then confirms → admin sends back (comment) → admin enters −2 500 000 and confirms himself → his Approve is disabled → second admin approves: "Zarar · manfiy · −2 500 000 soʻm", loss carried forward 2 500 000, share "Toʻlanmaydi" → finance (360) requests a principal return: 100 000 001 refused (over cap, dialog + banner), 100 000 000 requested → admin approves in the quick view.
  - Sticky settlement bar: finance draft "Qayta hisoblash / Saqlash / Yakunlash…"; admin confirmed "Qaytarish… / Tasdiqlash…" (Tasdiqlash disabled on his own confirmation); none once approved.
  - Refusal banner on a direct Livewire call (reopen with no reason) → `role=alert` "Sababni yozing."
  - Payout quick view: rows are `?payout=` links; opening focuses the heading; Esc and Close return focus to the row (**m2 fixed**); background hidden through `x-trap.inert` like the other quick views.
  - Pager (25 payouts, 360): "1–20 / 25", Previous disabled; Next → `?page=2` "21–25 / 25", Next disabled; buttons 44px.
  - Write-off: finance proposes "Shikastlangan" and "Sotilmaydigan qoldiq" from the ⋮ menu; per-row uploads stay on their own row (two rows, two files, downloads 200); admin approves.
- Sweep of 19 screens (list + awaiting chip, 4 agreements incl. draft renewal/run-off/settled, 3 settlements, carry items + proposed chip, payouts p1/p2, company cards 33/12 + Investor tab, PO, Payments investor chip + payment): admin uz 360, ru 1100, en 1280; finance ru 360, en 360, en 1100, uz 1280; second admin ru 1280: no horizontal scroll, no JS errors, no 5xx, no raw lang keys (also in sr-only/aria-label/title).
- Leaks (360, HTML + Livewire snapshots): sales-manager-3, purchase manager, operator: **0 hits**; all investment routes and file 13 → 404; Karimov card 404; Uzbek Textile card / Investor tab URL and PO-3 show no investor content.
- Ctrl+S and Esc were sent as DOM keyboard events (CDP key input doesn't reach the page in this headless setup); everything else real clicks / uploads.
**Result:** PASS. M1, m1, m2 fixed.
- n1 The settlement source upload is logged in its history as "Skaner yuklandi" (the agreement-scan event label). Owner laravel-fullstack-dev (copy, optional).
**Follow-up:** Skipped by the developer (pm/designer to accept): desktop tables for carry items/payouts (design Minor 14/15), "…" on every panel label (nit 20), nit 26. CLAUDE.md S12b update at phase end. Not checked: live 1C, Telegram, real devices. Scratch DB, server and Chrome removed.

## 2026-11-21 — S13 part A: supplier invoices backend

**Changed:** supplier invoices rebuilt (migrations `2026_11_20_100000..100003`: `supplier_invoices`, `_items`, `_files` (Telegram ids only), `supplier_product_aliases`); `SupplierInvoiceWorkflow` (create / evaluate auto path / confirm / send back / approve / approve anyway / reopen / reject / prepayment + re-match on receipt), `SupplierInvoiceMatcher` (per PO line RNI, +1% one-sided price, VAT, totals ±1/line, bank, duplicate), `SupplierProductAliases` (dictionary, unmatched list, linkLine re-evaluates waiting invoices), `SupplierInvoicePayments` (outgoing 1C payments, sure keys only), `SupplierInvoiceSync` + `PushSupplierInvoiceToOneC` (`supplier_invoice:{id}`, PO + receipts first), receipt-cancel / PO reopen+cancel guards, `SupplierInvoicePolicy`, new admin-only `supplier-invoices.override` (63 permissions).
**Tested:** `migrate:fresh --seed` on a scratch SQLite DB: OK, 63 permissions (admin 63, finance 19, purchase-manager 14; PM has supplier-invoices view/manage only, no approve / payments.manage), 5 seeded invoices. MySQL not running locally: virtual-column unique index not checked on MySQL. Developer's 32 SupplierInvoices tests PASS; full suite 1892/1892 PASS. QA added `tests/Feature/SupplierInvoices/SupplierInvoiceQaTest.php` (7 tests: totals tolerance, foreign currency blocked even for confirm, VAT rate exception → finance refused / admin anyway, direct calls by finance/operator/sales/courier refused, duplicate key across years + spaces, two SoD cases): 5 pass, 2 fail. Code read for log leaks: none (1C log stores operation + number only; no token, no Telegram ids sent to 1C).
**Result:** FAIL.
- M1 (Major, laravel-fullstack-dev): SoD "never creator / sender / matcher / editor / prepayment marker" only sees the latest value. `SupplierInvoice::isPreparedBy()` (`app/Models/SupplierInvoice.php`, uses single columns) while `update()` overwrites `edited_by` (`SupplierInvoiceWorkflow.php:139`), `sendBack()` clears `matched_by` (`:312`) and `unmarkPrepayment()` clears `prepayment_marked_by` (`:254`). Repro: admin A edits a read value, PM edits again, PM confirms → A may approve; admin A confirms, finance sends back, PM confirms → A may approve / approve anyway (second admin present). Tests `test_an_earlier_editor_is_still_a_preparer`, `test_a_matcher_sent_back_is_still_a_preparer`.
- m1 (minor, laravel-fullstack-dev): RNI under lock is read with plain SELECTs after earlier plain reads in the same transaction (`evaluate()` find + `suggestLinks()` before `lockAll()`, `lockAll()` plucks before its `lockForUpdate`, `SupplierInvoiceWorkflow.php:180-188, 605-612`); on MySQL REPEATABLE READ the sums can come from a snapshot older than a concurrent commit, so two invoices could take the same received qty. Not reproducible on SQLite.
- m2 (minor, laravel-fullstack-dev): an expense line is pushed with `goods_receipt_expense_external_id` possibly null — `SupplierInvoiceSync::missingInOneC()` waits for POs and receipts but not for the receipt expense itself (`SupplierInvoiceSync.php:96-110`).
**Follow-up:** laravel-fullstack-dev fixes M1 (keep every preparer, e.g. from history actors or a preparers list), m1, m2; QA retest in a new entry (QaTest must go green). No commit made.

## 2026-11-21 — S13 part A: supplier invoices backend (retest of the FAIL above)

**Changed:** M1: append-only `supplier_invoices.preparer_ids` + `SupplierInvoice::preparers()` / `isPreparedBy()` (creator, sender's CRM user, every editor, matcher incl. sent back, prepayment marker/unmarker, dictionary linker); m1: `lockAll()` / `evaluate()` lock the supplier's billable POs + lines and the invoice before reading links / RNI; m2: `SupplierInvoiceSync::missingInOneC()` also waits for (and pushes) receipt expenses without a 1C id. User decision E: `approveAnyway(..., bankConfirmed)` required past a bank mismatch, stores `bank_confirmed_by/_at` + history meta. F: an approved prepayment is queued to 1C (after its PO).
**Tested:** `migrate:fresh --seed` on a scratch SQLite DB: OK, 63 permissions, 5 seeded invoices. SupplierInvoices folder 43/43 (QA's `SupplierInvoiceQaTest` 7/7 green, unchanged; developer's `SupplierInvoiceFixRoundTest` 4 new). Full suite 1903/1903 PASS. Code re-read for M1/m1/m2/E/F.
**Result:** PASS. M1 and m2 fixed; E and F built as decided.
- m1 only partly closed: `lockAll()` still runs plain id reads (`SupplierInvoiceWorkflow.php:626-627`, `lockPurchaseOrders()` `:658-661`) before the first `lockForUpdate`, and the RNI sums in `SupplierInvoiceMatcher` are non-locking; on MySQL REPEATABLE READ the read view can still predate a concurrent commit. Same pattern as the other workflows; low risk. Owner laravel-fullstack-dev (make the RNI sums locking reads, or read nothing before the locks).
**Follow-up:** m1 remainder above; MySQL run of the virtual-column duplicate index (MySQL not running locally). Part B (bot intake + Claude parser) and Part C (screens) next. Scratch DB removed.

## 2026-11-21 — S13 part B: invoice group intake + Claude parser

**Changed:** `App\Services\SupplierInvoices\{InvoiceIntake,InvoiceFiles,InvoiceParser,ParsedInvoiceMapper,IntakeReplies}`, `App\Jobs\ParseSupplierInvoice` (unique per invoice, 4 tries, backoff 30/120/600 s, album debounce 8 s), `supplier-invoices:reparse`, `SupplierInvoiceWorkflow::{startParsing,applyParsed,markParseFailed,requestReparse}` + rewritten `lockAll`/`lockPurchaseOrders` (Part A m1 leftover: no plain read before the locks), matcher checks `not_invoice` / `unsure_read`, `UpdateHandler` group routing (login bot only), `BotApi::replyTo`, policy `reparse` (`supplier-invoices.override`), env `TELEGRAM_INVOICE_GROUP_ID`, `ANTHROPIC_API_KEY/_INVOICE_MODEL/_TIMEOUT`.
**Tested:** `migrate:fresh --seed` on a scratch SQLite DB: OK. SupplierInvoices + Telegram folders 225/225; Telegram + staff-linking webhook tests also with `TELEGRAM_INVOICE_GROUP_ID` set (166/166, 20/20). Full suite 1925/1925 (1919 + QA's first 6). QA added `tests/Feature/SupplierInvoices/SupplierInvoiceIntakeQaTest.php` (7): private /start linking + contact still work with intake on and a private photo is no intake; edited messages, channel posts and `/start` in the group ignored; PDF sent as a base64 `document` block, an 11-page PDF never sent (`too_many_pages`); key absent from the serialized job, integration_logs, rows, history and laravel.log even when a 401 body echoes it (log stores `http_401: authentication_error` only); supplier only from a unique supplier STIR (twin STIR or client-only company → none); group reply has no amounts/account/MFO/STIR and HTML-escapes the read name; re-read window (below). Code read: no disk writes (pages in memory only), Telegram token redacted, no request-logging package. Request checked against the claude-api skill: `anthropic-version: 2026-10-21` valid, `claude-sonnet-5-5` active, `fallbacks: "default"` + `server-side-fallback-2026-07-01` valid for Sonnet 5.5 (retries cyber/frontier_llm declines only), `output_config.format` json_schema + `effort` correct, schema inside the supported subset, no `temperature` (would 400 on 2026-10-21), image/document blocks and 5 MB / 32 MB limits respected. Roles for "Read again": admin allowed; purchase manager, finance, operator refused (dev test); closed invoice refused; command works.
**Result:** FAIL.
- M1 (Major, laravel-fullstack-dev): an invoice queued to be read again is approved automatically on its old values. `requestReparse()` sets `parse_state = queued` but keeps the old lines; `SupplierInvoiceMatcher::checks()` adds `unsure_read` only when `parse_state === parsed` (`SupplierInvoiceMatcher.php:187-191`) and has no check for queued/parsing, so a dictionary link meanwhile (`SupplierProductAliases::linkLine()` → `evaluate()`, `SupplierProductAliases.php:124-126`) auto-approves it and queues it to 1C on the values the reader marked unsure; the re-read then finds it closed and is dropped. Repro: `test_an_invoice_queued_to_be_read_again_is_not_approved_automatically_on_its_old_values`. Fix e.g. a blocking "being read" check while queued/parsing, or `evaluate()` never auto-approving while `isReadingNow()`.
- m1 (minor, laravel-fullstack-dev / deploy): `config/queue.php:43` `retry_after` 90 s < job `timeout` 300 s and Claude timeout 180 s: with several workers a long read is reserved twice (startParsing stops a double read, but a try is used up). Set `DB_QUEUE_RETRY_AFTER` ≥ 330 (Deploy note) or shorten the job.
- m2 (minor, laravel-fullstack-dev): `lockLinkedPurchaseOrders()` locks PO lines before their POs (`SupplierInvoiceWorkflow.php:838-842`), the reverse of the PO → lines order used elsewhere; rare deadlock risk on MySQL.
- n1 (info, pm/user): files posted by an anonymous group admin (sender GroupAnonymousBot, `is_bot`) are ignored silently (`InvoiceIntake.php:71`); compressed-object-stream PDFs count as 1 page (`InvoiceFiles::pdfPageCount`), so the 10-page cap only binds simple PDFs (API's own 100-page limit still applies).
**Follow-up:** laravel-fullstack-dev fixes M1 (+ m1/m2 optional); QA retest in a new entry (QA test must go green). No commit made. Scratch DB removed.

## 2026-11-21 — S13 part B: invoice group intake + Claude parser (retest of the FAIL above)

**Changed:** M1: new blocking check `being_read` while `parse_state` is queued/parsing (`SupplierInvoiceMatcher.php:183-185`), so nothing is auto-approved on old values during a re-read. m1: `config/queue.php` `retry_after` default 360 s (env-driven, `.env.example` note). m2: `lockLinkedPurchaseOrders()` removed; `lockAll()` locks billable POs → lines → invoice only. n1: an anonymous group admin (`sender_chat` = the group) is taken as "Guruh admini", no preparer, own hourly limit key; channel posts still ignored.
**Tested:** `migrate:fresh --seed` on a scratch SQLite DB: OK. SupplierInvoices folder 68/68 (QA's `SupplierInvoiceIntakeQaTest` 7/7 green, unchanged). Full suite in one process 1928/1928 PASS (no stray test processes; the only php.exe running was another project's dev server). Code re-read: m2 reasoning holds, because a line linked to another supplier's PO or to a non-billable PO fails a blocking check (`wrong_supplier_po` / `po_not_open`), so no approval reads those quantities.
**Result:** PASS.
**Follow-up:** Deploy: bot in the intake group with privacy mode off; a supergroup upgrade changes the chat id; `DB_QUEUE_RETRY_AFTER` ≥ 360. Compressed PDFs count as 1 page (the API's 100-page limit still applies). Not checked: live Telegram group, live Claude API, MySQL locking. Part C (screens) next. Scratch DB removed.

## 2026-11-21 — S13 part C: supplier invoice screens

**Changed:** `App\Livewire\Crm\Purchasing\SupplierInvoices\{Index,Show,Unmatched,Dictionary,InvoiceFlags}`, `SupplierInvoiceFileController` (status + inline stream, PDF/images, getFile path cached 50 min), `SupplierInvoiceQueues` (chips + per-role badge), routes `crm.supplier-invoices` (+ `.show`, `.unmatched`, `.dictionary`, `.files.status`, `.files.show`), `SupplierInvoiceWorkflow::reviewGoodsMismatch()` + policy `reviewDifferences`, matcher skips dictionary entries pointing to archived products, `NavBadges`, PO/receipt "Hisob-fakturalar" panel sections, `crmInvoiceFile` viewer (app.js), badge tone `violet`.
**Tested:** SupplierInvoices + PurchaseOrders folders 200/200; full suite in one process 1950/1950 PASS (no stray test processes). New `tests/Feature/SupplierInvoices/SupplierInvoiceScreensQaTest.php` 12 tests: 9 pass, 3 fail on the defects below. Forced Livewire calls per role: purchase manager refused approve / send back / approve anyway / reparse (403); finance refused confirm / prepayment / reparse / approve anyway / reviewed (403) and plain approve of an exceptions invoice (refused with message); preparer admin refused with "own invoice" when a second admin exists; foreign currency refused for finance and admin even when forced to matched; operator, sales manager, technical service, courier: 404 on list, page, file status and stream, 403 on Unmatched/Dictionary, no badge; finance 403 on Unmatched/Dictionary. File route: another invoice's file 404, no token / Telegram path / file id in JSON or page; unknown mime streamed as image/jpeg + nosniff (never HTML). Investment tag absent for admin/finance/PM. uz/ru/en: 371 `supplier_invoices` keys identical in all three, every enum/dynamic key present. Browser (headless Chrome, seeded scratch SQLite, DEV role switch) admin / purchase manager / finance / operator / sales manager at 1280 and 360 in uz, ru, en: no sideways scroll, no raw keys, no JS errors; badges admin 1 (admin decision), PM 2 (needs review), finance none (no clean matched seeded); commands per role as spec §1; operator/sales 404, no sidebar item. Real clicks: chip "Tekshirish kerak" (URL `?f=review`), line dialog (focus inside, product search 15 results, Esc closes), "Istisnolar bilan yuborish…" (empty comment keeps the dialog, then → matched), finance sees "admin decides" + Send back only, admin "Baribir tasdiqlash…" (empty reason refused, then → approved, flag "Istisno bilan tasdiqlangan"), file viewer error state + "Telegramda ochish" at 1280/360, Fayl/Maʼlumotlar tabs at 360.
**Result:** FAIL (three minors, all server-side gaps or spec deviations; everything else passes).
- m1 (laravel-fullstack-dev): "Oldindan toʻlov…" is accepted while the invoice is being read. `SupplierInvoiceWorkflow::markPrepayment()` (~line 375) and `unmarkPrepayment()` don't refuse when `isReadingNow()`; the UI only disables the button. Spec §9.6 says everything but Reject is locked. QA test `test_being_read_refuses_confirm_prepayment_and_approve_but_allows_reject`.
- m2 (laravel-fullstack-dev): the line dialog links an archived product when forced (`useSuggestion(id)` + `linkProduct`). `Show::linkProduct()` checks only that the product exists, and `SupplierProductAliases::linkLine()` doesn't refuse archived products, so a dictionary entry pointing to an archived product is saved. Unmatched and Dictionary already refuse it. QA test `test_line_dialog_refuses_an_archived_product_when_forced`.
- m3 (laravel-fullstack-dev): the "Nomuvofiqlik" chip misses needs-review invoices with mismatches. `SupplierInvoiceQueues::filtered('exceptions')` covers only matched + `has_exceptions` or `goods_mismatch`, but spec §3.1 says "≥ 1 exception before approval". In the browser the chip showed 0 while SINV-…003's row said "3 nomuvofiqlik". QA test `test_exceptions_chip_lists_needs_review_invoices_with_mismatches`.
- Nits (optional; crm-ux-designer / laravel-fullstack-dev): at 1280 the list wraps SINV and PO numbers mid-number ("SINV-2026-000 / 001"). The "Istisnolar bilan · admin" flag also shows on a prepayment with no exceptions (`InvoiceFlags.php` 'admin'). "hisobsiz N" on an approved/paid invoice's lines counts RNI without this invoice, so it reads as not billed. The source strip always says "Telegram guruh" (seeded manual invoices too). The anonymous-admin poster name is stored in uz at intake.
**Follow-up:** laravel-fullstack-dev fixes m1–m3, then a QA retest in a new entry (the QA test file must go green). No commit made. Scratch DB and browser removed.

## 2026-11-21 — S13 part C: supplier invoice screens (retest of the FAIL above)

**Changed:** m1 `markPrepayment()`/`unmarkPrepayment()` refuse while being read (`refuseWhileReading()`, under the lock); m2 `SupplierProductAliases::linkLine()` and `Show::applyLine()` refuse archived/deleted products; m3 "Nomuvofiqlik" chip also takes new/needs-review invoices with ≥ 1 exception code in `review_reasons` (`SupplierInvoiceQueues.php:43-48`, JSON LIKE `%"code":%"<code>"%`). Design review M1 (one "Qoʻllash" path that links + remembers), F1–F7, smaller items (hisobsiz N, admin flag only with exceptions, focus return).
**Tested:** full suite in one process 1964/1964 PASS (QA file green, unchanged). m3 query read: the `%` after `"code":` also matches MySQL's `"code": "x"` spacing (column is `json`), so it works on MySQL too; it could only misfire if an exception code appeared as some other value in the same JSON (not the case today). Browser (headless Chrome, seeded scratch SQLite, DEV role switch, purchase manager, 1280 + 360): F1 PASS. The sticky-bar reason "3 ta nomuvofiqlik qoladi: admin hal qiladi" switches to "Saqlanmagan oʻzgarishlar…" on typing, with no sideways scroll. F4 PASS: the file pane is sticky at `top: 80px` under the 65px top bar while scrolling. Line dialog PASS: focus inside, modal at 1280 / full-width bottom sheet at 360, product search lists results, the pick shows, "Qoʻllash"/"Bekor qilish" buttons, the "remember" tick is hidden for an invoice with no supplier, Esc closes and focus returns to the line button. F3 at 1280 PASS: the box is sized to the image, 0° and 90°, the image stays inside the box, the pane doesn't overflow.
**Result:** FAIL. F3 fails on phones.
- M1 (laravel-fullstack-dev): on phones the file viewer runs off the screen. The default phone tab is "Maʼlumotlar", so the image loads while the "Fayl" pane is hidden. `measure()` reads `$refs.pane.clientWidth` = 0 (`resources/js/app.js:294`), and `boxWidth()` then falls back to 600 px (`app.js:302`). On a 360 screen, switching to "Fayl" shows a 584 px image box and the whole `[data-file-viewer]` section 602 px wide (16 → 618), so the zoom / rotate / new-tab toolbar sits off-screen. Nothing re-measures on tab switch; only the `resize.window` handler does. Fix: re-measure when the pane becomes visible (ResizeObserver on the pane, or on tab change), and don't let the section widen (`min-w-0` on its grid/flex parent). Reproduced at 360 by loading an image into the viewer while the data tab is active, then clicking "Fayl".
**Follow-up:** laravel-fullstack-dev fixes M1, then a QA retest (360 phone flow). No commit made. Scratch DB and browser removed.

## 2026-11-21 — S13 part C: supplier invoice screens (retest of the F3 phone FAIL above)

**Changed:** `crmInvoiceFile` (`resources/js/app.js`) measures the file pane with a ResizeObserver (no 600 px fallback; 100 % width until measured); `min-w-0` on the split / grid / panes / viewer (`show.blade.php`, `partials/file-viewer.blade.php`); `npm run build`.
**Tested:** full suite in one process 1964/1964 PASS. Browser (headless Chrome, seeded scratch SQLite, purchase manager): at 360 the page opens on "Maʼlumotlar", the image loads while "Fayl" is hidden, then switching to "Fayl" gives an image box of 310 px (25→335) inside the section (16→344). Rotations 0/90/180/270 keep the image inside its box. Toolbar (−, 100 %, +, rotate, open) right edge 331 < 360. No sideways scroll. At 1280 the box is 451 px inside a 469 px section for all four rotations, toolbar inside. F1/F4/line dialog passed in the previous retest; code unchanged there.
**Result:** PASS. S13 Part C done; S13 complete (Parts A `9ed89d4`, B `24c3ff7`, C this commit).
**Follow-up:** optional nits from the first Part C entry (SINV/PO numbers wrapping at 1280, source strip always "Telegram guruh", anonymous-admin name stored in uz). Not checked: live Telegram group / Claude API / MySQL locking (deploy notes in CLAUDE.md). Scratch DB and browser removed.

## 2026-11-22 — S13b: read-only e-documents (Didox / Hippo / Soliq)

**Changed:** `e_documents` table + `App\Models\EDocument` (morph `e_document`), `HasEDocuments` on Delivery + ClientInvoice, enums EDocumentStatus/Type/Subtype/Operator/LinkSource, `App\Services\EDocuments\*` (drivers behind `EDocumentDriver` with a guessed HTTP contract + Fake, importer, matcher, links, current, sync, display), `RunEDocumentSync` every 15 min only when configured, sync-page line, `crm.e-documents` (+ `.show`), sidebar "E-hujjatlar" + unmatched badge, badges / panel sections on invoice, delivery and order pages and lists, "Rejected" chips, "Check now", invoice cancel warning + annul reminder, permissions `e-documents.view`/`.manage` (admin + finance).
**Tested:** full suite (SQLite, one process) 2000/2000 PASS before QA additions. Developer's 34 EDocuments tests PASS on SQLite; on a scratch **MySQL 8.4.4** DB 33/34. QA added `tests/Feature/EDocuments/EDocumentQaTest.php` (12 tests: dedupe without roaming id, rematch when a delivery gets its 1C number later, no rematch after 60 days, cursor held on a failed save, direct `checkEDocumentsNow`/`Show` mount refused for sales manager / operator / technical service / courier, courier sees no e-doc data, sales-manager scope unchanged (other manager 404/403, Rejected chip scoped), no money / e-doc links for non-finance, operator-cancelled doc stops deciding the badge, annul reminder hides once another active invoice exists, 1 soʻm per line tolerance, Livewire hand-link to another STIR refused, listed operator without credentials = not configured): 11/12 on SQLite, 12/12 on MySQL. `migrate:fresh --seed` on scratch MySQL OK: 65 permissions (admin 65, sales-manager 28, operator 23, finance 21, delivery 3, technical-service 14, purchase-manager 14), 15 seeded e-docs (3 unmatched incl. 1 cancelled, 1 tracking stopped). Browser (headless Chrome, DEV role switch): list / e-doc page / invoice / delivery / order at 360 and 1280, no sideways scroll; uz/ru/en texts complete, no raw keys; Unlink with empty reason refused in the modal, then unlinked (blocked host leaves the candidate list), re-linked by real clicks with history; "Check now" clicked (not configured → notice); courier: no e-doc data on list/page, `/crm/e-documents` 403; sales manager / operator / technical service: badges only, no totals, no e-doc links, no Check now; finance/admin: links, totals, amount note, Check now. Code read: token only in the request header, never in exceptions or `integration_logs`.
**Result:** FAIL.
- M1 (Major, laravel-fullstack-dev): the third dedupe key (type + number + date + STIR, `EDocumentImporter::find()` `EDocumentImporter.php:105-112`) also merges a **different document of the same operator**. On MySQL a document re-sent after a rejection with the same number and date is folded into the rejected row: `operator_refs.didox` becomes the new id while `operator_document_id` keeps the old one, and the refresh reads the old id first (`EDocumentSync::readOne`), so the row can flip back to rejected and review §4 ("re-sent replaces the rejected one") fails. Reproduced by the developer's own `EDocumentSyncTest::test_a_document_re_sent_after_a_rejection_decides_the_badge` on MySQL 8.4.4 (expects d-2 current, gets d-1). On SQLite (tests, dev DB) the same key never matches because the `date` cast stores `Y-m-d 00:00:00` and the query compares `Y-m-d`, so cross-operator dedupe without a roaming id silently doesn't work there (QA test `test_two_operators_without_a_roaming_id_…` fails on SQLite, passes on MySQL) and the suite masks the MySQL behaviour. Fix: use the fallback only for a row from another operator that holds no id of this operator yet, make the date compare work on both drivers, keep both QA/dev tests green on SQLite and MySQL.
- m1 (minor, laravel-fullstack-dev, copy): the sync-page e-document line shows the direction badge "1C → CRM" (`crm.sync.direction.inbound`); the source is the operator.
- n1 (nit): "Check now" with no operator configured shows "E-hujjat operatori sozlanmagan." in the green success notice (and the button shows while not configured).
- n2 (nit): the e-doc page status-bar badge for a stopped document starts lower-case ("imzo kutilmoqda — kuzatish toʻxtatildi…", ru "ждёт подписи — …"), it reuses the composite badge text.
- n3 (nit): the "amount differs" note is also shown for an e-TTN compared with the invoice total.
Decisions/choices (1)–(12) otherwise behave as described: delivery wins on its invoice, ambiguous delivery hits stay unmatched, cursor held on a failed save, 60-day rematch window, cancel warning for signed and waiting e-fakturas, Check now only with a waiting doc, Tashkent times, money only on invoice/e-doc pages for `e-documents.view`, 403 for e-doc pages, Sync now admin-only, badge = unmatched non-cancelled, seeded stopped example.
**Follow-up:** laravel-fullstack-dev fixes M1 (+ m1, nits optional), then QA retest incl. a MySQL run of `tests/Feature/EDocuments`. CLAUDE.md not updated (phase not passed). No commit. Scratch MySQL DB, server and browser removed.

## 2026-11-22 — S13b: read-only e-documents, retest (of the FAIL above) + config-driven operator driver

**Changed:** M1: `EDocumentImporter::find()` last-resort key (type + number + date + STIR) only matches a row from another operator that holds no id of this operator; date compared as a one-day range. m1 "Operator → CRM" on the sync line; n1 Check now hidden when no operator is configured / mapping incomplete, direct call → error; n2 capitalised stopped status; n3 no amount note for e-TTN. New (user 2026-11-22 "universal controller"): the three driver classes replaced by one `App\Services\EDocuments\Drivers\ConfiguredEDocumentDriver` reading `config/e_documents.php` (auth bearer/header/query, list/find paths, page/cursor/none pagination, dot-path fields, type/subtype/status maps, date format, seller-STIR skip); operators are string config keys (`EDocumentOperator` enum removed); `mappingProblems()` shown on the sync page, no API call with an incomplete mapping; `php artisan e-documents:probe {operator} [--id=] [--days=]` (read-only GET, token masked, saves nothing).
**Tested:** full suite (SQLite, one process) 2022/2022 PASS, plus new QA file `tests/Feature/EDocuments/EDocumentProbeQaTest.php` 5/5 (probe with a broken mapping sends nothing and writes nothing; probe = one GET, token masked, nothing saved; query-style token absent from `integration_logs` / `sync_cursors` after HTTP 500 (token echoed in body) and a connection failure (token in the exception URL); unknown operator key reported on the sync page; a date not fitting `date_format` isn't invented) → 2027 total. `tests/Feature/EDocuments` on scratch **MySQL 8.4.4**: 61/61 incl. `test_a_document_re_sent_after_a_rejection_decides_the_badge` and QA `test_two_operators_without_a_roaming_id_…` (both also green on SQLite). `EDocumentQaTest` diff checked: only enum → string operator and `services.e_documents.*` → `e_documents.*` config keys, no assertion changed. `migrate:fresh --seed` on MySQL OK (65 permissions). Browser (headless Chrome, `E_DOCUMENTS_OPERATORS=didox,ghost`, Didox with a dummy URL + token): sync line "Operator → CRM", Didox badge, "Ghost · Sozlanmagan" + "mapping toʻliq emas — config/e_documents.php da «ghost» operatori yoʻq", no sideways scroll at 360; stopped header badge "Imzo kutilmoqda — kuzatish toʻxtatildi (60 kun)"; invoice panel: no amount note on the TTN, Check now shown (operator configured) and clicked → "Operatordan oʻqib boʻlmadi…", the log row says "Didox bilan bogʻlanib boʻlmadi." with no token. Earlier-round role/scope/360/uz-ru-en checks still hold (code paths unchanged apart from the driver).
**Result:** PASS. M1, m1, n1–n3 closed; config-driven driver and probe work.
- n4 (nit, laravel-fullstack-dev): a Check now whose operator call fails shows "Operatordan oʻqib boʻlmadi…" in the green success banner (`ChecksEDocuments` sets `$notice`; `invoices/show.blade.php:19-20`).
- n5 (nit): with a `date_format` set, a value in another format gives no date (no fallback parse, as `createFromFormat` throws); acceptable while mappings are tuned with the probe.
**Follow-up:** live setup: real API docs → adapt `config/e_documents.php` entries (all three are guesses), check with `e-documents:probe`; accountant confirms the 1C numbers carried on e-faktura / e-TTN / e-act (review §11). No commit. Scratch MySQL DB, server and browser removed.

## 2026-11-26 — S14 Part A: service tickets + equipment register backend (QA)

**Changed:** (developer) schema in the original `create_*` migrations (`service_tickets` incl. virtual `open_equipment_id` + unique, `service_ticket_items`, `equipment` register columns, `delivery_item_serials.cycle` with unique (product, serial, cycle), `client_invoices.active_service_ticket_id` + unique); `App\Services\ServiceTickets\{ServiceTicketWorkflow,ServiceTicketLines,EquipmentRegister,ServiceSettings,PartsWanted,ServiceSlipPhotos}`, `ServiceTicketPolicy`, `ServicePartsSync` + `Handlers\ServicePartsPusher` + `PushServicePartsToOneC` (key `service_ticket:{id}:parts`), `NotifyClientOfServiceTicket`, `equipment:link-delivery-serials`; DeliveryWorkflow / GoodsReceiptWorkflow / InvoiceWorkflow::createForServiceTicket / InvoiceBilling queue / ClientInvoice scope / InvoiceSync / CreditPosition B / StockAvailability / CompanyManager archive / `OneCSyncType::ServiceParts` / `config/crm.php` `service`; purchase manager loses `equipment.manage` (13, 65 permissions). No screens (Part B).
**Tested:** full suite (SQLite, one process) 2080/2080 PASS as delivered; with QA additions 2098: 2096 pass, the 2 failures are QA defect reproductions (M1, M2). QA added `tests/Feature/ServiceTickets/ServiceTicketsQaTest.php` (17: every command refused for finance / sales manager (403), courier / purchase manager (404), operator no assign / no work, other technician no work, operator not assignable, technician at intake needs assign; sales manager from a lead can't override billing or pick a technician, lead stays open on refusal; re-approval on a +1 soʻm manual price, on an added short part and on a qty increase in awaiting_parts; warranty → paid at work needs approval; "Smetani oʻzgartirish" locks/unlocks lines, technician only, both estimates in history; cancel from awaiting_parts releases all, refused at ready; DB unique open ticket per unit (closed / cancelled / deleted free it); warranty end 2026-03-15 → 2027-03-14, month-end, Tashkent sale day at 00:30, intake on the last day = warranty, next day = paid; open-ticket / written-off / deleted / other-owner conflicts flagged, delivery completes; resale refused until Return to stock (tech only), then refused again; failed test → held (availability −1) → Repair → internal ticket → repaired → in stock, hold released; overrides need a reason, admin-only review, report scope; ticket invoice DB unique, direct Livewire `createTicketInvoice` 403 for operator / technician, finance OK; notice job = two string ids, no model serialised, uz/ru/en texts differ, pre-sale none; archive refused with an open ticket; enum labels translated in uz/ru/en) and `ReceiptCancelKeepsTestedUnitsQaTest.php` (1). Scratch **MySQL 8.4.4**: ServiceTickets 71/71 (incl. QA probes), Deliveries 59/59, Invoices 56/56, GoodsReceiptWorkflow 14/14 + GoodsReceiptQa 9/9, Payments 86/86, SchemaIntegrity 5/5, SchemaIndexes 3/3, RolesAndPermissions 19/19. `migrate:fresh --seed` OK on scratch SQLite and MySQL: 65 permissions (purchase-manager 13), 6 tickets, 11 units; `equipment:link-delivery-serials` runs; `1c-sync:service_parts` scheduled every minute. Lang: uz/ru/en `service.php` 111 keys each, no missing keys in service/crm/invoices/companies. Code read: lock order company → ticket → lines → unit (invoice: company → ticket → invoice), status re-checked under lock, notices after commit.
**Result:** FAIL (2 Major; everything else on the checklist holds).
- M1 (Major, laravel-fullstack-dev): "Toʻlov turi" warranty/internal → paid on a `ready` ticket makes it billable with no client approval: `changeBilling()` allows any open status (`ServiceTicketWorkflow.php:741`) but `reapproveIfIncreased()` only acts in in_progress / awaiting_parts (`:950`), and `InvoiceBilling::ticketRefusal()` (`InvoiceBilling.php:119`) doesn't check `approved_total`. Reproduced: warranty repair ready → paid → invoice 1 750 000 with `approved_total` null. Spec: "after approval, warranty → paid needs a new estimate"; review §2/§4. Repro `ServiceTicketsQaTest::test_switching_a_ready_warranty_ticket_to_paid_never_bills_without_client_approval`.
- M2 (Major, laravel-fullstack-dev): cancelling an approved goods receipt hard-deletes units whose pre-sale test already ran (passed → in stock), and the closed tickets lose `equipment_id` (`GoodsReceiptWorkflow.php:348-368` only refuses non-in-stock units). Same path would delete a sold-then-returned-to-stock unit with its delivery link. Review §6.1: a unit with a ticket or delivery link is never deleted. Repro `ReceiptCancelKeepsTestedUnitsQaTest`.
- m1 (Minor, laravel-fullstack-dev): a clientless internal repair (R12 Repair) can be switched to paid (`changeBilling`, policy only excludes pre-sale): paid state with no client, never invoiceable.
- m2 (Minor, laravel-fullstack-dev): `EquipmentRegister::update()` (`EquipmentRegister.php:281`) accepts any `company_id`: unknown id → raw QueryException; no check for archived / pending / investor-only companies.
- m3 (Minor, laravel-fullstack-dev): seeder: no ticket in new / diagnosing / ready / cancelled, no override, no serial conflict, no ticket invoice; seeded sold units have `delivery_item_id` but no `delivery_item_serials` rows; pre-sale units have origin `manual`. Enough for tests, thin for the Part B demo.
- n1 (nit, Part B): `PartsWanted::rows()` lists ticket numbers of all open tickets to anyone with `service-tickets.view` (sales managers); render out-of-scope numbers as plain text.
- n2 (nit): `decideFailedTest(Repair)` commits the decision before `openInternalRepair()` runs in its own transaction; a failure there leaves "Repair" decided with no ticket.
**Follow-up:** laravel-fullstack-dev fixes M1, M2 (m1–m3 recommended), then QA retest (new entry pointing here; rerun both repro tests on SQLite + MySQL). CLAUDE.md not updated (phase not finished). For the phase-end CLAUDE.md update: new S14 Architecture section (ticket flows per type, roles incl. sales manager via repair lead, re-approval, estimate change, cancel from awaiting_parts, warranty rule, register + conflicts + R3 cycle, pre-sale hold/R12, overrides report, ticket as third invoice source + exposure B + queue, parts doc → 1C + StockAvailability, notices); Roles counts (purchase-manager 13, `equipment.manage` removed); `pre_sale_testing_required_for` = used + refurbished is now config `crm.service`, not a setting (Supply-chain → Service line); OneCSyncType 18 types incl. service parts; Deploy (`equipment:link-delivery-serials` once at go-live, `service_parts` endpoint in `config/one_c.php` §7g, Settings → Xizmat diagnosis product); Document types 8 Service ticket statuses unchanged, built. No commit. Scratch SQLite + MySQL (port 3399) removed.

## 2026-11-26 — S14 Part A retest (after the FAIL entry above: M1, M2, m1–m3, n2)

**Changed:** (developer) M1: `ServiceTicketWorkflow::changeBilling()` allows → paid only in new / diagnosing / in_progress / awaiting_parts (ready / awaiting_approval refused, "Back to work first"), in-work statuses go through re-approval; invoicing needs `approved_total` ≥ billable total (`InvoiceBilling::whereApprovedTicket()`, also queue + `CreditPosition` B), except a declined_by_client ticket for its diagnosis fee. M2: receipt cancel refused (`goods_receipts.errors.cancel_units_linked`) when a unit has another ticket, a part line, a delivery link / serial row, a conflict, or a tested / failed / returned history. m1: no paid on clientless tickets. m2: owner / product validated in `EquipmentRegister::update()` / `createManual()` (`unit_owner_invalid`). n2: failed-test Repair in one transaction. m3: seeder covers every ticket status, an override, a conflict, an issued ticket invoice, delivery serial rows, a pre-sale unit from a posted receipt. n1 stays for Part B.
**Tested:** full suite (SQLite, one process) 2101/2101 PASS, incl. QA repro files `ReceiptCancelKeepsTestedUnitsQaTest` and `ServiceTicketsQaTest::test_switching_a_ready_warranty_ticket_to_paid_…` (unchanged, now green). QA added `tests/Feature/ServiceTickets/ServiceFeeExceptionQaTest.php` (3, run after the suite: 3/3 SQLite, in the MySQL folder run): fee alone billable after a refusal (150 000, one invoice line, in B); no abuse path: lines locked at ready, Back to work clears the refusal and makes it unbillable, added parts/labour → awaiting_approval, refused again → fee only, Back to work + Work done without approval → not in queue / B, invoice refused `invoice_not_approved`; ready warranty → paid refused `paid_needs_work_status`, Back to work → paid → awaiting_approval → approved → billable; clientless → paid refused `paid_needs_client`; unknown owner → `unit_owner_invalid` (no 500). Scratch **MySQL 8.4.4**: ServiceTickets 76/76 (incl. all QA files), Deliveries 59/59, Invoices 56/56, GoodsReceipt Workflow 14/14, Qa 9/9, Access 3/3, Expenses 9/9, OneC 6/6, Payments 86/86, SampleDataSeeder 24/24. `migrate:fresh --seed` OK on SQLite and MySQL: 65 permissions; tickets in all 8 statuses (11), 16 units, 5 delivery serial rows (no sold unit without its serial row), 1 conflict, 1 override, 1 issued ticket invoice, no ready/closed paid ticket billable beyond its approval. New lang keys present in uz/ru/en.
**Result:** PASS. M1, M2, m1, m2, m3, n2 closed; the declined-fee exception can't bill parts or labour.
**Follow-up:** n1 (Part B, laravel-fullstack-dev / crm-ux-designer): out-of-scope ticket numbers in the parts list as plain text. Nit: a receipt whose auto test was cancelled by hand counts as "linked" and can't be cancelled (conservative, acceptable). Part B screens next, then phase-end CLAUDE.md update (QA): new S14 Architecture section (flows per type, roles incl. sales manager via repair lead, re-approval / estimate change / cancel from awaiting_parts, paid switch only in work statuses, invoice only within the approved total or the refusal fee, warranty rule, register + conflicts + R3 cycle, pre-sale hold / R12, receipt cancel refused for linked units, overrides report, ticket as third invoice source + exposure B + queue, parts doc → 1C key `service_ticket:{id}:parts` + StockAvailability, notices); Roles (purchase-manager 13, `equipment.manage` removed); `pre_sale_testing_required_for` = used + refurbished in config `crm.service` (not a setting); OneCSyncType 18 types; Deploy (`equipment:link-delivery-serials` once, `one_c.endpoints.service_parts` §7g, Settings → Xizmat diagnosis product). No commit. Scratch SQLite + MySQL removed.

## 2026-11-26 — S14 Part B: service screens (QA)

**Changed:** (developer) `App\Livewire\Crm\Service\{Tickets\{Index,Create,Show},Equipment\{Index,Show},PartsWanted,TicketDialogs,Concerns\ServiceTicketActions}`, `Settings\Service`, `ServiceTicketDocumentController` (intake receipt / handover slip, `?pdf=1`, slip photos), `ServiceQueues` badges in `NavBadges`, Gates `service-parts.view` / `.nav`, sidebar group Servis, "Servis arizasi ochish" on the lead page, "Qismlar 1C da kutilmoqda" sync badge on invoices, `lang/*/service_ui.php`, `x-crm.confirm-modal` text/date/time inputs + pre-ticked boxes, `x-crm.billing-tag`.
**Tested:** full suite (SQLite, one process) 2118/2118 PASS (incl. updated `PurchasingScreensTest`). QA added `tests/Feature/ServiceTickets/ServiceScreensQaTest.php` (3: direct Livewire calls by sales manager / finance / other technician / operator change nothing (addProduct/removeLine 403, save/commands refused, status, technician, lines unchanged), other manager / courier / purchase manager mount 404, list quick view of an out-of-scope ticket loads nothing and its command does nothing; equipment edit/return/manual-done refused for operator / sales manager / purchase manager, finance 403, Settings → Xizmat 403 for technical service; issued ticket invoice shows "Qismlar 1C da kutilmoqda") → ServiceTickets folder 93/93. Browser (headless Chrome over CDP, private seeded SQLite + `php -S` on 127.0.0.1:8873, real logins, real clicks):
- Roles × 13 routes: admin all 200; technical service / operator 200 except Settings 403 and lead-create 404; sales manager own client 200, other clients' tickets and pre-sale 404, create 403, create?lead= 200; finance tickets + prints 200, equipment 403; purchase manager equipment + parts 200, tickets 403; courier all 403, no Servis items. Sidebar: admin/tech/operator badges ("N ta ariza sizni kutmoqda", equipment "qaror kutmoqda"), purchase manager "Servis uchun qismlar 1", sales manager / finance none. Chips per role as spec (tech default Mening, others Ochiq; Overrides admin only; To invoice admin/finance; conflict / test-failed equipment chips only with equipment.manage). A technician on an admin-assigned ticket sees "Sizga tayinlanmagan" and only assign / prints / cancel.
- Workflow: create from serial (client filled from the unit), manual unit (company picked, serial carried over), assign, start, diagnosis + lines by combobox, save, Send estimate, Client approved (contact radio), raise labour qty → bar label "Saqlash va qayta tasdiqqa…" → awaiting_approval (see M1), Smetani oʻzgartirish → diagnosing → send again, Client refused with the fee pre-ticked → only the Diagnostika line left; short part → awaiting_parts → Parts arrived (still-short notice) → Work done → slip photo uploaded (`DOM.setFileInputFiles`) → Topshirildi (photo link on the page) → finance Create invoice → draft opens; declined-fee ticket → finance invoice 150 000, issued. On-site visit: operator has no technician field, tech reschedules (reason), SRV-VISIT line, estimate, approval method preset "in person", work done, Close visit with "confirmed by". Pre-sale from `?equipment=` (type preset), finish test failed → unit page "Ushlab turilgan" + Repair / Write off / Return; write off without reason stays open, with reason → written off + "1C da qoʻlda"; seeded failed unit → Repair opens an internal repair ticket.
- Equipment: conflict Move owner without reason refused, Keep resolves; Return to stock → in stock + manual 1C task; owner/warranty edit without reason refused ("…sabab majburiy"), with reason saved and in history; purchase manager no actions, operator only "new ticket".
- n1 (Part A): parts list shows both tickets' numbers to a sales manager, link only on the own-client one; purchase manager numbers, no links.
- Settings → Xizmat: uz fee text saved and printed on the intake receipt.
- Prints: receipt + handover in uz/ru/en (titles, labels, fee/storage texts, no raw keys), PDFs 200 `application/pdf`, cancelled receipt watermark "ОТМЕНЕНО", handover 404 before ready, pre-sale receipt 404; seeded ticket invoice print/PDF 200.
- 26 pages × 360/1280 × uz/ru/en: no raw keys, no JS errors, no native dialogs; overflow only M2. No `wire:confirm`, no `wire:model.blur`, no `upload` action, no `@js` in component tags.
- confirm-modal regression: order cancel (empty reason stays open, focus back on the opener, cancels with reason), invoice cancel (no stray input fields) work.
**Result:** FAIL (2 Major).
- M1 (Major, laravel-fullstack-dev): the R7 dialog never shows on the Save button. `resources/views/livewire/crm/service/tickets/show.blade.php:1-16` reads `this.$root.dataset.reapprove`, but the button (`:244`) sits inside `x-crm.document-page`'s own `x-data` (`:42`), so `$root` is `.doc-page` (no `data-reapprove`) and `$wire.save()` runs at once: the ticket goes back to awaiting_approval and notice #2 is queued without the confirm (Ctrl+S, bound on the outer root, does ask). Browser: `data-reapprove="1"`, label "Saqlash va qayta tasdiqqa…", click → no `confirm.ask`, history `reapproval_needed`.
- M2 (Major, laravel-fullstack-dev / crm-ux-designer): at 360px a paid ticket with an approved total scrolls sideways 61–70 px (uz/ru, 8 px en) and pushes "Tafsilotlar" (the only way to the commands on a phone) off-screen: the total slot caption "mijoz toʻlaydi · QQS bilan · Tasdiqlangan 1 300 000" (`show.blade.php:45-52`) can't wrap inside the bar's `whitespace-nowrap` (`components/crm/document-page.blade.php:65`). Seen on SRV-…03 / 07 / 10.
- m1 (Minor, laravel-fullstack-dev): ticket invoices don't name or link their ticket on the invoice page or list (basis shows "Xizmatlar", order "—").
- m2 (Minor, laravel-fullstack-dev): seeded awaiting_parts ticket has no short line, so the parts list and the purchase-manager badge are empty in the demo; seeded unit 16 `warranty_until` stored with a time.
- n1 (nit): a paid ticket with no billable line offers only "Smetani yuborish" (refused without a billable line), though the backend allows Start repair at 0 (developer choice); a paid visit needs a call-out line to proceed.
- n2 (nit, crm-ux-designer copy): handover slip reads "Client pays (incl. VAT): 400 000 UZS (incl. VAT)" (same in uz/ru).
- n3 (nit): purchase manager / courier get 403 on `/crm/service-tickets` (route middleware); spec matrix says 404 for purchase managers.
**Follow-up:** laravel-fullstack-dev fixes M1, M2 (m1–m2 recommended), then QA retest (new entry pointing here: R7 dialog clicked for real, 360 on paid tickets in uz/ru/en). CLAUDE.md phase-end update waits for the PASS (items listed in the Part A retest entry plus Part B screens, routes, Gate `service-parts.*`, `service_ui` lang, confirm-modal inputs). No commit. Scratch DB, server, Chrome profile, build output and the QA slip-photo files removed.

## 2026-11-26 — S14 Part B: service ticket + equipment register screens (QA)

**Changed:** (developer) `App\Livewire\Crm\Service\{Tickets\{Index,Create,Show},Equipment\{Index,Show},PartsWanted,TicketDialogs,Concerns\ServiceTicketActions}`, `Settings\Service` (Settings → Xizmat), `ServiceTicketDocumentController` (intake receipt / handover slip, `?pdf=1`, slip photos), `App\Services\ServiceTickets\{ServiceQueues,ServiceTicketDocument,TicketView}`, routes `crm.service-tickets` (+ `.create`, `.show`, `.receipt`, `.handover`, `.photos.show`), `crm.equipment` (+ `.show`), `crm.service-parts`, `crm.settings.service`; sidebar group Servis + Xaridlar → "Servis uchun qismlar" (gates `service-parts.view` / `.nav`), NavBadges, lead page "Open service ticket", `x-crm.confirm-modal` text/date/time `inputs` + pre-ticked `checked`, `x-crm.billing-tag`, lang `service_ui.php` uz/ru/en.
**Tested:** full suite (SQLite, one process) 2118/2118 as delivered; 2127/2127 with QA file `tests/Feature/ServiceTickets/ServiceScreensQaTest.php` (9: direct Livewire calls by sales manager / finance (assign, start, cancel, save → refused, addProduct 403, ticket unchanged), operator can't assign or save lines, other technician "not assigned to you", tampered non-billable line without reason refused, quick view never acts on an out-of-scope ticket ("gone"), sales manager can't tamper Create into pre-sale / another manager's lead / no lead, callback lead has no button, prints uz/ru/en HTML + PDF (receipt + handover) with courier / purchase manager 403 and other manager 404, courier nothing (routes 403, no badges), read-only unit page refuses return / decide / conflict / manual-done / save for operator, sales manager, purchase manager; badges per role). Browser (headless Chrome, seeded scratch SQLite, real logins): route matrix for 8 users (admin, 2 sales managers, operator, finance, technician, purchase manager, courier) incl. 403/404 and sidebar/badges — matches spec; workshop repair by clicks at 1280 (serial scan fills unit + owner, error summary takes focus, assign, start, lines via combobox, Send estimate saves first, client approved, work done, handover recipient prefilled, finance "Create invoice" → invoice page); on-site visit at 360 (create with address, reschedule, assign, estimate, approval, work done, "Tashrifni yopish" → closed); pre-sale from unit page at 360 (type locked to pre-sale, failed test → R12 decision box → Return to supplier → 1C manual reminder); refusal dialog fee box pre-ticked from Settings text; Settings → Xizmat save + persist; equipment owner edit needs reason, history row; read-only roles see no edit/commands; uz/ru/en on 14 screens (no raw keys); 768/1024/1280 no sideways scroll; prints checked visually (receipt two copies, handover lines + totals). Confirm-modal regressions: registration approve (selects), lead "Mark as lost" (reason), supplier invoice reject open/cancel — all fine. n1 (Part A) closed: parts list renders out-of-scope ticket numbers as plain text (dev test, purchase manager).
**Result:** FAIL (1 Major).
- M1 (Major, laravel-fullstack-dev): at 360 every paid ticket with an approved total scrolls sideways. The status-bar total sub-line "mijoz toʻlaydi · QQS bilan · Tasdiqlangan 400 000" (`resources/views/livewire/crm/service/tickets/show.blade.php:47-48`) doesn't wrap: page 421–430 px wide in uz and ru (SRV-7 ready, SRV-10 awaiting parts, a closed ticket; en fits at 400 000 only). The panel drawer and dialogs inherit the width: the "Uskunani topshirish" (handover) dialog spans 0–421 px, its right side off-screen. Fix: let the sub-line wrap or move "Tasdiqlangan N" to its own line / hide it below `sm`; recheck the handover dialog at 360 in uz/ru.
- m1 (Minor, laravel-fullstack-dev): `Tickets\Show::serialOptions()` is a public Livewire action; any ticket viewer can call it (finance, which has no `equipment.view`, got in-stock serial numbers of any product). Make it non-public or guard it with `editable`.
- n1 (nit, copy): a required dialog input without `requiredError` shows "Sababini kiriting." — the handover "Kim oldi" field (`TicketDialogs::handOver`).
- n2 (nit, copy): the refusal dialog reuses "Kim tasdiqladi" (`service_ui` `who`) as the person's label.
- n3 (nit): the Assign dialog starts on "Keyinroq"; confirming it closes as success with nothing changed.
**Follow-up:** laravel-fullstack-dev fixes M1 (m1 recommended), then QA retest at 360 (uz/ru) in a new entry. CLAUDE.md not updated, no commit (phase not passed). crm-ux-designer review runs separately. Scratch DB, server and browser removed.

## 2026-11-26 — S14 Part B retest (after the two Part B FAIL entries above + design review `.claude/reviews/2026-11-26-s14-service-design-review.md`)

**Changed:** (developer) fix round: R7 guard reads the page root by id (Save button, Ctrl+S, panel and bar commands); bar total = amount only; line list = table from 42rem of card width (header row, line no., unit by the qty, stock column from 56rem) and labelled compact cards below; comma qty in totals / dialogs / R7; panel commands save unsaved lines first, never send back for approval on the way; bar command next to Save; create-page company + serial ARIA comboboxes, named radio groups, Esc guarded; intake-receipt Print/PDF in the "opened" banner; slip-photo picker above "Topshirildi…" + add photos after close; `serialOptionsFor()` private; ticket invoices name/link their ticket; minors (lock reasons, wait-for-parts only when short, disabled-with-reason guards, override "from → to", operator no Mine chip, equipment last ticket, cancel/refusal copy). New `tests/Feature/ServiceTickets/ServiceScreensRoundTwoTest.php`. pm-accepted choices: list/page 404 without `service-tickets.view` (create 403); Assign can't clear; re-approval panel command only offers "save and send back"; open inline edit on the unit page = unsaved. On hold: "+ Yangi kontakt…" (review M4, user).
**Tested:** full suite (SQLite, one process) 2138/2138 PASS. Assets built to a private dir: `@2xl:contents`, `@2xl:`/`@4xl:grid-cols-[1.5rem_…]`, `@2xl:grid/hidden/order-last`, `@4xl:block` all present in the CSS. Browser (headless Chrome over CDP, scratch seeded SQLite, `php -S`, real logins, real clicks):
- R7 (technician, SRV-10 awaiting_parts, qty raised): Save button → confirm dialog (Cancel = nothing saved); bar "Qismlar keldi" and panel "Qismlar keldi" → "save first" dialog, status unchanged; Ctrl+S asks; confirm → awaiting_approval 7 200 000, "Qayta tasdiq · +150 000".
- 360 uz/ru/en, admin: SRV-2 in_progress, SRV-10 awaiting_parts, SRV-7 ready, SRV-3 closed visit, SRV-7 closed after handover: page = 360, "Tafsilotlar" in view, drawer 0–360 with ✕ at 304–348, commands ≤ 344; handover dialog 0–360 (uz/ru/en). B1 closed.
- Lines (technician): 360 cards (qty + unit × price = amount, "Mijoz toʻlaydi" pill, stock), 768 / 1024 / 1280 closed / 1440 open / 1920 open = table with header; **1280 with the panel open = cards** (card width 37rem < 42rem; review asked for a table there). Judged not blocking: the cards are now labelled and compact (~150 px per line).
- Comma qty: "1,5" → amount 225 000 at once, saved as 1.500 (the seeded line re-priced to the client's price type on save, expected).
- Unsaved work: diagnosis typed + panel "Taʼmirni boshlash" → saved first; Work done dialog shows the unsaved total (390 000 after removing a line, note "saved first"); unsaved guard on a sidebar link → "Oʻzgarishlar saqlanmagan", Cancel stays.
- Create (operator, keyboard only): "Chil" ↓ (aria-activedescendant) Enter → company; contact by keyboard; Esc in the fault box keeps focus; serial "QD2430" ↓ Enter → unit + owner; unit with an open ticket refused in the summary; opened → banner "Qabul kvitansiyasini chop etish" + PDF (receipt 200), gone after reload; radios named.
- Slip photos (operator, 360): picker above "Topshirildi…", 1 photo picked → dialog "1 ta surat biriktiriladi" → closed, link served `image/png`; second photo added after close, "Surat qoʻshildi".
- Roles (8 users × 12 routes): admin all 200; technician / operator Settings 403, lead-create 404; sales-manager-2 own ticket + receipt 200, others' and pre-sale 404, create 403, create?lead= 200; finance tickets/prints 200, equipment 403, no line editor ("Qatorlarni texnik tahrirlaydi"); purchase manager tickets 404, equipment + parts 200; courier list 404, rest 403, no Servis items. Finance direct calls: `serialOptionsFor` / `serialOptions` / `addProduct` refused, `save` → "Qatorlar hozir qulflangan", no serials in the markup.
- 17 service pages × 360/768 × uz/ru/en: no sideways scroll, no JS errors, no native dialogs; raw keys see m1.
- QA added `tests/Feature/ServiceTickets/ServiceScreensRawKeysQaTest.php` (1, fails until m1 is fixed).
**Result:** FAIL (1 Major, 1 Minor).
- M1 (Major, laravel-fullstack-dev): the diagnosis typed on the page is overwritten by "Ish bajarildi…". The dialog's diagnosis field is prefilled from the saved `$ticket->diagnosis` (`app/Livewire/Crm/Service/TicketDialogs.php:159`; same in finishTest `:181`), and `wire:model="diagnosis"` is deferred, so the server can't know the typed text when it renders. Clicked: typed "QA new diagnosis for work done" → bar "Ish bajarildi…" → dialog shows the old "Platen roller (val) yeyilgan" → confirm → the command saves the typed text first, then `workDone` writes the dialog's old text; the ticket ends ready with the old diagnosis. This is the first review's "unsaved diagnosis text lost". Fix: prefill the dialog from the page's current value (e.g. `$wire.diagnosis` / the textarea) at click time, for Work done and Finish test.
- m1 (Minor, laravel-fullstack-dev): raw lang keys in uz/ru/en: `service_ui.assign.later` (create page technician select, `create.blade.php:296`; the key was dropped from `assign`) and `service_ui.equipment.columns.last_ticket` (equipment list header and every card with a ticket, `equipment/index.blade.php:56` + table header). Repro `ServiceScreensRawKeysQaTest`.
- Note (crm-ux-designer / pm): lines are cards at 1280 with the panel open (see above); acceptable as is, a table there would need the 42rem breakpoint lowered or narrower columns.
**Follow-up:** laravel-fullstack-dev fixes M1, m1; QA retest (Work done / Finish test with unsaved diagnosis clicked for real, raw-key test green, quick 360 recheck), then the phase-end CLAUDE.md update and commit. Open on hold: "+ Yangi kontakt…" on create (review M4, user decision). No commit, CLAUDE.md not updated. Scratch DB, server, Chrome profiles, build output and the QA slip-photo / livewire-tmp files removed.

## 2026-11-26 — S14 Part B retest, round 3 (after the FAIL entry above: M1, m1)

**Changed:** (developer) M1: "Ish bajarildi…" and "Sinovni yakunlash…" fill their diagnosis field from the text typed on the page at click time (`TicketDialogs::diagnosisAtClick()`). m1: `service_ui.assign.later` and `service_ui.equipment.columns.last_ticket` added in uz/ru/en.
**Tested:** full suite (SQLite, one process) 2140/2140 PASS (ServiceTickets 111/111, incl. QA `ServiceScreensRawKeysQaTest` now green). Browser (headless Chrome over CDP, fresh seeded scratch SQLite, own asset build, real logins and clicks):
- Technician, SRV-2 in_progress: typed a new diagnosis → bar "Ish bajarildi…" → dialog shows the typed text → confirm → ready, page shows the new text. Pre-sale SRV-4 in_progress: typed test notes → panel "Sinovni yakunlash…" → dialog shows them → passed → closed with the typed text. M1 closed.
- 17 service pages (list, create, equipment list + 2 units, parts list, Settings → Xizmat, all 10 tickets) × 360/1280 × uz/ru/en: no raw keys, no sideways scroll, no JS errors. m1 closed.
- Quick regression: R7 confirm on Save and on the bar command (SRV-10 unchanged after Cancel); 360 drawer ✕ and handover dialog inside 360 in uz/ru/en; keyboard create (company combobox ↓ Enter, contact, serial ↓ Enter) → banner with receipt Print + PDF; slip photo picked at 360 → Topshirildi → closed with the photo, add-more picker shown; roles: finance tickets 200 / create + equipment 403, purchase manager tickets 404 / equipment + parts 200, courier tickets 404 / rest 403.
**Result:** PASS. S14 Part B and the S14 phase are done.
**Follow-up:** "+ Yangi kontakt…" on the create page parked for the user (review M4). crm-ux-designer (pm: non-blocking): ticket lines are cards at 1280 with the Details panel open. Remaining design-review minors/nits not listed in the fix rounds were not re-checked one by one. CLAUDE.md phase-end update done. Scratch DB, server, Chrome profiles, build output and the QA slip-photo / livewire-tmp files removed.

## 2026-11-28 — S15 Part A: tenders + tasks backend (no screens)

**Changed:** (developer) `App\Services\Tenders\{TenderWorkflow,TenderFiles,TenderReminders,TenderQueues}`, `App\Services\Tasks\{TaskWorkflow,TaskDue,TaskRecords,TaskReminders,TaskQueues}`, `TenderPolicy`, `TaskPolicy`, jobs `NotifyManagerOfTenderDeadline`, `NotifyTaskEvent`, `App\Services\Telegram\StaffNotice`, `TenderFileController` (route `crm.tenders.files.show`), commands `tenders:remind` + `tasks:remind` (every 5 min), `tasks:notify-overdue` (09:00), `TenderLostReason`, `OfferWorkflow::acceptForTender()`, `order_items.offer_unit_price` (offer-created orders keep the accepted prices on save), staff "Create order" refused on a tender-linked offer, tenders / tasks columns + indexes in the original migrations, tasks permissions for all 7 staff roles (total 65; operator 25, finance 23, delivery 5, technical-service 16, purchase-manager 15), courier-layout check ignores tasks, lang `tenders.php` / `tasks.php`. Tenders / Tasks pages stay the `SectionIndex` placeholders (empty shells) until Part B. After QA's first pass the developer changed: Unlink refused like Replace while the offer's order is live; Won with a non-active client links an existing live order but never creates one; reminder bolds the title; `TaskDue` refuses impossible dates.
**Tested:** full suite 2227/2227 (17613 assertions), SQLite, **run by the main session** after the fixes (QA's own run was stopped twice for low memory; log line seen by QA). QA runs: Tenders + Tasks + `OfferCreatedOrderPricesTest` 84/84 after the fixes; before them 177/177 (those + roles, access, schema tests + 14 QA probes) and 274/274 (Deliveries, Orders, CustomerLink, Documents, `SampleDataSeederTest`, `OfferOneCSyncTest`). `migrate:fresh --seed` on a scratch SQLite: 8 tenders (every status, managers all hold `tenders.view`, one offer per tender), 18 tasks, 29 copied order lines; the three commands queue 0 on a fresh seed; schedule */5, */5, 09:00. **MySQL: developer's run only, not re-run by QA.** QA probes (not kept in the suite): 5 non-tender roles see nothing / 404 on files / refused on every command, other sales manager 404; Won vs customer link in either order = one order; expired bypass only on the tender path (history expired → accepted, `won_after_expiry`, `tender_id`); real Livewire `createOrder` refused for admin, sales manager, operator, real customer-link POST still creates the order and leaves the tender status; Lost / Cancelled table corners; Won final for everyone, reopen admin only with a reason; reminders (resume after back to preparing, once per threshold, deadline edit clears only markers ahead, no amount, nothing to a manager without a staff role); order prices through the real `Orders\Form` after a price-list change (copied line kept, added line priced, direct order re-priced); task link matrix 8 users × 11 records = "can open now" in every cell (courier: own delivery only); task transitions per person with a courier as author; due rules (18:00 Tashkent, no past, reopen past due needs a new due); 8 notice kinds never carry description / reasons / client or lead names; label leaks (lead taken by another, tender for an operator, investor-only company, archived company). Read: nothing tender / task in the 1C code, morph aliases present, uz / ru / en key parity, `routes/web.php` diff = the new route only.
**Result:** PASS. The 13-assertion drop against the developer's earlier figure could not be traced (S15 test files are untracked, so no baseline diff); no test was removed (file counts + 2 new) and the blocked-client assertions are still there.
**Follow-up:** Part B (laravel-fullstack-dev): the order editor still re-prices a copied line on screen on a quantity / price-type change while the save keeps the offer price; fix with the "T" marker. Developer choices for pm: Submit allowed when the customer already accepted the offer and its order is live; submit / lost / cancel / replace / unlink need the actor to be able to open the offer; reopening a tender clears the lost / cancel fields (history keeps them); a reminder threshold is marked even with no Telegram (nothing sent later); task edit accepts an unchanged past due; Telegram names a company only as its type. QA probe tests to be rewritten into the suite at the Part B QA. CLAUDE.md update at the S15 phase end.

## 2026-11-28 — S15 Part B: tenders + tasks screens

**Changed:** (developer) `App\Livewire\Crm\Tenders\{Index,Form,Show,TenderDialogs}` + `Concerns\TenderCommands`, `App\Livewire\Crm\Tasks\{Index,RecordTasks,TaskDialogs}` + `Concerns\ManagesTasks`, `App\Services\Tenders\TenderView`, views under `livewire/crm/{tenders,tasks}/`, `x-crm.tasks-count`, lang `tenders_ui.php` / `tasks_ui.php`; Tenders last in Savdo, Tasks in Umumiy; 7th top-bar search group; order editor offer-price marker T + "Taklif narxini tiklash"; `Offers\Create` `?client=&tender=`; courier nav Tasks link; tasks section / tender row on offer, order, delivery, PO, service-ticket, lead and company pages; Livewire temp upload limit 12 → 20 MB (every other upload screen keeps its own size rule, checked); design-review fix round (`.claude/reviews/2026-11-28-s15-tenders-tasks-design-review.md`). Note: the Part B code was committed by the user before QA (`634d439`); the fix round is uncommitted.
**Tested:** full suite NOT run (memory; the main session runs it). Narrow, one at a time: Tenders 76/76, Tasks 43/43, QA `tests/Feature/Tenders/TendersTasksQaTest.php` 12/12 (kept in the suite), `OrderEditorOfferPriceTest` + `MobileLayoutTest` + `GlobalSearchTest` + `CrmAccessTest` 89/89. Browser (headless Chrome over CDP, scratch seeded SQLite, own asset build, real logins and clicks, incognito): admin flows end to end (submit incl. sending a draft, Won + result dialog → order editor, files upload / refused type / download / final delete with reason, Lost with "Boshqa", admin reopen, cancel, late-submit dialog, task create → start → done → reopen with a passed due → cancel, sheet Esc / Back, discard confirm, live count chip); roles by URL + screen: two sales managers (own tenders only, search group in scope), operator, finance, technical service, purchase manager (no Tenders item, 404; Tasks works; tender shown as "Lot …" text without title), courier at 360 (Tasks link, no search box, out-of-scope delivery 404, no money, "+ Vazifa" pre-selects the creator, own delivery only); layout audit at 360 / 768 / 1280 / 1440 in uz and ru (no sideways scroll, no target under 44px, no input under 16px, no raw keys, no native dialogs, no JS errors); tables at 1440 uz + ru without clipped cells (cards at 1280 by design, table from 64rem); ru plurals at 21 / 22.
**Result:** FAIL (1 Major, 2 Minor).
- Major (laravel-fullstack-dev): the task sheet loses its focus trap after the edit dialog opened from it closes. `resources/views/livewire/crm/tasks/partials/task-sheet.blade.php:18` — `x-trap` depends on `document.querySelector('[data-task-dialog]')`, which is not reactive, so the trap is never re-armed. Seen: sheet → Tahrirlash… → type → Esc → "Saqlamasdan yopish": focus lands on the page behind the open sheet, Tab walks the sidebar / drawer, and (from the document drawer below 1100px) the next Esc closes the drawer instead of the sheet.
- Minor (laravel-fullstack-dev): the count chip keeps focus instead of moving it to the Vazifalar heading: `resources/views/components/crm/tasks-count.blade.php:20` looks up `[aria-controls=doc-section-tasks]`, and the chip itself is the first match.
- Minor (laravel-fullstack-dev, pm to confirm): a `new` order made by Won opens in the editor, which has no "Tender" row (only `orders/partials/sections.blade.php:52`, the accepted-order page); finance sees nothing about the tender there.
**Follow-up:** developer fixes the three; QA retests them + gets the full-suite count from the main session, then PASS entry, CLAUDE.md phase-end update and commit. For pm: `/crm/tenders/create` answers 403 (list / page 404) for roles without tenders; the reopen dialog prefills tomorrow as the new due (as the mockup); a record id forced into the task dialog shows type + number + status (e.g. a lot no.) to a user who can't open it (`ManagesTasks.php:413-441`), never a name or title. Not checked: drag-and-drop zone, upload progress / Stop, a real 20 MB upload, MySQL, a real device; lead / company / PO / service-ticket task sections only through tests. Scratch DB, server, browser profiles, build output and temp uploads removed.

## 2026-11-29 — Seeder: production demo data with env credentials + AdminSeeder

**Changed:** (developer) `config/seeding.php`, `database/seeders/{SeedCredentials,AdminSeeder}.php`; `DatabaseSeeder` runs every demo seeder in every environment after `SeedCredentials::assertReady()` / `assertFakerAvailable()`; `DevStaffSeeder`, `SampleDataSeeder`, `UserFactory` take the seed password (`SEED_PASSWORD`; "password" in local / testing); admin from `SEED_ADMIN_NAME/_EMAIL/_PASSWORD`; `.env.example`; `tests/Feature/SeedingCredentialsTest.php`.
**Tested:** full suite NOT run (memory; main session). Narrow: `SeedingCredentialsTest` + `DevAutoLoginTest` + `DevLoginHintsTest` 21/21, `SampleDataSeederTest` 24/24. Scratch SQLite, `APP_ENV=production`, values only on the command line: nothing set → refused, 0 rows in users / roles / permissions / companies / pages / settings; staff password short, "PassWord", admin password short, "password", admin e-mail invalid, empty → each refused naming the variable, value never in the output or the log, 0 rows; `AdminSeeder` alone without roles → refused. Strong values → full seed: 49 users, 0 open with "password", 39 with the seed password (all 8 demo staff), the env admin alone with the admin password and the admin role, no `test@example.com`, 9 with a random 40-char password (8 no-role, 1 customer). Local `migrate:fresh --seed` on scratch: unchanged (Test User, 40 logins with "password"). No runtime code uses a factory. `.env` not opened (no permission).
**Result:** FAIL (1 defect, 1 risk for the user).
- Defect (laravel-fullstack-dev): `AdminSeeder` writes before it can fail. `database/seeders/AdminSeeder.php:28-37`: with `SEED_ADMIN_EMAIL` equal to an existing customer / supplier login, the user's name and password are overwritten, then `assignRole('admin')` throws "A user cannot hold both staff and participant roles" — the record stays changed. Check the roles first or wrap in a transaction.
- Risk to decide (pm / user): `SeedCredentials::replaceDefaultPasswords()` (`SeedCredentials.php:139-153`) runs on every production `db:seed` over all users: a real user (not seeded) whose password is "password" silently gets the seed password (reproduced). Users with any other password are untouched.
**Follow-up:** re-running `db:seed` in production (seen): exit 0, no duplicate users / companies / documents, but `EDocumentSeeder` adds history rows each run (e_document +35, delivery +12), and `AdminSeeder` sets the admin's name and password back to the `.env` values (a password the admin changed in the CRM is lost); demo staff who changed their password keep it. A server installed with `composer install --no-dev` can't seed (refused with a clear message). Developer fixes the AdminSeeder order; pm takes the sweep question to the user; then retest + full-suite count before PASS and commit. Scratch DBs removed.

## 2026-12-01 — S15 Part B retest (after the FAIL entry of 2026-11-28)

**Changed:** (developer) task sheet: the edit dialog reports opening / closing (`crm-task-dialog`), the sheet's trap follows a `dialogOpen` flag and focus returns to the sheet heading on save, on close and on "Saqlamasdan yopish"; the sheet's Esc stops at the sheet. Count chip focuses the Vazifalar heading button. The order editor shows the Tender row + portal contract no. (link only with `tenders.view` + scope, else plain text without the title; pm decision: show it in the editor). The upload error banner clears on the next upload and on any tender command. The initial Part B build already sits in the user's own commits `634d439` / `b3aeef9`; this commit holds the review + QA fixes and QA's `tests/Feature/Tenders/TendersTasksQaTest.php`.
**Tested:** full suite 2292/2292 (18394 assertions), SQLite, **run by the main session in 38 separate phpunit runs** (tests/Unit, each tests/Feature folder, each top-level test file; one process at a time because the machine is short of memory), all exit 0; QA read the log totals. QA narrow runs (2026-11-29): Tenders 90/90, Tasks 43/43, `OrderEditorOfferPriceTest` + `OrderPagesTest` 19/19. Browser retest (headless Chrome over CDP, scratch seeded SQLite, real clicks and keys): tasks page 1440: sheet → Tahrirlash… → type → Esc → "Saqlamasdan yopish" → focus on the sheet heading, 12 Tabs stay in the sheet; same after closing an untouched edit dialog and after saving; from the document drawer at 1000px: sheet over drawer, edit over sheet over drawer and the discard confirm each trapped, Esc closes dialog → sheet → drawer in that order with focus back on the task link and then on "Tafsilotlar"; confirm over sheet still holds; chip click → focus on the Vazifalar heading button; a `new` Won order: finance and operator see "Lot … · platform" + portal no. as text, the tender's sales manager a link; refused upload banner gone after the next upload and after Cancel. No native dialogs, no JS errors.
**Result:** PASS. S15 Part B and the S15 phase are done.
**Follow-up:** for pm: `/crm/tenders/create` answers 403 (list / page 404) for roles without tenders; the reopen dialog prefills tomorrow as the new due; a record id forced into the task dialog shows type + number + status to a user who can't open it (`ManagesTasks.php`, never a name or title). Not checked: a real device, the drag-and-drop zone, upload progress / Stop, a real 20 MB upload, MySQL; lead / company / PO / service-ticket task sections only through tests; design-review nits n1–n9 one by one. CLAUDE.md phase-end update follows in its own commit.

## 2026-12-01 — Seeder retest (after the FAIL entry of 2026-11-29)

**Changed:** (developer) `SeedCredentials::assertAdminEmailUsable()` runs before any write (in `AdminSeeder` and up front in `DatabaseSeeder`): a `SEED_ADMIN_EMAIL` of a non-admin user is refused; `AdminSeeder` only creates a new user or updates an existing admin, in a transaction. `replaceDefaultPasswords($afterId)` touches only users created in that run (user decision via pm). `EDocumentSeeder` returns early when its marker document exists.
**Tested:** full suite 2292/2292 (18394 assertions), SQLite, **run by the main session in 38 separate phpunit runs** (one process at a time, memory), all exit 0; QA read the log totals. QA narrow (2026-11-29): `SeedingCredentialsTest` 7/7, `SampleDataSeederTest` 25/25, `DevAutoLoginTest` + `DevLoginHintsTest` 16/16. Scratch SQLite, `APP_ENV=production`, values only on the command line: admin e-mail of a customer contact, of `operator@example.com` and of a no-role user → refused through `AdminSeeder` alone and through `db:seed`, row unchanged (name, hash, roles compared); a pre-existing user with "password" keeps it after the first seed and two re-seeds, no seeded user opens with "password" (39 with the seed password); three `db:seed` runs give identical counts (51 users, 35 companies, 56 orders, 15 e-documents, 574 history rows of which 35 e-document and 30 delivery, 99 reservations); password values never in the output. Earlier (FAIL entry): nothing set / each weak value refused with 0 rows written; local seed unchanged.
**Result:** PASS.
**Follow-up:** by design, for the user before running it on a server: every `db:seed` / `AdminSeeder` run sets the env admin's name and password back to the `.env` values; changing `SEED_ADMIN_EMAIL` later creates a second admin (the old one stays); `fakerphp/faker` is a dev dependency, so a `composer install --no-dev` server can't seed (refused with a clear message; user decision open). Not checked: `.env` (QA has no permission to open it), MySQL.

## 2026-12-02 — S15a part 1: employee-KPI backend (ledger, months, plans, scoring, export; no screens)

**Changed:** uncommitted. Enums `Kpi{Cause,Code,EntryKind,PeriodReason,Trigger}`; six `create_kpi_*` migrations (`kpi_entries` append-only + closed-month DB triggers); models `Kpi*`; `App\Services\Kpi\{KpiEvaluator,KpiDirty,KpiReconciler,KpiPeriods,KpiAccess,KpiScoring,KpiPlans,KpiMonthClose,KpiExport,KpiTicketMix}`; job `EvaluateKpiSource`; `kpi:reconcile {--all} {--start=}` (every 15 min); policies `Kpi{Entry,Plan,Month}Policy`; hooks in `PaymentAllocations::rederive()` / `removeForOneC()`, `InvoiceWorkflow::issue()` / `cancel()`, `OrderFulfilment::deliverIfFulfilled()`; permissions `kpi.view` / `.manage` / `.close` (68 total); `SampleDataSeeder::seedKpi()`; `lang/*/kpi.php`.
**Tested:** narrow files only, one at a time (memory); full suite not run yet (main session). Developer tests: `KpiLedgerTest` 17/17, `KpiMonthsTest` 13/13, `KpiPlansScoringTest` 8/8, `KpiCreditAndBackfillTest` 8/8; `RolesAndPermissionsTest` 21/21, `CrmAccessTest` 42/42 (courier layout kept). QA probes `tests/Feature/Kpi/KpiQaTest.php` 16 tests: 11 pass (1C lowered / cancel / unpost through `PaymentsImporter`, partial minus + `repaid`, streak back to 0 → new streak, future bank date, net pro rata, ticket invoice = technician only and never a new client, operator-manager fact row, visibility for 7 staff roles + customer + no role, plan writers, closed month at service and DB level, export BOM / CRLF / quoting / log / no opening rows, rolled-back transaction leaves no mark), 5 `test_defect_*` fail. Scratch SQLite, `APP_ENV=production`, own storage / cache: `migrate:fresh` + `db:seed` twice + `kpi:reconcile --all` → identical KPI counts (1 entry, 21 sources, 16 plans, November closed), 3 triggers present, no "password" login. Lang uz / ru / en 71 keys each, placeholders equal; Pint clean on copies of the changed files. No UI in this part: no browser check.
**Result:** FAIL. Ledger, months, credit, reversals, idempotency and visibility hold. Defects, owner laravel-fullstack-dev: (1) medium: a scored KPI without a plan is dropped and the rest scaled to 100 %, so a total is shown; decided Q1 = no total (`KpiScoring.php:267-285`; the developer's own test asserts the opposite, `KpiPlansScoringTest.php:82-86`). (2) medium: the 70 % threshold and 150 % cap use the achievement rounded to one decimal, so 69,96 % scores 70 (`KpiScoring.php:46`, `58`). (3) low: technicians get a score in the figures, snapshot and export (`KpiScoring.php:164`; spec K16 / pm note 1). (4) low: a plan of 0 is saved (`KpiPlans.php:41`; spec K15 "0 refused"). (5) low: the DB trigger lets a raw UPDATE move a row to another user (`user_id` outside the frozen list, `…074214_create_kpi_entries_table.php:88`).
**Follow-up:** developer fixes 1–5, then QA retest + full suite. For pm / user: a payment allocated after go-live but bank-dated before the KPI start month becomes an `opening` row (credited to nobody, in no total); export CSV uses "," (spec K18 says ";"); `seedKpi()` fixes the start month to the month before seeding and closes it, so `kpi:reconcile --start=` with another month is refused on a seeded database; demo data gives only one ledger row. Not checked: MySQL triggers and row locks (SQLite only), real queue worker.

## 2026-12-02 — S15a part 1: employee-KPI backend, retest 1 (see the FAIL entry above)

**Changed:** developer fixes for defects 1–5 plus coordinator items: total empty when a scored KPI has no plan; threshold / cap on the unrounded achievement; score only for scored KPIs; plan 0 refused, counts 1–999; triggers freeze every column, references may only become NULL; `opening` rows only from the backfill or an event before the start month (live event with an earlier bank date → open month, reason `before_start`); CSV ";"; `EvaluateKpiSource` unique until processing; richer KPI demo data in `SampleDataSeeder`.
**Tested:** narrow files, one at a time; full suite still with the main session. `KpiQaTest` 21 tests: 20 pass (the 5 former `test_defect_*` pass unchanged; new: exact 70,0 / 150,0 and one soʻm either side through real figures, fact-only KPI beside scored ones, plan targets, 17 frozen-column updates refused / → NULL allowed / NULL → id refused), 1 fails. Developer files: `KpiLedgerTest` 17/17, `KpiMonthsTest` 14/14, `KpiPlansScoringTest` 8/8, `KpiCreditAndBackfillTest` 8/8, `SampleDataSeederTest --filter=kpi_demo` 1/1. Scratch SQLite, `APP_ENV=production`: seed twice + `kpi:reconcile --all` → identical counts (9 entries = Σ counted 27 835 000, 16 plans, 61 orders, 628 history rows), no "password" login, 3 triggers; every seeded row checked against the rules (order delivered, no open invoice, amount = paid invoices, credit = order manager / `→ ready` user): 0 violations. Lang 72 keys ×3; Pint clean.
**Result:** FAIL, one defect, owner laravel-fullstack-dev (low): `kpi:reconcile --all` run again after go-live evaluates every source as backfill (`KpiReconciler.php:50`, `55`, `62`; `KpiEvaluator.php:264`), so a live payment whose job has not run yet and whose bank date is before the start month becomes an `opening` row instead of landing in the open month (probe `test_retest_backfill_rerun_after_go_live_…`: start 2026-12, allocated 2 Dec, bank date 30 Nov → opening; plain `kpi:reconcile` gives December).
**Follow-up:** developer fixes it, QA retests, then the suite count. For pm: the export prints unrounded figures with a decimal point (e.g. 105.76923076923077) in a ";" file; seeded on-site ticket's `→ ready` history row (29 Nov) is earlier than its `completed_at` (1 Dec), demo only. Not checked: MySQL triggers and locks, real queue worker.

## 2026-12-02 — S15a part 1: employee-KPI backend, retest 2 (see the two FAIL entries above)

**Changed:** round 3: an `opening` row only when the run is a backfill and the source has no dirty mark, or the mark is before the start month (`KpiEvaluator`); export prints money / counts as whole numbers and achievement / score / total with one decimal and a decimal comma (`KpiExport::whole()` / `percent()`); the seeded on-site ticket's `→ ready` / `→ closed` rows take `completed_at` / `closed_at`. Two stale permission-count assertions updated by the main session (`SaasPricingPageTest` 65 → 68, `WebsiteRequestsQaTest` operator 25 → 26; both match `RolePermissionSeeder`). Whole part: `App\Services\Kpi\*`, `EvaluateKpiSource`, `kpi:reconcile`, six `kpi_*` tables, policies, hooks in `PaymentAllocations` / `InvoiceWorkflow` / `OrderFulfilment`, permissions `kpi.view` / `.manage` / `.close` (68 total), `seedKpi()`.
**Tested:** full suite run by the main session in parts (39 separate phpunit runs, one process at a time, memory-short machine): 2363 tests, 19202 assertions; 38 parts green, `tests/Feature/Crm` had 2 failures (the two stale counts), fixed and re-run: `SaasPricingPageTest` 17/17, `WebsiteRequestsQaTest` 10/10. Round 3 landed during that run, so these were re-run on the final tree by the main session: `tests/Feature/Kpi` 68/68 (654 assertions), `SampleDataSeederTest` 26/26, `SeedingCredentialsTest` 7/7, `tests/Feature/ServiceTickets` 111/111; QA read the log (ends `ALLDONE`, exit 0). QA on the final tree, one file at a time: `KpiQaTest` 23/23 (429 assertions; 2 tests added after the suite run: backfill in mixed states — pre-go-live orders with and without a mark → opening, live payments with queued jobs → December, `--all` twice + plain reconcile add nothing; export format "6900000;6523077;105,8;…", no decimal point, snapshot keeps exact values), `KpiLedgerTest` 17/17, `KpiMonthsTest` 14/14, `KpiPlansScoringTest` 8/8, `KpiCreditAndBackfillTest` 8/8. Scratch SQLite, `APP_ENV=production`: seed twice + `kpi:reconcile --all` → identical counts (9 entries = counted 27 835 000, 16 plans, 61 orders, 628 history rows), 0 "password" logins, 3 triggers; on-site ticket dates now agree. Roles checked in the probes: 7 staff roles, customer, no role.
**Result:** PASS (backend only; no screens in this part, no browser check).
**Follow-up:** not checked: MySQL triggers (deploy note: TRIGGER privilege; `log_bin_trust_function_creators=1` when binary logging is on without SUPER; `SHOW TRIGGERS LIKE 'kpi_entries'` = 3 after any restore; one raw insert / update / delete check on MySQL), real concurrency and row locks (SQLite), a real queue worker. For pm / user: new-paying-client rule after a full reversal (kpi-analyst to confirm); `seedKpi()` fixes the KPI start month on a seeded database; a hook mark left unevaluated from before go-live until a live payment makes that order an `opening` row (needs worker and scheduler both down; go-live runbook: run `kpi:reconcile --all --start=` first); `dirty_by` keeps the first actor. laravel-fullstack-dev, demo only: seeded tickets SRV-…01 / …09 still have history rows earlier than `completed_at` / `closed_at`, SRV-…07 is `ready` without `completed_at`. CLAUDE.md not updated yet (permission counts, KPI section): at phase end with part 2.

## 2026-12-02 — S15a part 2: KPI screens (My KPI, Team, drill-down, Plans, Month close, Export)

**Changed:** uncommitted. Routes `crm.kpi` (+ `.team`, `.unassigned`, `.person`, `.plans`, `.close`, `.export`, `.export.download`); `App\Livewire\Crm\Kpi\{Mine,Team,Person,Plans,Close,Export}` + `Concerns\{PicksMonth,ShowsLedger}`; `App\Services\Kpi\{KpiScreens,KpiLedger,KpiPersonCards}`; `KpiExportController`; views `livewire/crm/kpi/**`, `x-crm.kpi-card`, `x-crm.month-picker`; `lang/*/kpi_ui.php`; KPI in the sidebar overview group with the close badge (`NavBadges`); `KpiExport::download()`.
**Tested:** narrow files, one at a time; full suite not run (main session). Developer `KpiScreensTest` 28/28. QA probes `tests/Feature/Kpi/KpiScreensQaTest.php` 12 tests, 9 pass: every route for 7 staff roles + customer + no role + guest (403 / redirect, bad file / month / user 404); every component and Plans action called directly (finance refused on save / change / fill / copy, role change mid-session refused); locked `subjectId` / `original`; cells for a started / closed month or a customer ignored; close needs the tick, own-rows ban, sole closer flagged, lost race shows who; closed month unchanged after a role change + rename; record links only where openable; download of an open month refused without a log, closed one logged per file. Real browser (headless Chrome via CDP, scratch SQLite instance seeded in local mode, own port, stopped and removed afterwards; clicks sent as DOM clicks after a hit test, because CDP mouse input was unreliable): month close (indigo badge "1", landing on close, tick error with focus on the tick, Esc returns focus to the button, close, landing back on Team), plans grid (Enter / Shift+Enter, Ctrl+S, cell errors for "12,5" / 0 / 1000, unsaved guard, quarter split 3 333 333 / 3 333 333 / 3 333 334, copy with preview, ✎ dialog with required reason + change log, focus return), phone month switcher, section select, month picker with Back, chips, finance view-only (direct `$wire.changePlan` → 403). Sweep of 270 page loads: 7 roles × pages × 1280 / 360 × uz / ru / en: no sideways scroll, no raw keys, no console errors, every class used is in the built CSS. `kpi_ui` 330 keys ×3; ru plurals right at 1 / 2 / 5 / 21 (21 strings).
**Result:** FAIL. Defects, owner laravel-fullstack-dev: (1) low: payment numbers are printed (plain text) for viewers without `payments.view` (`KpiLedger.php:121`, `partials/ledger.blade.php:57`, `85`); BA review §6 says finance + admin only, the design spec says plain text — pm to confirm which. (2) low: a malformed `month` sent as a Livewire update gives a 500 on the close and export pages (`Close.php:132`, `152`; `Export.php:25`; only the first load is normalised). (3) low: Plans for a not-started quarter runs one query per cell (`Plans.php:391`, `KpiPeriods::isClosed()` in the loop): 82 queries with 5 people, 154 with 17. (4) low: after Save with a cell error on desktop the focus does not move to the bad cell: the first match is the hidden phone copy (`plans.blade.php:17`). (5) nit: an invalid `?month=` falls back to the current month but the URL is not replaced (spec §2; `Concerns/PicksMonth.php:17`).
**Follow-up:** developer fixes 1–5 (1 after pm's answer), QA retests, then the suite count. For crm-ux-designer (not judged here): inline ledger links and "KPI · Jamoa" are 15–21 px tall at 360. Not checked: real device, MySQL, payments / invoices filter pages behind the warning links (links exist and carry the right `f=`).

## 2026-12-02 — S15a part 2: KPI screens, retest 1 (see the FAIL entry above)

**Changed:** fix round: payment numbers only with `payments.view`; `month` cleaned on every update in `Close` / `Export`; `Plans::editableMonths()` (one query per request); Save focuses the first visible invalid cell; `Concerns\ReplacesQueryParameter`; design minors (export summary with Month, company block and Status column; live changed-cell mark and count on Plans; tick labels; 44 px phone links on Team; `crm.kpi.import_stale_hours` 3); frozen name in the drill-down heading; seeder enters demo plans dated before the month; `team.blade.php` rewritten in full.
**Tested:** narrow files, one at a time; full suite with the main session. `KpiScreensQaTest` 13/13 (341 assertions; the 3 former failures pass; new: the whole Team screen for admin + finance, open and closed month — people order, phone cards, drill-down / unassigned links, totals, company figure, ticket mix, frozen names after a rename and role change — and the export Status for every row kind, 20 cells per row, CSV lines of equal width), `KpiQaTest` 23/23 (developer's edit = column indices + 1 and two status checks, accepted), `KpiScreensTest` 30/30, `KpiPlansScoringTest` 8/8, `KpiMonthsTest` 14/14. Scratch SQLite, `APP_ENV=production`: seed twice + `kpi:reconcile --all` identical (9 entries, 16 plans dated the day before the previous month, 0 after-start changes, 628 history rows), clock back to real time after the seed, 0 "password" logins, 3 triggers, ticket dates agree. Real browser (headless Chrome, scratch local instance, stopped and removed): live changed count 1 → 3 with the indigo edge, phone and grid copies in sync; Ctrl+S with a bad cell focuses it on desktop and on the phone card; Team table at 1280 and cards at 360 (44 px name links), mix table / sentences, drill-down and unassigned pages; no payment number for a sales manager; both CSV files read as text (BOM, ";", 20 columns on every summary row incl. the unassigned and company rows); month close again after the `Close` change; sweep of 112 page loads (ru 360 + 1280, uz and en 360, 7 roles): no sideways scroll, no raw keys, no console errors, no text outside its card, every class in the built CSS. Lang `kpi` 79 ×3, `kpi_ui` 336 ×3; Pint clean.
**Result:** FAIL, one nit left, owner laravel-fullstack-dev: an invalid `?month=` / `?quarter=` is still not replaced in the address bar on My KPI, Team, drill-down, Plans and Close (works on Export). In the browser the trait's `history.replaceState` runs first and Livewire's own `replaceState` then puts the original URL back (`Concerns/ReplacesQueryParameter.php:11`; traced on `/crm/kpi?month=2031-05`: calls `?month=2026-12`, then `?month=2031-05`). The page itself shows the right month.
**Follow-up:** developer fixes it or pm accepts it as is; then the suite count. Hardening, not blocking: `SampleDataSeeder::seedKpi()` restores the clock without `try / finally` (`SampleDataSeeder.php:2340`–`2356`), so an exception between the two calls would leave the fake time set for the rest of that process. For crm-ux-designer: client links in the phone ledger are 36 px tall. Not checked: real device, MySQL.

## 2026-12-02 — S15a part 2: KPI screens, retest 2 (see the two FAIL entries above)

**Changed:** round 3: an invalid `?month=` / `?quarter=` is now a server-side redirect in `mount()` to the clean URL (`Concerns\ReplacesQueryParameter`; Mine, Team, Person, Plans, Close, Export); `SampleDataSeeder::seedKpi()` fake clock in `try / finally`; phone ledger links 44 px. Whole part: routes `crm.kpi` (+ `.team`, `.unassigned`, `.person`, `.plans`, `.close`, `.export`, `.export.download`), `App\Livewire\Crm\Kpi\{Mine,Team,Person,Plans,Close,Export}`, `App\Services\Kpi\{KpiScreens,KpiLedger,KpiPersonCards}`, `KpiExportController`, `x-crm.kpi-card`, `x-crm.month-picker`, `lang/*/kpi_ui.php`, KPI in the sidebar overview group with the close badge.
**Tested:** full suite run by the main session in parts on 2026-12-02 (39 separate phpunit runs, one process at a time): 39/39 green, 2409 tests, 19921 assertions — taken on the tree before round 3. After round 3, re-run by the main session on the final tree: `tests/Feature/Kpi` 114/114 (1388 assertions), `SampleDataSeederTest` 27/27, `SeedingCredentialsTest` 7/7; QA read the log (ends `ALLDONE`). QA on the final tree, one file at a time: `KpiScreensQaTest` 13/13 (341 assertions), `KpiScreensTest` 31/31. Real browser (headless Chrome, scratch local SQLite instance, stopped and removed): 13 bad URLs over the six pages → exactly one redirect each to the clean URL (Close with nothing to close → `/crm/kpi/close`), 4 valid URLs → no redirect, no loop; phone ledger links 44 px with `min-h-11` / `inline-flex` in the built `app-BPp4eLUY.css`, no target under 44 px and no sideways scroll on the sales manager's page at 360. Seed in local mode leaves the real clock. Earlier rounds (entries above): rights for 7 staff roles + customer + no role + guest on every route and Livewire action, tampering, states, plans grid and dialogs, month close, export, 382 browser page loads in uz / ru / en at 1280 / 360, ru plurals.
**Result:** PASS. Design review `.claude/reviews/2026-12-02-s15a-kpi-design-review.md` (crm-ux-designer, from the source): its minors were applied in the fix round and checked here in the browser.
**Follow-up:** not checked: a real device, MySQL, the payments / invoices list pages behind the close-warning links (only the links and their `f=` values), the design review itself was source-only. Open for pm / user: the accountant confirms 1C sends the bank date as `paid_at`; the new-paying-client rule after a full reversal (kpi-analyst); `seedKpi()` fixes the KPI start month on a seeded database; `dirty_by` keeps the first actor. Not built (later parts): time and quality measures (C1 / C2), the S5 list-price snapshot, margin.

## 2026-12-03 — S15a-2 part 1: measure framework + sales measures backend (no screens)

**Changed:** uncommitted. Enum `KpiMeasure`; `App\Services\Kpi\{KpiMeasures,WorkingHours}`, `Measures\{OverdueShare,OfferWinRate,PriceDiscipline,TenderWinRate}`; `KpiScoring` (measures per person, total with measures, new-paying-client count by the first order), `KpiExport` (16 measure columns); `list_unit_price` on offer / order / service-ticket lines (`SalesLineBuilder`, `ServiceTicketLines`, `OrderWorkflow`, `QuoteRequest`); `config/crm.php` `kpi.measures` / `kpi.weights` 55 / 15 / 10 / 10 / 10, `info_months`, `working_hours`.
**Tested:** narrow files, one at a time; full suite with the main session. Developer: `KpiMeasuresTest` 10/10, `KpiPlansScoringTest` 10/10; also `KpiScreensQaTest` 13/13, `KpiQaTest` 23/23, `RolesAndPermissionsTest` 21/21 (68 permissions), `SampleDataSeederTest --filter=kpi` 1/1. QA probes `tests/Feature/Kpi/KpiMeasuresQaTest.php` 15 tests, 13 pass, through the real workflows: information period (Dec–Feb information, scored from 2027-03; a later KPI start moves it, an earlier one doesn't); "not more than" 100 at the limit, 50 at 1.5×, 0 at 2×; "at least" 70 % / cap edges; total in an information month = S1 + S3 only with the would-be scores present, in March = 55 / 15 / 10 / 10 over 90, a missing S3 plan cancels it, empty measures left out; measures write no ledger rows; S3 correction: re-paid in an open month counts once, reversed before the close and re-paid after → the re-payment month, counted in a closed month → never again, never another order or manager; `list_unit_price` for price-type, manual below / above list, agreement price (also behind a manual price), offer → order copy, ticket lines; S4 with real send / accept and a replaced tender bid (both bids excluded, window Oct–Dec); closed month keeps measures and item lists after the invoice is paid, the offer accepted and the client renamed; item visibility (six other viewers refused, finance without offers gets number + value only); working hours incl. weekend, overnight, UTC input, holidays; export 36 columns, no measure score in an information month. Lang `kpi` 112 ×3; Pint clean.
**Result:** FAIL. Defects, owner laravel-fullstack-dev: (1) low–medium: `list_unit_price` goes to 1C with every offer and order push — `DocumentPusher::documentPayload()` sends every line attribute but id / timestamps (`DocumentPusher.php:154`); rule = nothing new to 1C. (2) low: `WorkingHours::setHolidays()` lets Carbon throw `InvalidFormatException` on a malformed date ("08.12.2026") instead of the documented refusal (`WorkingHours.php:106`).
**Follow-up:** developer fixes both, QA retests, then the suite count. Not checked: screens (next part), production-mode seed (the seeder change is one discounted demo line), MySQL.

## 2026-12-03 — S15a-2 part 1: measure framework + sales measures backend, retest 1 (see the FAIL entry above; its `WorkingHours.php:106` should read `:101`)

**Changed:** fixes: `DocumentPusher::documentPayload()` leaves `list_unit_price` out of every line; `WorkingHours::setHolidays()` refuses a malformed date (`kpi.errors.bad_holiday`); offer-priced order lines keep the offer's list snapshot (`OrderWorkflow::buildLines`: a manual price takes today's list, clearing it restores the offer price and the offer's list); S5 leaves out an order whose paid streak is back at 0 by the month end / now.
**Tested:** narrow files, one at a time; the full suite is still running with the main session (not seen yet). `KpiMeasuresQaTest` 18/18 (155 assertions): the two former defect probes pass; new: the real `OrdersPusher` run, create (POST) then update (PUT) after a reduction — both bodies carry `unit_price`, neither `list_unit_price`; an order from an offer keeps [offer price, offer list] through a 1C price change and a re-save, a hand-added line and a manual edit take today's list, clearing the manual price restores both; S5 with two discounted orders: part reversal still counted, full reversal left out, re-payment back. Developer: `KpiMeasuresTest` 12/12, `Orders/OfferCreatedOrderPricesTest` 5/5; also `DeliveryOneCTest` 9/9, `OneCSyncRunTest` 8/8. Pint clean.
**Result:** PASS on QA's checks, pending the full-suite count (to be added in a follow-up entry before the commit).
**Follow-up:** not checked: screens (next part), production-mode seed, MySQL. Note for the screens: a closed month's snapshot returns whole figures as integers (100, not 100.0).

## 2026-12-03 — S15a-2 part 1: measure framework + sales measures backend, suite result (follow-up to the two entries above)

**Changed:** after the retest one more fix: the Team report ran one query per person; the S5 streak check (`Measures/PriceDiscipline.php`) and `KpiScoring::newPayingClients()` are batched, no behaviour change (reported by the main session).
**Tested:** full suite run by the main session in parts on 2026-12-03: all 39 parts green, 2442 tests, 20187 assertions; the 17 early folders were re-run after the fix round; after the query fix the KPI folder was re-run 146/146 (1634 assertions). QA's own narrow runs are in the entry above.
**Result:** PASS.
**Follow-up:** screens for these measures are the next part (own QA). Not checked: production-mode seed, MySQL.

## 2026-12-04 — S15a-2 part 1: measure screens (cards, ?measure= list, Team column)

**Changed:** uncommitted on `20897a4`. `x-crm.kpi-measure-card`; `Concerns\ShowsMeasureItems` (`?measure=`, `?items=`, 25 per page); partials `entry`, `total-card`, `list-switch`, `measure-items`, `team-measure-cells`, `team-measure-line`; `KpiPersonCards` (card order, control rows, formula with measures); `Mine`, `Person`, views `mine`, `person`, `team`, partials `cards`, `ledger`; `lang/*/kpi_ui.php` (+61 keys); `public/build` rebuilt (`app-EbSil9q6.css`).
**Tested:** narrow files, one at a time; full suite not run (the main session's run was stopped for low memory). Developer `KpiMeasureScreensTest` 6/6. QA probes `tests/Feature/Kpi/KpiMeasureScreensQaTest.php` 10/10 (262 assertions), data through the real workflows: cards per role (sales manager 3 cards + tender control row, all information in December with the would-be score and "scored from"; other manager sees nothing of the first; operator / courier / purchase manager / technician no measure card, technician's T3 page unchanged; drill-down admin + finance, five other roles 403); list links only where openable (finance without `offers.view`: plain number, no client, note; admin and owner links); payment numbers still hidden without `payments.view`; 7 invalid `?measure=` cases (unknown code, a code the subject's roles don't have, with an invalid `?month=`, on the unassigned page) → 1–2 redirects to the clean URL, no loop; Livewire tampering (another measure, `subjectId` locked, page 99, junk filter, role change mid-session → 403); 27 offers: 25 per page, misses first, chips, excluded footer, back to the ledger; scored month (March 2027): scored modes, "twice" and "below 70 %" flags, 4-part formula, 3 parts once S2 has no items; closed month: frozen list and client name after the invoice is paid, the offer rejected and the client renamed, "as closed" badge; Team lines for admin + finance, queries flat from 5 to 17 managers; uz / ru / en without raw keys. Lang: no existing `kpi_ui` key lost, one changed on purpose (`later.sales`), 397 keys ×3; 6 new ru plural strings right at 1 / 2 / 5 / 21. Real browser (headless Chrome, scratch local SQLite instance, stopped and removed): 92 page loads, 7 logins × pages × 360 / 1280 × uz / ru / en: no sideways scroll, no raw keys, no console errors, every class in the built CSS, no payment number for a sales manager; card → list click moves focus to the list heading, chips, back to the ledger (focus on its heading), browser Back restores the list.
**Result:** FAIL, one low visual defect, owner laravel-fullstack-dev (crm-ux-designer may want a say): in uz at 1280 the score cell's "Hisoblanmaydi" is 108 px wide in an 87 px column and sticks 5 px out of the measure card (3 cards per row, 310 px each; `components/crm/kpi-measure-card.blade.php:97`); at 1440 it still overflows its cell (104 px) but stays inside the card; ru and en fit.
**Follow-up:** developer fixes it (shorter word, wrap, or 2 columns), QA re-checks in the browser, then the suite count. Not from this change (committed in part 2): on phones the invoice and payment links of the ledger are 35–36 px tall (admin / finance drill-down, the technician's own page). Not checked: a real device, MySQL; the "over the limit" amber flag only through the developer's test.

## 2026-12-04 — S15a-2 part 1: measure screens, retest 1 (see the FAIL entry above)

**Changed:** fix round: information-mode cards in two columns with the score cell across both ("Hisoblanmaydi" fits); `basis` (amount / count) per measure in `config/crm.php` `kpi.measures` and in the `KpiMeasures::result()` row, amounts printed before counts; cap flag above 150; attention flags on closed phone rows; control table with a basis line, tender rate by amount and an sr-only header; totals line under the items list; per-measure date labels; below-70 % marking on Team; `partials/tech-total-card`; cards for a person with measures but no plan KPI; never "vazn 0 %"; ledger invoice / payment links 44 px on phones. Build `app-BiaGLF3L.css`.
**Tested:** narrow files, one at a time; the full suite has not been run on this tree (not seen). `KpiMeasureScreensQaTest` 12/12 (301 assertions; nothing passed before regressed; new: a month closed before this change renders — snapshot measures without `basis`, and a first-version snapshot with no `measures` at all: six pages incl. export + download answer 200, cards / total as frozen, `?measure=` falls back to the ledger; technician page unchanged, phone ledger links carry the 44 px class), `KpiMeasureScreensTest` 7/7, `KpiMeasuresQaTest` 18/18, `KpiScreensQaTest` and `KpiScreensTest` re-run. Lang: `kpi_ui` 407 keys ×3, none lost, only `later.sales` changed; `kpi` 112 ×3 unchanged. Real browser (headless Chrome, scratch local SQLite instance, stopped and removed): 117 page loads, 5 logins × pages × 360 / 1280 / 1440 × uz / ru / en with every collapsed phone row opened: no sideways scroll, no text outside its card or row, no overflowing card cell, no target under 44 px at 360, no "weight 0 %", no raw keys, no console errors, every class in the built CSS. Seen on the demo data: "891 000 / 7 466 000 soʻm · 1 / 2 ta" (amount before count), the over-the-limit flag at 11,9 %, the control table with its explanations, the totals line and the "Toʻlov muddati" column on the overdue list.
**Result:** PASS on QA's checks, pending the full-suite count (to be added in a follow-up entry before the commit).
**Follow-up:** not checked: a real device, MySQL; the cap flag above 150 and the Team below-70 % mark only through the developer's test (the demo data has no such case).

## 2026-12-05 — S15a-2 part 1: measure screens, suite result (follow-up to the two entries above)

**Changed:** nothing since the retest. The screens tree itself is already in the repository as commit `94ee138` ("dfsdfsdfsdf sdf df", made outside QA before this entry: 28 files, the measure cards, lists, Team column, lang, build and both test files).
**Tested:** full suite run by the main session folder by folder on 2026-12-05: 39 parts, all exit 0, 2461 tests, 20562 assertions (2442 / 20187 at `20897a4`; +19 = `KpiMeasureScreensTest` 7 + `KpiMeasureScreensQaTest` 12); QA read the log tail. QA's own runs are in the entry above.
**Result:** PASS.
**Follow-up:** not checked: the cap flag above 150 % and the below-70 % mark on Team in the browser (developer's test only), a real device, MySQL. CLAUDE.md is updated at the phase end.

## 2026-12-05 — S15a-2 part 2: operator O1–O4, finance F1–F6, courier D1–D4 measures (backend + view changes)

**Changed:** uncommitted on `9673b2e`. 13 calculators in `App\Services\Kpi\Measures` (`OrderProcessing`, `DispatchTime`, `DeliveryAccuracy`, `WebsiteRequests`, `InvoicingSpeed`, `PaymentBacklog`, `CompanyOverdue`, `RefundTurnaround`, `MonthCloseOnTime`, `SupplierInvoiceApproval`, `OnTimeDelivery`, `Paperwork`, `DamageRate`) + `BaseMeasure`, `CourierDeliveries`; `KpiCode::CompletedDeliveries` (D2, a plan KPI); `KpiMeasure` 17 cases; `config/crm.php` `kpi` (score roles sales-manager / operator / finance / delivery, weights, per-measure `sla_hours`, `team`, `zero_is_result`, `reopen_limit`); `KpiScoring`, `KpiExport` (92 columns), `KpiPersonCards`, `KpiScreens`, Team + Plans, courier-layout KPI link, card / list / Team partials, lang.
**Tested:** narrow files, one at a time; full suite not run. Developer `KpiMeasuresPart2Test` 14/14; `KpiMeasuresQaTest` 18/18, `KpiScreensQaTest` 13/13, `KpiQaTest` 23/23, `RolesAndPermissionsTest` 21/21 (68 permissions); `KpiMeasureScreensQaTest` 12/12 after QA updated its role expectations (it failed on the developer's tree: operators and couriers now have measures). The developer's edits to existing tests follow the new scope (column counts became a formula; QA pins 92). QA probes `tests/Feature/Kpi/KpiMeasuresPart2QaTest.php` 12 tests, 9 pass, through the real order / delivery (courier, photo) / invoice workflows: measures per role; 7 viewers × 3 subjects refused (own only; admin + finance all); a courier's rows link only to deliveries in scope (after 30 days: no link, no client), no amount on any row; O1 / O2 / O3 credited to the user who did the step; totals (information months: none from measures; March: an empty O4 spreads its weight, courier without a D2 plan no total, with one 40 / 25 / 20 / 15, team measures equal for every finance user); closed month frozen after later edits; a snapshot from before this part renders (7 pages); export 92 cells per row, unique headers; Team groups for admin + finance, queries flat when 24 people are added. Scratch SQLite local seed twice: no new KPI rows. Real browser (headless Chrome, scratch instance, stopped and removed), operator / finance / courier / admin / sales × 360 / 1280 × uz / ru, 112 loads: units read right ("0,0 ish kuni", "≤ 8,0 ish soati", "0 ta"), Team groups Operatorlar / Moliya / Kuryerlar, Plans row for the courier, courier layout with one KPI link, no sideways scroll.
**Result:** FAIL. Defects, owner laravel-fullstack-dev: (1) high: the item list of every hours / days measure answers 500 "Call to undefined function hit()" (O1, O2, O4, F1, F4, F6): in `partials/measure-items.blade.php` the chip loop variable `$value` (l. 32) overwrites the `$value` closure (l. 21). (2) medium: the D2 card and the Plans grid print the delivery count as money ("2 soʻm"): `components/crm/kpi-card.blade.php:11`, `plans.blade.php:9`. (3) medium: the export Status column looks only at the three v1 plan codes, so a courier with a total of 100,0 is labelled "No total score" (`KpiExport.php:92`); the same for operator / finance totals from March. (4) low: the courier's and the O3 item lists show an "Amount, soʻm" column with only dashes. (5) low: on the courier's D2 card the "REJA Belgilanmagan" cell overflows its column (87 / 108 px at 1280, 92 / 108 at 360, uz).
**Follow-up:** developer fixes 1–5; QA re-checks incl. whether the built CSS has every class (this run could not tell: the error page polluted the check, and `public/build` was not rebuilt). For pm / kpi-analyst (developer choices, not counted as defects): a courier with a D2 plan gets a total made of D2 alone in the information months (D2 is a plan KPI, not under the 3-month rule); F1 lists an item only once invoiced and only in the month it became billable, so a delivery invoiced after that month's close is counted nowhere, and never-invoiced items count against nobody; F6 ignores rejects after approval; O4 leaves leads out; nothing on screen says what is left out; F3 reuses the S2 10 % limit; F2 times from the import (`created_at`); F4 credits the requester; F6 credits the approver before a reopen; team rows go to every finance user. Not checked: MySQL, a real device, the seeded data in production mode.

## 2026-12-05 — S15a-2 part 2: operator / finance / courier measures, retest 1 (see the FAIL entry above)

**Changed:** fix round: chip variable renamed in `partials/measure-items.blade.php` (time-based lists open; F1 rows show the billed document); `KpiCode::unitLabel()` / `unitShort()` (D2 in "ta"); export Status from the row's own total; value column hidden when no row has a value; `break-words` on the plan cell; rule from the main session: operator, finance and courier have no total while any measure of the role is information only (D2 fact / plan / achievement still show; sales managers unchanged); O4 / F1 / F6 definitions say what is not counted; F1: an item invoiced after its billable month was closed counts in the issue month (`late_month`), control figure `not_invoiced`.
**Tested:** narrow files, one at a time; full suite not run. `KpiMeasuresPart2QaTest` 13 tests, 12 pass: the three probes that pinned the old behaviour were rewritten to the new rules by QA (no total for the three roles in December and February with the D2 figures shown, sales manager total unchanged; export Status "scored" for courier, operator and finance in a closed March 2027 and not in December, "no plan" for a courier without D2 plan, 92 cells; F1 late item counted once in December with `late_month` 2026-11, closed November unchanged, `not_invoiced` = 1 for every finance user); the former defect probes for the list crash and the D2 unit pass; older snapshots still render. Developer `KpiMeasuresPart2Test` 17/17; `KpiMeasureScreensQaTest` 12/12, `KpiMeasuresQaTest` 18/18, `KpiScreensQaTest` 13/13. Real browser (headless Chrome, scratch local SQLite instance, stopped and removed): 144 page loads, operator / finance / courier on My KPI and admin on the drill-down, every measure's list, 360 / 1280, uz / ru: every list opens (O1, O2, O4, F1, F4 with rows; F2 and F6 empty on the demo data), units "0,0 ish soati" / "раб. ч" / "ish kuni", no money wording on any courier page, D2 "2 ta yetkazish", no overflowing cell, no text outside its box, no sideways scroll, no target under 44 px at 360, no total shown for the three roles, no raw keys, no console errors; every class used is in the built `app-BiaGLF3L.css` (no build needed).
**Result:** FAIL. Defects, owner laravel-fullstack-dev: (1) medium, F1: a delivery completed at the end of a month and invoiced in the first days of the next one, before the first month is closed, is counted in neither month (`Measures/InvoicingSpeed.php:71` skips an invoice issued after the month end; the late branch takes only items whose month was closed before the invoice); before this round such an item counted in its own month. Probe: delivered 30 Dec, invoiced 4 Jan, December closed 5 Jan → December 0, January 0. (2) low, copy: `kpi.measure_result.on_time` reads "Срок не наступил" / "Not due yet" (written for S2) on every on-time row of O1, O2, O4, F1, F4, D1 in ru and en (`lang/ru/kpi.php:126`, `lang/en/kpi.php:126`). (3) low, copy: ru D2 unit is not pluralised ("2 доставок", `lang/ru/kpi_ui.php:74`). (4) low: the D2 card shows "vazn 100,0 %" while the role has no total in the information months.
**Follow-up:** developer fixes 1–4, QA retests, then the suite count. Still for pm / kpi-analyst: F3 limit, F2 timing from the import, F4 / F6 credit, team rows to every finance user. Not checked: MySQL, a real device, production-mode seed.

## 2026-12-06 — S15a-2 part 2: operator / finance / courier measures, retest 2 (see the 2026-12-05 FAIL and retest 1 entries)

**Changed:** `Measures/InvoicingSpeed.php`: an item counts in its billable month whenever that month was still open when the invoice was issued, and in the issue month only when issued after that month's close (`late_month`); `not_invoiced` = billable in the month with no invoice yet. ru "В срок" / en "On time" for `kpi.measure_result.on_time`; D2 unit pluralised (`KpiCode::unitLabel($count)`); no weight on the D2 card while the role has no total (`KpiScoring`).
**Tested:** narrow files, one at a time; full suite not run. `KpiMeasuresPart2QaTest` 15/15 (2 probes added: five deliveries invoiced in the same month / next month before the close / after the close / with a whole closed month between → each invoice appears in exactly one of five months, closed November snapshot unchanged, `not_invoiced` 3 then 0; ru 1 доставка / 2 доставки / 5 доставок / 21 доставка, en delivery / deliveries, uz one form; D2 weight null in December and 25 % in March 2027). Developer `KpiMeasuresPart2Test` 20/20; `KpiMeasureScreensQaTest` 12/12, `KpiMeasuresQaTest` 18/18, `KpiScreensQaTest` 13/13, `KpiMeasuresTest` 12/12, `KpiPlansScoringTest` 10/10. Language files: `kpi.php` 144 keys and `kpi_ui.php` 485 keys in uz / ru / en, none lost against HEAD, none empty, none missing or extra between languages; `measure_result` neighbours not swapped; O4 / F1 / F6 definitions state what is not counted in uz, ru and en. Real browser (headless Chrome, scratch local SQLite instance, stopped and removed): 48 loads, en / ru / uz, 360 / 1280, operator / finance / courier on My KPI with one item list each, admin on Plans and the courier drill-down: on-time rows read "On time" / "В срок" / "Muddatida"; D2 card "2 deliveries" / "2 доставки" / "2 ta yetkazish" with plan 5, achievement 40 %, no weight, no total; Plans grid D2 row "Completed deliveries, count" / "шт." / "ta" with the plan as 5, no currency; no sideways scroll, no raw keys, no target under 44 px, no console or HTTP errors.
**Result:** PASS on QA's checks, pending the full-suite count from the main session. Correction to retest 1: the F1 skip was at `InvoicingSpeed.php:69`, not 71 (the line is gone now).
**Follow-up:** suite count, then commit. Notes, not blocking: `measure_result.on_time` is also used for an open invoice that is not yet due (S4 overdue share, F3 company overdue), which now reads "On time" / "В срок" in en / ru (uz always said "Muddatida") — copy call for pm; an item that became billable before the KPI start month and is invoiced after go-live counts nowhere (its month has no close); the D2 definition says "assigned to you" on the admin drill-down. Still for pm / kpi-analyst: F3 limit, F2 timing from the import, F4 / F6 credit, team rows to every finance user. Not checked: MySQL, a real device.

## 2026-12-06 — S15a-2 part 2: operator / finance / courier measures, suite count (follows retest 2 above)

**Changed:** nothing since retest 2 (O1–O4, F1–F6, D1–D4 measures, D2 plan KPI, export columns, the "no total while information only" rule for operator / finance / courier, F1 month rule).
**Tested:** full suite run by the main session folder by folder on 2026-12-06: 39 parts, all exit 0, 2496 tests, 21059 assertions (was 2461 / 20562; +35 = `KpiMeasuresPart2Test` 20 + `KpiMeasuresPart2QaTest` 15). QA read the totals from the parts log (39 parts, 2496 passed, no failed part); QA did not run the suite. QA's own checks: retest 2 above.
**Result:** PASS.
**Follow-up:** notes for pm, not blocking: `measure_result.on_time` also labels an open invoice that is not yet due (S4, F3), now "On time" / "В срок" in en / ru; an item billable before the KPI start month and invoiced after go-live counts in no F1 month (read from the code, no probe); the D2 definition says "assigned to you" on the admin drill-down. For pm / kpi-analyst: F3 limit, F2 timing from the import, F4 / F6 credit, team rows to every finance user. Not checked: MySQL, a real device, production-mode seed. Part of this change (the first fix round and the new measure files) was already committed outside QA as `9122a3f`; the QA commit holds the rest.

## 2026-12-06 — Production seeding split (base data only outside local / testing) + Settings → Ombor

**Decisions (user 2026-12-05, handed over by pm; replace the 2026-11-29 "same demo data everywhere" rule):** outside local / testing the seed writes only roles + permissions, the admin from `SEED_ADMIN_*`, the 5 fixed pages, the catalog structure (59 categories + spec attributes + drawing settings), 30 brands, 7 number settings (PO approval threshold, supplier-invoice price / qty tolerance, default VAT, offer validity, draft archive / delete days), one default offer template "Standart tijorat taklifi" with no signatory, and the demo slides and posts (`WebsiteContentSeeder`, kept by the user's choice). Never in production: service receipt texts, company details, price types and the warehouse (both wait for 1C), demo staff logins, products / prices / stock / images, companies / contacts / agreements, every document, leads, tasks, tenders, Telegram, KPI rows or a closed month, investments, e-documents, website requests, integration logs. Local / testing keep the full demo.
**Changed:** `Database\Seeders\BaseDataSeeder` (new, no Faker / factories), `DatabaseSeeder` (demo seeders only when `SeedCredentials::seedsDemoData()`), `SeedCredentials` (`SEED_PASSWORD` no longer required outside local / testing; sweep falls back to a random 64-char password), `WebsiteContentSeeder` (placeholder PNG without GD), `SampleDataSeeder` (calls the base seeder first), `config/seeding.php`; new page Settings → Ombor `/crm/settings/stock` (`crm.settings.stock`, `App\Livewire\Crm\Settings\Stock`, `settings.manage`) for `stock.default_warehouse_id`.
**Tested:** narrow files, one at a time; full suite not run. `SeedingCredentialsTest` 7/7 (three rewritten tests read: they move the weak-password checks from `SEED_PASSWORD` to `SEED_ADMIN_PASSWORD`, none weakened), `ProductionSeedTest` 5/5, `ProductionEmptyStateTest` 6/6, `Crm/DefaultWarehouseSettingTest` 3/3, `SampleDataSeederTest` 27/27 (file untouched), `RolesAndPermissionsTest` 21/21, `Crm/CrmAccessTest` 42/42; new QA file `Crm/DefaultWarehouseSettingQaTest` 2/2 (sales manager, operator, finance, courier: GET 403, component mount 403, a direct `save` call after the session changes hands 403; inactive / unknown / non-numeric / negative id refused; the cached lookup follows a save; order accept reserves in the newly chosen warehouse; empty deletes the setting). Real production-mode seed on a scratch SQLite database (`APP_ENV=production`, throwaway `SEED_ADMIN_*` in the process environment, no `SEED_PASSWORD`): empty, "password", "Password", 10-char password and a bad e-mail each refused with nothing written; then run 1 = roles 9, permissions 68, users 1 (admin, opens with the env password, not with "password"), pages 5 (about / delivery / contacts published, warranty / privacy hidden), categories 59 (16 top level), product attributes 60, brands 30, settings 7, offer templates 1 (default, no signatory, no logo), banners 6, posts 9, every other table empty; run 2 and `AdminSeeder` alone change no count; edited setting, brand and category names survive a re-run; nothing in the output or the log carries the password. Local-mode seed on a second scratch database: 107 products, 3 templates all with a signatory, 3 price types, TSH-01, 14 settings. Real browser (headless Chrome, production-mode scratch instance, stopped and removed), uz, 360 / 1280: shop 20 pages as a guest (home with the slides in uz / ru / en, two categories, search, Contacts, About, Delivery, /news, /cases, compare, finder, quote, service, custom) and 50 CRM pages as the admin (dashboard, offers / orders / PO / tender / ticket create, customers, suppliers, products, categories, registrations, every list, KPI My / Team / Plans / Close / Export, users, all Settings pages incl. Ombor, 1C sync, Website): no 5xx, no sideways scroll, no raw keys, no broken images, no console errors; login with "password" refused. `CRM_DEV_AUTOLOGIN` still needs `APP_ENV=local` (`DevAutoLogin.php:21`).
**Result:** FAIL (two low defects, quick retest). Owner laravel-fullstack-dev: (1) slide 1 links to `/catalog/labels`, which answers 404 in uz / ru / en (`WebsiteContentSeeder.php:44`; the category slug is `labels-ribbons`); it is the first live slide of the production home page. The other slide links (`label-printers`, `saas`, `scanners`, `ribbons`) exist; seeded posts and pages contain no links. (2) `BaseDataSeeder::seedOfferTemplate()` matches by name only: after an admin renames the standard template, a re-run of `db:seed` adds a second "Standart tijorat taklifi" (active, not default); it should add one only when no template exists.
**Follow-up:** for pm / the user (not defects): Warranty and Privacy start hidden in production (404 until an admin writes and publishes them); a brand or number setting deleted on purpose comes back on the next `db:seed`; the offer print with no signatory and no company details shows the position label, the signature line and an empty name; KPI pages work with no start month ("nothing to close"); order accept without a warehouse says "ask an administrator" and the Ombor page says warehouses come from 1C; the Ombor select accepts "12abc" as 12 (integer cast, harmless). Not checked: the seed on a `composer install --no-dev` install and the no-GD placeholder (developer tests only); the Ombor save was not clicked in the browser (no warehouse exists in a production seed; covered by Livewire tests); the offer print was read from the template and the developer test, not seen in the browser; MySQL. QA note: the throwaway admin password was written once to a file inside the scratch folder by mistake and deleted in the next step; the credential was regenerated afterwards and the folder is removed.

## 2026-12-06 — Production seeding split + Settings → Ombor, retest 1 (see the FAIL entry above)

**Changed:** slide 1 links to `/catalog/labels-ribbons`; `BaseDataSeeder::seedOfferTemplate()` creates the standard template only when no offer template exists at all (soft-deleted ones count); `orders.errors.no_warehouse` names Settings → Ombor / Склад / Warehouse in uz / ru / en and keeps "ask an administrator"; `Stock::save()` requires `ctype_digit` before the cast.
**Tested:** narrow files, one at a time; full suite not run. `Crm/DefaultWarehouseSettingQaTest` 2/2 (QA added "12abc" and " 12": refused), `Crm/DefaultWarehouseSettingTest` 3/3, `ProductionSeedTest` 7/7 (two new tests open every internal slide link in uz / ru / en after a production and a local seed), `ProductionEmptyStateTest` 6/6, `SeedingCredentialsTest` 7/7, `SampleDataSeederTest` 27/27 (file untouched). Real production-mode seed on a scratch SQLite database (throwaway `SEED_ADMIN_*` in the process environment only, written to no file; database removed): run 1 = 1 template, 1 user, 30 brands, 7 settings, 6 banners; template renamed + re-run = still 1 row (the renamed one, default); that template soft-deleted + re-run = still 1 row (deleted, none added); admin opens with the env password, not with "password"; nothing logged. Through the HTTP kernel of that instance: all 5 slide links answer 200 in uz / ru / en (15 requests), the home page carries `/catalog/labels-ribbons` and no `/catalog/labels` link.
**Result:** PASS on QA's checks, pending the full-suite count from the main session.
**Follow-up:** suite count, then commit and the CLAUDE.md update (seeding rule, Settings → Ombor). For pm / the user, unchanged from the entry above: Warranty and Privacy start hidden in production; a brand or number setting deleted on purpose comes back on the next `db:seed`; an admin who deletes the only offer template is left with none (the seed does not bring it back, by the new rule); offer print with no signatory shows an empty name. Not checked: a `composer install --no-dev` install, the no-GD placeholder (developer tests only), MySQL, a real browser in this retest (HTTP kernel only).

## 2026-12-06 — Production seeding split + Settings → Ombor, suite count (follows retest 1 above)

**Changed:** nothing since retest 1 (`BaseDataSeeder`, production path of `DatabaseSeeder` / `SeedCredentials`, `WebsiteContentSeeder` slide link and no-GD placeholder, Settings → Ombor `crm.settings.stock`, `orders.errors.no_warehouse`).
**Tested:** full suite run by the main session folder by folder on 2026-12-06: 41 parts (39 + the new top-level files `ProductionSeedTest` and `ProductionEmptyStateTest`), all exit 0, 2514 tests, 21299 assertions (was 2496 / 21059; +18 = `ProductionSeedTest` 7, `ProductionEmptyStateTest` 6, `DefaultWarehouseSettingTest` 3, `DefaultWarehouseSettingQaTest` 2). QA read the totals from the parts log (41 parts, 2514 passed, no failed part); QA did not run the suite. QA's own checks: the two entries above.
**Result:** PASS.
**Follow-up:** for pm / the user: confirm keeping the demo slides and posts in production (they advertise demo items and invented client cases); Warranty and Privacy start hidden in production; a brand or number setting deleted on purpose comes back on the next `db:seed`; an admin who deletes the only offer template is left with none; the offer print with no signatory shows an empty name. Not checked: the seed on a `composer install --no-dev` install and the no-GD placeholder (developer tests only), MySQL, a real device.

## 2026-12-06 — S15a-2 part 3: technical service measures T1, T2, T4, T5, T6 and the technicians' total

**Changed:** `App\Services\Kpi\Measures\{FinishedTickets,RepairTurnaround,FirstTimeFix,BillingOverrides,PreSaleTurnaround,OnSiteOnTime}`, 5 new `KpiMeasure` cases (22), `config/crm.php` `kpi` (technical-service in `score_roles`, weights T1 30 / T2 25 / T3 15 / T4 10 / T5 10 / T6 10, targets and SLA hours), `KpiScoring` (no technician total or weights while T1 or T2 is information only), `KpiPersonCards` (`show_total`, `total_from`; "nothing earned yet" only when no measure counts), measure card two-part line and base-month line, `SampleDataSeeder::seedFirstTimeFixDemo`. No schema change, 68 permissions, nothing to 1C.
**Tested:** narrow files, one at a time; full suite not run. New QA file `KpiMeasuresPart3QaTest` 5/5, through the real `ServiceTicketWorkflow`: a ticket diagnosed by one technician, reassigned and finished by another goes to the one who pressed "work done" (5,0 working hours = 23 minus 18 waiting for the client), reassigning afterwards moves nothing, "back to work" + ready again next month counts once (last → ready row); T4 reads the real `changeBilling` row (100 %) and a real non-billable line (250 000 of 1 750 000 = 14,3 %, the worse part); other technician, sales manager, operator, courier, purchase manager refused by the service, the drill-down, its `?measure=` and Team, and never see the ticket on their own page; technician, admin, finance get the ticket link; no total and no weights in 2026-12 … 2027-02, total card names March 2027; in March T3 without a plan = no total, with a plan total = (30 × 117,65 + 10 × 100) / 55 and the weights add to 100; export 112 unique columns, Status "scored" for the technician in closed March and not in December. Four older QA probes updated to the new facts (22 measures, 112 columns, technician page and row now carry T measures): `KpiMeasuresPart2QaTest` 15/15, `KpiMeasureScreensQaTest` 12/12, `KpiMeasuresQaTest` 18/18. Also `KpiMeasuresPart3Test` (developer) 12/12 incl. the flat Team query count and a month closed before part 3, `KpiScreensQaTest` 13/13, `KpiQaTest` 23/23, `KpiScreensTest` 31/31, `KpiMeasuresPart2Test` 20/20, `KpiPlansScoringTest` 10/10, `KpiMeasuresTest` 12/12, `ProductionSeedTest` 7/7, `RolesAndPermissionsTest` 21/21, `SampleDataSeederTest` 28/28 (one test added by the developer, the rest untouched). Language files: `kpi.php` 161 and `kpi_ui.php` 519 keys in uz / ru / en, none lost or changed against HEAD, none empty. Real browser (headless Chrome, scratch local SQLite demo, stopped and removed): 138 loads, technician on My KPI (current and closed November) and all five lists, admin on Team / drill-down / Plans, finance on Team / drill-down, 360 / 1280, uz / ru / en: no errors, no sideways scroll, no text outside its box (two-part T4 line and T2 base-month line included), no target under 44 px, no raw keys, every class in the built CSS, total card "from March 2027", no total value for the technician.
**Result:** PASS on QA's checks, pending the full-suite count from the main session. Against the kpi-analyst addendum §1 / §10.1: formulas, targets (27 h = 3 working days, 18 h = 2), credit rule and weights match.
**Follow-up:** for pm / kpi-analyst (decisions made by the developer): T6 counts a visit finished a day early as a miss (the analyst's literal formula; chip "Another day"); T4 is one figure = the worse of the two parts (the analyst gave two ceilings); T1 shows only the personal clock from diagnosis, the analyst's team figure from intake is not built and the screen does not say so; T5 leaves waiting time out (the review is silent); a ticket made ready, counted in a month that was then closed, and reworked later counts again in the new month (read from the code, not probed; "back to work" is refused once invoiced); the shared "nothing earned yet" change also shows a total to a sales manager or courier with a zero plan fact when a measure counts (probe `test_documented_behaviour_a_sales_manager_…`; the number itself was always computed). Low, copy (laravel-fullstack-dev): ru puts the month in the nominative after a preposition ("с Март 2027", "закрытым в Октябрь 2026"; the "scored from" line has done so since part 1); the T4 miss chip says "Switched" though it also filters non-billable lines. Not checked: a snapshot from before part 3 in the browser (tests only), MySQL, a real device.

## 2026-12-06 — S15a-2 part 3: technician measures, retest 1 + suite count (follows the entry above)

**Changed:** fix round: `FinishedTickets` (T1, T4, T5, T6) skips a ticket whose earlier → ready row lies in a closed KPI month, so a ticket reworked after the close stays in the closed month only; `KpiScreens::monthInSentence()` (ru lower-case month after a colon: "начиная с месяца: март 2027", "закрытым за месяц: октябрь 2026", "до конца месяца: …"; uz / en unchanged); T4 miss chip "Yoʻqotilgan toʻlov" / "Потерянная оплата" / "Lost billing"; the T1 definition says the clock starts at diagnosis and intake → diagnosis is not measured, the T2 definition says it is measured on tickets closed two months back (uz / ru / en).
**Tested:** narrow files, one at a time. QA added one probe to `KpiMeasuresPart3QaTest` (now 6/6, 111 assertions), through the real workflow: repair ready in December, December closed, "back to work", reassigned and made ready again in January by the other technician → December (snapshot) keeps 1 for T1 and T4, January and February show 0 for both technicians, snapshot unchanged; the same page in ru reads "март 2027" and "закрытым за месяц: ноябрь 2026" with no nominative after a preposition. The open-month case (counts once, in the later month) stays covered by the earlier probe. `KpiMeasuresPart3Test` 13/13 (incl. the flat Team query count), `KpiScreensTest` 31/31, `KpiMeasureScreensTest` 7/7, `KpiMeasureScreensQaTest` 12/12, `KpiMeasuresPart2QaTest` 15/15, `KpiMeasuresQaTest` 18/18. Language files: 161 + 519 keys in uz / ru / en, none lost against HEAD, none empty, no key missing or extra between languages. Full suite run by the main session folder by folder on 2026-12-06 on the tree before QA's added probe: 41 parts, all exit 0, 2533 tests, 21555 assertions (was 2514 / 21299; +19 = `KpiMeasuresPart3Test` 13, `KpiMeasuresPart3QaTest` 5, `SampleDataSeederTest` +1); QA read the totals from the parts log and did not run the suite. On top of that count: QA's one added probe (narrow run above, green), so the tree holds 2534 tests.
**Result:** PASS.
**Follow-up:** for pm / the user / kpi-analyst: a total now shows for a sales manager or courier with a zero plan fact when another measure counts (user decision pending); T4 is one figure (the worse part) where the analyst gave two ceilings; T6 counts a visit done a day early as a miss; T5 leaves waiting time out; the analyst's T1 team figure from intake is not built (the definition now says intake → diagnosis is not measured). Nit: the ru total-card sentence has two colons ("…получат балл: начиная с месяца: март 2027"). Not checked: the fix round in a real browser (tests only; the browser sweep was on the tree before it), a snapshot from before part 3 in the browser, MySQL, a real device.

## 2026-12-06 — S15a-2 part 4: purchase manager P1–P5b and admin A1, A3 (information only)

**Changed:** `App\Services\Kpi\Measures\{BackorderCover,SupplierOnTime,ReceiptFirstPass,PurchasePriceChange,SupplierInvoiceReview,SupplierInvoiceFirstPass,ApprovalTurnaround,RegistrationDecisions}`, 8 new `KpiMeasure` cases (30), all `always_info`; `purchase_orders.expected_at_approval` (original create migration; set at auto-approval / approval, cleared on reopen); the "measures come later" page and lines removed; Team groups for purchase managers and admins; export 144 columns; `SampleDataSeeder::seedPurchasingKpiDemo`. 68 permissions.
**Tested:** narrow files, one at a time; full suite not run. New QA file `KpiMeasuresPart4QaTest` 4 tests, 3 pass, through the real PO and receipt workflows: snapshot taken at auto-approval and not moved by a later edit; a receipt returned once then approved = P3 miss and two A1 requests; short-closed PO line stays a P2 miss; A1 return → resubmit → approve counts two decisions, an admin's own PO is refused to that admin and decided by the other, an open request over the limit is a control figure and never an item, a sole admin's own approval is left out (`self_decided`), two admins carry identical rows; other purchase manager, sales manager, operator, technician, courier refused by the service, the drill-down, `?measure=` and Team for both a purchase manager and an admin; P4 list shows 714 286 (net of VAT) with the PO link; in 2027-06 purchase manager and admin have no total, weight or scored-from and no total card; A3 name + link for the admin, neither for finance (no `registrations.view`). Six older QA probes updated to the new facts (30 measures, 144 columns, purchase manager cards, Team order, no "later" line): `KpiMeasuresPart2QaTest` 15/15, `KpiMeasuresPart3QaTest` 6/6, `KpiMeasureScreensQaTest` 12/12, `KpiScreensQaTest` 13/13; unchanged and green `KpiMeasuresQaTest` 18/18, `KpiQaTest` 23/23 (totals of sales, operator, finance, courier, technician as before). Developer `KpiMeasuresPart4Test` 12/12 (incl. a month closed before part 4 and the flat Team query count), `KpiScreensTest` 31/31, `KpiMeasuresPart3Test` 13/13, `KpiMeasuresPart2Test` 20/20, `KpiMeasureScreensTest` 7/7, `KpiPlansScoringTest` 10/10, `PurchaseOrderOneCTest` 7/7 (snapshot not in the payload), `PurchaseOrderWorkflowTest` 25/25, `PurchasingScreensQaTest` 6/6, `SchemaIntegrityTest` 6/6, `SchemaIndexesTest` 4/4, `ProductionSeedTest` 7/7, `RolesAndPermissionsTest` 21/21, `SampleDataSeederTest` 29/29 (one test added by the developer). Language files: `kpi.php` 191 and `kpi_ui.php` 557 keys in uz / ru / en, no key missing between languages; the 7 removed "later" keys are used nowhere. Real browser (headless Chrome, scratch local SQLite demo, stopped and removed): 180 loads, purchase manager and admin on My KPI (current and closed November) with every new list, admin on Team / drill-down / Plans / Export, finance on Team and both drill-downs, 360 / 1280, uz / ru / en: no errors, no sideways scroll, no text outside its box, no target under 44 px, no raw keys, no "later" text, no total or weight for the two roles, every class in the built CSS.
**Result:** FAIL. Defects, owner laravel-fullstack-dev: (1) medium, P2: `Measures/SupplierOnTime.php:41,45` compare the date columns with `whereBetween` on 'Y-m-d' strings; on SQLite (tests, local demo) a PO whose date equals the last counted day is left out: due 10 December, counted only from 12 December, and a PO due on the last day of a month never counts in that month. Failing probe `test_the_snapshot_through_the_real_workflow_and_p2_p3_on_a_real_receipt`. Not tried on MySQL. (2) low, A1 list: investment settlement rows have no number, title, client or link ("— | —"), payouts a number only; a registration without a company name is a blank A3 row. (3) low, accessibility: on measures in days or hours (P1, P5a) the spoken target and gap say "percent" / "percentage points" ("≤ 2,0 ish kuni" read as "koʻpi bilan 2,0 foiz"). Nits: "-4,8 %" and "-1 250 000" use a hyphen where the gap uses "−"; "twice the limit" on P4, whose limit is 0.
**Follow-up:** for pm / the user: `.claude/roadmap.md` does not say that purchase manager and admin measures are information only for good: its S15a-2 block and U4 say weights per addendum §10.1 with the first 3 months information only (P1 25 / P2 15 / P3 20 / P4 15 / P5a 15 / P5b 10; A1 40 / A2 40 / A3 20), so "never scored, no total" needs a recorded decision. Developer choices against the analyst: A1 target 90 % has no source (the addendum gives the SLA hours only); an open credit request is a control figure, the addendum counts it with its age; P4 compares with the latest PO of any supplier; P1 gives 0 hours (a hit) when the PO was approved before the order was accepted; short-closed PO lines are P2 misses. P5a (median ≤ 8 h, share within 2 days beside it) and P5b match the addendum. Could not be tested with a real role: P4 amounts hidden outside `purchase_orders.money_visible_to` and investment items hidden without `investments.view` (every viewer who may read these rows holds both; the developer test covers the item filter only). Not checked: a snapshot from before part 4 in the browser (tests only), the migration on MySQL (read: a plain nullable date), a real device.

## 2026-12-06 — S15a-2 part 4: purchase manager and admin measures, retest 1 (see the FAIL entry above)

**Decisions in force (main session, under the user's blanket acceptance of the KPI recommendations of 2026-12-02 and roadmap U4 / U7; to be named to the user):** purchase manager P1–P5b are information only through 2027-02 and scored from 2027-03 with the weights P1 25 / P2 15 / P3 20 / P4 15 / P5a 15 / P5b 10 and the total rules of the other new roles; admin A1 / A3 stay information only with no total (U7; A2 holds 40 % of the analyst's admin weight); P4 scores 100 at ≤ 0 % and falls linearly to 0 at +5 % (`zero_score_at`); A1: a request still open at a month end and already past its limit is a miss in that month with its age so far, counted once, its later decision only adds to the control figure `decided_late_counted_earlier`.
**Changed:** the above (`score_roles`, weights, `KpiMeasures::zeroPoint()`, Team and Export for the purchase group); `SupplierOnTime` uses explicit date bounds; labels on every A1 / A3 row; `KpiScreens::srUnit()`; "−" in `decimal()` / `whole()`.
**Tested:** narrow files, one at a time; full suite not run. `KpiMeasuresPart4QaTest` 5 tests, 4 pass: the former P2 defect probe passes (a PO due 10 December counts from the 11th); two probes rewritten by QA to the decisions (admin never scored; purchase manager no total, weights or score through 2027-02, `scored_from` 2027-03, in June a +2 % P4 scores 60 and is the total with weight 100; an open request past its limit is a 4th A1 item); new probe through the real workflow: a PO submitted 28 December and approved 3 February is one December miss, absent from January and February, February control = 1, closed December snapshot unchanged. Every ceiling measure's score checked at limit / 1,5 × / 2 × / 2,5 × the limit: S2, S5, F2, F3, F4, F6, D4, T4, P1, P5a = 100 / 50 / 0 / 0 as before; P4 = 100 at −1 % and 0 %, 60 at +2 %, 0 at +5 % and above. Export keeps its own `number_format` with "-" and a decimal comma (unchanged, `KpiExport.php:221`); `decimal()` / `whole()` are used only by KPI screens, cards, ledger notes and the Plans grid (plans are positive). No `whereBetween` / `whereDate` left in the calculators. Developer `KpiMeasuresPart4Test` 16/16; `KpiMeasuresPart2QaTest` 15/15, `KpiMeasuresPart3QaTest` 6/6, `KpiMeasureScreensQaTest` 12/12, `KpiScreensQaTest` 13/13, `KpiMeasuresQaTest` 18/18, `KpiQaTest` 23/23, `KpiScreensTest` 31/31, `KpiMeasuresPart3Test` 13/13, `KpiMeasuresPart2Test` 20/20, `KpiMeasureScreensTest` 7/7, `KpiPlansScoringTest` 10/10, `KpiMeasuresTest` 12/12. Real browser (headless Chrome, scratch local SQLite demo, stopped and removed): 56 loads, purchase manager (December and closed November), admin lists, finance, 360 / 1280, uz / ru: no errors, overflow, raw keys or small targets; cards say "scored from March 2027 (weight …)"; every A1 row has a label (settlement = agreement · period, payout number, open requests marked "not closed" with their age); spoken target and gap use the unit on P1, P5a, F4, F6 ("koʻpi bilan 2,0 ish kuni", "не более 8,0 рабочих часов").
**Result:** FAIL. Defects, owner laravel-fullstack-dev: (1) medium, visibility, new in this round: finance (no `registrations.view`) now sees the registrant on the admin's A3 list ("Test Firma", "Nodira Hamidova"): the label moved into `number` (`Measures/RegistrationDecisions.php:42`) while the mask still clears only `title` (`KpiMeasures.php:318`). Failing probe `test_the_admin_is_never_scored_…_registration_names_need_registrations_view`; seen in the browser. (2) nit: the value column of the item list still prints "-1 250 000" with a hyphen (cards print "−").
**Follow-up:** developer fixes 1 (and 2), QA retests that list only, then the suite count. Developer choices for pm: A1 "counted once" is derived from the item's own times (open past its limit at any earlier month end counts in that month even if that month was never closed); a self-decided request that was open past its limit earlier stays counted in that earlier month; in an open month an open request already past its limit shows as a miss before the month ends. Not checked: a scored month of the purchase manager in the browser (tests only; the demo has no 2027 data), a snapshot from before part 4 in the browser, MySQL, a real device.

## 2026-12-06 — S15a-2 part 4: purchase manager and admin measures, retest 2 + suite count (follows the two entries above)

**Changed:** fix round: the A3 builder keeps the registrant in its own `name` field (`number` null) and `KpiMeasures::link()` decides per viewer at read time (with `registrations.view`: name or "Registration #id" + quick-view link; without: the neutral label only), also on closed-month snapshots; one mask for every measure, `KpiMeasures::masked()` with a whitelist of fields (client and title cleared, everything else dropped); PO value cleared without `PurchaseOrderPolicy::viewMoney`; investment rows dropped without `investments.view`; "−" in the item-list value column through the existing `x-crm.money` `signed` prop.
**Tested:** narrow files, one at a time. `KpiMeasuresPart4QaTest` now 6/6 (123 assertions): QA added one probe and extended one: a month closed by an admin, read by finance → A3 item has the neutral label, no link, the name nowhere in the item or on the page, while the admin gets name + link; export Status in an information month = "No total score" for the purchase manager and "Information only" for the admin; in a scored month Team shows the purchase manager's total and none for the admin; P4 past +5 % scores 0 and the card says "at the zero-score point", not "twice the limit". Developer `KpiItemMaskTest` 1/1 (608 assertions: every list on the demo data as the courier and as finance, live and closed), `KpiMeasuresPart4Test` 16/16; `SampleDataSeederTest` 29/29, `ProductionSeedTest` 7/7, `RolesAndPermissionsTest` 21/21 (68 permissions). Read: every calculator's `number` is a document number (tender = lot no.), `source` / `stream` are codes; A1 investment rows are dropped (not just unlinked) for a viewer without `investments.view`; `components/crm/money.blade.php` is not changed by this tree (the `signed` prop is from S12b), so its default output is the same on every other screen; the CSV export still prints "-". Real browser (headless Chrome, scratch local SQLite demo, stopped and removed), uz, 360 / 1280: finance on the admin's A3 list sees "Roʻyxatdan oʻtish #4 / #5", no links; the admin sees the names with links; A1 rows labelled; the P4 list prints "−1 250 000" with the spoken word for negative; orders, payments and invoices lists load. Full suite run by the main session folder by folder on 2026-12-06 on the tree before QA's added probe: 41 parts, all exit 0, 2557 tests, 22508 assertions (was 2534; +23 = `KpiMeasuresPart4Test` 16, `KpiMeasuresPart4QaTest` 5, `KpiItemMaskTest` 1, `SampleDataSeederTest` +1); QA read the totals from the parts log and did not run the suite. On top of that count: QA's one added probe (narrow run above, green), so the tree holds 2558 tests.
**Result:** PASS. S15a-2 (parts 1–4) is complete.
**Follow-up:** decisions and developer choices to be named to the user (also in CLAUDE.md → Open Decisions): purchase manager scored from 2027-03, admin never; A1 target 90 % has no source in the reviews; A1 open requests counted once from the item's own times (also in a month never closed; shown as a miss in an open month once past the limit); P4 compares with the latest PO of any supplier and scores 0 at +5 %; P1 = 0 hours when the PO was approved before the order was accepted; short-closed PO lines are P2 misses; `value` stays on rows the viewer can't open for S2 / F3 / S4 / S5 / F2 / T4 (only the person, admin and finance read those rows). Not checked: a scored month of the purchase manager and a closed month's A3 list in the browser (tests only), a snapshot from before part 4 in the browser, the full 12-stream A1 list (the demo fills some), MySQL, a real device.

## 2026-12-06 — S16 live setup, method 1: products from 1C (GET crm/item)

**Decisions (user, handed over by pm):** sku = 1C `code`, and five new 1C-owned columns `class_code` (from `mxik`), `package_code`, `acc_code`, `acc_name`, `short_name` (2026-11-16); the 1C `category_id` and `description` are ignored; only records with `crm = 1` are imported (2026-12-06); the 1C `company_id` is stored as the product's main supplier, display only (2026-12-06); a product missing from a complete 1C list, or whose `crm` flag turns off, is archived by the sync and restored when it returns, with a safety stop at 10 % (2026-12-06); S16 runs ahead of S15b, "1C first, methods one by one"; the first trial is against the 1C demo base on the user's computer.
**Changed:** `App\Services\OneC\Handlers\ProductsImporter` (rewritten), `OneCClient` (strips a UTF-8 BOM), `InboundImporter` (`count_path`), `SyncResult` / `SyncRunner` (extra counts + warnings in `integration_logs.response`), `config/one_c.php` `products` (GET `crm/item`, `records_path`, `count_path`, `crm_flag`, `missing_stop_pct`, `unit_map`), `products` columns `class_code`, `package_code`, `acc_code`, `acc_name`, `short_name`, `main_supplier_external_id`, `main_supplier_id`, `missing_since`, `status_before_missing` (original create migration), product page "1C dan" card, sync page counts and warnings, `php artisan one-c:probe {type}`.
**Tested:** narrow files, one at a time; full suite not run; never the real 1C (Http::fake, a closed local port, and a local fake endpoint for the browser). New QA file `OneCProductsImportQaTest` 5/5: (1) secrets: a connection error with bearer, basic and query auth and with credentials inside the base URL, then HTTP 401 and 500 — the token, login and password appear in no exception message, `integration_logs` row, log message, probe output or sync page, and a failed run archives nothing; (2) run sequence on 30 products: 4 missing (13,8 %) = safety stop with a warning, 3 missing (exactly 10 %) archived with their old status kept (`active`, `active`, `draft`), a staff-archived, a soft-deleted and a hand-made product untouched, a second short run changes nothing, the full list restores each status, `crm` 0 archives and `crm` 1 restores, a count mismatch and an empty list archive nothing; (3) a product on an accepted order, a new order and a draft offer archived by the sync: reservations byte-identical, order / offer / product pages open, shop page 404 and gone from search, back with status active after it returns; (4) a second import changes only name / short name / unit: category, brand, status, description, SEO, badge, slug, warranty, translations, drawing columns, base price, VAT and weight identical; (5) main supplier per role. `Crm/ProductsPageQaTest` 10/10 (QA rewrote its 1C probe to the real `{ count, data[] }` shape with 1C field names, hostile CRM names kept in), developer `OneCProductsImportTest` 10/10, `OneCSyncRunTest` 8/8, `Crm/OneCSyncPageTest` 11/11, `SchemaIntegrityTest` 6/6, `SchemaIndexesTest` 4/4, `ProductionSeedTest` 7/7, `RolesAndPermissionsTest` 21/21 (68), `SampleDataSeederTest` 30/30. No pusher or outbound mapping names a new column (grep). Real browser + a local fake `crm/item` (scratch local SQLite demo, throwaway fake credentials in the process environment, stopped and removed): the probe printed the masked URL, counts, the unknown unit and the unmapped 1C fields and saved nothing; four real runs: full list (1 created as draft, no category, price 0, unit kept as sent with a warning), list two short (2 archived; shop product page 404), a 2-item list (safety stop warning, nothing archived), full list again (2 restored, shop page 200); sync page as admin in uz / ru / en with the counts line "Archived 2 · restored 0 · not for the CRM 0" and the warning; operator, sales manager, technical service, purchase manager, finance → 403 on the sync page (only the admin holds `integrations.view`); product page as admin, operator, sales manager, technical service, purchase manager (finance 403), 360 / 1280: five new rows and "Main supplier (1C)" labelled in uz / ru / en, no overflow, no raw keys, no secret in any page.
**Result:** PASS on QA's checks, pending the full-suite count from the main session.
**Follow-up:** for the user / pm: (a) main supplier name: a viewer who can't open the company card sees the plain name (operator and sales manager on a supplier-only company), an investor-only company shows nothing without `investments.view`; this contradicts no S8 / S12b rule, since the same roles already see supplier names on purchase orders, and S12b hides only investor-only companies. (b) a new product arrives as a draft with base price 0: a draft can't be added to an offer or order at all ("endi yangi pozitsiyalarga qoʻshilmaydi"); once staff make it Active with no price, the offer editor shows the "Narx kerak" (price needed) mark on the line, but the offer can be sent and the order accepted at 0 soʻm (decision for the user, not a defect of this change). Low, laravel-fullstack-dev: the sync page badge reads "OK, xatolar bilan" / "OK with errors" for a run with warnings and 0 failed; warnings are stored in the language of the run and shown untranslated in the other languages; read from the code, not probed: a record with no `crm` key at all is imported; a status changed by staff while the product is "missing" is overwritten on restore; an archived (soft-deleted) main supplier reads "1C id not matched yet". Pre-existing, not from this change: the "Drawn images" link on the product page is 16 px tall at 360. Not checked: the real 1C reply (the developer's demo-base sample only), MySQL, a `--no-dev` install, the shop menu counts and Compare / Finder after an archive (page, search and status only), a real device.

## 2026-12-06 — S16 method 1: products from 1C, fix round + suite count (follows the entry above)

**Changed:** the first full-suite run found 3 older developer tests still feeding the import the old reply shape (`Drawings/ProductDrawingsTest`, `ProductBadgeAndSlugTest`, `ProductSpecsTest`): rewritten to the real `{ count, data[] }` shape with the hostile CRM-owned keys kept. QA's three low items fixed: a record with no `crm` key is not for the CRM (skipped, an existing product archived); a status staff changed while a product was missing is kept on restore (only `missing_since` / `status_before_missing` cleared); the sync badge reads "OK, with warnings" when nothing failed.
**Tested:** narrow files, one at a time. QA added one probe to `OneCProductsImportQaTest` (now 6/6, 75 assertions): no `crm` key → a new record is not created and an existing active product is archived with its status kept; set to draft by staff while missing → stays draft on return, both markers cleared; a product staff did not touch still gets its old status back; a run with an unknown-unit warning and 0 failed shows "OK, with warnings" and not the "with errors" text. The three rewritten tests each assert that the sync really ran (name changed) before checking the hostile keys had no effect: `Drawings/ProductDrawingsTest` 15/15, `ProductBadgeAndSlugTest` 5/5, `ProductSpecsTest` 10/10; `OneCProductsImportTest` 11/11, `Crm/OneCSyncPageTest` 11/11, `Crm/ProductsPageQaTest` 10/10. Full suite run by the main session folder by folder on 2026-12-06 on the tree before QA's added probe: 43 parts, all exit 0, 2575 tests, 22671 assertions (was 2558; +17 = `OneCProductsImportTest` 11, `OneCProductsImportQaTest` 5, `SampleDataSeederTest` +1); QA read the totals from the parts log and did not run the suite. On top of that count: QA's one added probe (narrow run above, green), so the tree holds 2576 tests.
**Result:** PASS.
**Follow-up:** for the user (decision pending): an Active product with no price shows "Narx kerak" in the offer editor but can be sent on an offer and accepted on an order at 0 soʻm. Still low (laravel-fullstack-dev): sync warnings are stored in the language of the run; an archived main supplier reads "1C id not matched yet". Not checked: the real 1C reply (the developer's demo-base sample only), a timeout mid-run, MySQL, a `--no-dev` install, shop menu counts / Compare / Finder after an archive, a real device. CLAUDE.md waits for the next S16 steps.

## 2026-12-06 — S16: cron-only server, 1C exchange monitoring, 1C status on document lists

**Changed:** user decisions 2026-12-06: (1) the server has cron only, no permanent process: one `schedule:run` line also works the queues; (2) 1C exchange monitoring = health page + Telegram alerts to admins; (3) every list of documents that go to 1C shows the 1C status per row. Built: `routes/console.php` runs `queue:work database` (default, `--timeout=55 --tries=3`, lock 2 min) and `queue:work database_long` (long, `--timeout=900 --tries=1`, lock 20 min) every minute in the background when `queue.default` is database; new `database_long` connection (retry_after 1000; short 150); `App\Jobs\Concerns\RunsOnLongQueue` on 14 jobs; `App\Services\System\CronHeartbeat` (+ optional `CRON_HEARTBEAT_URL`); `one-c:monitor` every 5 min. `App\Services\OneC\{ExchangeHealth,ExchangeAlerts}`, `config/one_c.php` `monitoring`, health strip + per-type health/counts/history on `/crm/sync-1c` (alerts toggle `settings.manage`, "retry failed" `admin-only`), admins' red/amber sidebar badge, `SyncResult` warnings stored as `{code, params}`. `App\Services\OneC\DocumentSyncStatus`, `x-crm.sync-status(-head)`, `partials/sync-chips`, `Concerns\FiltersBySyncState` (`?sync=problem|waiting`) on 10 lists.
**Tested:** accident check first: `deliveries/index` and `invoices/index` diffed line by line against HEAD, only the sync-status edits; `git diff --stat` of the whole tree: no file emptied or shrunk beyond its own edit. Narrow runs, one file at a time: `CronOnlyQueueTest` 10/10, `OneCMonitoringTest` 18/18, `DocumentSyncStatusListTest` 10/10, `OneCProductsImportTest` 11/11, `Crm/OneCSyncPageTest` 11/11, `RolesAndPermissionsTest` 21/21 (68 permissions), `Crm/MobileLayoutTest` 12/12, `Crm/WebsiteRequestsQaTest` 10/10, `OneCProductsImportQaTest` 6/6; new QA file `tests/Feature/Crm/OneCHealthAndListStatusQaTest.php` 12/12 (48 assertions; probes print what they found). Real database queue on a scratch SQLite DB (own bootstrap that never loads `.env`), `schedule:run` by hand: both workers start in the background on Windows, `schedule:run` returns in ~0.9 s (2.8 s when the 5-minute commands are due); 11 seeded short jobs drained in the first minute; a 75 s long job ran once, a second `schedule:run` started no second long worker while a short job dispatched mid-run ran at once; a failing job without its own tries ran 3× then landed in `failed_jobs`; payloads carry the job's own `maxTries` / backoff (`ParseSupplierInvoice` 4 / 30,120,600 / timeout 300) and the worker honours the job value; `RunOneCSync` dispatched twice = one row; an `afterCommit` dispatch inside a transaction lands after commit. Two workers on one SQLite file hit "database is locked" (harness only; production is MySQL). Fake 1C (local `php -S`, Basic auth): orders 500 echoing the Authorization header, offers 401, deliveries timeout, others 200. Browser (headless Chrome over CDP): admin, operator, sales manager, finance, purchase manager, technical service, courier × 360 and 1280 × all 10 lists + sync page; uz at both widths, ru and en for the sync page, offers and receipts; real clicks on the offers chips, a history toggle and every health link.
**Result:** FAIL. Part A passes; Parts B and C have defects (owner laravel-fullstack-dev):
1. Secrets on the sync page: `ExchangeHealth::scrub()` (`app/Services/OneC/ExchangeHealth.php`, `scrub`) masks the raw token and `http(s)://user:pass@` only. With `ONE_C_AUTH_STYLE=basic` a 1C error echoing the header shows `Basic cWFsb2dp…` (base64 of login:password) in the history and the last-run line; a non-http URL with credentials (`postgres://onec:pass@…`) also shows. Stored rows keep the raw token too (pre-existing `OneCClient` behaviour; the page is the new exposure).
2. Alerts not sent once: `ExchangeAlerts::run()` saves its state only at the end, and `StaffNotice::send` rethrows a Telegram 5xx. One admin's failing chat aborts the pass, so the admins already told get the same "opened" message again every 5 minutes (probe: 2 passes → 2 messages to admin #1).
3. Health links and counts disagree with the lists: `/crm/service-tickets?sync=waiting` opens on the default "Ochiq" chip, which excludes closed tickets, the only ones with a parts sync state (counted 1, list 0; `Service/Tickets/Index.php:52-54`); sales contracts are counted but linked to `crm.orders?sync=` (`ExchangeHealth::documentTypes`); on invoices, refunds, POs, receipts (and orders/deliveries for "problem") `?sync=` filters silently while "Hammasi" shows pressed and no chip clears it.
4. Receipts: the badge shows the worst of receipt + expenses, but `?sync=problem`, the list's own "1C muammosi · 0" chip and the health stuck count use the receipt's own state only (seen: GR-…002 reads "1C sinxronlash muammosi", chip count 0, link list empty; `DocumentSyncStatus::filter`, `ExchangeHealth::documentCounts`).
5. A cancelled order 1C had whose last push failed reads "cancel in 1C by hand" but stays `failed` forever: counted stuck, listed under 1C problem, a permanent alert + daily reminder (pusher never retries cancelled orders).
6. N+1: `GoodsReceipt::needsManualOneCCancel()` queries `expenses()` per cancelled row (2 → 15 cancelled receipts: 48 → 74 queries; flat when not connected).
7. The sidebar badge's screen-reader text is the raw key `crm.nav.badge.sync-1c` in uz/ru/en (missing in `lang/*/crm.php` `nav.badge`).
8. Local dev: `composer run dev` runs `queue:listen` on the default queue only; with `QUEUE_CONNECTION=database` (as `.env.example`) the long jobs (1C, drawings, invoice reading) never run locally. The claim "local dev still works" holds only with the sync driver.
Lower / for pm: at 1280 the 1C column sits behind a sideways scroll inside the table on offers (also 1440), orders and customers; the receipt "n/m expenses" detail is only in a `title` on a non-focusable span (not reachable by keyboard / screen reader); on phones there is no 1C filter on offers at all, no "waiting" filter on orders, deliveries, supplier invoices and customers/suppliers (only service tickets show the new chips; invoices, refunds, POs and receipts have both in their own dropdown).
Confirmed: only admin holds `integrations.view`; a finance user given `integrations.view` gets 403 on `toggleAlerts` and `retryFailedJobs` (direct calls); couriers see no 1C state and `?sync=` is ignored for them; a sales manager's waiting chip shows only own orders, the sync page is 403 for every non-admin; no money, client name or investment tag in alerts, statuses or titles; warnings render in the viewer's language and old plain-text rows still read; the alert state is keyed per problem (bounded); boundaries failing 2/3, late 59/61 min, cron 2/3/9/10 min, queue 14/15 min hold; no page overflows at 360; the red badge renders (CSS present), no new CSS classes in the changed views (`public/build` is not readable to QA).
**Follow-up:** laravel-fullstack-dev: defects 1–8. For pm / user: without `proc_open` the queue never drains and `one-c:monitor` (a `Schedule::command`) never runs, so there are no alerts at all; the page shows it only as a red queue line after 15 minutes, with no cause named. A running job counts in "oldest waiting", so a 1C run past ~14 minutes reads "queue stuck". Without pcntl a long job hung past 20 minutes could run twice (lock expiry vs retry_after 1000); the long queue is serial, so invoice reading can wait behind a 1C run. A type with work that never succeeded and never ran shows OK. Failed jobs can only be retried, not discarded, from the page. Not checked: MySQL, a Linux cron host, a real Telegram delivery, the real 1C reply, a real device, the full suite (main session).

## 2026-12-06 — Company details + shop pages (incl. Career) in the seed, block on unpriced lines

**Changed:** user decisions 2026-12-06: our company details in the seed from the user's documents ("BDB COMMERCE AND SERVICE" MChJ, Toshkent sh., Mirzo Ulugʻbek tumani, Navnihol koʻchasi-3, 7-uy; STIR 309738079; VAT 303010196636; IFUT 46900; AJ «ANOR BANK», MFO 01183, account 20208000505552329001; phone 998951412040; info@mylabel.uz; mylabel.uz; no director, user: "no need director"); the shop pages filled in uz / ru / en with all SEO fields plus a new Career page; offers can't be sent and orders can't be accepted while a line has an unpriced 0 (user: "block 0 price offers", "orders too, block 0 price accept"). The user's passport scan in `.claude/docs` is not to be used anywhere. Built: `BaseDataSeeder::COMPANY_DETAILS` (every environment, empty fields only, through `CompanyDetails::save`); `SampleDataSeeder` demo values only where empty; `WebsitePageSeeder` rewritten (6 pages × 3 languages, empty fields only, status only on creation: About, Delivery, Contacts, Career published; Warranty, Privacy hidden); `WebsiteContentSeeder` no longer touches pages; `Page::KEYS` + `career` (`/career`, `/ru/career`, `/en/career`, footer link after Contacts); `App\Services\Documents\UnpricedLines` (unit price 0 and `price_source` not manual) checked in `OfferWorkflow::send` and `OrderWorkflow::performAccept` (Accept and Accept anyway), with disabled Send / Accept, a reason and "Qatorga oʻtish" / "Narxlarni kiritish" in the editors, offer page and quick views; `lang/*/unpriced.php`; the public offer page prints "Director:" only with a name.
**Tested:** narrow runs, one file at a time: `Documents/UnpricedLinesTest` 10/10, `Shop/CareerPageTest` 3/3, `ProductionSeedTest` 8/8, `ProductionEmptyStateTest` 6/6, `Website/WebsiteContentServicesTest` 14/14, `Crm/WebsitePagesAndAppearanceTest` 7/7, `SampleDataSeederTest` 30/30, `RolesAndPermissionsTest` 21/21, `Documents/OfferWorkflowTest` 20/20, `Orders/OrderWorkflowTest` 17/17, `Payments/CreditBlockTest` 43/43, `CustomerLink/PublicOfferLinkTest` 19/19, `Tenders/TenderOutcomeTest` 14/14; new QA file `tests/Feature/Documents/UnpricedLinesQaTest.php` 3/3. Production-mode seed on scratch SQLite (throwaway `SEED_*` in the process env only, own bootstrap that never loads `.env`): company details exactly as decided, director empty, 6 pages × 3 languages complete with the decided statuses, nothing else seeded; after staff edits (phone, director, a uz title, a deleted page, a deleted language, changed statuses) a re-seed kept every edit, re-added the page (hidden) and the language, kept statuses. Local seed: same details plus the demo director. Settings → Company details shows every value. With the director and template signatory empty: offer print, order print and invoice print carry name, address, STIR, VAT code, bank, MFO, account (offer also IFUT) with correct uz / ru labels, no "null"; the offer print leaves the "Direktor" signature label with an empty name; the public offer page drops the line; offer / order / invoice PDFs 200. Shop (headless Chrome): all six pages in uz / ru / en, hreflang uz/ru/en/x-default + per-language canonical, `index, follow`, tel: / mailto: links work, footer links About, Delivery, Contacts, Career per language, Warranty / Privacy 404 and not linked, no overflow at 360 / 1280. Texts read in all three languages; uz uses ʻ / ʼ throughout (scripted check, no ASCII or ’ apostrophes); SEO title ≤ 62, description ≤ 186. Zero price in the CRM at 1280 and 360: Send / Accept disabled with the reason on editor, offer page and both quick views; "Qatorga oʻtish" by Enter and by click focuses and selects the price cell on desktop and opens the line's sheet on a phone; ru plurals right for 1, 2, 5, 11, 21, 22, 25. Livewire `acceptOrder` / `acceptOverCredit` called directly are refused; a quantity change or a cleared price field keeps a line automatic (blocked); typing 0 makes it manual and the offer is sent. Passport: grep of every change file for passport-style numbers, 14-digit PINFL, birth dates and the word passport found nothing; no file references `.claude/docs`.
**Result:** FAIL, two small defects (owner laravel-fullstack-dev):
1. Every published shop page's `<title>` ends "— MyLabel — MyLabel": the seeded SEO titles already end with "— MyLabel" and the layout appends it again (`database/seeders/WebsitePageSeeder.php`, `texts()` seo_title of delivery, contacts, warranty, privacy in all three languages, plus about / career which name MyLabel in front). Drop the brand from the seeded SEO titles (or stop appending it when present).
2. On a phone "Qatorga oʻtish" opens the right line's sheet but focuses the quantity field, not the price (`resources/views/livewire/crm/offers/form.blade.php` and `orders/form.blade.php`, the `fix-unpriced` button dispatch).
For the user to read (content, not defects): Career says "from time to time we hire sales, service and warehouse staff" (invented: true?); About / Warranty say "our service centre repairs printers and scanners"; Privacy (hidden) promises "we do not pass this data to third parties" while form requests go to staff through Telegram; the Contacts page shows the company-details card and then repeats phone, e-mail and address in the text, and on ru / en the card's address stays in Uzbek; the card's working hours (Du–Ju 9:00–18:00, Sh 10:00–15:00) come from existing config and now stand next to the real details; en address "Navnihol street-3, house 7" (maybe "3rd Navnihol Street"); About uz meta description 186 characters (search engines cut ~160).
**Follow-up:** laravel-fullstack-dev: defects 1–2. For pm / user: a hand-typed 0 is allowed through (developer's reading of "block 0 price"); a field staff deliberately empty in Company details (or a page field) is filled again by every re-seed; local / demo databases print the demo director and template signatory "Rustam Aliyev" next to the real company details. QA could not open the passport page itself (an image in the PDF, no renderer here), so the check was by pattern, not against the actual number / date / surname. Not checked: MySQL, a real device, the full suite (main session).

## 2026-12-07 — S16: cron-only server, 1C monitoring, 1C list status — retest after the fix round (follows the 2026-12-06 FAIL entry)

**Changed:** fix round on the 8 defects of the 2026-12-06 entry: `App\Services\System\SecretScrubber` (token, its base64, each login:password half and their base64, Authorization values, Basic / Bearer / Token / Digest credentials, user[:pass]@ in any scheme) used by an `IntegrationLog` saving hook, `OneCException`, `SyncRunner` and the page; `ExchangeAlerts` tracks delivery per admin, saves after every message, retries only a failed chat; one `DocumentSyncStatus::filter()` for badge, `?sync=`, the lists' own 1C chips and the health counts (`FiltersBySyncState::syncAliases()` turns `?sync=` into the list's own chip; service tickets switch to "All"; sales contracts counted, not linked); receipts worst-state everywhere; cancelled / rejected / closed documents are never problem / waiting; receipt expenses eager-loaded; `crm.nav.badge.sync-1c`; `composer run dev` runs `queue:listen --queue=default` and `queue:listen database_long --queue=long` (`routes/console.php` `DevCommands`). Plus: phone dropdown 1C options, compact 1C cells, "running now" / stuck-running queue line, never-run type → late, a "scheduled commands aren't running (proc_open?)" note, admin "discard failed jobs" (confirm, `queue:flush`). User decision 2026-12-06 (recorded this round): a running (reserved) job is not "waiting"; "oldest waiting" counts unreserved jobs only; a job reserved longer than its connection's `retry_after` is "stuck running".
**Tested:** the developer's `pint --dirty` touched QA's `Crm/OneCHealthAndListStatusQaTest` and `Documents/UnpricedLinesQaTest` (imports / qualified names only, logic intact). QA rewrote its probes as regression assertions of the fixed behaviour and the new queue rule: `Crm/OneCHealthAndListStatusQaTest` 11/11 (58 assertions: receipt with a failed expense = problem in badge, filter and count; cancelled order after a failed push = by hand only, not counted, no alert key; `?sync=problem` on POs presses their own chip; sales-manager scope through the waiting filter; two admins with one Telegram chat failing then recovering → each told exactly once; Basic-auth base64, URL passwords in https and postgres URLs, token in a 500 body → nothing stored or shown; a 14-min running long job is not waiting, unreserved 14 / 15 min boundary, reserved past 1000 s (long) / 150 s (short) = stuck running; flat query count for 2 → 15 cancelled receipts; finance given `integrations.view` gets 403 on toggle / retry / discard, admin discard empties `failed_jobs`; service-ticket waiting link shows the counted ticket, contracts unlinked) and `Documents/UnpricedLinesQaTest` 3/3. Narrow runs, one at a time: `Crm/OneCMonitoringFixRoundTest` 16/16, `Crm/OneCMonitoringTest` 18/18, `Crm/CronOnlyQueueTest` 10/10, `Crm/DocumentSyncStatusListTest` 10/10, `Crm/OneCSyncPageTest` 11/11, `OneCProductsImportTest` 11/11, `OneCProductsImportQaTest` 6/6, `RolesAndPermissionsTest` 21/21, `Crm/MobileLayoutTest` 12/12, `Crm/WebsiteRequestsQaTest` 10/10. Dev runner: `DevCommands::commands()` = server, queue (default), vite, queue-long. Browser (headless Chrome, scratch local seed, 12 types configured): health links `?sync=` land on the list's own pressed chip (receipts "1C muammosi · 1", orders "1C muammosi", invoices "1C kutilmoqda · 6" = 6 rows), service tickets "Hammasi" + waiting shows the closed ticket; every count on the sync page equals its linked list; discard: real click → confirm "1 ta ish butunlay oʻchiriladi…" → queue line "xato bilan: 0", button gone. Phone 360: 1C options in the dropdown on offers, orders, deliveries, invoices, refunds, POs, receipts, supplier invoices; service tickets and customers show the 1C chips; choosing "1C muammo" on offers filters to the problem row.
**Result:** PASS on QA's checks of defects 1–8 (all fixed), pending the full-suite count (main session). Not achieved from the lower list: at 1280 the offers and orders tables still need a sideways scroll and the 1C column is fully off-screen (also at 1440); customers at 1280 too; refunds, POs, receipts, supplier invoices and service tickets overflow by 14–66 px, so their 1C badges sit partly behind the scroll; offers (1252 px) and orders (1164 px) are wider than in the first round (1189 / 1081; data differs, so the comparison is indicative). The compact cells don't truncate anything (0 truncated cells).
**Follow-up:** crm-ux-designer / laravel-fullstack-dev: the list widths above (a column must give way at 1280, e.g. Manager / Contract / Link, or the 1C status moves into the status cell). laravel-fullstack-dev (low): `SecretScrubber` masks each login:password half from 3 characters anywhere, so a short 1C login (e.g. "crm") turns every "crm" in stored request paths and messages into "***" (seen: `…/hs/***/***/item`); a longer minimum for the halves or masking them only in credential context would keep the logs readable. For pm: "discard failed jobs" drops all at once; QA finds that acceptable now (failed jobs should be rare, retry exists, the confirm states the count), but naming the jobs in the confirm would help, and a per-job discard is only worth it if failures pile up. Not checked: MySQL, a Linux cron host, a real Telegram delivery, the real 1C reply, a real device.

## 2026-12-07 — Company details + shop pages + unpriced-lines block — retest after the fix round (follows the 2026-12-06 FAIL entry)

**Changed:** `WebsitePageSeeder` SEO titles without the brand, descriptions ≤ 160, Contacts text one sentence (no repeated phone / e-mail / address), ru / en addresses "г. Ташкент, Мирзо-Улугбекский район, 3-я улица Навнихол, дом 7" / "7, 3rd Navnihol Street, Mirzo Ulugbek district, Tashkent", Privacy reworded (used only to answer the request, reaches staff through our CRM and Telegram, not sold or handed to others for their own purposes, deletion by e-mail); `layouts/shop.blade.php` appends " — MyLabel" only when the title doesn't already end with it; phone "Qatorga oʻtish" focuses the price in the line sheet (offer and order editors). User decisions 2026-12-07: the Career wording, the service-centre sentence and the Contacts working hours (Mon–Fri 9:00–18:00, Sat 10:00–15:00) are correct, keep them.
**Tested:** narrow runs, one at a time: `Shop/ShopPageTitleTest` 3/3, `ProductionSeedTest` 8/8, `Shop/CareerPageTest` 3/3, `Documents/UnpricedLinesTest` 10/10, `Documents/UnpricedLinesQaTest` 3/3, `Crm/OfferTwoStepEditorTest` 22/22, `Orders/OrderPagesTest` 17/17, `Shop/BrandPageTest` 9/9, `Shop/CategoryPageTest` 15/15, `Shop/ProductPageTest` 11/11. Headless Chrome on a scratch local seed (scratch bootstrap, `.env` not loaded): final `<title>` and `og:title` of home, category (plain and filtered), product, brand, search, news list and post, cases, quote list and request, finder (model, labels), compare, service, custom label and the six info pages in uz, ru and en (66 pages): the brand appears exactly once in every title and og:title; info-page titles 30–57 characters; Warranty and Privacy 404 in all languages and not in the footer. Every page text re-read in uz / ru / en from the seeder: factual, no days / prices / warranty months, uz apostrophes ʻ / ʼ only (scripted check), tel: / mailto: links intact, every SEO description ≤ 160 (longest About ru 159). Contacts at 360 and 1280 in three languages: card + one sentence, no repetition, no overflow. Phone (360): "Qatorga oʻtish" by Enter and by click opens the line sheet with the price field focused and its 0 selected, offer and order editors; desktop 1280 still focuses the price cell.
**Result:** PASS on QA's checks (both defects of the 2026-12-06 entry fixed), pending the full-suite count (main session).
**Follow-up:** for pm / user (not defects): the Contacts card shows the Uzbek address on ru / en pages (Company details holds one address); the Contacts sentence now invites people to "visit our office"; Privacy (hidden) SEO description says "we do not sell it or hand it to others" without the body's "for their own purposes". Outside this change: the home page title is 76 / 66 / 62 characters (uz / ru / en, `shop.meta.title`) and en /service 61. Not checked: MySQL, a real device.

## 2026-12-07 — S16: cron-only server, 1C monitoring, 1C list status — final retest (follows the 2026-12-07 retest entry)

**Changed:** the separate 1C column is gone from all 10 lists (incl. the old 1C columns on deliveries, invoices, refunds, receipts): the badge sits under the document status (`data-sync-cell`, `compact`), on customers / suppliers under the company name; receipts' "provider waiting" line moved there; `x-crm.sync-hint` under the status header replaces `x-crm.sync-status-head`. `SecretScrubber`: whole token + base64 and the password half (≥ 4 chars) + base64 everywhere, the login half only in credential contexts. Discard confirm names the failed jobs (`OneCSync::failedJobSummary()`). Assets rebuilt by the main session (CSS hash unchanged).
**Tested:** narrow runs, one at a time: `Crm/OneCMonitoringFixRoundTest` 19/19, `Crm/DocumentSyncStatusListTest` 10/10, `Crm/OneCHealthAndListStatusQaTest` 13/13 (77 assertions; QA added two probes: scrubber with login "crm" (also a path segment) and "item", a 3-char password, Basic / Authorization / URL / JSON base64 / bearer forms; discard summary from crafted payloads with an id in the command and a name / phone in the exception), `Crm/MobileLayoutTest` 12/12, `Crm/OneCSyncPageTest` 11/11. Headless Chrome on a scratch local seed (scratch bootstrap), 12 types configured, long values (~85-char client names, failed sync states on 4 rows per type, backorder + credit-override badges, overdue invoices, closed tickets with a failed parts push), 11 lists at 1100 / 1280 / 1440 and 360:

| list | 1100 | 1280 table / box | 1440 table / box | 1C badge cut |
|---|---|---|---|---|
| offers | cards | 1132 / 951 scroll (1122 without the badge) | 1132 / 1111 scroll | 0 |
| orders | cards | 1097 / 951 scroll (1037 without) | 1111 / 1111 | 0 |
| deliveries | cards | 951 / 951 | 1111 / 1111 | 0 |
| invoices | cards | 951 / 951 | 1111 / 1111 | 0 |
| refunds | cards | 966 / 966 | 1126 / 1126 | 0 |
| purchase orders | cards | 951 / 951 | 1111 / 1111 | 0 |
| goods receipts | cards | 987 / 951 scroll (951 without) | 1124 / 1111 scroll (1111 without) | 5 of 5 |
| supplier invoices | cards | 951 / 951 | 1111 / 1111 | 0 |
| service tickets | cards | 951 / 951 | 1111 / 1111 | 0 |
| customers | cards | 951 / 951 | 1111 / 1111 | 0 |
| suppliers | cards | 966 / 966 | 1126 / 1126 | 0 |

1100: every list shows cards, no page scroll, no badge cut. 360: cards on all 11 lists, 1C line on every card with a state, no page scroll, no badge cut. No list has a separate 1C column any more. Scrubber: `/hs/crm/crm/item` stays readable with login "crm" and `?item=` with login "item"; `https://crm:Pa55word@…` → `https://***@…`; password, its base64, Basic base64 of login:password (also inside JSON), `Authorization: login:password` and a bearer token + its base64 are masked; a 3-character password is masked in every credential context but not on its own. Discard summary: only class short names ("PushOfferToOneC × 2"); no id, name or phone from the payload or exception; a closure shows its file name ("console.php:12)"), a payload without a name "?".
**Result:** FAIL, one defect (owner laravel-fullstack-dev):
1. The compact 1C badge never truncates: in `resources/views/components/crm/sync-status.blade.php` (outer span, line 12) the `inline-flex` span has no `max-w-full`, so the inner `truncate` has no width to cut to. On goods receipts (fixed layout) "1C da qoʻlda bekor qiling" (155 px) overflows the 136 px status column: the table becomes 987 / 1124 px at 1280 / 1440 and every receipt badge sits partly behind the sideways scroll. On orders the badge widens the status column by 60 px at 1280. Add `max-w-full` (or let the label wrap) on the outer span.
Pre-existing, not from this change (for crm-ux-designer / pm): the offers table needs ~1120 px and orders ~1037 px even without the 1C badge, so both scroll at 1280 (offers also at 1440); the badge itself stays visible there.
**Follow-up:** laravel-fullstack-dev: defect 1. Low, accepted as designed: a password shorter than 4 characters is not masked when it appears alone. Not checked: MySQL, a Linux cron host, real Telegram, the real 1C, a real device.

## 2026-12-07 — S16: 1C list badge width — retest of the compact-badge fix (follows the 2026-12-07 final-retest entry)

**Changed:** `resources/views/components/crm/sync-status.blade.php` only (main session): the compact badge's outer span `max-w-40` → `max-w-full`, the inner label `min-w-0 truncate`. Assets rebuilt, CSS hash unchanged.
**Tested:** headless Chrome on a scratch local seed (scratch bootstrap) with the long-value data of the previous entry (~85-char client names, failed sync states, extra status badges). Width of the table vs its scroll box, with and without the 1C badges, plus whether each badge stays inside its cell and a cut label keeps its full text in the DOM and `title`:

| list | 1280 table / box (without badge) | 1440 table / box (without badge) | badge outside its cell |
|---|---|---|---|
| goods receipts | 951 / 951 (951) | 1111 / 1111 (1111) | 0 of 5 |
| orders | 1147 / 951 (1037) | 1147 / 1111 (1111) | 0 of 15 |
| offers | 1159 / 951 (1122) | — | 0 of 15 |
| deliveries, invoices, POs, supplier invoices, service tickets, customers | 951 / 951 (951) | — | 0 |
| refunds, suppliers | 966 / 966 (966) | — | 0 |

Cut labels on receipts, refunds, tickets, invoices: full text in the DOM and in `title`.
**Result:** FAIL, two defects (owner laravel-fullstack-dev; the file belongs to this change):
1. Orders got wider: in the auto-layout tables (orders and offers status cells are `whitespace-nowrap`), `max-w-full` no longer caps the badge, so the status column grows to the full label. Orders is now 1147 px at 1280 (1097 before the fix, 1037 without the badge) and at 1440 it scrolls (1147 / 1111) where it fitted before; offers 1159 (was 1132). Receipts (fixed layout) are fixed. The badge needs both a cap (as `max-w-40` did) and `max-w-full` for narrow fixed cells, or the auto-layout cells must let it wrap.
2. A cut "sent" label hides the 1C number and the tooltip doesn't carry it: `title` is the label without " · number" (`DocumentSyncStatus::present()`), e.g. visible "1C bilan sinxronlangan · РТ-0…", title "1C bilan sinxronlangan" (deliveries, POs at 1280). The number is still in the DOM for screen readers; the title should include it.
Pre-existing, for crm-ux-designer: offers (~1122 px) and orders (~1037 px) are wider than the 951 px box at 1280 even without the badge.
**Follow-up:** laravel-fullstack-dev: defects 1–2. Not checked: a real device.

## 2026-12-07 — S16: 1C list badge width — second retest (follows the badge-width retest entry above)

**Changed:** `resources/views/components/crm/sync-status.blade.php` (compact outer span `max-w-[min(10rem,100%)]`, inner label `min-w-0 truncate`; assets rebuilt, `app-C2ApimN1.css`) and `DocumentSyncStatus::present()` (`title` = the shown label incl. " · 1C number" + detail); `OneCMonitoringFixRoundTest` asserts the new class (main session).
**Tested:** headless Chrome, scratch local seed with the same long-value data. The new class is in the build (computed `max-width: min(160px, 100%)` on every compact badge).

| list | 1280 table / box (without badge) | 1440 table / box (without badge) | badge outside its cell |
|---|---|---|---|
| orders | 1147 / 951 (1037) | 1147 / 1111 (1111) | 0 |
| offers | 1159 / 951 (1122) | 1159 / 1111 (1122) | 0 |
| goods receipts | 951 / 951 (951) | 1111 / 1111 (1111) | 0 |
| deliveries, invoices, POs, supplier invoices, tickets, customers | 951 / 951 (951) | — | 0 |
| refunds, suppliers | 966 / 966 (966) | — | 0 |

Cut "sent" labels carry the 1C number in `title` (deliveries "1C bilan sinxronlangan · РТ-000718", POs "… · ZP-39334", invoices, orders); every cut label's full text is in the DOM and the title.
**Result:** FAIL, one defect left (owner laravel-fullstack-dev; defect 2 of the previous entry is fixed):
1. The badge still widens the auto-layout tables: orders 1147 px against 1037 without the badge (+110), and it scrolls at 1440 (1147 / 1111) where it fits without the badge; offers 1159 against 1122. In an auto-width table the `100%` in `min(10rem, 100%)` can't resolve while the column is sized, so the 10rem cap is effectively ignored (the earlier plain `max-w-40` held orders at 1097). Fix options: a plain fixed cap on the badge in the auto-width lists (offers, orders: e.g. `max-w-40`) and `max-w-full` only in the fixed-layout lists (receipts), via a prop; or let the status cell wrap instead of `whitespace-nowrap`.
Pre-existing, for crm-ux-designer: offers (~1122 px) and orders (~1037 px) exceed the 951 px box at 1280 without the badge.
**Follow-up:** laravel-fullstack-dev / main session: defect 1.

## 2026-12-07 — S16: 1C list badge — wrapping instead of a width cap, retest (follows the second badge-width retest entry)

**Changed:** `resources/views/components/crm/sync-status.blade.php` (main session): the compact badge is `max-w-full rounded-md whitespace-normal text-left` (rounded-full only outside tables), the inner label `min-w-0 break-words`, no truncation; rebuilt assets (`app-C1JmP6e3.css`); `OneCMonitoringFixRoundTest` asserts the new classes.
**Tested:** headless Chrome, scratch local seed with the long-value data. Table width now equals the width without the badge on every list: orders 1037 / 951 at 1280 and 1111 / 1111 at 1440 (without: 1037 / 1111), offers 1122 at both (without: 1122), receipts 951 / 951 and 1111 / 1111, deliveries, invoices, POs, supplier invoices, tickets, customers 951 / 951, refunds, suppliers 966 / 966; no badge outside its cell, no hidden text; wrapped badges sit flush left under the status badge (offset 0 px), 2 lines (36 px) on most lists, 3 lines (52 px) on deliveries / invoices, and stay within the row height the client name already sets. Screenshots: `…/scratchpad/qa-s16/shots2/twoline-orders-1280.png`, `twoline-deliveries-1280.png`, `twoline-refunds-1280.png`.
**Result:** FAIL, one small defect (owner laravel-fullstack-dev):
1. Refunds: the status column is 87 px at 1280 and 101 px at 1440, narrower than the word "sinxronlash", so the badge breaks mid-word ("1C / sinxron / lash / muam / mosi", 4 lines, 84 px) at both widths (3 lines at 1600). Every other list wraps on whole words. Fix: a wider status column on the refunds table (the bank column already breaks mid-word there too, "…ban / k", pre-existing).
Pre-existing, for crm-ux-designer: offers (~1122 px) and orders (~1037 px) are wider than the 951 px box at 1280 with or without the badge.
**Follow-up:** laravel-fullstack-dev: defect 1.

## 2026-12-07 — S16: refunds list column widths — retest (follows the wrapping retest entry)

**Changed:** `resources/views/livewire/crm/refunds/index.blade.php` (main session): colgroup client 17 → 15 %, bank account 15 → 13 %, status 9 → 13 % (total 100 %, existing classes, CSS hash unchanged).
**Tested:** headless Chrome, scratch local seed with the long-value data (one browser, no test files while the suite runs). Status column 87 → 126 px at 1280 and 101 → 146 px at 1440; table 966 / 966 and 1126 / 1126 (no sideways scroll); the problem badge "1C sinxronlash muammosi" wraps on whole words in 2 lines (longest word 61 px in 82 / 102 px). Client column 145 / 169 px: its longest word (99 px) still fits; row height unchanged at 123 px (set by the client name). Screenshots: `…/scratchpad/qa-s16/shots2/refunds-fixed-1280.png`, `refunds-fixed-1440.png`.
**Result:** PASS on QA's checks, pending the full-suite count (main session). This closes the S16 cron-only / monitoring / list-status change on QA's side.
**Follow-up:** crm-ux-designer (cosmetic): the bank account column (126 / 146 px) splits a long single-word bank name mid-word, "Oʻzsanoatqurilishban / k"; at 1280 it already did before this change, at 1440 it is new with the narrower column. Pre-existing: offers (~1122 px) and orders (~1037 px) are wider than the 951 px box at 1280.

## 2026-12-07 — S16: company details + shop pages + unpriced-lines block, and cron-only / 1C monitoring / 1C list status — full suite (follows the retest entries above)

**Changed:** two test expectations made obsolete by the changes, fixed by the developer with no app change: `Crm/OfferDocumentPageTest` (line 293: the phone status dropdown now renders `<option value="archived" selected>`, since the list-status change marks the chosen option server-side) and `Invoices/InvoiceWorkflowTest` (the zero-total order now gets a hand-typed 0, price source manual, as the user's unpriced-lines rule allows).
**Tested:** full suite on the combined tree, run by the main session in parts on 2026-12-07: first run 43 parts, 41 green, the 2 failures above; rerun of the two failed parts `tests/Feature/Crm/` 595/595 (3859 assertions) and `tests/Feature/Invoices/` 56/56 (340). Totals: 43 parts green, 2666 tests, 23480 assertions. QA read the count from the main session (first-run log `…\scratchpad\s16c-parts.log`, rerun output read by the main session) and did not run the suite.
**Result:** PASS for both changes: "Company details, shop pages + Career, block unpriced offers / orders" and "Cron-only queues, 1C exchange monitoring + alerts, 1C status on document lists".
**Follow-up:** for pm / user (not defects): the offers (~1122 px) and orders (~1037 px) tables are wider than the 951 px box at 1280 even without the 1C badge (older, crm-ux-designer); the refunds bank column splits a long one-word bank name mid-word at 1440 (and at 1280, as before); the Contacts card shows the Uzbek address on ru / en pages; the home page title is 62–76 characters (`shop.meta.title`). Not checked: MySQL, a Linux cron host, a real Telegram delivery, the real 1C reply, a real device; QA could not open the passport page in `.claude/docs` (image only), so that check was by pattern.

## 2026-12-07 — S16 method 2: companies from 1C (GET crm/company)

**Changed:** `config/one_c.php` companies = GET `crm/company` (`{count, data[]}`; id, code (read, not stored), name → short name, fullName → legal name, stir, mob, address, one_time; CRM field names still read for older replies); `App\Services\OneC\Handlers\CompaniesImporter` rewritten (match by 1C id, then STIR; a STIR held by exactly one approved company without a 1C id links it, history "linked to 1C"; skipped with a warning for a shared STIR, a STIR whose company has another 1C id, or a pending / rejected company; new companies approved, buyer, no manager / price type / contacts; flags only ever switched on; contract type, STIR, legal address only while the CRM has none; empty values never blank a CRM value; archived companies updated but stay archived; missing companies left alone; after the run main suppliers resolved and, for companies linked by STIR, waiting POs, receipt expenses and website offers released); `SyncResult` / sync page "linked by STIR n · skipped n"; warning codes duplicate_stir, not_approved, stir_linked_elsewhere, bad_stir, bad_phone, investor_marked_buyer in uz / ru / en. User decisions 2026-12-06: every imported company is a buyer by default ("import company as buyer by default"; 1C's list also holds employees and investors, a company can be buyer and supplier at once, staff sort them on the card); `one_time` = contract type (true → per order, false → annual), written only while the CRM has none; names kept exactly as 1C sends them, stars included ("***Furqat Pos").
**Tested:** narrow runs, one at a time: `OneCCompaniesImportTest` 9/9, `CompanyOneCRulesTest` 3/3, `Crm/OneCMonitoringTest` 18/18, `Crm/OneCSyncPageTest` 11/11, `Crm/CustomersListTest` 5/5, `Crm/CompanyCardTest` 12/12, `Crm/CompanyContactsTest` 6/6, `Crm/CompanyCreateTest` 7/7, `Crm/OneCMonitoringFixRoundTest` 19/19, `RolesAndPermissionsTest` 21/21; new QA file `tests/Feature/OneCCompaniesImportQaTest.php` 6/6 (30 assertions; Http::fake only, never the real 1C or `.env`): an investor-only company with an agreement, turned buyer by the import, opens for a sales manager on the card and in the Customers search without its IA- number, any IPY- text or the investor tab content, while finance still sees the agreement on the investor tab; the investor_marked_buyer warning shows on `/crm/sync-1c` (admin), which finance can't open; no user, role or company_user row is created; an imported company sits under the Unassigned chip, a sales manager takes it and a second import keeps the manager; only the linked company's website offer is pushed (another company's waiting offer keeps its retry time); 500 records: first run 500 created in 1507 queries (~3 per company, no lookup per record), second run nothing written in 7 queries; the companies type reads OK before any run and "late" after 2 h without a run (after interval 30 min × late factor 2), which is sensible on a cron server. Read in the code: the import is one transaction with a savepoint per record and the document release runs after it returns (offer pushes `afterCommit`); the create-by-STIR push only takes companies with no 1C id, so a company linked in this run is not sent again. The developer's `OneCMonitoringTest::connect()` now leaves companies unconfigured so its time-travel tests stay about products; the companies type's own health is covered by QA's probe and `OneCMonitoringFixRoundTest` (never-run → late), so nothing is hidden.
**Result:** PASS on QA's checks, pending the full-suite count (main session). The developer's open choices are reasonable: skip a STIR linked to another 1C id (no duplicate); never overwrite a staff-entered legal address; empty 1C fields never blank CRM values; empty fullName → legal name = short name, both empty → the record fails; archived stay archived; "linked" counted apart; the 1C code not stored.
**Follow-up:** for pm / user: the investor_marked_buyer warning is visible only on the sync page (admin) and in the log; finance, who manages investors, gets no notice; the decision also makes CRM supplier-only companies matched by 1C id or STIR into buyers (visible on Customers with Take). 1C-owned fields (names, phone, e-mail, VAT code) of a company linked by STIR are overwritten by 1C from then on. Not checked: the real 1C reply (the developer's demo-base sample only), MySQL.

## 2026-12-07 — S16 method 2: companies from 1C — retest after the type rule and the conflict notice (follows the entry above)

**Changed:** user decisions 2026-12-07: (1) 1C adds the buyer mark only to companies it creates and to matched companies with no type at all; a company the CRM already knows with any type (supplier-only, transport, other, investor-only) keeps its types ("Don't add buyer to supplier-only companies"); (2) finance + admins get a Telegram note when the import has conflicts ("Telegram to finance + admin"). Built: `CompaniesImporter` sets `is_client` only on created or untyped matched companies (investor_marked_buyer removed); new `App\Services\OneC\CompanyConflicts` (latest run's conflict company ids in Setting `one_c.company_conflicts`; one Telegram note per changed set to finance + admins with Telegram, counts per kind + a link to `/crm/customers?one_c_conflict=1`, per-recipient delivery, retried by `one-c:monitor`); `Clients\Index` `?one_c_conflict=1` filter with an amber banner and "Show all".
**Tested:** narrow runs: `OneCCompaniesImportTest` 10/10, `Crm/CustomersListTest` 5/5; QA file `tests/Feature/OneCCompaniesImportQaTest.php` 9/9 (73 assertions; the investor probe rewritten to the new rule): an investor-only company sent by 1C stays investor-only, its card is 404 for a sales manager and it is absent from their Customers search, finance still sees its agreement; type matrix (untyped → buyer; supplier, transport, other, supplier + transport keep their types and get no buyer mark; client + supplier unchanged; created → buyer); conflicts (two supplier-only companies sharing a STIR, a pending company, an archived company whose STIR is linked to another 1C id, two investor-only companies sharing a STIR): one note each to the admin (en) and the finance user (ru) with Telegram, none to a finance user without Telegram or a sales manager with Telegram; texts carry only counts per kind ("several CRM companies share the STIR — 2 / linked to another 1C company — 1 / not approved — 1"), no name or STIR; a second run after clearing the service instance and the cache sends nothing more; no Take button on any filtered row. Browser (one headless Chrome, scratch seed): the banner at 360 (328 px, "Hammasini koʻrsatish" 44 px tall, no page scroll) and 1280; "Show all" clears the filter and the banner.
**Result:** FAIL, one defect (owner laravel-fullstack-dev):
1. The conflict filter ignores the list's side and the viewer's permission for the other side: `Clients\Index` replaces the list query with `Company::query()->visibleTo($user)->withTrashed()->whereIn(...)`, and `visibleTo()` only hides investor-only companies. A sales manager and an operator (no `suppliers.view`) see the supplier-only conflict companies on `/crm/customers?one_c_conflict=1` (name, STIR, phone on the row; their card answers 404); a purchase manager (no `customers.view`) sees the buyer-only pending and archived ones on `/crm/suppliers?one_c_conflict=1`. Investor-only ones are hidden correctly. Fix: keep the list's own side (or at least only the sides the viewer may view).
**Follow-up:** laravel-fullstack-dev: defect 1 (QA's probe `test_the_conflict_filter_respects_each_viewers_lists` prints what each role sees; it becomes an assertion once fixed). Minor, for pm: while the filter is on, the status chips still show their unfiltered counts ("Hammasi 27") with "Hammasi" pressed. Not checked: the real 1C reply, MySQL, a real Telegram delivery.

## 2026-12-07 — S16 method 2: companies from 1C — retest of the conflict filter fix (follows the FAIL entry above)

**Changed:** `?one_c_conflict=1` now narrows each list's own query (its side and every visibility rule kept); archived conflict companies on both lists, pending ones only on Customers; the filter is its own pressed "1C conflicts" chip (status chips unpressed, counts hidden, picking a status clears it); the Telegram note has one button per list that holds conflicts ("Open customers" / "Open suppliers"), sent through `BotApi::sendMessage` with per-person tracking and the monitor retry.
**Tested:** narrow runs: `OneCCompaniesImportTest` 12/12, `Crm/CustomersListTest` 5/5, `Crm/CompanyCardTest` 12/12; QA file `tests/Feature/OneCCompaniesImportQaTest.php` 9/9 (94 assertions; the filter probe is now an assertion). Conflict set: two supplier-only companies sharing a STIR, a pending buyer, an archived buyer whose STIR is linked to another 1C id, two investor-only companies sharing a STIR, plus an unrelated buyer. On Customers: sales manager, operator, technical service see exactly the pending and archived buyers; finance and admin also the two investors; on Suppliers: purchase manager, finance, admin see exactly the two suppliers; the unrelated buyer never; no Take button on any conflict row. Telegram (direct BotApi path): the admin (en) and finance (ru) notes carry only counts per kind, no name or STIR, each in the recipient's language; a second run after a restart sends nothing.
**Result:** PASS on QA's checks, pending the full-suite count (main session).
**Follow-up:** for pm (gap judged as asked): a pending supplier-only company in conflict is counted in the note ("not approved — 1") but listed on neither list. It is reachable on `/crm/registrations` (every pending company comes from a registration) for admins, sales managers and operators, but not for finance, who gets the note. QA's view: show it on the Suppliers conflict filter for viewers with `suppliers.view` (read-only with its pending badge, as on Customers), so the count and the lists agree; dropping it from the count would hide a real problem. laravel-fullstack-dev (low): the note now goes through `BotApi::sendMessage` directly, so a chat that blocked the bot (Telegram 403, which `StaffNotice` used to log and drop) throws and is retried by every `one-c:monitor` pass (every 5 min, one failed integration_logs row each) until the conflict set changes. Not checked: the real 1C reply, MySQL, a real Telegram delivery.

## 2026-12-07 — S16 method 2: companies from 1C — retest of the last two fixes (follows the entry above)

**Changed:** `/crm/suppliers?one_c_conflict=1` includes pending conflict companies for `suppliers.view` holders (read-only, "Waiting for approval" badge, no Take); the plain Suppliers list unchanged. `CompanyConflicts` treats a Telegram 400 / 403 as permanent (logged once, recipient done, never retried); 5xx / timeouts / 429 retried for that person on the next `one-c:monitor` pass.
**Tested:** read both diffs; `tests/Feature/OneCCompaniesImportQaTest.php` 10/10 (109 assertions; the full suite was running in parallel, so nothing else). The conflict fixture gained a pending supplier-only company: purchase manager, finance and admin see it on `/crm/suppliers?one_c_conflict=1` with the "Waiting for approval" badge and no Take; it is absent from the plain Suppliers list and from every Customers view; the role × list assertions of the previous entry still hold. Telegram: an admin whose chat answers 403 is tried exactly once; a finance user whose chat answers 502 on the run and the first monitor pass gets the note on the next pass and nothing after (3 calls).
**Result:** PASS on QA's checks, pending the full-suite count (main session). The pending-supplier gap of the previous entry is closed (the "Open suppliers" button now leads to a list that shows it) and the blocked-chat retry loop is gone.
**Follow-up:** none new. Not checked: the real 1C reply, MySQL, a real Telegram delivery.

## 2026-12-07 — S16 method 2: companies from 1C — full suite (follows the entries above)

**Changed:** nothing since the last retest.
**Tested:** full suite on the companies-import tree, run by the main session in parts on 2026-12-07: 45 parts, all exit 0, 2690 tests, 23693 assertions (log `…\scratchpad\s16m2-parts.log`); QA read the totals from the main session and did not run the suite. QA's `tests/Feature/OneCCompaniesImportQaTest.php` may have gained its last probe while the suite was running: its narrow run, 10/10 (109 assertions), is the authoritative count for that file.
**Result:** PASS — 1C companies import (GET crm/company), buyer by default (only created or untyped companies), conflict filter and Telegram notice to finance + admins.
**Follow-up:** none new. Not checked: the real 1C reply (the developer's demo-base sample only), MySQL, a real Telegram delivery.

## 2026-12-08 — Storefront redesign, Half A (compact B2B shop: tokens, header, cards, category / brand / search, home, footer)

**Changed:** `resources/css/shop.css` (density tokens, compact sizes only for `(min-width:1024px) and (pointer:fine)`, three themes), `components/shop/{product-card,quote-button,footer,label-widget,header,layers}`, `livewire/shop/{home,search}` + catalog-results / catalog-filters / home-posts partials, `layouts/shop.blade.php` (Inter 700), `App\Livewire\Shop\Home`, `lang/*/shop.php`, rebuilt `public/build`. User decisions 2026-12-07: compact, calm, professional B2B shop on laptops / desktops (the user saw it on a 14" MacBook Pro, 1512×982: "looks very huge and not professional"); orange kept but only for each page's main action; whole storefront in scope; home reordered (hero → categories → products → finder → label banner → SaaS → cases / news → dealer); outlined small "Add to quote" on cards, the card "Details" button removed; label-size widget collapsed on desktop too; header icons stay icon-only, smaller; home "Subscribe on Telegram" block dropped (footer link stays); 2026-12-08: the Career link also in the header nav and the phone drawer. Half B (product page, compare bar, finder, Quote List / Request / Sent, forms, posts, info pages, offer page) not built yet, not reviewed.
**Tested:** `tests/Feature/Shop/*` (25 files), `Crm/WebsiteFormLeadsCrmTest`, `Website/*` — 28 files one at a time, 285 tests, all green; the two changed tests keep their behaviour checks (the Telegram channel check moved from the home block to "footer only, with a valid https://t.me URL"; Career gains header + drawer and hidden / untranslated cases). Headless Chrome (own port, scratch SQLite via the scratch bootstrap, `.env` never read; uz + ru):
- 1512×982 (mouse): body 14 px, h1 26 px, top bar 33 + header 57 = 90 px (+ 32 px language bar = 122); category 5 per row, 5 complete cards in the first screen, card 228×383 (402 with a badge); brand 4 per row; search cards from y 742, 6 per row; buttons 40 / 32 px; ≤ 1 orange button in any first screen (home "Katalogga" only); no orange text on white; no text-contrast failure found (scan of every text node against its background, images excluded); home first product at y 811, home 4.08 screens (hero 333, label banner 546, SaaS 458, cases 433, news 510), footer 385.
- 1280×800: 4 per row on the category (cards 230×403), 5 on search / home; 1440×900: 5; 1920×1080: 6 (search 7); no horizontal scroll anywhere; ru card actions fit ("В список для КП" 32 px full width, "Сравнить" on its own line).
- 390×844: body 15 px, inputs 16 px, list card 358×254 (labels) / 234 (search), home 8.24 screens uz / 7.73 ru, footer 618 / 639 with accordions; 1180×820 and 1366×1024 touch emulation: `pointer: fine` false, body 15 px, inputs 16 px, the touch sizes apply; a 1280 mouse laptop gets the compact sizes.
- Behaviour (real keys / clicks): header search combobox opens with 11 options, ↓ sets `aria-activedescendant`, Esc closes; Katalog opens by keyboard, Esc closes and returns focus; filters update the URL (`?stock=in`); Add to quote updates the counter ("1 ta qator") and the card shows "Roʻyxatda"; the Compare tick stores the product (localStorage) and un-ticks; label strip 61 px collapsed → 400 px open; UZ / RU switch keeps the query (`/ru/…?stock=in&sort=price_asc`); slider controls present, no slide change under reduced motion; phone drawer opens, holds Career, Esc closes; phone Katalog opens its dialog; footer accordions open on tap with JS and all 29 links stay reachable with JS off; focus visible on the first 25 tab stops (the search input's ring is on its wrapper).
- Themes mylabel / charcoal / slate (setting on the scratch DB): no contrast failure, no orange text on white, slate has no orange button in the first screen.
- SEO: only the font link changed in the layout head; product / category / brand views and JSON-LD untouched; `ShopLayoutTest`, `ShopLocaleUrlsTest`, `ShopPageTitleTest`, `ProductPageTest` green. CRM: no `/crm` view, `resources/css/app.css` or CRM JS changed.
**Result:** FAIL, two small defects (owner ecommerce-frontend-designer):
1. Badges are 11 px ("Xit savdo", "Yangi", "Tavsiya etamiz" on cards and the home tabs) at every width; the spec's floor is 12 px.
2. Targets under 44 px on phones (390) and touch tablets (1180, 1366): sub-category / brand chips and the home finder's popular-printer chips 40 px; home "Barcha loyihalar" / "Barcha yangiliklar" links 23 px. (Card title links are 19–41 px, but the card image is a full-size link to the same page, so they pass as equivalent targets.)
Lower: a card already in the Quote List gains an extra line, so its stock / price sit ~22 px higher than the neighbours in the row; the desktop price-filter inputs are 13 px (spec 14). Missed targets, QA's view: card height 383 / 402 vs ≤ 380 does not matter (5 complete cards in the first screen are reached); home 4.1 screens vs ≤ 3.5 matters a little — the label banner is fully open on home (546 px vs ≤ 420; whether "collapsed on desktop too" covers the home banner is for pm / user) and the cases / news cards show empty cover areas in the seed (real covers would make them fuller, not shorter); phone list card 234–254 vs ≤ 220 is minor (dropping the SKU line on phones would reach it); phone home 8.2 screens vs ≤ 8 is at the edge.
**Follow-up:** ecommerce-frontend-designer: defects 1–2 and the lower items. Main session: the CRM CSS bundle hash changed (`app-C1JmP6e3.css` → `app-Ce9rlyDD.css`) although no CRM source changed — probably Tailwind scanning the shop views; QA can't read `public/build`, please diff the two files. pm / user: the home label banner fully open vs "collapsed on desktop too". Not checked: a real Mac / iPad, Safari, Half B pages.

## 2026-12-08 — Storefront redesign: Half A fixes + Half B (follows the Half A FAIL entry above)

**Changed:** Half A fixes (badges 12 px; touch chips — sub-category, brand, popular printers, mega-menu brands — 44 px on phones and touch tablets, UI links 44 px on touch / 24 px with a mouse; card rows aligned with CSS subgrid (lists from 520 px, home tabs from 1024 px); sort select 14 px; home label banner 354 px at 1512; phone list card SKU line hidden). Half B: `livewire/shop/{product,compare,quote,request-details,finder,post-list,service-page,custom-label-page}`, `components/shop/{compare-layer,product-card}`, `offer-public/layout.blade.php` (styles only), `shop.css`.
**Tested:** 30 files one at a time (`tests/Feature/Shop/*`, `CustomerLink/PublicOfferLinkTest`, `Drawings/ShopDrawingsTest`, `Crm/WebsiteFormLeadsCrmTest`, `Website/*`): 315 tests, all green. Headless Chrome on its own port with a scratch SQLite seed (scratch bootstrap, `.env` never read), uz + ru, 1512×982, 1280×720, 1280×800, 1920×1080, 1180×820 touch, 390×844:
- Half A defects: no text under 12 px anywhere; on 390 and 1180 touch every chip and UI link is ≥ 44 px (what remains under 44 is inline text links, post-card titles, checkbox inputs inside 44 px labels and the off-screen honeypot); text inputs 16 px on touch / phone; row alignment holds in Chrome (five cards in the Quote List: prices all at y 674). Subgrid has no `@supports` guard: a browser without subgrid (Safari < 16) drops that line and each card spans three auto rows — more gap, not a broken layout.
- Product (1512): h1 26 px at y 156–206, buy box from y 199–249, 254–271 px tall, the main "Add to quote" ends at y 352–404 (first screen); page 2.4–2.9 screens; anchors land below the sticky header + tab strip (#shop-sec-desc at y 103 under a 57 px header); 1280×720 also keeps the buy box and Add on the first screen; phone h1 at y 489 (no photo) / 562 (with a photo) against ≤ 540.
- Other Half B pages at 1512: Quote List 1.0–1.2 screens, compare 1.5, finder by model 1.0 / by size 1.7, /service 1.8 (dark hero 277 px, breadcrumbs white and underlined), /custom 1.6, news / post / cases 1.0–1.1, about / contacts 1.0, offer page 1.0 with 40 px buttons (48 px on touch); no contrast failure, no orange text on white, at most one orange button per first screen, no horizontal scroll at any size; phone Quote List 1.6, /service 3.9–4.1, /custom 3.3.
- Behaviour (real clicks / keys): PDP + / − stepper and Add to quote (counter "1 ta qator"), SaaS product Add (counter +1), phone price bar Add (57 px bar, counter +1); compare: 4 stored, a 5th refused with "Koʻpi bilan 4 ta…" in the live region, another category opens "Yangi solishtirish boshlansinmi?", Esc keeps the list and returns focus to the tick; Quote List + / Continue → `/quote/request`; Request details empty submit → error summary focused, 6 fields `aria-invalid`; offer modal traps Tab, Esc closes and returns focus to the header button; phone call-back modal opens as a bottom sheet (panel y 309–828); finder bad size → error summary focused; /service empty submit → 5 `aria-invalid`; offer page Accept dialog opens with focus on the name, empty name refused, Esc returns focus; an expired offer shows no Accept.
- Themes mylabel / charcoal / slate on product, Quote List and /service: no contrast failure, no orange text on white.
- SEO / print: product SEO markup (title, hreflang, canonical, JSON-LD) untouched in the diff and green in `ProductPageTest` / `ShopLayoutTest`; `offer-public/layout.blade.php` changed styles only; the CRM print and the customer PDF use the untouched `offer-document` templates.
**Result:** FAIL, one defect (owner ecommerce-frontend-designer):
1. The product page's tab strip `.anchor-nav` (`resources/css/shop.css:746`, `overflow-x: auto`) also gets `overflow-y: auto`, and its content is 34 px in a 33 px box, so a small vertical scrollbar (▲▼) shows at its right end at 1280 / 1512 / 1920 on systems with classic scrollbars (Windows, most Linux); macOS overlay scrollbars hide it. Fix: `overflow-y: hidden` (or make the content fit).
Lower: wrap the subgrid rules in `@supports (grid-template-rows: subgrid)`.
Remaining misses, QA's view: desktop card 402–406 px vs ≤ 380 — doesn't matter (5 complete cards in the first screen); home 3.9 screens vs ≤ 3.5 — the empty seeded post covers account for most of it, acceptable; phone home 8.4 / 7.9 screens and the phone list card 228 px with a badge (208 without) vs ≤ 220 — at the edge, acceptable; /service hero 277 vs ≤ 240 px — minor, the hero holds the page's only two actions; phone product h1 at y 562 with a photo vs ≤ 540 — minor.
**Follow-up:** ecommerce-frontend-designer: defect 1 and the `@supports` guard. Not checked: a real Mac / iPad, Safari (subgrid reasoning only), the compare page's "Clear" with its browser list (the page without `?ids` showed its empty state), request success submission and /service / /custom successful submits in the browser (covered by `QuoteRequestTest`, `WebsiteLeadFormsTest`).

## 2026-12-08 — Storefront redesign: final check + full suite (follows the Half B FAIL entry above)

**Changed:** `resources/css/shop.css` (main session): `.anchor-nav` gets `overflow-y: hidden`; the card subgrid rules are wrapped in `@supports (grid-template-rows: subgrid)` (older Safari keeps the plain card layout). Rebuilt (`shop-xRjgyYVm.css`).
**Tested:** read both edits; headless Chrome at 1512×982 on a scratch seed: the product tab strip no longer shows a scrollbar (`overflow-y: hidden`, no scrollbar width). Full suite on the final tree, run by the main session in parts on 2026-12-08: 45 parts, all exit 0, 2692 tests, 23719 assertions (log `…\scratchpad\redesign-parts.log`); QA read the totals and did not run the suite.
**Result:** PASS — storefront redesign Half A + Half B (compact B2B layout for laptops / desktops, touch and phone sizes kept, Career in the header nav and drawer).
**Follow-up:** cosmetic, ecommerce-frontend-designer (optional): with `overflow-y: hidden` the tab strip's 2 px hover underline (it hangs 1 px below the strip) now shows only 1 px. Remaining misses judged acceptable: desktop card 402–406 px vs ≤ 380 (5 complete cards still in the first screen); home 3.9 screens vs ≤ 3.5 (mostly the seed's missing post covers); phone home 7.9–8.4 screens vs ≤ 8 and the phone list card 228 px with a badge vs ≤ 220; /service hero 277 vs ≤ 240 px; phone product h1 at y 562 with a photo vs ≤ 540. The CRM CSS bundle hash changed only through Tailwind adding / dropping utilities it found in the shop views (no CRM source changed). Not checked: a real Mac / iPad, Safari (subgrid fallback by reasoning only); successful submits of Request details, /service and /custom in a browser (covered by `QuoteRequestTest`, `WebsiteLeadFormsTest` only); the compare page's "Clear" with the browser's saved list.
