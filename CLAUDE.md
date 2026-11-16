<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application running on PHP 8.4. You are an expert with the Laravel ecosystem. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists (settled decisions, non-obvious traps, standing constraints). Framework and package guidelines that only apply to specific paths (testing, frontend, components) also live there, under `.ai/rules/boost` — this is not just recorded decisions, it is load-bearing guidance you have not seen inline. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.
- Record durable rules with `record-rule` so the next agent or teammate inherits them instead of working them out again. Pass a `glob` (e.g. `app/Http/Controllers/**`), a short `title`, and a few-line `note`. Always use `record-rule`, never your native memory or notes tool — native memory is personal and session-scoped; only `.ai/rules` is shared with the team and persists in the repo.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== livewire/core rules ===

# Livewire

- Livewire allows you to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>

<!-- Project-specific content below is NOT managed by Laravel Boost — safe across `boost:install` reruns. -->

## Project Overview

CRM + e-commerce platform for **MyLabel**, a reseller of Auto-ID / retail automation equipment and supplies: label and receipt printers, labels, ribbons, scanners, POS, scales, software/services, servers, PCs, SaaS (cloud/rented servers), self-service kiosks, banknote counters, bill validators.

- **`/`** — public storefront (business buyers). **`/crm`** — staff backend (roles: admin, sales-manager, operator, finance, delivery, technical-service, purchase-manager; customers/suppliers are users too but never enter `/crm`).
- **1C** is the master for core catalog data (sku, name, price, stock) and receives offers, orders and purchasing documents. Two-way REST/JSON over a custom 1C HTTP-service.
- **Telegram**: Mini App (second storefront channel, same backend), assistant bot, and a planned restricted bot that OCRs a supplier invoice photo into `supplier_invoices`.
- No Filament — custom Livewire 4.4 (`App\Livewire\Crm\*`, `App\Livewire\Shop\*`), Tailwind v4.
- **Environment**: PHP/Composer not on PATH (OSPanel). PHP 8.4 at `D:\OSPanel\modules\PHP-8.4\PHP\php.exe`; composer at `D:\OSPanel\data\PHP-8.4\default\composer\composer.phar`, run as `php -d output_buffering=0 <phar>`. Local git repo, no remote (nothing pushed); one commit per QA PASS with message "S12: <change> — QA PASS".

## Team & Workflow

Six agents in `.claude/agents/` (older agents archived in `.claude/agents-archive/`, not used):

- **`pm`** — the user's default contact. **Always asks clarifying/case questions first** (standing rule, even for simple requests), one at a time, each with a recommended default. Scopes, resolves business ambiguity, delegates, and reuses agents via SendMessage for fixes/retests.
- **`laravel-fullstack-dev`** — default implementer: backend, CRM Livewire, schema/migrations, 1C, all Telegram (bots, Mini App, OCR).
- **`ecommerce-frontend-designer`** — storefront and the customer-facing offer page, plus product content, taxonomy and SEO.
- **`crm-ux-designer`** — `/crm` design, mockups and design reviews.
- **`business-analyst`** — review-only: supply-chain and document-workflow rules (procure-to-pay, order-to-cash, inventory/1C, service, segregation of duties). Writes reviews under `.claude/reviews/`, never edits code. pm consults it before a new document type, role or status flow is designed.
- **`qa-tester`** — verifies every change (tests + manual checks, every affected role) and is the **only writer of `PROGRESS.md`** (append only, never overwrite) **and of this file** (updated at phase end or when pm hands over decisions). pm doesn't report work as done without a PASS entry in PROGRESS.md.

This file records current rules and design; `PROGRESS.md` records what's built and verified.

## Architecture Decisions

- **Roles/permissions**: `spatie/laravel-permission`. Every participant (staff, customers, suppliers) is a `users` row on the `web` guard, told apart by role (no separate customer guard). `config/crm.php` `staff_roles` / `participant_roles`. A user may hold several staff roles but **never staff + participant together** (`User::assignRole()`/`syncRoles()` throw). No role = zero permissions, no `/crm`.
- **CRM entry**: the `/crm` group requires `crm.access` (staff roles only); each section has its own permission from `config/crm.php`. The `admin-only` gate exists for sections without a permission (only 1C "Sync now" uses it).
- **Own-records scoping** (query scope, not a permission): sales managers may create offers/orders for **any** client. New document `manager_id` = client's `companies.manager_id`, else the creator. Scoped roles see `manager_id = me OR created_by = me`. Changing a client's manager doesn't move existing documents. `App\Models\Concerns\HasStaffVisibility` + `config/crm.php` `document_visibility`. Unscoped: offers → admin, operator; orders → admin, operator, finance; any other role with the view permission is scoped. `OfferPolicy`/`OrderPolicy` return 404 out of scope. **Leads**: unscoped = admin only; others with `leads.view` see own **plus unassigned** leads; out of scope → 404. Unassigned website drafts (no manager, no creator) are visible to admin/operator only. **Deliveries** (S10, `Delivery::visibleTo()`):
  - `deliveries.manage` (admin, operator) sees all.
  - A courier (`deliveries.update-status` only) sees only deliveries assigned to them: pending, plus completed or cancelled in the last 30 days (cancel reason hidden). Out of scope → 404.
- **Timezone**: `Asia/Tashkent`. **One legal entity**: Settings → Company details (`App\Livewire\Crm\Settings\CompanyDetails`).
- **Prices include VAT** (sales and purchase). Line VAT = line_total × rate / (100 + rate). Total = Σ line totals; vat_total = Σ line VAT; subtotal = total − vat_total. Whole sum, half up. Item tables carry `vat_amount`. `App\Services\Documents\DocumentTotals`. Foreign-currency POs will need cents later (not handled).
- **Pricing**: by customer type only, 3 price types: Client ("Mijoz"), Software integrator ("Dasturiy integrator"), Dealer ("Diler"). **No quantity tiers** (don't re-add `product_price_tiers`; agreements have no `min_qty` either: one line per product, one price). Precedence: manual price > active price agreement > company's price type > base 1C price. Lines snapshot price + `price_source`. `App\Services\Pricing\{PriceResolver,ResolvedPrice,StockAvailability}`, `App\Services\Documents\SalesLineBuilder`. Guests/no company: `DefaultPriceType::forStorefront()` (Client), no agreement.
- **Currency**: UZS for everything. Only POs may be foreign currency (their supplier invoice and payment follow). PO, supplier invoice and payment each store their own `exchange_rate` + `exchange_rate_date` (null for UZS); the difference is FX gain/loss.
- **ULID primary keys for every business document** (offer, order, delivery, price agreement, client invoice, supplier invoice, purchase order, goods receipt, service ticket, payment) — shareable without leaking volume. Everything else (Product, Company, User, Category, Lead, Tender, SalesContract, …) is auto-increment.
- **Clients are Companies** (`companies`); customer-role users are contacts; documents use `company_id`; suppliers in the same table (`is_client` / `is_supplier` / `is_transport` / `is_other`). Contacts link through `company_user`; **exactly one primary company per user**, enforced by virtual generated `company_user.primary_user_id` + unique index (virtual because MySQL rejects ON DELETE CASCADE on a stored one's base column). Change only via `User::makePrimaryCompany()`; `CompanyUser` hooks assign the first and promote the oldest remaining (bulk `detach()` and cascade deletes skip them). `registration_status` (default `approved`; Mini App starts `pending`); pending companies are excluded from client pickers (`Company::activeClient()`) and the 1C create-company push. Contacts have a role (enum); `companies` has a default contact; signatory phone = `users.work_phone`, else company phone.
- **Stock write path**: 1C owns physical stock; `stock_balances` is written **only** by the 1C stock sync. The CRM enters goods receipts (and repair write-offs), pushes them to 1C; stock changes when 1C posts and syncs back. The CRM owns `stock_reservations`.
- **Status history**: one polymorphic `document_status_history` table for every document type (optional `event` column, `DocumentHistoryEvent`).
- **Morph map**: `AppServiceProvider` `Relation::enforceMorphMap` with stable aliases; add an alias for every new morphable model.
- **Languages**: `uz` (Latin) default, plus `ru`, `en` (`config/crm.php` `locales`/`locale_names`). Per user `users.locale` (null = default) via `User::preferredLocale()`, set in My Profile or by an admin on `/crm/users/{user}`. `SetLocale`: signed-in user's language, else session. The CRM switch (`GET /locale/{locale}`) is only on the login page; a user with no saved language gets the default whatever the login page showed. **Never use `config('app.locale')` as the default language** (`App::setLocale()` overwrites it); use `config('crm.default_locale')`. Bot messages follow the user's language, else Telegram `language_code` if supported, else uz. Phone placeholders +998. uz dates use Carbon `uz_Latn` (`config/crm.php` `date_locales`, applied in `AppServiceProvider` at boot and on `LocaleUpdated`).
- **Migrations convention**: until production, edit the original `create_*` migration (no `add_*`/alter), rebuild with `migrate:fresh --seed`. Every new table ships with model + relationships + factory + realistic seeder.
- **Production DB**: MySQL (verified on MySQL 8.4.4 and SQLite; MariaDB untested). Composite indexes: (manager_id,status) and (company_id,status) on the 10 document tables, deliveries (assigned_user_id,status), client/supplier invoices (status,due_date), leads/tenders (manager_id,status), tasks (assignee_id,status), products (category_id,status), 4 offers-list indexes, sessions (user_id,last_activity), integration_logs (status,created_at); morph type columns `string(32)`. Name long indexes explicitly (64-char limit). Query rules: no `whereDate()` on indexed columns (use ranges); offer search matches companies via `orWhereIn(company_id, Company::search())`; price many lines with `PriceResolver::resolveMany()`.
- **Search rule** (pickers and searches): from 3 characters, at most 20 results, name/STIR/SKU, covers oʻ/gʻ apostrophe variants, Cyrillic case variants, ё=е (`App\Services\Search\SearchTerm`); `SearchTerm::like()` escapes `%`/`_` (escape `!`). Beyond the generated variants, case-insensitivity depends on DB collation.
- **Document numbering**: `DocumentSequence` (period row via `insertOrIgnore`, read under `lockForUpdate`). An offer's number is taken only after pricing succeeds (no gaps on refusal). `documents:prepare-sequences` pre-creates next year's rows incl. `sales_contract` (1 Dec 03:00).
- **Settings cache**: `Setting::lookup()` caches forever; save/delete through the model to forget. Raw writes leave stale values.
- **Copy to clipboard**: always `x-crm.copy-toast` + `window.crmCopyText()` (Clipboard API → `execCommand` → "Press Ctrl+C"). Never report "copied" when it wasn't.
- **Sessions**: `SESSION_LIFETIME=5256000` (~10 years, database driver), no "remember me". Admin ends sessions per device or all (also rotates `remember_token`) on `/crm/users/{user}` — the only way to withdraw access. Global lifetime, so it applies to storefront sessions too.
- **CRM sign-in**: email + password, or mobile + 6-digit Telegram bot code. Phone comes from Telegram "share contact" during linking (Profile → "Connect Telegram" → one-time `t.me/<bot>?start=<token>`). Code hashed, 5 min, 5 tries, 60 s resend cooldown, same reply whether or not the number is known. `App\Services\Auth\TelegramLoginCode`, `App\Services\Telegram\{BotApi,UpdateHandler}`, webhook `POST /telegram/webhook` (outside the web group, `X-Telegram-Bot-Api-Secret-Token`), `php artisan telegram:set-webhook`. Env `TELEGRAM_BOT_TOKEN`, `_BOT_USERNAME`, `_WEBHOOK_SECRET`. Without a token, local/testing log outgoing messages.
- **Dev login bypass**: `CRM_DEV_AUTOLOGIN=true` (only with `APP_ENV=local`) signs `/crm` in as `CRM_DEV_USER` (default seeded admin), topbar DEV role switcher (`DevStaffSeeder`). Gates still apply. Runs only on `crm`, `crm/*`, and `/livewire*` POSTs whose every component `memo.path` is `crm` or `crm/…`; uploads/assets never sign in, so the shop stays guest.

### Telegram assistant bot (built; live setup pending)

- **Bots**: one bot by default (login bot = assistant). `TELEGRAM_ASSISTANT_BOT_TOKEN` moves the assistant to a second bot with webhook `POST /telegram/assistant/webhook` and its own secret (`config/services.php`, `App\Services\Telegram\TelegramBots`).
- **Main account** via Telegram Business: only ids in `TELEGRAM_BUSINESS_ACCOUNT_IDS` are trusted (empty = ignore all, fail closed). All message types (file id only, edits/deletes, outgoing) stored in `telegram_conversations` / `telegram_messages` (`BusinessUpdateHandler`, `ConversationRecorder`). Unknown sender → one lead (`telegram_main_profile`) + one greeting with the bot link; known client → saved, no reply.
- **Assistant bot** asks only for "Share contact"; only the sender's own contact; creates a no-role user with verified phone, no email (`AssistantChatHandler`).
- **Mini App**: `/mini-app` + stateless `/api/mini-app/*` (state, sections, stir, registration, offers, orders, purchase-orders), each call verified by initData (`VerifyTelegramInitData`, `TELEGRAM_INIT_DATA_TTL`) and rate-limited. These are the only `/api` routes. Registration: name, STIR (`App\Services\Stir\StirLookup`, no driver yet), types buyer/supplier/transport/other. New STIR → pending company; existing STIR → pending contact join; one pending registration per user. Sections by approved type: buyer offers/orders (deliveries "coming soon"), supplier POs.
- **Registrations** `/crm/registrations` (`registrations.view`/`.approve`, `App\Services\Registrations\RegistrationReview`): approve assigns the role, converts the lead, queues notices; approver becomes manager (a join keeps the existing one). Pending oldest first; Approve/Reject only in the `?registration=` quick view; "Check STIR again" (`StirCheck`); "Also add type" on joins. A new buyer company gets a price type picked on approve (default Client, `App\Services\Pricing\DefaultPriceType`; **only an admin may give Dealer/Integrator**, others give Client); a join keeps the company's. Reject: reason (`App\Enums\RegistrationRejectReason` → `rejection_reason_code`) + prefilled message in the person's language. Approve previews the message; STIR not found → "I checked this company exists" tick required (`stir_confirmed_by/_at`). 30 s refresh; decided meanwhile → "Approved/Rejected by X", buttons disabled. Website registrations: see Storefront → Website requests in the CRM.
- **Lead page** `/crm/leads/{lead}` (`App\Livewire\Crm\Leads\Show`, `App\Services\Leads\LeadWorkflow`): conversation across both channels with tags; Take (row lock, **status stays `new`**), Assign… (admin), Create company from lead… (approved client, Client price type, manager = lead's manager else actor, contact user with no email + customer role + Telegram link), Link to existing company…, Mark as lost… (reason required), Open registration. A pending registration disables Create and Link. Timeline: registration submitted/approved/rejected, converted, lost. Converted lead → "Open contact".
- **Leads list** `/crm/leads` (`Leads\Index`, `App\Services\Leads\LeadQuery`): last message + channel, unread count, Unassigned/Mine/Unread chips, message search, Take. Sidebar badge = new unassigned (incl. website form leads) + own with unread. Website form leads: see Storefront → Shop forms → Leads.
- **Conversations** `/crm/telegram` (`telegram-conversations.view`), read-only, links to lead + registration status. **No own-records scope: every sales manager and admin sees all conversations, by design.** Unread per staff user (`telegram_conversation_reads`, `telegram_conversations.last_inbound_message_id`, `App\Services\Telegram\{UnreadMessages,NavBadges}`): "New messages" divider, opens there; sidebar badges Telegram (unread), Registrations (pending).
- **Files** on demand via `crm.telegram.files.show`; `crm.telegram.files.status` (JSON) first (getFile reused 50 min). 410/413/502 shown in place; >20 MB → "Open in Telegram"; stickers labelled, no button.
- Env: `TELEGRAM_ASSISTANT_BOT_TOKEN/_USERNAME`, `TELEGRAM_ASSISTANT_WEBHOOK_SECRET`, `TELEGRAM_BUSINESS_ACCOUNT_IDS`, `TELEGRAM_MINI_APP_URL`, `TELEGRAM_INIT_DATA_TTL`, `STIR_LOOKUP_DRIVER/_URL/_TOKEN/_TIMEOUT`, `SHOP_TELEGRAM_CHANNEL_URL` (newsletter link; empty hides it).

### 1C integration (built; 1C's HTTP-service doesn't exist yet)

- The CRM polls and pushes; 1C has **no** `/api` routes. `App\Services\OneC\OneCClient` (retries connection errors/5xx). `App\Enums\OneCSyncType` = 17 data types with direction, handler (`App\Services\OneC\Handlers\*`) and cron. `SyncRunner` logs to `integration_logs`, advances `sync_cursors` only after commit. **Every inbound import** keeps its cursor before the first failed record (`InboundImporter::nextCursor()`): a stuck record holds that type until fixed. `App\Jobs\RunOneCSync` unique per type. `config/one_c.php` + `ONE_C_*` env; the token never goes to logs. Endpoint details: `.claude/integrations/1c-api.md` (user fills in).
- **Inbound**: price types, warehouses (daily), products/companies/payments (30 min), prices (hourly), stock (15 min). Writes only `Product::ONE_C_OWNED_COLUMNS` (+ bookkeeping); companies get only fields 1C sends. Products: lookup `withTrashed()` by unique `sku` and restore; new SKUs created `draft` with generated `slug`.
- **Outbound** (every 5 min): orders (accepted/delivered), POs (approved and later), goods receipts (posted), supplier invoices (approved/partially paid/paid); create-company-by-STIR on demand (STIR, no 1C id).
- **Offers → 1C**: every change (not link settings) marks "Waiting for 1C"; coalesced push of the latest version: first POST stores 1C id/number, later PUT, deleting a synced draft sends DELETE. Idempotency key `offer:{id}:v{n}`. Retries 1/5/15 min then hourly; >24 h → "1C sync problem". Nothing in the CRM is blocked. **The internal note is never sent**, and a notes-only change doesn't mark waiting (`Offer::NOT_SYNCED_COLUMNS`). `App\Jobs\PushOfferToOneC`, `App\Services\OneC\OfferSync`, `Handlers\OffersPusher`.
- **Website offers → 1C** (S4): never pushed without the company's `external_1c_id` (also after Send); they wait with "Waiting for the client in 1C" (`Offer::awaitsCompanyInOneC()`, no 24 h flag). The approve job runs the company create; success (`CompanyCreatePusher` → `OfferSync::companyReady()`) pushes them; the scheduled Offers run retries the company create first. A company create that keeps failing shows only on `/crm/sync-1c` (accepted).
- **Orders → 1C**: accept, reduce/close remaining and the automatic/service-only `delivered` set waiting; every push of an order 1C already has uses the `update` endpoint. Push includes the contract, omits the note (`OrdersPusher` excludes `notes`, `sales_contract_id`). **Cancellations are never sent**; if 1C already had the order, the page shows a "cancel it in 1C by hand" reminder (`Order::needsManualOneCCancel()`); cancelling before that clears waiting. Orders show "1C problem" on the **first** failed push.
- **Shipments → 1C** (S10, `1c-api.md` §7d): a completed delivery with accepted qty > 0 is sent once (idempotency `delivery:{id}`).
  - Scheduled every minute while due.
  - "1C problem" on the first failure.
  - "Waiting for the order in 1C" (never flagged) until the order has a 1C id; the run pushes the order first.
  - Never sent: notes, photos, refused qty. `App\Services\OneC\DeliverySync`, `Handlers\DeliveriesPusher`.
- **Client invoices → 1C** (S11, `1c-api.md` §7e): sent once on issue, never updated, key `client_invoice:{id}`; a delivery invoice waits for its delivery in 1C ("Waiting for the delivery in 1C", never flagged; the run pushes order and delivery first), a service invoice for its order; "1C problem" on the first failure; reply's 1C id/number stored (payment matching). Never sent: note, paid amounts, status, cancellations (manual-cancel reminder when 1C had it; a not-yet-pushed cancelled invoice clears its sync state). `App\Services\OneC\InvoiceSync`, `Handlers\ClientInvoicesPusher`.
- **Refund requests → 1C** (S11, §7f): sent once, key `refund:{id}`, every minute while due; cancel never sent (manual reminder). `RefundSync`, `Handlers\RefundsPusher`.
- **Payments ← 1C** (S11, §9, `Handlers\PaymentsImporter`): posted → confirmed, unposted → pending (cancelled if it had been confirmed), deleted → cancelled. Payer by 1C company id, else STIR; unknown → no company + STIR, flagged, re-resolved every run (D6). A 1C cancel, a lowered amount (newest allocations removed until it fits; flagged only if any were removed) or a payer change (all allocations removed; unknown new payer → no company) is flagged, logged, invoices re-derived; every confirmed → cancelled is flagged; no Telegram notice. Foreign currency flagged, never matched, not credit. Outgoing payment naming a refund (basis id or RFD number) marks it paid (paid less → difference back to credit; paid after cancel → paid with warning); **1C cancelling that payment puts the refund back to requested (or cancelled), credit held again (or returned)** (user 2026-11-14); unlinked outgoing never touches credit.
- **Sales contracts → 1C**: created once, offer-style queue (`App\Jobs\PushSalesContractToOneC`, `App\Services\OneC\ContractSync`, `Handlers\SalesContractsPusher`, every minute while due, flagged after 24 h). `1c-api.md` §7c, `config/one_c.php` `sales_contracts`.
- Not configured → line shows "Not configured", schedule doesn't run, offers/contracts stay waiting with no jobs/logs.
- **Sync page** `/crm/sync-1c` (`App\Livewire\Crm\Integrations\OneCSync`, `integrations.view`): one line per type with direction, last run, result, counts, "Sync now" (confirm modal, `admin-only` gate). Refreshes every 30 s. Schedule stays in code (no on/off/interval controls).

### Offer customer link & PDF

- `/offer/{NUMBER}-{16-char code}`, no login, only the code checked (ascii_bin); bad/unknown/private links → same 404. `PublicOfferController`, `App\Services\Documents\{OfferPublicLink,CustomerAcceptance}`.
- Staff enable it with the Public checkbox; Generate/Copy/Regenerate; Send creates the link if missing and copies it.
- Headers noindex, no-referrer, no-store, frame deny on every `/offer/*` response incl. 429 (`PublicOfferHeaders`, priority in `bootstrap/app.php`); `robots.txt` disallows `/offer/`. Separate `offer_session` cookie (2 h, path `/offer`).
- Rate limits: views 30/min (bots excluded), PDF 10/min, accept 5 per 10 min per IP and per code. `BlockOfferEnumeration`: 20 not-found per IP in a clock hour → 429 on all `/offer/*` until the hour ends.
- OG tags in the offer's language, never the total, template image. Signed-in staff see a banner and no Accept; staff POST → 403.
- Accept requires name + phone; records history meta (source `customer_link`, name, phone, IP, browser), creates exactly one `new` order (race safe), queues `App\Jobs\NotifyManagerOfOfferAccepted` (ids only; links to the order page). Closed offers show a notice. The page renders the template as it is now (no snapshot).
- **PDF**: `barryvdh/laravel-dompdf`, `App\Services\Documents\OfferDocument`, DejaVu font. Customer PDF omits notes, price type, ids; CRM Print/PDF adds watermarks; "Page N of M" via `page_text`; dates via `OfferDocument::sentenceDate()`; ru labels the date "Действует до".

### Customers, suppliers and price agreements (S8, built; spec `.claude/crm/customers-and-agreements.html` #spec, review `.claude/reviews/2026-11-04-s8-customers-agreements.md`)

- **Lists**: `/crm/customers` (`customers.view`) and `/crm/suppliers` (`suppliers.view`), one component `Clients\Index` in two modes; everyone with the view permission sees every row. Search from 3 chars by name, STIR, company or contact phone. Chips: All / Mine / Unassigned / Blocked / Waiting for approval (pending only here, read-only) / Archived. Take on unassigned rows (sales managers, row lock).
- **New company** `/crm/clients/create` (`customers.manage` or `suppliers.manage`): STIR required (9/14 digits); live and locked duplicate check incl. archived and pending registrations. A duplicate is refused with a link; an admin may "Create as a branch…" (reason required, history `created_as_branch`, short name prefilled). Approved at once; a sales-manager creator becomes manager; queued for 1C create-by-STIR.
  - **Supplier mode**: only with `suppliers.manage` (purchase manager, admin). Purchase managers create suppliers only (no Buyer). Users without `suppliers.manage` can't create a supplier-only company or untick Buyer so a card becomes supplier-only.
  - Foreign supplier: "Foreign company" tick, country + registration number instead of STIR (suppliers only).
- **Company card** `/crm/clients/{company}?tab=` (`Clients\Show`, `CompanyPolicy`, `App\Services\Companies\{CompanyManager,CompanyContacts,BankAccounts,CompanyHistory,CompanyDuplicates}`):
  - Tabs Overview / Contacts / Price agreements / Documents / History (tablist with arrow keys; labelled select below 640px).
  - Opens with `customers.view` (client side) or `suppliers.view` (supplier sections), else 404.
  - Each card edits inline (Edit → Save/Cancel). Unsaved guard; save conflict → "Changed by … Reload" (Reload only, nothing saved).
- **Edit scope**: admin and operator edit every client; sales managers edit own (manager = them) or unassigned clients. Supplier-only cards need `suppliers.manage` (no scope). Archived and pending/rejected companies are read-only.
  - Admin only: Dealer/Integrator price type, archive/restore, change manager.
  - Admin + finance: credit limit, payment terms (used by S11 due dates and the credit block), block/unblock, bank accounts.
- **1C-owned details** (legal/short name, STIR, VAT code, phone, email) are read-only once `external_1c_id` is set; the internal note is always editable. STIR never changes after creation.
- **Money/risk changes go to history** as `field_changed` (price type, credit, terms, manager, status, types, bank, contract type); contact added/detached and default/primary changes are logged too.
- **Contacts**: one user per person (normalised phone/email lookup). A known participant is linked, never duplicated; a staff number is refused. A Telegram-verified phone is read-only. Name/phone/email change for every company of the person; role/position/can order are per company. Detach = one model delete (never bulk `detach()`); detaching the default contact requires a new default. Pending Mini App joins are read-only with a link to the registration. Row actions sit in the ⋮ menu.
- **Bank accounts**: admin + finance edit, every change logged (history shows ••••last 4). Full numbers for admin, finance and purchase manager; last 4 digits for others. Validation: MFO 5 digits + 20-digit account, or SWIFT + IBAN for foreign companies.
- **Block** (admin, finance, reason required): stops new documents only: no new offers/orders, drafts can't be sent, customers can't accept sent offers, new orders can't be accepted. Contacts keep their participant role and Mini App access to existing documents; agreements unchanged; not sent to 1C. `ParticipantRoles` no longer depends on company status.
- **Archive** (admin): only with no open documents (draft/sent offers, new/accepted orders, open POs, active/scheduled/waiting agreements). Soft delete, restorable by admin.
- **1C company rules**: the importer only switches client/supplier flags on, never off. Price type is CRM-owned; 1C fills it only when empty. 1C never restores an archived company (logged).
- **Price agreements** `/crm/price-agreements` (`price-agreements.view`, unscoped) and `/crm/price-agreements/{id}` (`PriceAgreements\{Index,Show}`, `App\Services\PriceAgreements\{PriceAgreementWorkflow,AgreementPricing}`, `PriceAgreementPolicy`):
  - **Draft**: created from the card (`price-agreements.manage` + client in edit scope, active client) as a numbered draft; manager = client's manager, else creator.
  - **Lines**: one per product, agreed price whole UZS incl. VAT, compared with the client's price-type price. More than 20% below = amber warning, never a block. Keyboard combobox; phone bottom sheet per line.
  - **Dates**: end required, default from + 12 months − 1 day, max 24 months.
  - **Activate**: "Submit for activation" is a flag (Waiting for activation / Scheduled are labels, not statuses). Activate with `price-agreements.activate` (admin), never by the creator unless they are the sole admin (logged `self_activated`). Return to draft needs a comment; the creator gets Telegram notices on activate/return. Admins get a sidebar badge.
  - **Overlap**: one agreement in force per client per day. Activating ends an earlier-started active agreement the day before (same transaction); a later-starting one refuses. A past start becomes today.
  - **Cancel / copy / delete**: cancel (activators, reason required); copy to a new draft (from the day after the source ends, archived products dropped); delete drafts only. Not sent to 1C.
  - **Jobs**: `price-agreements:expire` 00:10; Telegram reminder to the manager 14 days before the end at 09:00 (skipped when a replacement is active/scheduled).
  - **Effect on documents**: draft offers and new orders re-price non-manual lines on their next save with a "Prices changed: agreement … started/ended" notice. Sent offers and accepted/delivered orders never change. The offer Send dialog warns when the offer's validity runs past the agreement's end.

### CRM top-bar search (S9, built; user 2026-11-07; spec `.claude/crm/top-bar-search.html` #spec)

- `App\Livewire\Crm\GlobalSearch` + `App\Services\Search\CrmSearch`, Alpine `crmGlobalSearch` (ARIA 1.2 combobox). The box is shown only if the user may view at least one group (delivery: no box, no shortcuts).
- **Groups** (fixed order): offers, orders, companies (label "Customers & suppliers" or one side), products, price agreements, leads.
  - Each group shows only with its view permission and uses the **same visibility scope and list search scope** as its list (`listSearch` scopes, `LeadQuery::search(withMessages: false)`), so it never shows a record the user can't open.
  - Leads match name, company name, phones and Telegram name/@username, never message text.
- **Ranking**: an exact full number / contract / 1C number / STIR / SKU / barcode goes first, is highlighted, and its group moves to the top; then active rows; then inactive ones (archived/cancelled/expired/lost/blocked/pending, with a badge); newest change first. Fragments are never exact; converted leads rank as normal.
  - Up to 5 rows per group, plus "See all" (`?q=`, Customers and Suppliers links for companies) when there's a 6th. No counts.
- **Input**: from 3 characters, max 100, 250 ms debounce. Phones (company, contact, lead incl. Telegram) match only a phone-like term: digits/spaces/+/-/() with ≥5 digits (`CrmSearch::looksLikePhone()`); lists still match phones from 3 digits. Lead rows show full phones; phones aren't highlighted.
- **Throttle**: 60 searches/min per user, shown as a notice in the panel.
- **Keyboard**: Enter opens the highlighted row only (nothing highlighted: nothing happens; it waits while results are stale). Esc closes, then clears. Ctrl/⌘+K and "/" focus the box; "/" is ignored in fields and contenteditable, Ctrl/⌘+K in contenteditable; both are ignored while a modal or the document drawer is open.
- **Phones (<901px)**: the icon opens a full-screen sheet with its own history entry (Back/Close/Esc close it). A tapped result replaces that entry, so one Back returns to the page.
- Recents parked (roadmap Parking lot).

### Client invoices, payments, refunds, credit block (S11, built; user 2026-11-12/13/14; review `.claude/reviews/2026-11-12-s11-invoices-payments-refunds.md`, spec `.claude/crm/invoices-payments.html` #spec, all 15 §8 defaults)

- **Client invoices** (`App\Services\Documents\{InvoiceWorkflow,InvoiceBilling,InvoiceDocument}`, `ClientInvoicePolicy`, `App\Livewire\Crm\Invoices\{Index,Show}`, routes `crm.invoices`, `.show`, `.print`, `.pdf`):
  - Bill only what was delivered, no prepayment. "Create invoice" per completed delivery with accepted qty > 0 (order panel, delivery page for admin, "To be invoiced" queue): accepted qty at the order's prices. One active invoice per delivery (DB: virtual `active_delivery_id` + unique; a draft counts too); cancelling/deleting frees it.
  - Services: each service line billed once, in full (unique `billed_service_order_item_id`). Ticked by default only on the order's first active invoice; a service-only order gets one invoice after "Mark as completed". **D3**: unbilled services are locked onto the invoice of the delivery that completes the order (re-checked at Issue); "Invoice remaining services" needs ≥ 1 completed delivery, nothing pending and no billable delivery. A billed service line can't be reduced. A draft removes its delivery from the queue and counts as billed for the service guard, but not as invoiced for the archive check.
  - Draft → Issue: number from `DocumentSequence` `client_invoice` only on issue (drafts have no number, no PDF). **D1 due date** = issue day + order terms, else company terms, else the issue day (0 = "On the invoice date"); an untouched draft shows/uses today's computed date (`ClientInvoice::effectiveDueDate()`); a hand-picked date is kept at issue, Issue refused (up front) once it has passed. Snapshots our bank details. Total 0 → paid. Blocked clients may be invoiced.
  - Cancel (reason, no active allocations) frees delivery + services; never sent to 1C. Delete = drafts only. Statuses `partially_paid`/`paid` are derived from allocations. "Overdue" = a badge + filter (open invoice, Tashkent today after the due date, no grace), not a status.
  - List chips incl. "To be invoiced" queue (admin/finance; sidebar badge = its size), Overdue, 1C problem/waiting; quick view `?invoice=`. PDF in the order's language and template: title TOʻLOV UCHUN HISOB / СЧЁТ НА ОПЛАТУ / INVOICE, contract line, delivery billed, due date, bank snapshot, VAT per line, watermark only when cancelled. Delivery screens still show no money (number + status only).
  - Visibility: admin, finance, operator, technical-service see all (`config/crm.php` `document_visibility.client_invoices`); others with `client-invoices.view` through the order scope (out of scope 404). Create / edit draft / issue / delete / cancel = `client-invoices.manage` (admin, finance). E11: delivered goods orders with no completed delivery were billed outside the CRM (nothing to bill, not in exposure B).
- **Payments** (1C only, no manual entry; `App\Services\Payments\{PaymentMatcher,PaymentAllocations}`, `App\Livewire\Crm\Payments\{Index,Show}`): auto-match once per payment: 1C basis document → `INV-` numbers in the purpose → 1C invoice number within the same company and the payment's year; another company's invoice → flag (logged), never matched; open invoices, oldest due first, capped at what remains; the rest is company credit (no auto-apply). Manual "Allocate…" (admin/finance) to issued/part-paid invoices of the same company; **cap = min(payment's unallocated, company credit)** under the company lock (a refund-held sum can't be allocated). Remove with reason (row kept). Review flags cleared by "Koʻrib chiqildi" (logged). Amount inputs: whole sums, spaces allowed; minus/decimals/letters refused. Chips Queue / Unallocated / Unknown payer / Needs review / Unlinked outgoing; sidebar badge amber when an unknown payer or negative credit exists.
- **Credit** (`CreditPosition`) = confirmed incoming UZS unallocated − refunds requested (amount) / paid (paid amount); may go negative (flagged). **Exposure** = A owed (open invoices' remaining) + B unbilled (accepted/delivered orders minus their issued-or-later invoices, E11 excluded) + C the order being accepted − D credit. Shared table `x-crm.credit-summary`.
- **Refunds** (`RefundWorkflow`, `App\Livewire\Crm\Refunds\{Index,Show}`, `RefundStatus` requested/paid/cancelled, `RefundReason` fixed list + "other" with text): admin/finance from credit (amount ≤ credit under the company lock), a company bank account snapshotted; **D5**: refused if the same user added/changed that account in the last 30 days (`company_bank_accounts.changed_by/_at`). Cancel (requested only, reason) returns the credit. No print/PDF.
- **Credit block on order accept** (`OrderWorkflow::accept`, company locked before the order): blocked when (limit > 0 and exposure > limit) or **limit 0 and exposure after credit > 0** (a fully prepaid order passes; user 2026-11-14) or any overdue invoice, also with an empty limit (D2). Blocks everyone who accepts (admin included); the box shows on render, Accept disabled with the reason; a changed position while the dialog is open → "Kredit holati oʻzgardi". Never blocks offers, customer acceptance via the link, website requests or deliveries.
  - "Accept anyway" (admin, finance; `OrderPolicy::acceptOverCredit`): reason required, full accept minus the credit check, re-checked under lock; the dialog = the credit table (overdue invoices as their own rows) + the stock preview, warnings list only the stock shortage; **D4**: the order's creator or manager can't, except a sole admin (logged `self_override`); `orders.credit_override_by/_at`, history event, badge "Limitdan oshib qabul qilingan", Telegram to whoever asked. In the editor it saves unsaved lines first, then re-checks (no block left → says a normal accept is possible).
  - "Ask finance" (users who may accept): optional comment, once per 30 min per order (`orders.credit_approval_requested_at`), `NotifyFinanceOfCreditApproval` to finance + admins with Telegram in their language; works with no recipients (filter only). Requests don't expire; finance-only Orders badge; list chips for admin/finance.
- **Company card**: finance strip on every tab (owed, unbilled, credit, exposure vs limit, "new orders accepted?" line); Moliya tab per Q8 (amounts for every viewer, invoice links only when openable, payment rows / refund button only for finance + admin). Credit limit and terms stay edited on Overview (admin + finance). Archive refused while issued/part-paid invoices, credit ≠ 0, requested refunds or completed unbilled deliveries exist.

### Other built pieces

- **CRM Categories** `crm.categories` (`categories.view`), `crm.categories.create` / `.edit` (`categories.manage`, admin): `App\Services\Categories\CategoryManager`, `App\Livewire\Crm\Categories\{Index,Form}`, icons `config/shop.php` `category_icons`. Two levels only; uz name required, ru/en optional (missing badge); slug from uz name until edited (a-z0-9, single hyphens; warning when a saved slug changes); earlier/later among siblings (10, 20, 30); delete only from the edit page via confirm modal, blocked by non-deleted products or children (re-checked under lock, `CategoryManager::refusal()`); own spec attributes editable, parent's read-only; `external_1c_id` hidden; search from 3 chars over uz/ru/en + slug; no unsaved guard; save/move/delete clears the menu cache for all locales.
- **CRM Products** (S7, user 2026-11-04): `crm.products` (`Products\Index`) and `crm.products.show` `/crm/products/{product}` (`Products\Form`). Edits go through `App\Services\Products\ProductEditor`, which writes only `CRM_OWNED_COLUMNS` and refuses 1C-owned ones. Admin and operator manage (`products.manage`); sales-manager, technical-service and purchase-manager view only; finance and delivery get 403.
  - **List**: search name/SKU/barcode from 3 chars. Filters (category incl. subs, brand, status, badge, missing translation, no photo) live in the URL. Below 56rem of its own width the list shows cards.
  - **Bulk edit**: tick rows, set category / brand / status / badge, confirm modal with the count. ≤100 rows; each row is re-checked; skipped rows are listed and stay ticked. Category can't be cleared.
  - **Product page**: CRM fields + read-only "From 1C" card; per-language texts; advanced SEO (canonical, OG image, robots, JSON-LD override); category specs + typed printer/label/ribbon specs; compatibility (ARIA combobox for our products + free-text models, duplicates by `modelKey`). One Save (Ctrl/⌘+S), unsaved guard, error summary takes focus.
  - **Fixed choices**: the slug can't be edited; description has no picture button (photos stay in Photos); spec values outside the current category are kept; Active needs no category, but such a product isn't shown in the shop.
  - **Label spec**: columns 1–6; the label width is recomputed from roll width + columns.
- **Product texts per language** (S7): `description`, `seo_title`, `seo_description`, `seo_keywords`. uz is stored in the columns, ru/en in `products.translations` JSON. Read with `Product::text($field, $locale)`, which falls back to uz. The description is Tiptap HTML sanitised by `RichText`. To be Active a product needs only the uz `seo_title` (developer choice, accepted). The shop product page uses each language's own texts. **A custom `canonical_url` applies to the uz page only**; ru/en keep their own canonical (pm, 2026-11-05).
- **Product images**: `product_images`, virtual `main_product_id` + unique index (one main photo). `ProductImage::url()` absolute; `Product::images()` main first; `App\Services\Products\ProductImages`. Routes `crm.products.photos`, `crm.products.images` (`App\Livewire\Crm\Products\Images`), `products.manage`. jpg/png/webp, 5 MB, 20 per upload. Force delete removes `products/{id}/`; soft delete keeps files. `ProductImageSeeder` local only, fixed `seed-N.png`, never deletes. **Livewire 4 gotchas**: `upload` is a reserved `$wire` name (action is `savePhotos`, test guards it); multi-file `wire:model` appends, so use `$wire.$uploadMultiple(..., false)`; `wire:model.blur` sends nothing, use `wire:model.live.blur`.
- **Auto-drawn product images** (S11b, built; user 2026-11-14; spec `.claude/web/product-auto-images.html` #spec, all 15 defaults + 14 designer choices; `App\Services\Products\Drawings\*`, `App\Jobs\DrawProductImages`):
  - Labels, ribbons and receipt rolls ("Chek lentasi"). Per category `categories.draw_images` on / off / null = inherit (a top-level category with no setting = off); per product "Rasm chizilmasin" tick (`draw_images_off`). Turning off removes the drawings, never uploads.
  - Three views, 1200×1200 white, no logo, number-only captions as glyph paths (decimal comma, "≈" for a calculated diameter, no units): front (liner strip, 3–4 rows to `label_geometry` + dimension lines; ribbon / receipt strip), side (core hole + ring + wound material, ink IN/OUT marker, notch), "3D" shaded roll with a tail. No diameter possible → front only, CRM card names what's missing.
  - Inputs: label `liner_colour` (light yellow default / white / blue / transparent); ribbon colour (black default / white / red / blue / gold / silver), core notch (none / one / both), optional roll diameter; ink side from `winding`; receipt rolls through `receipt_roll_specs` (paper width required, core mm (empty = coreless), length m and/or outer Ø (missing one calculated), paper thermal / offset; Ø must exceed core + 2 walls). An entered diameter wins; else calculated from **Settings → Chizmalar** (admin): thickness per label material, ribbon type and paper type in µm (1 decimal) + core wall per kind in mm; nothing invented — empty = no side/3D view.
  - Saved, not drawn per view: one PHP renderer (`RollDrawer`) for the files and the CRM preview; SVG + PNG raster via **resvg CLI v0.49.0** (`SvgRasterizer`, `services.resvg`, env `RESVG_BINARY`/`RESVG_TIMEOUT`; tests bind `FakeSvgRasterizer`). `product_images` rows `source = auto`, `view` front/side/roll, `raster_path`; file names carry the input hash (`DrawingInputs::hash()`, `VERSION` bump redraws all). Unique queued job: any input change (spec save, bulk category, category setting, Settings) redraws; failure → status `failed`, old images kept, short reason, "Qayta chizish" (`products.manage`) + `php artisan products:redraw --all|--product|--category`. Photo uploads/deletes don't redraw. Never written by the 1C sync.
  - Order: uploads first; the drawn front is main only when there's no upload. Drawn images can't be deleted one by one (read-only group on the Photos page); the "No photo" filter counts uploads only. Non-admins see the drawing state only on the product card.
  - Shop: gallery uploads → front, side, 3D (SVG); caption "Chizma · oʻlchamlar mm da" (+ ", diametr taxminiy") tied by `aria-describedby`, hidden on photos; thumbnails' sr text "(chizma)"; alt per language (`ProductImage::altFor()`); cards use the main image; spec rows liner colour, ribbon colour, notch, diameter "N mm" / "≈ N mm (taxminan)", receipt "Vtulkasiz". og:image and JSON-LD use the PNG (absolute `APP_URL`); uploads win, a custom `og_image` wins over both. Receipt-roll filters/finder parked.
- **Partner price API**: designed, **parked in `.claude/parked/partner-api/` (not in the app) until the last phase**. One hashed token per company; admin and the company's manager manage product list + token (`partner-api.manage`, not seeded while parked). JSON file generated on Save and daily 06:00. `GET /api/v1/partner/products`, Bearer, 1 req/min per token (429 + `Retry-After`). Content: sku, name, brand, category, unit, barcode, vat_rate, partner price incl. VAT (`PriceResolver`), in_stock/on_order, description, specs, images, all languages; `generated_at`, `Last-Modified`, `X-Generated-At`.

### Deploy notes

- Queue worker (Telegram notices, every 1C run and push) + scheduler cron: `offers:expire` 00:05, `offers:prune-drafts` 00:15, `sessions:prune-guests` 03:30 (guest sessions idle >30 days), `documents:prepare-sequences` 1 Dec 03:00 (also prepares the delivery counter), per-type 1C jobs (shipments, client invoices and refund requests every minute while due).
- Install resvg v0.49.0 (`RESVG_BINARY`, `RESVG_TIMEOUT`; Windows `D:\OSPanel\modulesesvgesvg.exe`, Linux `/usr/local/bin/resvg`), then `php artisan products:redraw --all`; the queue worker runs `DrawProductImages`.
- Fill `ONE_C_*`, Telegram assistant/Business/Mini App and `STIR_LOOKUP_*` env; register webhooks; connect the bot via Telegram Business.
- `php artisan storage:link`; correct `APP_URL` (links, OG tags); mask `/offer/` codes in access logs.

## Roles & Permissions

`RolePermissionSeeder` (idempotent; renames legacy grants such as `invoices.*` → `client-invoices.*`, `manager` → `sales-manager`): 9 roles, 58 permissions. Counts: admin 58, sales-manager 28, operator 23, finance 17, delivery 3, technical-service 14, purchase-manager 14. Every staff role has `crm.access`. **Admin-only:** `purchase-orders.approve`, `brands.manage`, `price-types.view`, `categories.manage`, `settings.manage` (Settings → Contracts), `website.view`/`website.manage` (Website group), `price-agreements.activate` (activate / return / cancel agreements), 1C "Sync now". By policy (no permission): Dealer/Integrator price types, archive/restore and changing a client's manager are admin only; credit limit, payment terms, block/unblock and bank accounts are admin + finance. Segregation of duties: purchase-manager never gets `payments.manage` or `supplier-invoices.approve`.

- **admin**: everything.
- **sales-manager**: leads, customers, price-agreements, offers, tenders, tasks (view/manage); orders (view/manage/assign/cancel); categories/products view; stock.view/reserve; purchase-orders, client-invoices, service-tickets, equipment view; registrations.view/approve; telegram-conversations.view. **No deliveries** (deliberately), brands, price types, users, settings. Own records only, but may create offers/orders for any client.
- **operator**: categories view; products view/manage (CRM-owned fields only); customers, offers, orders (incl. assign/cancel), deliveries view/manage; stock.view/reserve; purchase-orders, goods-receipts, client-invoices, equipment view; service-tickets view/manage; registrations.view (no approve). Sees all offers and orders.
- **finance**: orders view (all, read-only, Print/PDF; by policy "Accept anyway" on credit-blocked orders, not its own/managed ones); price-agreements view; client-invoices, payments, refunds view/manage; stock, customers, suppliers, purchase-orders, goods-receipts, service-tickets view; supplier-invoices view/approve.
- **delivery** (courier): deliveries view/update-status. Lands on `/crm/deliveries` (courier layout); can only complete deliveries assigned to them and download their note PDF while not cancelled. No create/edit/cancel/assign.
- **technical-service**: categories, products, customers, suppliers, purchase-orders, client-invoices view; stock.view/reserve; service-tickets view/manage/assign; equipment view/manage. Scope: client equipment repairs (intake with serial + fault → diagnosis → repair → return), pre-sale prep/testing, on-site visits, spare parts.
- **purchase-manager**: categories, products, stock view; suppliers, purchase-orders, goods-receipts, supplier-invoices, equipment view/manage. Scope: suppliers, POs, receipts, supplier invoices (from OCR bot, matched to POs).
- **customer**, **supplier**: no permissions, no `/crm`.

Orders: admin/operator all; sales-manager own; finance view-only (+ Accept anyway); others 403. Client invoices: manage admin + finance; view all admin, finance, operator, technical-service; sales managers through the order scope. Payments and refunds: admin + finance only (sidebar items hidden for others). Deliveries (S10):
- Admin/operator (`deliveries.manage`): create from an accepted order, assign a courier, edit pending, cancel, complete. The creator may complete their own (logged).
- Sales managers (own orders) and finance (orders they can open) see a read-only Deliveries section on the order page and no delivery screens (403).
Telegram: admin + sales-manager only. Registrations: approve admin + sales-manager; operator view only. Company card edits follow the S8 edit scope (Architecture → Customers, suppliers and price agreements); price agreements: sales-manager drafts (`price-agreements.manage`), admin activates (`price-agreements.activate`), finance views. Tests: `tests/Feature/RolesAndPermissionsTest.php`, `tests/Feature/Crm/CrmAccessTest.php`.

## Business Domain — Document Workflow

### Cross-cutting rules

- ULID keys (see Architecture). Every document has a `status` with **its own enum** (never reuse another type's).
- Every document has `company_id` + a total from its lines. Exceptions: `company_id` nullable on `supplier_invoices` (until OCR identifies the supplier), `service_tickets` (pre-sale prep) and `payments` (unknown 1C payer, D6); deliveries and goods receipts compute totals from lines; price agreements have no total.
- Every status change goes to `document_status_history`. 1C stays master of base price/stock/sku; a price agreement is a client-specific override.
- Shared code: `App\Services\Documents\{OfferWorkflow,OrderWorkflow,StatusRecorder}`.

### Document types

1. **Company** must exist before any document references it (see Clients are Companies).
2. **Offer** — `draft` → `sent` → `accepted` / `rejected` / `expired`.
   - Only drafts are edited or (soft) deleted; no going back to draft. Reject reason optional. Accepting past `valid_until` is refused; overdue offers show a badge. `offers:expire` daily 00:05 (history as system).
   - Customer accepts via the public link; staff have "Create order" instead of Accept. Acceptance creates exactly one `new` Order (`orders.offer_id` unique) copying lines, `manager_id`, `created_by`; first history comment = offer number, shown as "Created from offer …" link. `Offer::order()`.
   - **Two-step New offer**: step 1 `/crm/offers/create` (`App\Livewire\Crm\Offers\Create`), all pre-filled: client (required; sales-manager picker = any active client), recipient (default contact, cards with role, select when >6), valid until today + default days, language follows recipient until changed, default template (warns if it lacks the language), price type from the client card (required with a link if missing; changing it asks before re-pricing), internal note. "Continue to lines" validates, creates the numbered draft and replaces the URL with `…/{offer}/edit?step=header`. Step 2 `/crm/offers/{offer}/edit` (`Form`): header summary + "Edit header" in the panel (`Concerns\EditsOfferHeader`), applied on Apply, saved on Save; changing client/price type with lines asks to re-price. Same product again → qty +1 with message + highlight. Sticky bar only: **Save draft** (Ctrl/⌘+S) and **Send** (saves, picks recipient); Send disabled with reasons (no lines, no contacts, template lacks language) + fix buttons. Lines rebuilt only when changed (`OfferWorkflow::update`).
   - **Templates** (Settings, `App\Livewire\Crm\Settings\{OfferTemplates,OfferTemplateEditor}`): "Mahsulot rasmlari" tick (`columns.images`, off by default) adds the main image per line to the CRM print/PDF, the customer PDF (96 px PNG data URI), the customer page (36/28 px) and the order print (S11b); colour contrast ≥ 4.5:1, image uploads, preview. A language is complete with title, payment terms and signatory position; sending in an incomplete language is refused. Used templates can only be hidden. **VAT display** per template: Price and Amount columns incl. (default) / excl. / both (`columns.price_vat`/`amount_vat`, `App\Enums\VatDisplay`, `OfferTemplate::vatDisplay()`); excl. is display only (`DocumentTotals::netUnitPrice/netLineTotal`); shared table `resources/views/offer-document/lines-table.blade.php`. Phone layout shows excl. only for an excl.-only column; bold amount is incl. in both-mode; no "Total excl. VAT" row.
   - **Draft clean-up**: not updated for `offers.draft_archive_days` (30) → `archived_at` set (not a status; "Archived" filter); in-scope `offers.manage` users can restore (restarts the clock); archived drafts can't be edited/sent. Archived and not updated for `offers.draft_delete_days` (60) → soft-deleted. `offers:prune-drafts` 00:15 (deletes, then archives). Logged with `event`, from = to = draft.
   - **Unavailable products**: archived product → line keeps price, "product archived"; deleted/missing → "product no longer available" (`Product::unavailableReason()`); can't be added as new lines. On save, non-manual active lines re-price; manual prices stay.
3. **Order** — exactly `new`, `accepted`, `delivered`, `cancelled` (don't add others without asking). From an accepted offer **or** directly (don't assume a parent offer).
   - `App\Livewire\Crm\Orders\{Index,Create,Form,Show}`, `App\Services\Documents\{OrderWorkflow,OrderDocument}`, routes `crm.orders`, `.create`, `.show`, `.edit`, `.print`, `.pdf`.
   - List: search from 3 chars incl. contract and 1C number; status chips + "Backorder" + "1C problem"; cards below 56rem; quick view `?order=`.
   - Two-step New order: header (client, contact, price type, language, payment terms, delivery address, note); Continue creates a numbered `new` order + contract and opens `/crm/orders/{id}/edit`. **Client fixed after Continue; orders are never deleted** (cancel). Editor: stock hints, same product → +1, sticky Save/Accept. Lines editable only while `new`.
   - **Accept**: preview, then server re-check under lock; full-qty reservations in `stock.default_warehouse_id`; a short line is only flagged `is_backorder` (no short qty stored).
   - **Cancel**: reason required, releases reservations. Refused while a delivery is pending, once a delivery accepted anything, or when a client invoice exists. An order whose only completed delivery was fully refused stays cancellable.
   - **Fulfilment (S10)**: "Mark as delivered" is removed (existing delivered orders untouched).
     - Orders with goods finish through deliveries: they stay `accepted` while partly delivered (label "Qisman yetkazildi n/m", list chip "Qisman yetkazilgan") and become `delivered` automatically when every goods line is fully accepted (`OrderFulfilment`).
     - Service-only orders get "Mark as completed".
   - **Reduce quantity / Close remaining** (page `/crm/orders/{order}/reduce`, `?mode=close`, `Orders\Reduce`): accepted orders; admin, operator, and sales managers on own orders (`OrderPolicy::reduceLines`).
     - Reason required. New qty ≥ accepted + pending. Not every goods line to 0 (that's Cancel). Close remaining only after something was accepted.
     - Prices unchanged, totals recalculated, the reduced qty released from the reservation, the order re-sent to 1C.
   - Print/PDF in the order's language with "Contract No. N of DD.MM.YYYY"; watermark only when cancelled. Template = source offer's template (even if deactivated), else default, else plain (`OrderDocument::template()`): accent, logo (fallback Company details), sku/unit/discount/VAT toggles; title, contract line, terms, watermark unchanged.
4. **Delivery** (S10, built; user 2026-11-11; review `.claude/reviews/2026-11-11-s10-deliveries.md`, spec `.claude/crm/deliveries.html#spec`). One or more per accepted order, goods lines only (services never). `App\Services\Documents\{DeliveryWorkflow,OrderFulfilment,OrderReservations,DeliveryPhotos,DeliveryNote}`, `DeliveryPolicy`, `App\Livewire\Crm\Deliveries\{Index,Form,Show,Complete}`.
   - **Statuses** exactly `pending`, `partial`, `delivered`, `cancelled`; **no `in_transit`** (rejected). `partial` = the client accepted less than shipped (label "Qisman qabul qilindi" / "Принята частично" / "Partly accepted"); pending badge = info. Only pending can be cancelled (reason required).
   - **Lines**: qty ≤ open (ordered − accepted − pending). Beyond stock is allowed with a warning. Decimals only for units outside `config/crm.php` `whole_number_units`.
   - **Methods**: courier, pickup (no courier, optional power-of-attorney no.), transport company (carrier name; completed at handover; tracking required at completion).
   - **Address**: one of the company's addresses, the order's address, or a one-off typed address (never saved to the card); always snapshotted on the delivery. Blocked client: no new deliveries, but a pending one may still be completed.
   - **Completion**: accepted qty per line + recipient name required. If anything is short: one reason (damaged / wrong item / changed mind / missing / other; text only for "other"; "damaged" shows a 1C write-off hint). Everything refused → `partial` with 0, not sent to 1C, all qty back to open.
     - Up to 3 waybill photos (private disk); `deliveries.manage` may add photos later (max 3 total, logged).
     - Serials optional and stored only (no equipment rows), unique per product + normalised serial (`delivery_item_serials`).
     - Consumes the reservation by accepted qty.
   - **Delivery note** PDF/print: in the order's language, no prices, contract line, watermark when cancelled. No money appears on any delivery screen. Map link = Yandex Maps search. No client notices in S10 (Mini App deliveries stay "coming soon").
5. **Price Agreement** — per client, one line per product with an agreed price (whole UZS incl. VAT), `valid_from`/`valid_to`; overrides the price type. Statuses `draft`, `active`, `expired`, `cancelled` (rules: Architecture → Customers, suppliers and price agreements).
6. **Invoices, payments, refunds** (S11, built; rules in Architecture → Client invoices, payments, refunds, credit block): **client invoice** (`client_invoices`: `draft`, `issued`, `partially_paid`, `paid`, `cancelled`; paid states derived from allocations), **payment** (from 1C: `pending`, `confirmed`, `cancelled`; allocations in `payment_allocations`), **refund** (`refunds`, `RefundStatus`: `requested`, `paid`, `cancelled`), and **supplier invoice** (`supplier_invoices`, from the OCR bot: `new`, `needs_review`, `matched`, `approved`, `partially_paid`, `paid`, `rejected`).
7. **Sales contract** (shartnoma/договор, separate from price agreement): `sales_contracts` (auto-increment), `App\Models\SalesContract`, `App\Services\Documents\{SalesContracts,ContractNumberFormat}`. `companies.contract_type` `annual`|`per_order` (`App\Enums\ContractType`) on `/crm/clients/{company}` (`App\Livewire\Crm\Clients\Show`; view `customers.view`, change `customers.manage` + confirm). Created/reused when an **order** is created (company row locked): annual → first order of the Tashkent calendar year creates it, later orders reuse; per-order → new each time. Offer-created order for a client with no type → per-order contract, card stays unset. A cancelled order's contract stays issued. One global counter (`DocumentSequence` `sales_contract`), resets 1 Jan. Settings → Contracts (`App\Livewire\Crm\Settings\Contracts`, admin): format tokens + preview, counters can't go ≤ last issued, skip-ahead confirms. Printed on orders and delivery notes (built) and invoices (not built), never on offers.
8. Other statuses (`app/Enums`): **Purchase order** `draft`, `pending_approval`, `approved`, `sent`, `partially_received`, `received`, `closed`, `cancelled`. **Goods receipt** `draft`, `posted`, `cancelled`. **Payment** `pending`, `confirmed`, `cancelled`. **Service ticket** `new`, `diagnosing`, `awaiting_approval`, `awaiting_parts`, `in_progress`, `ready`, `closed`, `cancelled`. **Lead** `new`, `in_progress`, `converted`, `lost`. **Tender** `preparing`, `submitted`, `won`, `lost`, `cancelled`. **Task** `open`, `in_progress`, `done`, `cancelled`. Tables: `.claude/reviews/2026-10-15-supply-chain-review.md` §2.

### Supply-chain rules

- **Stock** reserved on Order `accepted`; backorders allowed (flag only; purchasing demand not built). Completed deliveries consume reservations by accepted qty; `StockAvailability` subtracts shipments 1C hasn't reflected yet.
- **PO approval**: above `purchase_orders.approval_threshold_uzs` (Settings) → `pending_approval`, admin approves (`purchase-orders.approve`); nobody approves their own PO (not enforced yet, service layer). Below → auto-approved (`approved_at` set, `approved_by` null).
- **Supplier invoice match**: qty exact, price ±1%. Only finance approves for payment and pays.
- **Service**: warranty checked from the `equipment` serial registry, technician may override with a reason; client approves a paid-repair estimate first; pre-sale testing mandatory only for used units (`service.pre_sale_testing_required_for` = `["used"]`). Supplier warranty claims deferred.
- Not built (deliberate): product_variants, stock_movements, purchase_requests, service_visits, RMA/returns, tender_items.

## Product Schema

Source of truth: `Product::ONE_C_OWNED_COLUMNS` / `CRM_OWNED_COLUMNS` / `SYNC_BOOKKEEPING_COLUMNS`; the 1C sync writes only 1C-owned + bookkeeping.
- **1C-owned**: `external_1c_id`, `sku`, `name`, `unit`, `base_price`, `compare_at_price`, `vat_rate`, `supplier_ref`, `barcode` (also EAN), `weight`, `length`/`width`/`height`. Stock lives in `stock_balances`.
- **CRM-owned**: `slug`, `category_id`, `brand_id`, `kind`, `is_serialized`, `warranty_months`, `min_order_qty`, `pack_qty`, `country_of_origin` (char(2)), `status` (draft/active/archived), `badge` (nullable `App\Enums\ProductBadge` hit/new/recommended; staff edit it on the Products screen), `description`, `seo_title`, `seo_description`, `seo_keywords`, `translations` (ru/en texts), `canonical_url`, `og_image`, `robots_meta`, `structured_data`. Bookkeeping: `source_system`, `synced_at`.
- **Drawing columns** (CRM-owned, never synced): `products.draw_images_off`, `drawing_status/_hash/_error/_updated_at`; `categories.draw_images`; `label_specs.liner_colour`; `ribbon_specs` colour / core notch / roll diameter; `receipt_roll_specs` (paper width, core, length, outer Ø, paper type; through the category spec-attribute mechanism, `receipt_length` replaced `paper_length`; the 58/80 "Chek kengligi" select lives on "Printerlar" only, "Qogʻoz eni" filters "Chek lentasi"); `product_images.source` (upload/auto), `view`, `raster_path`.
- **No `product_variants`** (each colour/size is its own SKU). **No tiered pricing.**
- **Specs** (CRM-owned, never synced): `product_attributes` per category via `category_product_attribute` (`Category::effectiveSpecAttributes()`), values `product_attribute_values` (`Product::syncSpecValues()`; covering indexes `pav_attribute_text/number_product_index`); typed `label_printer_specs`, `label_specs`, `ribbon_specs` (`LabelSpec/RibbonSpec::fitsPrinter()`); `product_compatibility` → a product or free-text model; `categories.icon`.
- **Category names**: uz = `categories.name`, ru/en in `categories.name_translations`; always read via `Category::displayName()`. Product names stay as 1C sends them.
- **Label geometry**: stored width = **total roll width**, split equally into N columns (default 1, range 1–6); gap 2 mm, side margin 1.5 mm, row gap 3 mm, min label width 10 mm (`config/shop.php` `label_geometry`). Printer fit compares roll width with the printer's max media width.

## Storefront

- **Audience**: business buyers, often not confident computer users, plus supply-chain staff comparing products. Large text-labelled buttons; never promise payment or a firm total — prices are estimates.
- **Conversion = the Offer path, not checkout**: Quote List (not "Cart", product + qty; software/services and SaaS allowed) → **Request details** (not "Checkout"; company/contact, STIR optional, 3 delivery options with the delivery price given in the offer, notes, no payment) → numbered **draft** Offer (manager reviews and sends) → customer accepts → Order. Forms and leads: see Shop forms → Leads.
- **Shell**: `shop.home` (`/`, `App\Livewire\Shop\Home`), `shop.category` (`/catalog/{category:slug}`), `shop.product` (`/product/{product:slug}`), `shop.search` (`/search?q=`), `shop.search.suggest` (`/search/suggest?q=`, JSON), `shop.find` (`/find?model=`), `shop.find.labels` (`/find/labels?w=&h=&core=&mat=&printer=`), `shop.find.ribbons` (`/find/ribbons?w=&type=&wind=&printer=`), `shop.compare` (`/compare?ids=`). Layout `layouts/shop.blade.php` with its own `resources/css/shop.css` + `resources/js/shop.js` (the CRM bundle never loads). Header, Katalog and footer from DB categories. Theme from setting `shop.theme` (`mylabel`/`charcoal`/`slate`, unknown → `mylabel`; `App\Services\Shop\Storefront`, `config/shop.php`).
- **Header & layout** (S4b, built; user 2026-10-31/11-03): fluid up to `--maxw` 1600px (wider padding, more grid columns, readable text widths). One compact header row (`x-shop.header`): logo, Katalog (dark button, icon + word), search, then icon buttons with no visible text: Get offer (inert until S5), Call (`tel:`; the number is shown as text from 1280px, working hours in its tooltip), Quote List and Compare (count badges, muted "0"). Names via sr-only text/aria-label; tooltips CSS-only, `aria-hidden`, on hover/focus-visible, Esc hides them. 44px targets. Below 901px: logo + Call + Quote List + Menu, then Katalog + search on a second line (focus order follows the screen, S5), the only part pinned while scrolling (`--hdr-row1`, `--hdr-sticky`); Get offer and Compare live in the drawer / Compare bar; "Request a call" stays in the drawer and footer.
- **Catalog**: labels and ribbons under own brand **MyLabel**; top-level "Chek printerlari" (`/catalog/receipt`: "Printerlar", "Chek lentasi"); other brands from the CRM brand list.
- **Visibility**: a product shows only if active and its category (and parent) are active (`App\Services\Shop\Catalog::isVisible()` / `whereVisible()`); else 404, incl. compatibility links (hidden targets shown as plain text).
- **Category page**: filters brand, stock (single choice), price range, category specs (number specs as tick boxes; single-option specs hidden); sort popular (order lines of non-cancelled orders in last 12 months, ties newest)/price/newest; 24 per page + "Show more" (`?page=`); state in URL, unknown values ignored; facet counts cover the whole category; no results → "Clear filters" + shop phone; chip row = sub-categories with counts; services count as available; cards show only "Details".
- **Brand page** (S11c, user 2026-11-14; `shop.brand` `/brand/{slug}` per language, `App\Livewire\Shop\Brand` + `Concerns\BrowsesCatalog` shared with the category page, partials `catalog-filters` / `catalog-results`): every visible product of the brand across categories; unknown slug or no visible products → 404; no `/brands` index. Category chips with counts (each product's own category; uncategorised products only under "All"; counts ignore stock/price filters; Clear filters keeps the chip); the category page's stock/price filters (no brand filter) and sort; 24 + Show more. Plain page indexable (hreflang + canonical), filtered/sorted/paged `noindex, follow`; title "{Brand} — MyLabel". No logo/text (brands table has none), no inactive-brand flag (the 404 covers it), no CRM "Open in the shop" (no CRM brand screen). Linked from mega-menu brands (plain page), the product-page brand name and the card brand.
- **Prices**: every visitor sees the Client price incl. VAT, labelled an estimate; none → "Price on request"; `unit = month` → "/ oy" (translated). Stock shown as "In stock" / "On order" only, never quantities. "Add to quote" on cards, product page, phone price bar and SaaS calculator (see Quote List).
- **SEO**: `config/shop.php` `seo_content_locale = 'uz'` (category SEO texts uz-only; ru/en get translated name + generic description, no keywords). Product SEO fields output in every language; custom `structured_data` overrides generated JSON-LD. JSON-LD Offer: Client price (whole UZS), `priceCurrency` UZS, `priceValidUntil` = today + `shop.json_ld_price_valid_days` (30), `UnitPriceSpecification` with `valueAddedTaxIncluded: true`, SaaS `referenceQuantity` 1 MON; no price → no `offers`.
- **Katalog mega menu**: breakpoint 1024px. ≥1024 non-modal drop-down: groups (icon, name, count; active = orange bar + tint + bold) left, panel right ("Hammasi · N", sub-categories in 2 columns, up to 6 brands, promo slot from `config/shop.php` `menu_promos`). <1024 full-screen 2-level dialog with Back/Close. Empty groups muted (shop phone); empty sub-categories hidden. Hover intent: last 120 ms of pointer trail (`resources/js/shop.js` `trailWindowMs`), waits 70/320 ms, long wait renewed at most twice. Data `Storefront::catalogMenu()` (3 queries), cached 300 s per locale (`menu_cache_seconds`, `Storefront::catalogMenuCacheKey()`), cleared on category/brand save/delete.
- **Per-language URLs** (user, 2026-10-30): uz at `/` (`/catalog/receipt`), ru at `/ru/…`, en at `/en/…`; `/uz/…` and unknown prefixes 404. Every shop route is registered per language as `{locale}.shop.*` (`App\Services\Shop\ShopLocale::routes()`); `route('shop.x')` resolves to the current language via the missing-route resolver; `ShopLocale::url($name, $params, $locale)` for a given one. The URL decides the language (even for a signed-in user with another profile language); Livewire updates keep it (`SetShopLocale`, persistent middleware). `/crm`, `/offer/*`, `/mini-app`, `/telegram/*`, `/api` and `GET /locale/{locale}` (CRM login switch) are unprefixed. CRM "Open in the shop" opens the staff member's language (developer choice, reported to the user).
- **Language bar**: no automatic redirect. If the saved choice (`shop_locale` cookie → profile language → session → Accept-Language) differs from the URL, a dismissible bar offers that version, worded in that language. Dismissal in localStorage (all languages), hidden before first paint. The UZ/RU/EN switch keeps the full query string (incl. Livewire-changed filters) and sets the cookie (1 year).
- **SEO (URLs)**: hreflang uz/ru/en + x-default and a per-language canonical (incl. home) only on indexable pages; search, filtered/sorted/paged lists, finder results and compare are `noindex, follow`. Suggest responses (incl. 429) send `X-Robots-Tag: noindex` (`NoIndexHeader`); the suggest route has no session/CSRF/cookie.
- **Search** (`App\Services\Shop\ShopSearch`, `App\Livewire\Shop\Search`): from 3 chars, `SearchTerm` rules (oʻ/gʻ, Cyrillic case, ё=е, `%`/`_` literal). Visible products only; every word must match name/SKU/barcode/brand or a category name in uz/ru/en (a category word covers its sub-categories). Order: exact SKU → name starts with the term → name. Models: devices we sell (label printers or anything a part fits) and free-text compatibility models, matched by normalised key (`ProductCompatibility::modelKey()`: "ZD-421T" = "zd421t"); devices we sell rank ahead of free-text models unless exact key (developer choice). Suggestions: ≤4 models ("Consumables for X", "Device model"), ≤4 categories, ≤6 products + "All results"; fixed query count; throttle `shop-search` 120/min/IP. Results page 24 + Show more (≤20 pages). ARIA 1.2 combobox (↑/↓, Enter opens highlighted or submits, Esc closes then clears), polite count in the live region.
- **Consumables finder** (`App\Services\Shop\ConsumablesFinder`, `App\Livewire\Shop\Finder`): by model → resolution: device we sell with that key → free-text model with that exact key → single search hit → "Which model?" list; results: fitting labels + ribbons (label printers we sell) + parts listed for the model; nothing → shop phone; popular printer chips. Labels by size: ONE label's w × h; exact ±1 mm, near ±5 mm closest first; core ±0.05 and material exact when given; with a printer only rolls that fit; a label wider than the printer's max media → message. Ribbons: width exact ±1 mm, near up to +40 mm wider; type/winding exact; printer fit. Inputs: label w 10–250, h 5–500, core 10–100, ribbon w 20–250, comma decimals; errors in a linked summary that takes focus (no `role=alert`, developer choice) + `aria-invalid`/`aria-describedby`. ≤60 per group; empty groups say "none". Cards show label size, across, roll width, core.
- **Compare** (`App\Livewire\Shop\Compare`, Alpine store `compare` in `shop.js`): max 4 products of ONE category, kept in localStorage, synced across tabs. Ticking another category asks "Start a new list?" (Esc keeps, focus returns); a 5th tick is refused with a visible + screen-reader message. Floating bar on every shop page except /compare (body padding). `/compare?ids=` is shareable and adopts the list; the server uses the first 4 ids, drops duplicates/hidden/unknown silently and other-category ids with a notice. Table: price, stock, brand + spec union; differing rows tinted + "(differs)"; "show only differences" client-side; phones: table scrolls inside `.cmp-wrap`, sticky first column. Count labels use `Intl.PluralRules` (`pluralLabel()`).
- **Badges** (`x-shop.badge`): one optional badge (Xit savdo / Yangi / Tavsiya etamiz) on product cards (category, search, finder, compatible) and the product gallery; never in Compare. Home badge tabs: see Website content.
- **Phone price bar** (product page, <901px): price + "taxminiy, QQS bilan", "Price on request", "/ oy"; button = "Add to quote" (stepper qty). Stacks under the Compare bar; `syncBottomBars()` in `shop.js` sets body padding (`--shop-bars-h`) via ResizeObserver.
- **Custom-label widget** (`x-shop.label-widget`, Alpine `shopLabelWidget`): roll width (13–250), label height (5–500), columns 1–6, core, material, live preview per `label_geometry`; defaults 61×40, 1 column. "Find this size in stock" → `/find/labels` with ONE label's width; "Order a custom print" = tel link (form in S5). Placement: home banner (full); compact strip on label/ribbon categories incl. subs (detected by category icon; collapsed below 900px); small strip on label product pages (prefilled, collapsed). The preview box has a fixed height (`.lbl-prev` `--lbl-prev-h` 240px, 200px ≤480px; SVG fits inside; the message and the hidden caption keep the same space), so the widget never changes height.
- **Other sizes** (label product pages, `ConsumablesFinder::otherSizes()`): same material + core (±0.05), visible only, nearest |Δw|+|Δh| first, ≤12 chips (size · N across, price, stock), hidden when empty.
- **Slugs**: `App\Services\Shop\Slug::from()`; "×" between numbers joins them (58×40 → `58x40`), elsewhere a word `x`.
- **List query params**: `FlattenShopQuery` 301s `?brand[]=a&brand[]=b` → `?brand=a,b` on shop GET pages (not suggest); shop filters are always comma strings.
- **Quote List → Request details → draft Offer** (S4, built; user 2026-10-31 + follow-ups):
  - **Quote List** (`App\Services\Shop\QuoteList`, server session; `App\Livewire\Shop\{QuoteHub,Quote}`, route `shop.quote`): qty 1–9,999 in the product's 1C unit, max 50 lines, min order/pack qty ignored, same product = +qty (one line); one SaaS line per configuration (`SaasQuote`, qty = months, same configuration again = no change). Priced at the Client price; no price → "price needed" line (unit price 0); hidden/archived items dropped at submit with a notice. Header counter + phone Quote List bar (<901px, off on quote pages and product pages). Everyone is a guest, staff included.
  - **Request details** (`shop.quote.request`, `App\Livewire\Shop\RequestDetails` → `App\Services\Shop\QuoteRequest`): company name + STIR optional (9 or 14 digits), name, phone (+998 + 9 digits), phone call / Telegram preference, delivery = to address (region of 14 + address required) / pickup (Company details address) / agree with manager, note, consent required. Spam: honeypot `website` → fake success, nothing saved; 5 per 10 min per IP, 3 per hour per phone; no captcha.
  - **Result**: numbered **draft** offer, `source = website`, URL language, default template + validity, Client price type, visitor note → customer notes, IP/language/flags → internal note. **Sent** screen (`shop.quote.sent`): real number, estimate, line count, 3 next steps; no customer link. Staff Telegram notice `NotifyStaffOfWebsiteRequest` (manager, else admins + operators with Telegram).
  - **Matching** (atomic locks on STIR + phone): approved company by STIR (oldest if shared, noted) → phone's contact + primary company (unless a different STIR) → pending/rejected company by STIR (rejected re-opened) → new `pending` company + Lead (source site) + website registration + user (no email, `phone_verified_at` null, no role until approved). New person on a matched company = **pending** contact link (not a Send recipient until "Confirm as contact", `customers.manage`). Staff phone never attached (flagged). Existing data never overwritten. Known client → no lead; manager = company's manager, else unassigned.
- **Website requests in the CRM** (S4): "From website" filter + Offers sidebar badge = unassigned website drafts (admin/operator). Website registrations in `/crm/registrations` (`company_registrations.source` mini_app/website, `tax_id` nullable): staff enter the STIR in the quick view (**required before approve**; a STIR of an approved company is refused), "Call the client" instead of a Telegram message. Approve → drafts with no manager get the company's manager, company created in 1C, then drafts pushed; reject → company rejected, website drafts soft-deleted, lead lost; **"Belongs to existing company…"** moves drafts + contact to an approved client, lead converted, pending company removed. The quick view lists every website draft (number, status, total); it is a link only when the viewer may open it (user, 2026-11-03). Pending company: draft editable/re-priceable, client fixed, Send disabled "Verify the client first" + Open registration, no order, no 1C push ("Waiting for client verification", no 24 h flag). `App\Services\Registrations\{RegistrationReview,WebsiteDrafts}`.
- **Shop forms → Leads** (S5, built; user 2026-11-04): `App\Services\Leads\WebsiteLeadIntake`.
  - **Forms**: "Get a commercial offer" modal (`App\Livewire\Shop\OfferModal`), "Request a call" modal (`CallbackModal`), `/service` repair form (`ServicePage`, route `shop.service`: name, phone, device model, serial optional, fault, consent; no photos), `/custom` custom-label print (`CustomLabelPage`, route `shop.custom`: label widget prefilled from `?roll=&h=&cols=&core=&mat=`, noindex with parameters). Modals: focus trapped, Esc/backdrop close, focus returns to the opener, bottom sheet on phones.
  - **Offer modal**: "include Quote List items" ticked with items → the S4 `QuoteRequest` (draft Offer, delivery "agree", contact by phone, text → customer notes) and the Sent page; otherwise an offer-request Lead.
  - **Lead**: source site, `kind` (`App\Enums\LeadKind` offer_request/custom_label/repair/callback), answers + page/language/IP in `details`, status new, **unassigned** until taken. A known client (approved company by STIR, else the phone owner's primary approved company; staff phones never) is linked via `matched_company_id`/`matched_user_id`, never `company_id`, never changed. Lead page "Website request" section. Telegram notice `NotifyStaffOfWebsiteLead` to admins + sales managers with Telegram.
  - **Spam**: honeypot → fake success, nothing saved; 5 per 10 min per IP and 3 per hour per phone (own counters, separate from the Quote List request); phone +998 + 9 digits; STIR 9/14 digits; consent required.
  - **Dealer**: "Become a dealer" (top bar, drawer, footer, product note, home band) = `t.me/<assistant bot>?startapp=dealer` (`Storefront::dealerUrl()`); the signed `start_param` sets `company_registrations.wants_dealer_prices` (badge in `/crm/registrations`; the approver still picks the price type). No bot username → opens the call-back modal prefilled with the dealer request. Needs the bot's Main Mini App set in BotFather.
  - **Newsletter**: "Subscribe on Telegram" home block + footer link to `SHOP_TELEGRAM_CHANNEL_URL` (https://t.me/ only; empty hides both). Email signup parked.
- **Website content** (S6, built; user 2026-11-04; spec `.claude/crm/website.html` #spec): CRM sidebar group "Website" (between Operations and Integrations): Banners, Posts, Pages, Appearance (`App\Livewire\Crm\Website\{Banners,Posts,Pages}\{Index,Form}`, `Appearance`; routes `crm.website.*`). `website.view` sees everything read-only ("View only", no actions); `website.manage` (admin only) for every save/move/delete/upload/apply, checked on the server too.
  - **Banners** = home hero slider: per-language title (uz required; a slide shows only in languages with a title)/text/button, one link (`/…` or `https://…`), desktop image required, phone image optional (warning), on/off, from/to dates, order. **Max 5** on and not ended (checked under row lock); a new slide starts off when full. Hard delete with images (`website/banners/{id}/`). Slider: autoplay 7 s, pauses on hover/focus/Pause, none with reduced motion, "N of M" slides; static hero when no live slide in that language.
  - **Posts** (news / article / case; cases add client name + industry): per-language title, summary, body, SEO; slug from the uz title, unique incl. deleted; draft/published, published_at (future = Scheduled). Shown only when published, date passed and the language has title + body; publishing needs a complete uz version. Concurrent-save conflict ("Reload theirs / Save mine anyway"), unsaved guard, soft delete (no restore screen). Shop `/news`, `/news/{slug}` (news + articles), `/cases`, `/cases/{slug}`, 12 per page + Show more; paged/filtered lists noindex.
  - **Pages**: fixed set about / delivery / contacts / warranty / privacy (`shop.page`, `/{page}`), published or hidden; no create/delete. Contacts shows Company details above the text. Hidden or untranslated → 404; the footer links only published, translated pages.
  - **Rich text**: Tiptap 3 (`x-crm.rich-text`, `resources/js/rich-text-editor.js`, dynamic chunk, CRM only): Paragraph/H2/H3, bold, italic, lists, quote, link (`/…`, https, http, mailto, tel), image (upload under `website/posts|pages/{id}/`, alt or "decorative", caption; a new post must be saved first). Dialogs are `div role=dialog` (never a nested `<form>`). Every save is sanitized server-side by `App\Services\Website\RichText` (`symfony/html-sanitizer` allowlist: p h2 h3 strong em ul ol li blockquote a img figure figcaption br; own-storage images only; external links `noopener nofollow` + new tab).
  - **Untranslated content**: hreflang lists only translated languages; the UZ/RU/EN switch and language bar fall back to that language's list or home page.
  - **Home badge tabs** (Xit savdo / Yangi / Tavsiya etamiz): purely badge-driven, visible products, popular order, ≤12 per tab, empty tabs hidden (`App\Services\Website\HomeBadgeTabs`); Appearance shows a read-only status table.
  - **Appearance**: theme radio (mylabel / charcoal / slate) → confirm → `shop.theme` setting. `?theme_preview={theme}` on the shop works only for a signed-in user with `website.view` (bar "Theme preview… Close"), never stored or cached.
  - Packages (approved): npm `@tiptap/core`, `@tiptap/starter-kit`, `@tiptap/pm` 3.32; composer `symfony/html-sanitizer` 8.1. Tables banners, posts, post_translations, pages, page_translations.
- **SaaS server calculator** (S3, built; user 2026-10-31):
  - **Calculable** = valid `products.saas_pricing` (CRM-owned JSON: resources range/toggle/select, periods, presets) **and** a category (or its parent) with icon `cloud`. Physical servers never qualify. A SaaS product without rates is a normal product.
  - **Pricing** lives only in `App\Services\Pricing\SaasCalculator::quote()` (+ `SaasPricing`, `SaasPricingValidator`, `SaasQuote`):
    - monthly = Σ(range price × value) + toggles on + chosen option, then × (100 − period discount)/100, whole sum, half up;
    - total = monthly × months; VAT via `DocumentTotals::line()`;
    - unknown keys, off-range or off-step values, unknown options and unknown periods are refused.
  - **One set of rates (the Client rate) for everyone.** Dealers and integrators get a manual price on the offer line.
  - **Shop: the calculator price wins.** "from X / oy" = default configuration for 1 month, cached in `products.saas_from_price` (CRM-owned). Cards, the price filter and price sort use it; 1C `base_price` is hidden for calculable products. **CRM offers/orders are unchanged** (`PriceResolver` 1C/price-type price, no configurator).
  - **Placements:** product-page calculator (`livewire/shop/partials/saas-calculator`, `shopSaasCalc` in `shop.js`, mirrors the server formula), home banner `x-shop.saas-banner` (presets + period; features `config('shop.saas_banner_sku')` = SAAS-VPS), SaaS category strip `x-shop.saas-strip`, phone price bar. "Hisoblash" opens the product with `?preset=&months=`, applied server-side on first paint (invalid → defaults). Units: `config/shop.php` `saas_units`; texts in `lang/*/saas.php`.
  - **Main button:** "Add to quote" + an on-screen configuration summary. The Quote List line = `SaasQuote`: qty = months, unit price = monthly after discount, configuration text.
  - **CRM form** `/crm/products/{product}/saas-pricing` (`crm.products.saas-pricing`, `App\Livewire\Crm\Products\SaasPricing`): admin only via `admin-only` (no new permission, still 55); non-SaaS product → 404; linked from the products list for admins.
    - Validation rules: a 1-month period is required; a select needs ≥2 options; discount 0–90% (warning above 30%).
    - Presets: uz name required, ru/en optional; values checked against limits. A preset that no longer fits is flagged on save, kept, and hidden in the shop.
    - "Turn off calculator" (confirm) clears both columns.
  - **1C sync never writes** `saas_pricing` / `saas_from_price`.
  - **Seeded:** VPS 286 000, 1C hosting 590 000, Backup 180 000.
  - **Parked for S7:** product switcher and full shop-style preview on the form.

## Design System & Mockups

Static mockups under `.claude/` are the visual/IA reference; port to Blade/Tailwind v4 + Livewire. Once a screen is built, the built screen is the reference.

- **CRM shell** `.claude/crm/index.html`: sidebar + top bar, light only, indigo/violet on slate, fluid content (no max-width). Sidebar: *Catalog* (Categories, Products) → *Sales* (Customers, Price Agreements, Offers, Orders, Deliveries) → *Operations* (Payments, Client Invoicing, Refunds; admin/finance badges: payments queue, "To be invoiced") → *Website* (Banners, Posts, Pages, Appearance) → *Integrations* (1C Sync, Telegram) → *Team* (Users & Roles, Settings). Groups collapsible (per browser; current group always open). Fixed sidebar ≥901px, off-canvas drawer below (no burger/docked variants). **No language toggle in the top bar.** Component reference: 4 button variants (primary/secondary-outline/danger/ghost-icon), list toolbar (search + chips), row ⋮ menu, pagination, empty state. **Status badges** 5 colours by lifecycle role: not-started muted, in-progress info, needs-attention warn, terminal-success ok, terminal-failure bad (Offer "accepted" = ok, Order "accepted" = info).
- **Mobile-first `/crm`**: every page works at 360px portrait. Touch targets ≥44px, phone inputs 16px. Below `sm` lists become cards (`sm:hidden` cards, `hidden sm:block` table), main action visible, no sideways scroll; list cards may switch by container query (offers/orders up to 56rem). No bottom nav; drawer has close button, scroll lock, safe-area insets, `inert` when closed, closes when crossing 901px. Shell breakpoint `min-[901px]`, content `sm`. PWA/Mini App styling deferred. `tests/Feature/Crm/MobileLayoutTest.php`.
- **Shared components** (`resources/views/components/crm/`): `x-crm.money`, `x-crm.document-lines`, `x-crm.status-timeline`, `x-crm.document-totals`, `x-crm.confirm-modal` (**always** use it, never native `confirm()`/`wire:confirm`; focus returns to the opener on Cancel/Esc; supports selects/checkboxes), `x-crm.copy-toast`, `x-crm.unsaved-guard` (opt-in `track-input sticky` for pages with deferred `wire:model`: any input latches dirty, the window event `crm-guard-dirty` latches it from code, only `crm-guard-clean` resets it; used on the delivery form and Complete page), `x-crm.icon`, `x-crm.row-menu` + `x-crm.row-menu-item` (⋮ menu: ↑/↓/Home/End, Esc returns focus to ⋮; build item confirms with `Js::from`, never `@js` in component tag attributes — a guard test enforces it).
- **Document page** (`x-crm.document-page` + `x-crm.panel-section` + `x-crm.panel-action`): left = line items only; right panel = everything else (details, notes, totals, history, commands). ≥1100px: sticky 360px column, **closed by default** unless localStorage `crm-document-panel-open` = 'open' (server renders `data-panel-open`). <1100px: right drawer (overlay, Esc, focus trap, shell inert via `crm-doc-drawer`, scroll lock, safe areas, `role=dialog` only here). Always-visible bar: number, status, total, Details toggle (`panel-right-open`/`-close` icons). Only panel sections collapse (`crm-doc-section-*`). Create page opens the panel with Details; validation errors open it without changing the preference. Open from a form: `Alpine.$data(document.querySelector('.doc-page')).openPanel()`.
- **Two-step editor pieces** (reuse): stepper (✓ done, `aria-current`); `role=alert` error summary + aria-linked inline errors; keyboard product combobox (stale results greyed, unclickable); sticky bottom command bar only; `x-crm.unsaved-guard` (confirm modal on link click while dirty, `beforeunload` only for close/reload, arms after a change); confirm modals focus the reason field else Cancel; phones: 44px rows, 16px inputs, line edit in a bottom sheet.
- **CRM offer UI**: quick view over the dimmed list (`?offer=`), one-row lines (bottom sheet on phones), "Open as customer".
- Mockups: `.claude/web/commercial-offer.html` (customer offer page/PDF/accept), `.claude/crm/offers-and-templates.html`, `.claude/crm/orders-and-contracts.html`, `.claude/web/shop.html` (**current storefront reference**, incl. label-size banner with Columns + live preview, new-category screens, server page, SaaS catalog/calculators (VPS, 1C hosting)/product page, home SaaS banner, Quote List SaaS line, CRM SaaS pricing form). `.claude/web/index.html` is the old indigo storefront: visual direction superseded, but its audience notes and Quote List / Request details / Compare flow still apply.
- **Storefront brand** (modelled on rightscan.ru): orange #F26B1D, charcoal #23262B, white; dark orange #C2500F for links/small orange text; greys #4A4E55 / #5B5F66; background #F6F5F2; border #DDDAD3. Space Grotesk headings, Inter body. Charcoal text on orange buttons; **never #F26B1D text on white**; dark sections charcoal with white text. Theme preset switched in CRM → Website → Appearance (S6).

## Implementation Status

Built (details and verification in PROGRESS.md):
- Foundation: roles/permissions, `/crm` shell, uz/ru/en, Telegram-code login, session revoke, mobile-first CRM.
- Single migration pass (all business tables + models, factories, `SampleDataSeeder`, `tests/Feature/SchemaIntegrityTest.php`).
- Offers (two-step form, templates + VAT display, customer link, PDF, draft clean-up), Orders + sales contracts, templated order print.
- 1C sync layer + sync page + offer/order/contract pushes (not live).
- Telegram assistant bot parts 1–2 + follow-ups (not live).
- Product images; CRM Categories screen; CRM Products screen (roadmap S7); customers, suppliers, company card and price agreements (roadmap S8); CRM top-bar search (roadmap S9); deliveries, courier screens, order reduce/close remaining and 1C shipments (roadmap S10); client invoices, payments, allocations, refunds and the credit block on order accept (roadmap S11); shop brand page (roadmap S11c); auto-drawn label/ribbon/receipt-roll images (roadmap S11b).
- Storefront Phase 1 (shell, spec tables, Auto-ID catalog, Katalog mega menu), Phase 2a (catalog + product page, category translations, new categories seeded), Phase 2b / roadmap S1 (per-language URLs + language bar, search, consumables finder, Compare) and 2a leftovers / roadmap S2 (badges, phone price bar, label widget, Other sizes, size slugs, list-param redirect, ru plurals) and 2c / roadmap S3 (SaaS calculator on the shop + CRM SaaS pricing form) and 3a / roadmap S4 (Quote List → Request details → draft Offer, website registrations) and roadmap S4b (fluid shop + compact header) and 3b / roadmap S5 (shop forms → Leads, dealer mark, newsletter link) and 4 / roadmap S6 (CRM Website group: banners, posts, pages, appearance + shop rendering).
- Demo data: `SampleDataSeeder` — 25 clients (6 unassigned, 1 blocked), 4 suppliers (1 also client), 31 contacts, 107 products (30 brands, 59 categories, 16 images) × 3 price types, 40 offers, 50 orders (12 from offers), reservations, backorders, agreements, leads, tenders, tasks. Logins incl. `sales-manager-2@example.com`, `sales-manager-3@example.com` / `password`. `stock.default_warehouse_id` = TSH-01.

**Work is split into sessions in `.claude/roadmap.md` (user, 2026-10-30)**: one fresh conversation per session, ending with a QA PASS; pm then ticks it, writes a handoff and asks the user to start the next one. Follow its session protocol.

Next, in order:
1. **Roadmap S12** (purchase orders + goods receipts; business-analyst review first).
2. **Last**: Partner price API (parked in `.claude/parked/partner-api/`).

Later: purchasing, service, invoice-OCR bot; live setup of 1C and Telegram. Nothing checked on a real device yet.

## Open Decisions & Follow-ups

User/pm decisions:
- Invoice bot (S13): the parser uses Claude vision (user decision); the API token comes from `.env` only, never stored, shown or logged. Still open: its sender allowlist (user ids vs role).
- `app/Providers/AppServiceProvider.php` was emptied and rebuilt from transcripts during S11b (2026-11-14); QA found nothing missing that code relies on, the user is comparing it with the hosting copy.
- Should `operator` get leads/tenders/tasks (currently no)? Is operator's `deliveries.manage` confirmed?
- Storefront/Mini App sign-in for customers/suppliers (same Telegram-code flow?).
- `SampleDataSeeder` doesn't price through `PriceResolver` (awaiting sign-off).
- Document drawer at 768px with classic scrollbars shifts the page ~85–120px (scroll lock); `scrollbar-gutter: stable` is a design call.
- Draft clean-up runs delete before archive, so after a missed run a draft may show Archived ~1 day before deletion (accepted unless changed).
- STIR lookup API (no driver yet; user will provide). Mini App transport deliveries "later". Telegram retention and AI tools (OCR, voice) undecided.
- S4b phone header: only Katalog + search stay pinned, so Menu needs a scroll up (pm/user to accept; the focus order was fixed in S5).
- Lead Take on an invisible lead replies "Already taken by <name>" (`LeadWorkflow.php:49-50`), revealing the other manager — pm to confirm.
- uz Backorder label wording ("Buyurtma asosida") under review.
- `.claude/integrations/1c-api.md` waits for the user; §8 still says "direction: TODO" for POs/goods receipts/supplier invoices (all are CRM → 1C). TODO: `config/one_c.php` field mappings, company manager mapping from 1C.

Technical follow-ups:
- laravel-fullstack-dev: uz distinct/required validation messages start lower-case; Mini App top-level `message` keeps English "(and N more errors)"; Registrations sidebar badge doesn't update on the 30 s poll; 3 seeded converted leads have a null history comment ("Lead converted: —"); office sample lines in `OfferTemplateEditor.php` preview and `EquipmentFactory`; menu counts lag up to 300 s after 1C bulk writes; `ProductImagesTest` flaky when parallel runs share `Storage::fake('public')`; 16 orphan placeholder files in `products/1..8/` (may delete); 1C sync error text stored in the run's language; `ProductSpecs::attributesFor()` one query per category on card lists; `Slug::from()` drops a decimal comma and `*` ("58,5×40" → `585x40`); SaaS form remove confirm in ru/en shows the resource's uz label (cause unchecked); order editor lines table cuts the amount ("10 452 0…") and the ru "КОЛ-…" header at 1280 with the Details panel open; the invoice PDF's chief-accountant signature is blank (Company details has no such field).
- ecommerce-frontend-designer: customer offer page compact table cuts 9+ digit prices / 10+ digit totals at 360px (`offer-public/lines.blade.php`); template editor preview overflows at ~1280px; hyphenated SKUs wrap; template intro "prices include VAT" texts not adjusted for excl.-only templates (admin content); mega menu promo CTA 44px, mylabel active bar 2.79:1 (not the only signal), level-2 Hammasi full width only below 640px; ru 320px: product-page SaaS calculator summary card 3px too wide (amounts clipped); 320px pre-existing: ru category sort row +13px (Parking lot); ru 1024 mega menu group names break mid-word; ru `{0}`-first / `[5,*]` plural strings in `lang/ru/categories.php:18`, `lang/ru/crm.php`, `lang/ru/telegram.php`; card brand link 32px tall on phones; label widget "5 mm" label cramped at 250×5.
- Service layer (when built): enforce "nobody approves their own PO"; MariaDB untested; seeder dates use `now()->subDays()` instead of `today()`.

## References

- `PROGRESS.md` — append-only record of what's built and verified; authoritative for "is X done".
- `CLAUDE-history.md` — archive of this file before slimming (2026-10-30): background and history of decisions. Not loaded automatically; read only when you need why a rule exists.
- `.claude/agents/` — the team; `.claude/reviews/` — business-analyst / design reviews; `.claude/integrations/1c-api.md` — 1C endpoints; `.claude/parked/` — parked code.
- Mockups: see Design System & Mockups.
