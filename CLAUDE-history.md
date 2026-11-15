<!-- Archive of CLAUDE.md as of 2026-10-30, before slimming.
History and background of decisions; CLAUDE.md is the current source of truth.
Not loaded automatically — read it only when you need the background of a decision. -->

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

A CRM + e-commerce platform for a reseller company, **MyLabel**, which sells Auto-ID / retail automation equipment and supplies (label and receipt printers, labels, ribbons, scanners, POS, scales, software/services; user, 2026-10-24; plus servers, PCs, SaaS (cloud/rented servers), self-service kiosks, banknote counters and bill validators, user 2026-10-25; seeded 2026-10-30):

- **`/` (root)** — public e-commerce storefront, primary route, browsed by end customers (business buyers, per the "Business Domain" audience notes below).
- **`/crm`** — internal backend for staff (staff roles: admin, sales-manager, operator, finance, delivery, technical-service, purchase-manager; customers/suppliers are users too but never enter `/crm`).
- **1C** is the master system of record for core catalog data (sku, name, price, stock) and receives offers, orders and purchasing documents from the CRM. Integration is two-way REST/JSON over a custom 1C HTTP-service.
- **Telegram**: a Mini App (Web App) is a planned second storefront channel (same products/orders backend), plus a separate restricted-access bot that OCRs a supplier invoice photo into a `supplier_invoices` record.
- No Filament — custom Livewire 4.4 build (`App\Livewire\Crm\*` for backend, `App\Livewire\Shop\*` for storefront), Tailwind v4.

## Team & Workflow (how requests on this project get handled)

- **The user talks to the `pm` agent (`.claude/agents/pm.md`) by default**, not specialists directly.
- **Before acting on any request, `pm` always asks several clarifying/case questions first** — covering realistic and edge cases the request touches — rather than proceeding on its own reading, even when a request looks simple. This is a standing process rule the user asked for explicitly, not a per-request judgment call.
- `pm` then scopes the request, resolves business ambiguity, and delegates implementation to the right specialist persona: `laravel-fullstack-dev` (default backend/full-stack implementer), `database-engineer` (schema/migrations), `ecommerce-frontend-designer` (storefront UI), `content-manager` (product copy/SEO/taxonomy), `crm-workflow-expert` (order/document business rules), `telegram-bot-developer` (Mini App + invoice-OCR bot). Plus `supply-chain-architect` (`.claude/agents/supply-chain-architect.md`): **review-only** senior supply-chain persona (procure-to-pay, order-to-cash, inventory/1C, after-sales service, segregation of duties). It writes reviews under `.claude/reviews/` and never edits code, CLAUDE.md or PROGRESS.md. pm calls it before a new document type, role or status flow is designed. Plus `crm-ux-designer` (`.claude/agents/crm-ux-designer.md`, user 2026-10-18), a senior enterprise B2B UI/UX designer who owns `/crm` design. `ecommerce-frontend-designer` keeps the storefront and the customer-facing offer page.
- **Every implementation change then goes to `qa-tester` (`.claude/agents/qa-tester.md`)**, which verifies it (tests + manual checks). **`progress-recorder` (`.claude/agents/progress-recorder.md`) then appends the dated entry to `PROGRESS.md` and updates this file** to match what was built and decided. It is the only writer of both files, and PROGRESS.md entries are appended, never overwritten. `pm` does not report a change/phase as done to the user without a corresponding PASS entry there.
- Full architecture plan (this file's source of truth's own history) lives in the Claude Code plan file for this project; read `PROGRESS.md` for what has actually been built and verified so far, since this file records intent/design while `PROGRESS.md` records what's real.

## Architecture Decisions

- **Roles/permissions**: `spatie/laravel-permission`, not a hardcoded enum. **Every participant (staff, customers, suppliers) is a `users` row on the `web` guard, told apart by role.** This replaced the earlier plan for a separate `customer` guard/table (user decision, 2026-10-15). Staff roles and participant roles are listed in `config/crm.php` (`staff_roles` / `participant_roles`). A user may hold several staff roles, but **never staff + participant roles together**: `User::assignRole()`/`syncRoles()` throw on a mix. A user with no role gets **zero permissions** (fail-closed) and can't enter `/crm`.
- **CRM entry**: the whole `/crm` route group requires the `crm.access` permission, which only staff roles carry. Each section is further gated by its own permission from `config/crm.php`. Brands and Price Types use `brands.manage` / `price-types.view` (admin-only grants), which replaced the `admin-only` gate (2026-10-17). The `admin-only` gate still exists for sections that have no permission, and none use it today.
- **Own-records scoping** (user, 2026-10-17; replaced the 2026-10-15 "manager_id only" rule): this is a query scope, not a permission. Sales managers may create offers/orders for **any** client. A new document's `manager_id` is the client's `companies.manager_id`, or the creator if the client has none. The creator keeps visibility: scoped roles see rows where `manager_id = me OR created_by = me`. Changing a client's manager doesn't move existing documents. Built for offers/orders: `App\Models\Concerns\HasStaffVisibility` + `config/crm.php` `document_visibility`. Unscoped roles: offers: admin, operator; orders: admin, operator, finance. Any other role with the view permission is scoped. `OfferPolicy`/`OrderPolicy` return 404 for out-of-scope records. **Leads** (2026-10-23): `document_visibility.leads` = admin only; anyone else with `leads.view` sees their own leads **plus unassigned ones** (scope on `Lead`), out of scope → 404. Not built yet for customers/deliveries etc.
- **Timezone** (user, 2026-10-17): `config/app.php` `timezone` = `Asia/Tashkent`.
- **Prices include VAT** (user, 2026-10-17): all sales **and** purchase prices are VAT-inclusive. Line VAT = line_total × rate / (100 + rate). Header total = Σ line totals; vat_total = Σ line VAT; subtotal = total − vat_total. All amounts are rounded to whole sum (half up). Item tables carry `vat_amount`. Code: `App\Services\Documents\DocumentTotals`. Foreign-currency documents (import POs) will need cents later; not handled yet.
- **Pricing** (user, 2026-10-17): prices depend on customer type only, through 3 price types: Client ("Mijoz"), Software integrator ("Dasturiy integrator") and Dealer ("Diler"). There are **no quantity tiers** (`product_price_tiers` removed). Precedence: manual price (any value) > active price agreement > the company's price type > base 1C price. Each line stores a snapshot of its price plus `price_source`. Code: `App\Services\Pricing\{PriceResolver,ResolvedPrice,StockAvailability}`, `App\Services\Documents\SalesLineBuilder`.
- **CRM sign-in**: email + password, **or** mobile number + a 6-digit code from the Telegram bot. The phone is captured from Telegram's own "share contact" while linking, so it's verified to belong to that Telegram account. Linking flow: Profile → "Connect Telegram" → one-time deep link `t.me/<bot>?start=<token>` → bot asks to share contact. Code: stored hashed, 5 min, 5 tries, 60 s resend cooldown, same reply whether or not a number is known. Code: `App\Services\Auth\TelegramLoginCode`, `App\Services\Telegram\{BotApi,UpdateHandler}`, webhook `POST /telegram/webhook` (registered outside the web group, verified by `X-Telegram-Bot-Api-Secret-Token`), `php artisan telegram:set-webhook`. Env: `TELEGRAM_BOT_TOKEN`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_SECRET`. Without a token, local/testing log outgoing bot messages instead of sending them.
- **Telegram assistant bot** (user, 2026-10-21/23; parts 1 and 2 built 2026-10-23; part-2 follow-ups + mockup gaps built and QA-verified 2026-10-24, kept by the user):
  - **Bots**: one bot by default (the login bot is also the assistant). Setting `TELEGRAM_ASSISTANT_BOT_TOKEN` moves the assistant to a second bot with its own webhook `POST /telegram/assistant/webhook` and secret (`config/services.php`, `App\Services\Telegram\TelegramBots`).
  - **Main account**: a Telegram Business connection. Only ids in `TELEGRAM_BUSINESS_ACCOUNT_IDS` are trusted; empty = every business message ignored (fail closed). Messages (every type, file id only, edits/deletes, outgoing) are stored in `telegram_conversations` / `telegram_messages` (`BusinessUpdateHandler`, `ConversationRecorder`). Unknown sender → one lead (`telegram_main_profile`) + one greeting with the bot link. Known client → saved, no reply.
  - **Assistant bot**: asks only for "Share contact". Only the sender's own contact is accepted; it creates a no-role user with a verified phone and no email (`AssistantChatHandler`).
  - **Mini App**: `/mini-app` + stateless `/api/mini-app/*` (state, sections, stir, registration, offers, orders, purchase-orders), every call verified by Telegram initData (`VerifyTelegramInitData`, TTL `TELEGRAM_INIT_DATA_TTL`) and rate-limited. Registration: name, STIR (`App\Services\Stir\StirLookup`, `STIR_LOOKUP_*`, no driver yet), types buyer/supplier/transport/other. A new STIR creates a pending company; an existing STIR joins it as a pending contact; one pending registration per user. Sections by approved type: buyer offers/orders (deliveries "coming soon"), supplier POs.
  - **Registrations queue** `/crm/registrations` (`registrations.view`/`.approve`; `App\Services\Registrations\RegistrationReview`): the approver becomes the manager by default (a join keeps the existing manager); approve assigns the role, converts the lead, queues notices; reject stores the reason. Pending shown oldest first; columns Submitted/Person/Company/Types/Case/Status; Approve/Reject only in the `?registration=` quick view. STIR badge + "Check STIR again" (`App\Services\Registrations\StirCheck`). "Also add type" on joins. **Approving a new buyer company picks its price type** (select, default Client, `App\Services\Pricing\DefaultPriceType`, code `client`; user 2026-10-23); a join keeps the company's own price type.
  - **Registration dialogs** (2026-10-24): Reject has a reason list (`App\Enums\RegistrationRejectReason`: verify/not_business/duplicate/other, stored in `rejection_reason_code`) and a message prefilled in the person's language with a preview. Approve shows a preview of the Telegram message; when the STIR lookup didn't find the company, an "I checked this company exists" tick is required (stored `stir_confirmed_by/_at`). The page refreshes every 30 s; a registration decided by someone else meanwhile shows "Approved/Rejected by X" with Approve/Reject disabled.
  - **Lead page** `/crm/leads/{lead}` (`App\Livewire\Crm\Leads\Show`, `App\Services\Leads\LeadWorkflow`; visibility see Own-records scoping): conversation across both channels with channel tags; Take (row lock, **status stays `new`**), Assign… (admin), Create company from lead… (approved client, Client price type, manager = lead's manager else the actor, contact user with no email + customer role + Telegram link), Link to existing company…, Mark as lost… (reason required), Open registration. **A pending registration disables Create and Link.** Timeline: registration submitted/approved/rejected, converted, lost. A converted lead has "Open contact". Developer choices, not objected to by the user.
  - **Leads list** `/crm/leads` (2026-10-24; `App\Livewire\Crm\Leads\Index`, `App\Services\Leads\LeadQuery`): last message + channel, unread count, Unassigned/Mine/Unread chips, message-text search, Take from the list. **Leads sidebar badge** (`NavBadges`) = new unassigned leads + own leads with unread.
  - **Company card** `/crm/clients/{company}` (2026-10-24): Types, Registration and Telegram contacts cards; types are editable with `customers.manage`.
  - **CRM conversations** `/crm/telegram` (`telegram-conversations.view`), read-only, linking to the lead and showing registration status. **Every sales manager and admin sees all conversations: no own-records scope, by design** (user, 2026-10-23). Unread is per staff user (`telegram_conversation_reads` + `telegram_conversations.last_inbound_message_id`; `App\Services\Telegram\{UnreadMessages,NavBadges}`): "New messages" divider, opens at the divider/newest, list counts + Unread chip, sidebar badges Telegram (unread) and Registrations (pending).
  - **Files** are fetched on demand through `crm.telegram.files.show`; `crm.telegram.files.status` (JSON) reports the state first (getFile result reused 50 min). Errors 410/413/502 shown in place; >20 MB → "Open in Telegram"; stickers labelled, no button.
  - Env: `TELEGRAM_ASSISTANT_BOT_TOKEN/_USERNAME`, `TELEGRAM_ASSISTANT_WEBHOOK_SECRET`, `TELEGRAM_BUSINESS_ACCOUNT_IDS`, `TELEGRAM_MINI_APP_URL`, `TELEGRAM_INIT_DATA_TTL`, `STIR_LOOKUP_DRIVER/_URL/_TOKEN/_TIMEOUT`.
- **Sessions last "forever"**: `SESSION_LIFETIME=5256000` (~10 years, database driver) and no "remember me". An admin ends sessions per device, or all at once, on `/crm/users/{user}`. That's the only way access is withdrawn. Ending all sessions also rotates `remember_token`. Note: the lifetime is global, so it will also apply to future storefront sessions.
- **1C integration** (built 2026-10-20; the CRM polls and pushes, which replaced the earlier inbound `/api/1c/*` Sanctum design, so 1C has no `/api` routes; the only `/api` routes are the Mini App's, see Telegram assistant bot): REST/JSON calls to 1C's HTTP-service through `App\Services\OneC\OneCClient` (retries connection errors/5xx). `App\Enums\OneCSyncType` lists 13 data types with direction, handler (`App\Services\OneC\Handlers\*`) and cron. `SyncRunner` logs each run to `integration_logs` and advances `sync_cursors` only after commit. `App\Jobs\RunOneCSync` is unique per type. Config: `config/one_c.php` + `ONE_C_*` env (base URL, token, auth style, timeouts, retries, idempotency header). The token never goes to logs. 1C's actual HTTP-service doesn't exist yet.
  - **Inbound** (1C → CRM): price types, warehouses (daily), products/companies/payments (30 min), prices (hourly), stock (15 min). Writes only `Product::ONE_C_OWNED_COLUMNS`. Companies get only the fields 1C sends.
  - **Outbound** (CRM → 1C, every 5 min): orders (accepted/delivered), **purchase orders** (approved and later), goods receipts (posted), **supplier invoices** (approved/partially paid/paid). POs and supplier invoices go CRM → 1C (user, 2026-10-20). Create-company-by-STIR (on demand) sends companies with a STIR but no 1C id.
  - **Offers → 1C** (user, 2026-10-20; extends the earlier orders-only push): every offer change (not link settings) marks it "Waiting for 1C". A coalesced push sends the latest version: the first POST stores the 1C id/number, later changes PUT with that id, deleting a synced draft sends DELETE. Idempotency key `offer:{id}:v{n}`. Retries after 1/5/15 min, then hourly. Over 24 h it shows "1C sync problem". Nothing in the CRM is blocked. **The internal offer note is never sent to 1C**, and a notes-only change doesn't mark the offer waiting (`Offer::NOT_SYNCED_COLUMNS` includes `notes`). Code: `App\Jobs\PushOfferToOneC`, `App\Services\OneC\OfferSync`, `Handlers\OffersPusher`.
  - **Orders → 1C** (user, 2026-10-21): accept and Mark as delivered set "Waiting for 1C". The push sends the order's contract and omits the internal note (`OrdersPusher` excludes `notes`, `sales_contract_id`). Cancelled orders are skipped: **cancellations are never sent to 1C**. If 1C already had the order, the order page shows a "cancel it in 1C by hand" reminder (`Order::needsManualOneCCancel()`). Cancelling before 1C had it clears the waiting state. **Orders show "1C problem" on the first failed push** (unlike offers/contracts, which flag after 24 h).
  - **Sales contracts → 1C** (user, 2026-10-21): each contract is created in 1C once, through an offer-style queue (`App\Jobs\PushSalesContractToOneC`, `App\Services\OneC\ContractSync`, `Handlers\SalesContractsPusher`; `OneCSyncType::SalesContracts`, every minute while one is due, flagged after 24 h). It has a "Contracts" line on the 1C sync page (14 lines now). Endpoint: `.claude/integrations/1c-api.md` §7c, `config/one_c.php` `sales_contracts`.
  - Not configured → that line shows "Not configured", its schedule doesn't run, and offers/contracts stay waiting with no jobs or logs.
  - Endpoint details come from `.claude/integrations/1c-api.md` (§6c Offers, §7c Sales contracts included). The user fills it in.
- **1C sync page** (user, 2026-10-19; built 2026-10-20): `/crm/sync-1c` (`App\Livewire\Crm\Integrations\OneCSync`), one line per data type with direction, last run (Tashkent), result, counts and "Sync now" (confirm modal). It refreshes every 30 s. The page needs `integrations.view`. "Sync now" uses the `admin-only` gate because no `integrations.manage` permission exists. The schedule stays in code: no on/off or interval controls.
- **ULID vs auto-increment** (user decision, 2026-10-15; replaced the earlier five-type list): ULID primary keys apply to **every business document type**: offer, order, delivery, price agreement, client invoice, supplier invoice, purchase order, goods receipt, service ticket, payment. They need to be shareable without leaking sequential volume or being guessable. Every other model (Product, Company, User, Category, Lead, Tender, ...) keeps auto-increment ids.
- **Currency** (user decision, 2026-10-15): **UZS for everything.** Only purchase orders may be in a foreign currency (imported items), and their supplier invoice and payment follow it. Stock value and all client-facing documents stay in UZS. This replaced the review's RUB default. **Exchange rate** (user, 2026-10-17): the PO, supplier invoice and payment each record their own `exchange_rate` + `exchange_rate_date` (null for UZS). The difference between them is FX gain/loss. This replaced the earlier unconfirmed "same rate" assumption.
- **Clients are Companies** (user decision, 2026-10-15): a `companies` table. Customer-role users are contacts belonging to a company, documents reference `company_id`, and suppliers live in the same table. This replaced the earlier `client_id`/"Client" wording. A company can be client and supplier at once (`is_client` / `is_supplier` flags). A contact can belong to several companies through the `company_user` pivot. **Exactly one is primary** (user, 2026-10-17). The DB enforces this with a `company_user.primary_user_id` virtual generated column + unique index. It's virtual, not stored, because MySQL rejects ON DELETE CASCADE on a stored generated column's base column. Change the primary only through `User::makePrimaryCompany()`. `CompanyUser` model hooks auto-assign the first link and promote the oldest remaining one. Limitation: bulk `detach()` and company cascade deletes skip those hooks. Also `is_transport` / `is_other` flags and `registration_status` (default `approved`; Mini App registrations start `pending`). Pending companies are excluded from the client pickers (`Company::activeClient()` scope) and the 1C create-company push.
- **Stock write path** (user, 2026-10-15): 1C owns physical stock. `stock_balances` is written **only** by the 1C stock sync. The CRM enters goods receipts (and repair parts write-offs), pushes them to 1C, and stock changes only when 1C posts them and syncs back. The CRM owns reservations (`stock_reservations`).
- **Status history**: one shared polymorphic `document_status_history` table (document type + id, from/to status, user, timestamp) for every document type (user decision, 2026-10-15). This replaced the open per-type-table option.
- **Languages**: Uzbek (Latin) `uz` is the default (`APP_LOCALE=uz`, fallback `en`), plus `ru` and `en` (`config/crm.php` `locales`/`locale_names`). This replaced the earlier EN/RU-only setup. The language is stored per user in `users.locale` (null = app default) via `User::preferredLocale()`, and the user sets it in My Profile or an admin sets it on `/crm/users/{user}`. `SetLocale` reads the signed-in user's language, or the session for guests. The UZ/RU/EN switch (`GET /locale/{locale}`) appears only on the login page. Bot messages (login codes, linking replies) follow the user's language, and before the user is known they use Telegram's `language_code` if supported, otherwise uz. Phone placeholders use +998. Dates under `uz` use Carbon `uz_Latn` (Carbon's plain `uz` is Cyrillic), mapped in `config/crm.php` `date_locales` and applied in `AppServiceProvider` at boot and on `LocaleUpdated`. The app locale itself stays `uz`. This replaced the earlier "Uzbek dates in Cyrillic" known issue. A user with no saved language gets the app default (uz), whatever language the login page was in (2026-10-30). **Convention: never use `config('app.locale')` as "the default language"** (`App::setLocale()` overwrites it); use `config('crm.default_locale')` (`APP_LOCALE`, fallback uz).
- **Migrations convention (user instruction, 2026-10-15)**: until production, edit the original `create_*` migration instead of adding `add_*`/alter migrations, then rebuild locally with `migrate:fresh --seed`. Every new table ships with its Eloquent model + relationships + factory + a seeder with realistic sample data.
- **Production DB** (user, 2026-10-17): MySQL. Migrations are verified on MySQL 8.4.4 (OSPanel) and on SQLite (tests/local). MariaDB is not tested. Composite indexes: (manager_id,status) and (company_id,status) on the 10 document tables, deliveries (assigned_user_id,status), client_invoices and supplier_invoices (status,due_date), leads/tenders (manager_id,status), tasks (assignee_id,status), products (category_id,status). Give long index names explicitly (MySQL 64-char limit). DB review fixes (2026-10-19, `.claude/reviews/2026-10-18-db-performance-review.md`): 4 offers list composite indexes (redundant ones dropped), sessions (user_id,last_activity), integration_logs (status,created_at), morph type columns `string(32)`. Query rules: no `whereDate()` on indexed columns (use ranges); offer search matches companies via `orWhereIn(company_id, Company::search())`; price many lines at once with `PriceResolver::resolveMany()`.
- **Morph map**: `AppServiceProvider` calls `Relation::enforceMorphMap` with stable aliases, so polymorphic columns (e.g. `document_status_history`) store the alias, never the class name. A model with no alias throws when used in a morph. Add an alias for every new morphable model.
- **Product column ownership**: `Product::ONE_C_OWNED_COLUMNS`, `CRM_OWNED_COLUMNS` and `SYNC_BOOKKEEPING_COLUMNS` are the source of truth. The 1C sync may update only the 1C-owned + bookkeeping columns.
- **1C product sync** (built 2026-10-20): products are soft-deleted and `sku` is unique, so the importer looks up with `withTrashed()` and restores. New SKUs are created as `draft` with a generated `slug`.
- **Offer customer link** (user, 2026-10-18/19): `/offer/{NUMBER}-{16-char code}`. Code: `PublicOfferController`, `App\Services\Documents\{OfferPublicLink,CustomerAcceptance}`.
  - No login. Only the code is checked (ascii_bin). Bad, unknown and private links all get the same 404.
  - Staff turn it on with the offer's Public checkbox and can Generate, Copy or Regenerate it. Send creates the link if missing and copies it.
  - Headers: noindex, no-referrer, no-store, frame deny, on every `/offer/*` response including 429s (`PublicOfferHeaders`; middleware priority set in `bootstrap/app.php`). `robots.txt` disallows `/offer/`.
  - Rate limits: views 30/min (bots excluded), PDF 10/min, accept 5 per 10 min per IP and per code.
  - **Anti-enumeration** (user, 2026-10-19; was an open decision): `BlockOfferEnumeration` counts not-found responses per IP. 20 in a fixed clock hour → 429 on every `/offer/*` URL until that hour ends.
  - Uses a separate `offer_session` cookie (2h, path `/offer`).
  - OG tags are in the offer's language, never show the total, and use the template's image.
  - Signed-in staff see a banner and no Accept button. A staff POST gets 403.
  - Customer accept requires name + phone. It records history meta (source `customer_link`, name, phone, IP, browser) and creates exactly one `new` order (double-submit and staff race safe). It then queues `App\Jobs\NotifyManagerOfOfferAccepted` (Telegram, ids only).
  - Closed offers show a notice. The page always renders the template as it currently is (no snapshot).
- **Offer PDF**: `barryvdh/laravel-dompdf` ^3.1 (user-approved dependency), `App\Services\Documents\OfferDocument`, DejaVu font for Cyrillic and oʻ/gʻ. The customer PDF leaves out notes, price type and ids. CRM Print/PDF adds watermarks. The "Page N of M" footer is drawn with dompdf `page_text`. Document dates go through `OfferDocument::sentenceDate()` (uz months lowercase, no doubled ru period); ru labels the date "Действует до".
- **Copy to clipboard**: always `x-crm.copy-toast` + `window.crmCopyText()` (Clipboard API → `execCommand` → "Press Ctrl+C" prompt). Never report "copied" when it wasn't.
- **Settings cache**: `Setting::lookup()` caches each key forever; saving/deleting a setting through the model forgets it. Writing `settings` bypassing the model leaves stale values. With `CACHE_STORE=database` the gain is small (infra note).
- **Document numbering**: `DocumentSequence` creates a period row with `insertOrIgnore` and reads it under `lockForUpdate`. An offer's number is taken only after pricing succeeds, so a refused save leaves no gap. `documents:prepare-sequences` pre-creates next year's rows (scheduled 1 Dec 03:00), including the `sales_contract` sequence.
- **One legal entity** (user, 2026-10-19): a single set of company details in Settings → Company details (`App\Livewire\Crm\Settings\CompanyDetails`).
- **Deploy notes** (production):
  - run a queue worker (Telegram notices and **1C sync**: every run and offer push is queued) and the scheduler cron (`offers:expire` 00:05, `offers:prune-drafts` 00:15, `sessions:prune-guests` 03:30 daily — deletes guest sessions idle >30 days, `documents:prepare-sequences` 1 Dec 03:00, plus the per-type 1C sync jobs);
  - fill in the `ONE_C_*` values in `.env`;
  - fill in the Telegram assistant/Business/Mini App and `STIR_LOOKUP_*` values, register the webhook(s) and connect the bot to the main account via Telegram Business;
  - run `php artisan storage:link` (template uploads);
  - set a correct `APP_URL`, which links and OG tags use;
  - mask `/offer/` codes in web-server access logs.
- **Dev login bypass**: `CRM_DEV_AUTOLOGIN=true` (honoured only when `APP_ENV=local`) auto-logs `/crm` in as `CRM_DEV_USER` (default the seeded admin), with a topbar DEV role switcher backed by `DevStaffSeeder` users. Gates still apply — it signs in a real user, it does not disable auth. It runs only on `crm` and `crm/*` requests, and on a `/livewire*` request only if it is a POST with components whose every `memo.path` is `crm` or starts with `crm/`; uploads/assets never sign in (verified 2026-10-30; replaced the plain `livewire*` match). So `/` and the shop's Livewire requests stay guest.
- **CRM Categories screen** (built 2026-10-30): `crm.categories` (`/crm/categories`, `categories.view`), `crm.categories.create` / `crm.categories.edit` (`/crm/categories/{category}/edit`, `categories.manage`, admin only). `App\Services\Categories\CategoryManager`, `App\Livewire\Crm\Categories\{Index,Form}`, icons from `config/shop.php` `category_icons`. Rules (developer choices, not objected to): two levels only; uz name required, ru/en optional (missing-translation badge); slug from the uz name (oʻ/gʻ apostrophes dropped) until edited, a-z0-9 with single hyphens, warning when a saved slug changes; earlier/later among siblings (10, 20, 30); delete only from the edit page via confirm modal, blocked by non-deleted products or children (re-checked under row lock, one-sentence `CategoryManager::refusal()`); own spec attributes editable, the parent's read-only; description + SEO editable, `external_1c_id` hidden; search from 3 chars across uz/ru/en + slug; no unsaved-changes guard; save/move/delete clears the Katalog menu cache for all locales.
- **Storefront shell** (built 2026-10-25): routes `shop.home` (`/`, `App\Livewire\Shop\Home`), `shop.category` (`/catalog/{category:slug}`, `App\Livewire\Shop\Category`) and `shop.product` (`/product/{product:slug}`, `App\Livewire\Shop\Product`; both built in Phase 2a, 2026-10-30). Own layout `layouts/shop.blade.php` with its own `resources/css/shop.css` + `resources/js/shop.js` bundle (the CRM bundle never loads there). Header, Katalog drawer and footer come from DB categories; UZ/RU/EN switch. Theme from the `shop.theme` setting (`mylabel`/`charcoal`/`slate`, unknown → `mylabel`; `App\Services\Shop\Storefront`, `config/shop.php`).
- **Partner price API** (user, 2026-10-29; agreed design, **deferred to the last phase (user, 2026-10-29); code parked in `.claude/parked/partner-api/`, not in the app**; replaced "being built"):
  - One hashed API token per company (partner). The admin and the company's own manager manage the product list and token (new permission `partner-api.manage`). Staff pick single products.
  - A ready JSON file is generated on Save and rebuilt daily at 06:00 Tashkent (time is pm's default).
  - `GET /api/v1/partner/products`, Bearer token, 1 request/min per token (429 + `Retry-After`).
  - Content: sku, name, brand, category, unit, barcode, vat_rate, partner price incl. VAT (`PriceResolver` precedence), in_stock/on_order flag, description, specs, images; all languages in one file. Top-level `generated_at`, plus `Last-Modified` and `X-Generated-At` headers.
  - It will reuse product images (built separately, see Product images). The `partner-api.manage` permission is not seeded while parked (55 permissions).
- **Product images** (built 2026-10-29/30): `product_images` table; a virtual `main_product_id` (= product_id when `is_main`) with a unique index allows one main photo per product. `ProductImage::url()` is absolute; `Product::images()` lists main first. Service `App\Services\Products\ProductImages`. CRM routes `crm.products.photos` (product picker) and `crm.products.images` (`App\Livewire\Crm\Products\Images`), both `products.manage`. jpg/png/webp, 5 MB each, 20 per upload. Product force delete removes `products/{id}/` files; soft delete keeps them. `ProductImageSeeder` runs locally only, writes fixed `seed-N.png` names and never deletes (the public disk is shared by every local DB).
  - **Livewire 4 gotchas**: `upload` is a reserved `$wire` name (the action is `savePhotos`; a test guards the name against vendor `livewire.js`); a multi-file `wire:model` appends on each pick, so the page uses `$wire.$uploadMultiple(..., false)` to replace the selection.
- **Environment note**: PHP/Composer are not on this machine's PATH (OSPanel install) — PHP 8.4 at `D:\OSPanel\modules\PHP-8.4\PHP\php.exe`, composer.phar at `D:\OSPanel\data\PHP-8.4\default\composer\composer.phar`, invoked as `php -d output_buffering=0 <phar>`. No git repository exists for this project yet.

## Roles & Permissions (implemented, Phase 1; review §3 matrix built 2026-10-17)

Seeded by `database/seeders/RolePermissionSeeder.php`: 9 roles and 55 permissions. Resources: crm, leads, registrations, telegram-conversations, categories, products, brands, price-types, stock, customers, suppliers, price-agreements, offers, orders, deliveries, purchase-orders, goods-receipts, supplier-invoices, client-invoices, payments, refunds, service-tickets, equipment, tenders, tasks, integrations, users, settings. Every staff role has `crm.access`. **Review §3 matrix approved by the user (2026-10-17)**. `invoices.*` was renamed to `client-invoices.*` (this replaced the earlier "not renamed" note), and the seeder renames legacy grants in place and is idempotent. Permission counts (2026-10-23): admin 55, sales-manager 28, operator 22, finance 17, delivery 3, technical-service 14, purchase-manager 14. **Admin-only:** `purchase-orders.approve`, `brands.manage`, `price-types.view`. Segregation of duties: purchase-manager never gets `payments.manage` or `supplier-invoices.approve`.

- **admin**: every permission.
- **sales-manager** ("Sales Manager" / "Менеджер по продажам"; replaced the `manager` placeholder, renamed in place by the seeder): leads, customers, price-agreements, offers, tenders, tasks (view/manage), orders (view/manage/assign/cancel), categories + products (view), plus (2026-10-17) stock.view/reserve, purchase-orders.view, client-invoices.view, service-tickets.view, equipment.view, plus (2026-10-23) registrations.view/approve and telegram-conversations.view. **No deliveries**: the review's proposed `deliveries.view` was deliberately not applied. Also no brands, price types, telegram, users or settings. Sees **only their own records** (manager_id = me OR created_by = me; see Own-records scoping), but may create offers/orders for any client.
- **operator**: categories (view), products (view/manage, CRM-owned fields only), customers (view/manage), offers (view/manage), orders (view/manage/assign/cancel), deliveries (view/manage), plus (2026-10-17) stock.view/reserve, purchase-orders.view, goods-receipts.view, client-invoices.view, service-tickets.view/manage, equipment.view. Operator keeps offer create/edit for **all** clients and sees every offer and order (user, 2026-10-17; this closed the earlier open decision on operator offers.\*). *deliveries.manage is still unconfirmed (see Open Decisions).*
- **finance**: orders (view: sees all orders, read-only, only Print/PDF; 2026-10-21), price-agreements (view), client-invoices (view/manage), payments (view/manage), refunds (view/manage), plus (2026-10-17) stock.view, customers.view, suppliers.view, purchase-orders.view, goods-receipts.view, supplier-invoices.view/approve, service-tickets.view. No product/order-content editing.
- **delivery**: deliveries (view/update-status) only. "Only sees deliveries assigned to them" is a query-scope concern, not a permission.
- **technical-service** (built 2026-10-17; replaced the `crm.access`-only placeholder): crm.access, categories.view, products.view, stock.view/reserve, customers.view, suppliers.view, purchase-orders.view, client-invoices.view, service-tickets.view/manage/assign, equipment.view/manage. Scope (user, 2026-10-15): repairs of clients' equipment (intake with serial number + fault → diagnosis → repair → return), pre-sale prep/testing, on-site visits, spare parts from stock.
- **purchase-manager** ("Purchase Manager" / "Менеджер по закупкам"; built 2026-10-17, replaced the placeholder): crm.access, categories.view, products.view, stock.view, suppliers.view/manage, purchase-orders.view/manage, goods-receipts.view/manage, supplier-invoices.view/manage, equipment.view/manage. Scope (user, 2026-10-15): suppliers, POs, goods receipts, supplier invoices (from the OCR bot, matched to POs).
- **customer**, **supplier** (participants): no permissions, and they can't enter `/crm`. What they can do on the storefront/Mini App is defined when those are built.

No new sidebar sections were added for the new resources (2026-10-17). **Orders** (user, 2026-10-21): admin/operator see all; sales-manager only own (manager_id = me OR created_by = me); finance view-only (Print/PDF); other roles 403. Settings → Contracts (`settings.manage`) and the 1C sync page's "Sync now" are admin-only. Changing a client's contract type needs `customers.manage`. **Telegram** (`telegram-conversations.view`) and **Registrations** (`registrations.view`/`.approve`): admin + sales-manager only (2026-10-23; replaced the assumed `integrations.view` gate). Covered by `tests/Feature/RolesAndPermissionsTest.php` (16 tests) and `tests/Feature/Crm/CrmAccessTest.php`.

## Business Domain — Reseller CRM Workflow

This app models the reseller's sales/fulfillment process as a chain of **documents**, mirroring how 1C itself models business documents (each has its own number, status, client, and monetary total). Full architecture plan: `.claude/plans` history for this project; day-to-day workflow rules for the team live in `.claude/agents/`.

### Document types and flow

1. **Company registration** — a client is a **Company** (`companies` row) and must exist before any document references it. Its people are customer-role users attached to it as contacts. Suppliers are companies too.
2. **Offer** — a quote/proposal to a client. Listed under its own menu/section. Has line items (product + qty + price) just like an Order, since accepting it creates one.
   - Statuses: `draft`, `sent`, `accepted`, `rejected`, `expired`. Flow (user, 2026-10-17): draft → sent → accepted / rejected / expired.
   - Only drafts can be edited or deleted (delete is a soft delete). There's no going back to draft: a sent offer is locked, so make a new one. The reject reason is optional. Accepting an offer whose `valid_until` has passed is refused. `offers:expire` runs daily at 00:05 and records history as the system.
   - Accepting an Offer auto-creates exactly one Order at `new`, linked by `orders.offer_id` (unique). The order copies the line items, `manager_id` and `created_by`. Its first history comment is the offer number, shown as a translated "Created from offer …" link (user-approved 2026-10-17). Code: `App\Services\Documents\{OfferWorkflow,StatusRecorder}`, `Offer::order()`.
   - **Acceptance** (user, 2026-10-18/19): the customer accepts through the public link (see Architecture Decisions → Offer customer link). Staff no longer have an Accept button. A staff "Create order" action replaces it. The reject reason stays optional.
   - **Offer form** (user, 2026-10-18/19):
     - Language and template.
     - Price type: comes from the client card. It is required if the card has none, and changing it asks before re-pricing.
     - Recipient: defaults to the company's default contact.
     - Contacts have a role (enum), and `companies` has a default contact. The signatory phone is `users.work_phone`, falling back to the company phone.
   - **Two-step New offer** (user, 2026-10-18…20; built 2026-10-21):
     - **Step 1, header** (`/crm/offers/create`, `App\Livewire\Crm\Offers\Create`): a plain form, every field pre-filled. Client required. Recipient: default contact, shown as cards with role (a select when >6). Valid until today + default days. Language follows the recipient until changed by hand. Default template (warns if it lacks the language). Price type from the client card, required with a link if the card has none. Internal note.
     - "Continue to lines" validates, then creates the numbered draft (a refusal burns no number) and replaces the URL with `…/{offer}/edit?step=header`, so Back returns to the draft, never a blank form.
     - **Step 2, lines** (`/crm/offers/{offer}/edit`, `Form`): header summary + "Edit header" in the right panel (`Concerns\EditsOfferHeader`). Header edits apply on Apply (validated) and stay unsaved until Save. Changing client or price type with lines asks to re-price on Apply.
     - Adding the same product again raises its qty by 1 (with a message and highlight).
     - Only a sticky bar has the commands: **Save draft** (stays on the page, Ctrl/⌘+S) and **Send** (saves, then picks the recipient). Send is disabled with reasons: no lines, no contacts, template lacks the language (with fix buttons).
     - Saves mark the offer "Waiting for 1C". A change to only the internal note is not a 1C change, and lines are rebuilt only when they actually changed (`OfferWorkflow::update`).
     - Sales-manager's client picker stays "any active client".
   - **Search rule** (offer client + product pickers): starts at 3 characters, matches name/STIR/SKU, at most 20 results, and covers oʻ/gʻ apostrophe variants, Cyrillic case variants and ё=е (`App\Services\Search\SearchTerm`). `SearchTerm::like()` escapes `%`/`_` (escape char `!`), so they match literally in every search (2026-10-23). *On non-SQLite DBs, case-insensitivity beyond these generated variants depends on collation.*
   - **Offer templates** (Settings, `App\Livewire\Crm\Settings\{OfferTemplates,OfferTemplateEditor}`):
     - Colours need contrast of at least 4.5:1. Templates support image uploads and have a preview.
     - A language is complete when it has a title, payment terms and signatory position. Sending in an incomplete language is refused.
     - Templates that have been used can only be hidden, not deleted.
     - **VAT display** (user, 2026-10-24): each template sets Price and Amount columns to incl. VAT (default), excl. VAT or both (excl. then incl.): `columns.price_vat` / `columns.amount_vat`, `App\Enums\VatDisplay`, `OfferTemplate::vatDisplay()`. Excl. values are display only (`DocumentTotals::netUnitPrice/netLineTotal`). Shared table: `resources/views/offer-document/lines-table.blade.php` (CRM print/PDF, customer page + PDF, editor preview, order print).
     - Developer choices, reported to the user (2026-10-24): (a) customer page phone layout shows excl. only for an excl.-only column, "both" shows incl., caption names the mix; (b) the order discount column needs the toggle and a discounted line; (c) the bold amount is incl. in both-mode, excl. in excl.-only mode; (d) totals block unchanged (no "Total excl. VAT" row).
   - Overdue offers (`valid_until` passed) show a badge and have no Accept button (user-approved 2026-10-17).
   - **Draft clean-up** (user, 2026-10-17):
     - A draft not updated for `offers.draft_archive_days` (setting, 30) is archived: `offers.archived_at` is set (this is not a status). It's hidden from the list and shown under the "Archived" filter.
     - `offers.manage` users in scope can restore it, which restarts the clock. An archived draft can't be edited or sent until it's restored.
     - An archived draft not updated for `offers.draft_delete_days` (setting, 60) is soft-deleted. Non-draft offers are never touched.
     - `offers:prune-drafts` runs daily at 00:15 (deletes first, then archives). Archive, restore and auto-delete are logged in `document_status_history` with the `event` column (`DocumentHistoryEvent`, from = to = draft).
   - **Unavailable products in a draft** (user, 2026-10-17):
     - A line whose product is archived keeps its quoted price and shows "product archived". A soft-deleted or missing product shows "product no longer available" (`Product::unavailableReason()`).
     - Such products can't be added as new lines.
     - On save, active lines that aren't manually priced re-price, while manual prices stay (re-pricing user-approved 2026-10-17).
   - **The storefront's primary conversion flow *is* this Offer creation path**, not an instant checkout: a buyer builds a "Quote List" (product + qty), submits it via "Request Details" (company/contact info, delivery preference, notes — no payment collected), which creates an Offer at status `sent`. An operator reviews/confirms pricing, the customer accepts it, and only then does the Order get created. The storefront UI never promises a payment or a firm total — summaries there are always labeled an estimate. This reflects the actual audience: business buyers (often low PC literacy) and supply-chain staff who need to compare products before committing, not consumer impulse buyers. See `.claude/web/index.html` for the mockup of this flow, including a product-comparison screen.
3. **Order** — the thing being fulfilled. Can be created **from an accepted Offer, or created directly with no Offer at all** — both paths are valid, don't assume an Order always has a parent Offer.
   - Statuses: `new`, `accepted`, `delivered`, `cancelled`. (Exactly these four — do not add processing/shipped/etc. without asking.)
   - Lines are editable only while the order is `new` (user, 2026-10-17). Until Deliveries exist, accepted orders get a "Mark as delivered" button. **Operational warning:** until 1C is configured and posts the pushed order (accepted/delivered orders are pushed, see 1C integration), every "Mark as delivered" needs a sale posted manually in 1C. Otherwise available stock is overstated.
   - **Orders screens** (built 2026-10-21; `App\Livewire\Crm\Orders\{Index,Create,Form,Show}`, `App\Services\Documents\{OrderWorkflow,OrderDocument}`, routes `crm.orders`, `.create`, `.show`, `.edit`, `.print`, `.pdf`):
     - List: search from 3 chars incl. contract and 1C number; status chips plus "Backorder" and "1C problem" filters; cards below 56rem; quick view `?order=`.
     - **Two-step New order** (user, 2026-10-20/21): step 1 header (client, contact, price type, language, payment terms, delivery address, note). Continue creates a numbered `new` order and assigns its contract, then opens `/crm/orders/{id}/edit` (developer choice, accepted). **The client is fixed after Continue. Orders are never deleted** (cancel instead). Step 2 editor: stock hints, same product → +1 qty, sticky Save/Accept.
     - Order page: lines with Short / Was short flags, a Stock section, the contract, history.
     - **Accept**: a preview, then a server re-check under lock. Full-qty reservations go into the default warehouse (`stock.default_warehouse_id`). **A short line is only flagged backorder (`is_backorder`); no short qty is stored** (user).
     - **Cancel**: reason required, releases reservations, refused if a delivery or client invoice exists. Not sent to 1C (see 1C integration).
     - **Mark as delivered**: consumes reservations. Short lines give a **warning only**, plus the manual-1C warning.
     - Print/PDF in the order's language with "Contract No. N of DD.MM.YYYY". **Watermark only on cancelled orders** (user). **Order print follows a template** (user, 2026-10-24): the source offer's template (even if deactivated), else the default template, else the old look (`OrderDocument::template()`). It takes the accent, logo (falls back to Company details), sku/unit/discount/VAT toggles and Price/Amount VAT settings; title, contract line, terms and watermark unchanged.
     - The offer's "Open order", the "Created from offer" timeline link and the manager's Telegram accept notice now open the order page.
4. **Delivery** — fulfillment of an Order. **Every Delivery must reference an Order** (no standalone deliveries). An Order can be fulfilled by one Delivery (in full) or several partial Deliveries.
   - Statuses: exactly `pending`, `partial`, `delivered`, `cancelled`. The review's proposed `in_transit` was **rejected** by the user (2026-10-15). Don't add it.
   - Partial fulfillment is tracked at line-item level: a `delivery_items` table records qty-shipped per order line, so remaining-to-deliver quantities are always derivable across multiple partial deliveries against the same Order.
5. **Price Agreement** — a per-client document: line items with an agreed price, valid for a period (`valid_from`/`valid_to`). When building an Offer/Order for a client with an active Price Agreement, its prices take precedence over the standard (1C-synced) price.
6. **Invoice is split in two** (user, 2026-10-15; replaced the single "Invoice" type): a **client invoice** (the bill we issue, `client_invoices`) and a **supplier invoice** (the supplier's bill, `supplier_invoices`; the Telegram OCR bot produces these, see `.claude/agents/telegram-bot-developer.md`).
7. **Sales contract** (shartnoma/договор; user, 2026-10-19/21; built 2026-10-21). Separate from the price agreement. `sales_contracts` table (auto-increment id), `App\Models\SalesContract`, `App\Services\Documents\{SalesContracts,ContractNumberFormat}`.
   - `companies.contract_type` (`annual` | `per_order`, `App\Enums\ContractType`) is set on the minimal client card `/crm/clients/{company}` (`App\Livewire\Crm\Clients\Show`; view needs `customers.view`, change needs `customers.manage` + confirm).
   - The contract is created or reused when an **order** is created (company row locked). Annual client: the first order of the calendar year (Tashkent) creates that year's contract and later orders reuse it. Per-order client: each order gets a new one.
   - An order created from an accepted offer for a client with no contract type gets a per-order contract, and the card stays unset (developer choice, accepted by the user).
   - **A cancelled order's contract stays issued** (user).
   - One global counter (`DocumentSequence` `sales_contract`) across all clients, restarting at 1 every 1 January. **Settings → Contracts** (`App\Livewire\Crm\Settings\Contracts`, admin): format tokens with validation and live preview, yearly counters that can't go ≤ the last issued number, skip-ahead asks to confirm.
   - Printed as "Contract No. N of DD.MM.YYYY" on orders (built), invoices and deliveries (not built) — not on offers. Synced to 1C (see 1C integration).
8. **Purchase order**, **goods receipt**, **service ticket** and **payment** are documents too (tables: `.claude/reviews/2026-10-15-supply-chain-review.md` §2).
9. **Other status sets** (review §2, accepted by the user 2026-10-17; enums in `app/Enums`):
   - Purchase order: `draft`, `pending_approval`, `approved`, `sent`, `partially_received`, `received`, `closed`, `cancelled`.
   - Goods receipt: `draft`, `posted`, `cancelled`.
   - Supplier invoice: `new`, `needs_review`, `matched`, `approved`, `partially_paid`, `paid`, `rejected`.
   - Client invoice: `draft`, `issued`, `partially_paid`, `paid`, `cancelled`.
   - Payment: `pending`, `confirmed`, `cancelled`.
   - Service ticket: `new`, `diagnosing`, `awaiting_approval`, `awaiting_parts`, `in_progress`, `ready`, `closed`, `cancelled`.
   - Price agreement: `draft`, `active`, `expired`, `cancelled`.
   - Lead: `new`, `in_progress`, `converted`, `lost`.
   - Tender: `preparing`, `submitted`, `won`, `lost`, `cancelled`.
   - Task: `open`, `in_progress`, `done`, `cancelled`.

### Storefront rules (user, 2026-10-24/25)

- **Catalog**: Auto-ID / retail automation. Labels and ribbons are sold under the own brand **MyLabel**. Receipt printers and receipt paper form a top-level "Chek printerlari" group (`/catalog/receipt`, sub-categories "Printerlar" and "Chek lentasi"; user, 2026-10-29; replaced receipt paper under Labels & ribbons; seeded 2026-10-30). POS/peripheral/scale brands come from the CRM brand list. Software/services can go into the Quote List.
- **Commercial-offer modal**: when "include Quote List items" is ticked, it creates a **draft** Offer (not `sent`).
- **Request details**: STIR is optional; 3 delivery options, with the delivery price given in the offer; the Sent screen shows the real offer number.
- **Custom-label, repair and call-back forms** create Leads.
- **Dealer button**: opens the normal Mini App registration with a "wants dealer/integrator prices" mark; the approver picks the price type.
- **Newsletter**: Telegram channel first, email second.
- **Category names translated** (uz/ru/en; built 2026-10-30): categories only; product names stay as 1C sends them (user, 2026-10-25; pm's reading of the user's "I like it", not contradicted). uz = `categories.name`, ru/en in `categories.name_translations`; always read via `Category::displayName()`. The mega menu cache has one entry per locale.
- **Visibility** (built 2026-10-30): the shop shows a product only if it is active and its category (and that category's parent) is active: `App\Services\Shop\Catalog::isVisible()` / `whereVisible()`. Anything else, including product URLs reached via compatibility links, is 404; compatibility rows to hidden products show as plain text.
- **Category page** (`shop.category`, 2026-10-30): filters brand, stock (single choice), price range, category specs (number specs as tick boxes; a spec with only one option is hidden); sort popular/price/newest; 24 per page + "Show more" (`?page=`); filter/sort state in the URL, unknown values ignored. Facet counts cover the whole category; no results → "Clear filters" + shop phone. The chip row is the group's sub-categories with counts. Developer choices, reported to the user, not objected to: popular = order lines of non-cancelled, non-deleted orders in the last 12 months, ties newest; services count as available; cards show only "Details".
- **Guest prices** (2026-10-30): `PriceResolver` with no company uses `DefaultPriceType::forStorefront()` (Client) and no agreement. No price → "Price on request". `unit = month` shows "/ oy" (translated). "Add to quote" is inactive with a call button until Phase 3 (developer choice, not objected to).
- **Phase 2b rules** (user, 2026-10-30; being built):
  - **Per-language shop URLs** (first item; will replace the session-based shop language): Uzbek stays at `/` (e.g. `/catalog/receipt`), Russian at `/ru/…`, English at `/en/…`, with hreflang tags. **No automatic redirect**: if the visitor's earlier choice or browser language differs from the URL, a small dismissible bar offers the other-language version. Shared links and Google always get the language from the URL.
  - **Search**: products (name, SKU, barcode, brand), categories (uz/ru/en names) and printer models from the compatibility list ("ZD421" → the printer plus "consumables for ZD421"). Suggestions while typing, plus a full results page.
  - **Compare**: up to 4 products, same category only, list kept in the visitor's browser, a shareable compare-page link, "show only differences".
  - **Consumables finder by size**: the buyer types ONE label's width × height; results show each roll's columns and total roll width, and only rolls that fit the chosen printer. This replaced the open "roll width / label width switch" question; the stored geometry rule is unchanged (see Product Schema → Label geometry).
- **Shop SEO** (2026-10-30; developer choices, not objected to): `config/shop.php` `seo_content_locale = 'uz'`: category SEO texts are uz-only; ru/en pages get the translated name + a generic description and no keywords. Product SEO fields are output in every language; a product's custom `structured_data` overrides the generated JSON-LD.
- **Product JSON-LD price** (user, 2026-10-30; replaced the developer's earlier "no price in JSON-LD" choice): the Offer carries the Client price (whole UZS, same as the page), `priceCurrency` UZS, `priceValidUntil` = today (Tashkent) + `shop.json_ld_price_valid_days` (30), a `UnitPriceSpecification` with `valueAddedTaxIncluded: true`, and for SaaS `referenceQuantity` 1 MON. No price → no `offers`.
- **SaaS server calculator** (user, 2026-10-25; not built), for SaaS products only:
  - Rate per unit: the admin sets a monthly price per resource (vCPU, RAM GB, SSD GB, toggles e.g. backup, selects e.g. OS/licences), each with min/max/step/default, plus period discounts (e.g. 1/6/12 months). Stored as a JSON field on the product, edited through a CRM form (not raw JSON).
  - Shop page: the buyer sets values and sees the monthly price and period total incl. VAT, labelled an estimate.
  - "Add to quote" creates ONE line: the SaaS product, qty = months, price = calculated monthly price after discount, configuration shown on the line (pm's default, reported to the user, not objected to).
  - **No configurator for physical servers** (user: the calculation is only for SaaS).

### Supply-chain rules (user, 2026-10-15, from the review's defaults)

- **Stock**: reserved when an Order is `accepted`. Backorders are allowed: the line is flagged short and creates purchasing demand. Built 2026-10-21 as a flag only (no short qty stored); purchasing demand isn't built.
- **PO approval**: POs above a threshold (kept in Settings, `purchase_orders.approval_threshold_uzs`) go to `pending_approval` and need admin approval (`purchase-orders.approve`, admin-only). Nobody approves their own PO, so the approving admin can't be the creator. This isn't enforced in code yet; it belongs in the service layer. POs under the threshold are auto-approved: `approved_at` set, `approved_by` null (user, 2026-10-17).
- **Supplier invoice match**: quantity must match exactly, price within ±1%. Only finance approves for payment and pays.
- **Service**: warranty is checked automatically from the serial-number (`equipment`) registry, and a technician can override it with a reason. The client approves a paid-repair estimate before work starts. Pre-sale testing is mandatory only for used units (setting `service.pre_sale_testing_required_for` = `["used"]`, confirmed 2026-10-17). Supplier warranty claims are deferred.

### Cross-cutting document rules

- **All document types (offer, order, delivery, price agreement, client invoice, supplier invoice, purchase order, goods receipt, service ticket, payment) use ULID primary keys**, not auto-increment integers. They need to be safely shareable (URLs, with clients, with 1C) without leaking sequential volume info or being guessable. Non-document models (Product, Company, User, Category, etc.) keep normal auto-increment ids.
- **Every document has a `status` column** using the enum specific to that document type (above) — never reuse Order's statuses for Offer/Delivery or vice versa.
- **Every document has a company and a total price** (`company_id` + computed total from its line items). Exceptions (user, 2026-10-17): `company_id` is nullable on `supplier_invoices` (until OCR identifies the supplier) and `service_tickets` (pre-sale prep has no client). Deliveries and goods receipts have no stored total and compute it from their lines. Price agreements have no total.
- **Every status change is logged** to the shared polymorphic `document_status_history` table (see Architecture Decisions).
- 1C remains the master for base product price/stock/sku (see the "1C-owned vs CRM-owned" split already recorded in the architecture plan) — a Price Agreement price is a client-specific override on top of that, not a replacement for the sync.

## Product Schema (table built in the migration pass; spec tables 2026-10-25; storefront catalog/product pages 2026-10-30)

The source of truth is `Product::ONE_C_OWNED_COLUMNS` / `CRM_OWNED_COLUMNS` / `SYNC_BOOKKEEPING_COLUMNS`.
- **1C-owned** (read-only in CRM, overwritten on sync): `external_1c_id`, `sku`, `name`, `unit`, `base_price`, `compare_at_price`, `vat_rate`, `supplier_ref`, `barcode` (also covers EAN, so there's no separate `ean` column), `weight`, `length`/`width`/`height`. barcode, weight, dimensions and vat_rate as 1C-owned confirmed by the user, 2026-10-17. Stock isn't a product column: it lives in `stock_balances` (1C sync only).
- **CRM-owned** (never touched by sync on update): `slug`, `category_id`, `brand_id`, `kind`, `is_serialized`, `warranty_months`, `min_order_qty`, `pack_qty`, `country_of_origin` (char(2) nullable, user 2026-10-17), `status` (draft/active/archived), `description`, `seo_title`, `seo_description`, `seo_keywords`, `canonical_url`, `og_image`, `robots_meta`, `structured_data`.
- **Variants: no `product_variants` table** (user, 2026-10-17). Each colour/size is its own 1C SKU. This replaced the earlier separate-variants-table plan.
- **No tiered/bulk pricing**: `product_price_tiers` was removed (user, 2026-10-17). Prices vary by customer price type only (see Architecture Decisions → Pricing).
- Bookkeeping: `source_system`, `synced_at`.
- **Specs (CRM-owned, built 2026-10-25; 1C sync never writes them)**:
  - attribute definitions `product_attributes`, assigned per category via `category_product_attribute` (`Category::effectiveSpecAttributes()`), values in `product_attribute_values` (`Product::syncSpecValues()`);
  - typed specs `label_printer_specs`, `label_specs`, `ribbon_specs` (`LabelSpec/RibbonSpec::fitsPrinter()`);
  - `product_compatibility` points at a product or a free-text model; `categories.icon`.
  - Filter design: values indexed attribute→value→product, so an attribute filter uses `pav_attribute_text/number_product_index` as a covering index.
- **Label geometry** (user, 2026-10-24/25): the typed width is the **total roll width**, split equally into N columns (default 1, range 1–6). Gap across 2 mm, side margin 1.5 mm, row gap 3 mm, minimum label width 10 mm (`config/shop.php` `label_geometry`). Printer fit compares roll width with the printer's max media width. The shop finder takes one label's width × height as input and shows each matching roll's columns and total roll width (user, 2026-10-30); storage is unchanged.

## Design System & Mockups

Static HTML prototypes under `.claude/` are the approved visual/IA reference for their surface. The two shells were approved 2026-09-06. The offer mockups were approved 2026-10-18/19 and are built (PROGRESS.md 2026-10-19). None is wired into the Laravel asset pipeline; port into real Blade/Tailwind-v4 + Livewire when each phase builds that screen.

- **`.claude/crm/index.html`** — `/crm` backend shell. Left sidebar + top bar, light-mode only, indigo/violet-on-slate palette, mobile-friendly (off-canvas sidebar). Sidebar order: *Catalog* (Categories, Products) → *Sales* (Customers, Price Agreements, Offers, Orders, Deliveries) → *Operations* (Payments, Client Invoicing, Refunds) → *Integrations* (1C Sync, Telegram) → *Team* (Users & Roles, Settings). Content area is fluid (no max-width), per the user's request. Sidebar groups are collapsible in the built app (per-browser state; the group holding the current page always opens). The built CRM top bar has **no language toggle**: language is a profile setting, and the switch exists only on the login page. Includes a "Component Reference" block documenting the shared system every future list page reuses: 4 button variants (primary/secondary-outline/danger/ghost-icon), a standard list toolbar (search + filter chips), row-actions ⋮ menu, pagination footer, empty state. Status badges keep 5 colors (ok/info/warn/bad/muted) mapped **by a status's role in its document's lifecycle** (not-started→muted, in-progress→info, needs-attention→warn, terminal-success→ok, terminal-failure→bad) — consistently across document types even where the literal status word repeats with a different meaning (e.g. Offer's terminal "accepted" is `ok`, Order's mid-lifecycle "accepted" is `info`).
- **Mobile-first `/crm`** (user, 2026-10-17: "should be mobile and all routes"; the remaining points are PM defaults the user was told about but didn't confirm one by one): every CRM page has to work at 360px portrait (iOS Safari, Android Chrome). Below the breakpoint, touch targets are at least 44px and phone inputs are 16px (this stops iOS zoom). Below `sm`, list tables become stacked cards (`sm:hidden` cards, `hidden sm:block` table) with the main action visible, and nothing scrolls sideways. There's no bottom nav bar; phones use the drawer only, which has a close button, scroll lock and safe-area insets. The shell breakpoint is `min-[901px]` and page content uses `sm` (640px). The approved mockups stay as they are. For mobile, the built Blade components are the reference. PWA and Telegram Mini App styling are deferred.
- **Shared document components** (built 2026-10-17): Blade `x-crm.money`, `x-crm.document-lines`, `x-crm.status-timeline`, `x-crm.document-totals` (`resources/views/components/crm/`).
- **Document page layout** (user, 2026-10-17, final and QA-verified; it replaced the earlier "totals/history on the left, panel stacks on phones" plan and a collapse-to-rail version). Built as `x-crm.document-page` + `x-crm.panel-section` + `x-crm.panel-action`.
  - **Left:** only the line items. **Right panel:** everything else (number, status, client, contact, manager, created by, dates, price agreement, related document, notes/reject reason, totals, status history, commands).
  - **1100px and wider:** the panel is a sticky 360px column with simple open/close. When closed, the items take the full width. **Closed by default** (user, 2026-10-18; replaced "default open"). It opens on load only if localStorage `crm-document-panel-open` holds 'open'. The server renders `data-panel-open`, so the page doesn't flash on load.
  - **Below 1100px:** the panel is a right-side drawer with an overlay. It closes with Esc, the overlay or the close button, traps focus, and makes the top bar and sidebar inert (`crm-doc-drawer` event). It locks scroll, respects safe-area insets, and is `role=dialog` only in drawer mode.
  - **Always visible:** a bar above the items (number, status, total, Details toggle). The toggle uses a side-panel icon (user, 2026-10-18): Lucide-style `panel-right-open` when closed and `panel-right-close` when open, both inline in `x-crm.icon`.
  - **Collapsible:** only the panel's sections (Details/Totals/History), each remembered in `crm-doc-section-*`.
  - **Opening rules:** the create page opens the panel with Details. Validation errors open the panel without changing the saved preference.
- **`.claude/web/commercial-offer.html`** (screens 1–5 and 9 approved): the customer offer page, PDF and accept. **`.claude/crm/offers-and-templates.html`** (approved): CRM offers plus Settings offer templates. The two-step New offer is built (2026-10-21); the built screens are its reference.
- **Two-step editor pieces** (built 2026-10-21, reuse for New order):
  - Stepper with ✓ on done steps and `aria-current` on the current one.
  - Error summary with `role=alert`, plus aria-linked inline errors.
  - Product combobox with keyboard support. While results load, stale ones are greyed out and can't be clicked.
  - Sticky bottom command bar (no duplicate buttons elsewhere).
  - `x-crm.unsaved-guard`: a link click while dirty opens a confirm modal ("Keep editing"). The browser's `beforeunload` prompt is used only for tab close/reload. It arms only after a change.
  - Confirm modals focus the reason field, or else Cancel/"Keep editing".
  - Send result uses `crmCopyText` and is carried to the offer page.
  - Phones: 44px line rows, 16px inputs, line editing in a bottom sheet.
  - Opening the document panel from inside the form: `Alpine.$data(document.querySelector('.doc-page')).openPanel()`.
- **`.claude/crm/orders-and-contracts.html`** (approved 2026-10-21): Orders list/quick view, two-step New order, order page, client card contract type, Settings → Contracts. Built 2026-10-21; the built screens are its reference.
- **Navigation stays original** (user, 2026-10-18): fixed sidebar at ≥901px, off-canvas drawer below. This replaced the burger/docked experiments, which the user reverted.
- **Confirmations**: always use `x-crm.confirm-modal`. It replaced every native `confirm()`/`wire:confirm` (user, 2026-10-18/19). On Cancel/Esc, focus returns to the button that opened it (2026-10-23). It also supports selects and checkboxes (2026-10-23).
- **CRM offer UI**:
  - quick view over the dimmed list (`?offer=`);
  - one-row line items, with a bottom sheet on phones;
  - an "Open as customer" action.
- **Responsive lists:** list cards switch by container query (the offers list shows cards up to 56rem).
- **`.claude/web/shop.html`** (approved 2026-10-24/25, Auto-ID): the storefront reference. Includes a label-size banner with a Columns field and a live preview (yellow liner, white rounded labels). Phase 1 shell built from it 2026-10-25. Its 2026-10-25 additions (new-category catalog screens, server product page, SaaS catalog/calculators/product page, home SaaS banner, Quote List SaaS line, CRM SaaS pricing form preview) approved by the user 2026-10-29.
- **Shop Katalog mega menu** (user, 2026-10-25; built and QA-verified 2026-10-25):
  - Breakpoint 1024px. From 1024: non-modal drop-down, groups (icon, name, count; active = orange bar + tint + bold) on the left, the group's panel on the right ("Hammasi · N", sub-categories in 2 columns, up to 6 brands, a promo slot). Below 1024: full-screen 2-level dialog with Back/Close.
  - Empty groups are muted (shop phone shown); empty sub-categories are hidden.
  - Hover intent (2026-10-29): only the last 120 ms of pointer trail decide whether the pointer aims at the panel (`resources/js/shop.js` `trailWindowMs`); waits 70 ms / 320 ms, long wait renewed at most twice.
  - Data: `Storefront::catalogMenu()`, 3 queries, cached 300 s per locale (`config/shop.php` `menu_cache_seconds`, `Storefront::catalogMenuCacheKey()`), cleared on category/brand save/delete. Promos from `config/shop.php` `menu_promos`.
- **`.claude/web/index.html`** — public storefront (earlier mockup; its audience and Quote List flow still apply). It will be built mobile-first in its own phase (user default, 2026-10-17). Went through two rejected visual directions (neo-brutalist; bold gradient/maximalist) before the real audience surfaced: business buyers who are often **not confident computer users**, plus supply-chain staff who need to **compare products**. Final direction: modern/colorful but simplified hard — indigo primary (`#4F46E5`), light neutral ground, 48px+ tap targets, every action button text-labeled (never icon-only except universal back/search), 15px base font. Screens: Home, Product Detail, **Quote List** (not "Cart"), **Request Details** (not "Checkout" — no payment collected, every total labeled an estimate), and **Compare** (checkbox on product cards → floating bar → side-by-side spec table). The storefront's "Add to Quote" → "Submit Quote Request" flow *is* the Offer-creation path described above, not a separate concept. **Superseded as the visual direction** by the new storefront design below (2026-10-24); its flow and audience notes still apply.
- **New storefront design** (user, 2026-10-24; mockup approved 2026-10-24/25, additions 2026-10-29; partly built): modelled on https://www.rightscan.ru/, replacing the indigo mockup as the direction. Mockup: `.claude/web/shop.html`.
  - **MyLabel brand colours**: orange #F26B1D, charcoal #23262B, white; dark orange #C2500F for links and small orange text; greys #4A4E55 / #5B5F66; warm background #F6F5F2; border #DDDAD3.
  - **Fonts**: Space Grotesk headings, Inter body.
  - **Rules**: charcoal text on orange buttons; never #F26B1D text on white; dark sections are charcoal with white text.
  - **Themes**: switchable; an admin picks a preset in CRM Settings (not built).
  - **Sections**: Service center (repair request form), Become a dealer (sign-up through the Mini App registration), Client cases, News.
  - **Prices**: every visitor sees the Client price, labelled an estimate incl. VAT.
  - **Stock**: "In stock" / "On order" only, never quantities.
  - **Consumables**: compatible-consumables blocks on product pages (built in Phase 2a, from the CRM-owned `product_compatibility` table, built 2026-10-25); the homepage "find consumables for my printer" finder is being built in Phase 2b.
  - The Quote List / Request details flow is unchanged.

## Implementation Status

- **Phase 0 (subagent team)** — done, `.claude/agents/*.md`.
- **Phase 1 (foundation)** — mostly done: `spatie/laravel-permission` + `RolePermissionSeeder`; `/crm` shell ported from the CRM mockup (login, permission-gated section routes driven by `config/crm.php`, uz/ru/en localization with per-user language), staff roles with `crm.access`, Telegram-code login + per-device session revoke. Telegram login is built and tested, but it isn't live until a bot token is set and the webhook is registered. See PROGRESS.md 2026-10-15. The storefront layout was built in Storefront Phase 1 (2026-10-25, below). Every section is permission-gated: Brands and Price Types moved from `admin-only` to `brands.manage` / `price-types.view` on 2026-10-17. The Client Invoicing, Payments and Refunds sidebar items are "soon" and have no route (404), which is expected. 1C Sync has a page since 2026-10-20. The own-records scope is built for offers/orders only (2026-10-17).
- **Piece A, Offers screens**: **done, QA-verified 2026-10-17** (PROGRESS.md). It includes Livewire `Crm\Offers\{Index,Show,Form}`, routes `crm.offers`, `.create`, `.show`, `.edit`, the document/pricing services, offer/order visibility scope + policies and the `offers:expire` schedule. 306 tests pass. **The server needs a scheduler cron** (`schedule:run`) for `offers:expire`. The Orders screens (Piece B) were built 2026-10-21 (see Work queue).
- **Offers follow-ups**: **done, QA-verified 2026-10-17** (PROGRESS.md). They cover draft archive/delete (`offers:prune-drafts`), the unavailable-product warning, the right-panel document page, unit-code translations, 44px phone inputs and container-query list cards. 341 tests pass. **The server cron must run both `offers:expire` (00:05) and `offers:prune-drafts` (00:15).** Not yet checked on a real device.
- **Commercial offer feature**: **done, QA-verified 2026-10-19** with minor follow-ups (PROGRESS.md). It covers the customer link, customer accept, PDF, the Settings screens (company details, offer templates) and the CRM offer UI. 420 tests pass. Deploy needs a queue worker, `storage:link`, `APP_URL` and the cron (see Architecture Decisions → Deploy notes). The Telegram accept notice now links to the order page (2026-10-21).
- **Commercial offer follow-ups, DB performance batch, anti-enumeration**: **done, QA-verified 2026-10-19** (PROGRESS.md). 452 tests pass. Remaining small follow-ups are listed in that entry.
- **1C sync page + Offers → 1C push**: **done, QA-verified 2026-10-20** (PROGRESS.md). The three 1C test files (31 tests) pass. Live use needs the `ONE_C_*` env, filled-in endpoint details, a queue worker and the cron. The full suite was not green at QA time because of the parallel offer-form work.
- **Work queue** (user, 2026-10-19; updated 2026-10-20), in order:
  1. ~~1C sync page~~: done 2026-10-20;
  2. ~~two-step New offer~~: done, QA-verified 2026-10-21 (PROGRESS.md). 507 tests pass. It also closed the 2026-10-19 offer-form follow-ups (form Send button, "Save and send" copy result, line tap targets);
  3. ~~Orders screens + sales contracts~~: done, QA-verified 2026-10-21 with minor follow-ups (PROGRESS.md). 546 tests pass;
  4. Telegram assistant bot: **part 1 done, QA-verified 2026-10-23 with follow-ups** (PROGRESS.md; 631 tests at QA). Business connection intake → leads, share-contact bot, Mini App registration + `/api/mini-app/*`, Registrations queue, read-only conversations. **Part 2 done, QA-verified 2026-10-23 with follow-ups** (PROGRESS.md; 673 tests): lead page + Take/Assign/Create company/Link/Lost, per-user unread + sidebar badges, in-place file states, Registrations quick view/STIR check/Case column/Also add type, buyer Approve price type select. **Part-2 follow-ups + mockup gaps done, QA-verified 2026-10-24** (PROGRESS.md; 721 tests at QA): the 5 fixes, Leads list + Leads badge, reject reasons + prefilled message/preview, STIR tick, Approve message preview, Registrations 30 s refresh with "decided meanwhile", company card Types/Registration/Telegram contacts. Remaining: low follow-ups (see Open Decisions) and live setup (tokens, webhooks, Business connection, STIR driver).
- **Offer template VAT display + templated order print**: done, QA-verified 2026-10-24 (PROGRESS.md; 748 tests). No migration.
- **New storefront design**: mockup `.claude/web/shop.html` approved (2026-10-24/25); shell and Katalog mega menu built (see Storefront plan). Its 2026-10-25 additions (new-category screens, server product page, SaaS catalog/calculators (VPS, 1C hosting)/product page, home SaaS banner, Quote List SaaS line, CRM SaaS pricing form preview) were approved by the user 2026-10-29; not built.
- **Product images** (product_images + CRM upload): **done, QA-verified 2026-10-30** (PROGRESS.md; 847 tests, 4 unrelated DevAutoLoginTest errors), reused by the storefront product page. **Partner price API**: parked in `.claude/parked/partner-api/` (QA-verified 2026-10-30), deferred to the last phase (user, 2026-10-29; after Storefront Phase 4).
- **Storefront plan** (user-approved 2026-10-25), 4 phases:
  1. foundation: **done, QA-verified 2026-10-25** (PROGRESS.md; 770 tests). Shop shell, CRM-owned spec tables, Auto-ID sample catalog. **Katalog mega menu redesign + D2/D3 fixes done, QA-verified 2026-10-25** (PROGRESS.md; 777 tests), with low follow-ups (see Open Decisions);
  2. catalog / product page / search / finder / compare, in this order (user, 2026-10-29):
     - 2a catalog + product page, plus category uz/ru/en names, a top-level "Chek printerlari" group (receipt printers + receipt paper), the new categories seeded, a simple CRM Categories screen: **done, QA-verified 2026-10-30** (PROGRESS.md; 859 tests), including the CRM Categories screen (own QA, PASS 2026-10-30). Not built in 2a: badges, compare checkbox, mobile sticky price bar, label-size widget, custom-label banners, other-sizes block;
     - 2b per-language shop URLs (first) + search + consumables finder + Compare: **being built** (rules settled 2026-10-30, see Storefront rules → Phase 2b);
     - 2c SaaS calculator + CRM SaaS pricing form.
     - Category page (as in the mockup): filters brand, stock, price range, category specs; sort popular/price/newest; 24 per page + "Show more"; filter/sort state in the URL.
  3. Quote List → Request details → Offer; the commercial-offer modal → draft Offer; custom-label/repair/call forms → Leads;
  4. a CRM "Website" group: banners, posts (news/articles/cases), pages, theme. New tables for these are user-approved.
- **Demo data** (2026-10-17; catalog replaced 2026-10-25): `SampleDataSeeder` seeds 25 clients (6 unassigned, 1 blocked), 4 suppliers (1 also a client), 31 contacts, **107 Auto-ID products (30 brands, 59 categories incl. servers, PCs, SaaS, kiosks, banknote counters, bill validators; 16 product images)** × 3 price types (2026-10-30; replaced 72 products / 37 categories, which had replaced the 64 office products), 40 offers, 50 orders (12 from offers), plus reservations, backorders, agreements, leads, tenders and tasks. Extra logins: `sales-manager-2@example.com` and `sales-manager-3@example.com` / `password`. Setting `stock.default_warehouse_id` = TSH-01.
- **Phases 2–7** (catalog, sales documents, 1C integration, polish, Telegram Mini App, invoice-OCR bot) — the Offers part of the sales documents (Piece A above) and the 1C sync layer (2026-10-20) are built. The rest isn't started. **Sequencing (user, 2026-10-15):** a `supply-chain-architect` review of the full workflow runs first. Then **all migrations are written in a single pass**. This replaced the earlier "one model at a time" approach for the schema.
- **Mobile-first `/crm`**: done for every current page (PROGRESS.md 2026-10-17). Checked by emulating 360–1280px; not yet checked on a real device. Covered by `tests/Feature/Crm/MobileLayoutTest.php`. On phones, the closed drawer is `inert`, and crossing the 901px breakpoint closes it (PROGRESS.md 2026-10-17 fixes). Known gap: the top-bar search does nothing yet.
- **Roles**: 9 seeded. technical-service and purchase-manager have their review §3 permission sets as of 2026-10-17; before that they were `crm.access`-only placeholders.
- **Supply-chain review**: done, `.claude/reviews/2026-10-15-supply-chain-review.md`. The user answered its §4 decisions on 2026-10-15 and the migration-pass follow-up questions ("defaults") on 2026-10-17. Both are recorded above.
- **Single migration pass**: **done, QA-verified 2026-10-17**. It has 44 business `create_*` migrations with models, relationships, factories and `SampleDataSeeder`, plus `tests/Feature/SchemaIntegrityTest.php`. The defaults follow-up (PROGRESS.md 2026-10-17) added exchange_rate_date, country_of_origin, primary-company enforcement and composite indexes, and it was verified on SQLite and MySQL 8.4.4 (236 tests). Deliberately not built (review defaults): product_variants (replaced by one SKU per variant), stock_movements, purchase_requests, service_visits, RMA/returns, tender_items. No CRM screens, own-records scopes or 1C sync use these models yet.

## Open Decisions (flagged, not yet resolved)

- OCR engine/provider for the invoice-intake bot (self-hosted Tesseract vs cloud vision/OCR API vs LLM-vision) — unresolved.
- Exact sender allowlist for the invoice-intake bot (specific Telegram user ids vs an internal role) — unresolved.
- Whether `operator` should also get leads/tenders/tasks is undecided (currently it doesn't).
- Whether customers/suppliers sign in on the storefront/Mini App with the same Telegram-code flow (storefront login not built).
- `operator` role's `deliveries.manage` permission: an extrapolation the user hasn't re-confirmed. (Operator offers.\* was settled 2026-10-17; see Roles & Permissions.)
- `SampleDataSeeder` doesn't price through `PriceResolver` (Piece A deviation; still awaiting sign-off).
- Document drawer at 768px with classic scrollbars: opening or closing it shifts the page ~85–120px because scroll lock removes the scrollbar. `scrollbar-gutter: stable` is a possible fix but a design call.
- Draft clean-up ordering: deleting runs before archiving, so after a missed run a draft can show as Archived for about a day before deletion. Accepted as-is unless pm/user says otherwise.
- Telegram assistant bot: which external STIR lookup API (`STIR_LOOKUP_DRIVER` has no driver yet; the user will provide it). Transport-company deliveries in the Mini App are "later". Retention and AI tools (OCR, voice) not decided. *Recorder's extrapolation, pm to confirm.*
- Follow-ups (not user decisions): uz distinct/required validation messages start with a lower-case attribute; the Mini App's top-level `message` keeps the English "(and N more errors)" suffix in ru/uz. Offer documents (2026-10-24, older cosmetic issues): the customer page's compact table cuts off 9+ digit prices / 10+ digit totals at 360px (`offer-public/lines.blade.php`); the template editor preview runs past the page edge at ~1280px; hyphenated SKUs wrap in narrow SKU columns. Template intro texts saying "prices include VAT" aren't adjusted for excl.-only templates (admin-edited content).
- Telegram bot low follow-ups (2026-10-24, not user decisions unless noted): the sidebar Registrations badge doesn't update on the Registrations 30 s poll (only on next page load); Take on a lead the sales-manager can't see replies "Already taken by <name>", revealing the other manager's name (`LeadWorkflow.php:49-50`, by design, **pm to confirm**); the 3 seeded converted leads have a null history comment, so `ConversationLog` would show "Lead converted: —" for them.
- 1C endpoint details: `.claude/integrations/1c-api.md` (now with §6c Offers) is waiting for the user to fill in. Its §8 still says "direction: TODO" for POs/goods receipts/supplier invoices, though POs and supplier invoices are decided CRM → 1C. Goods receipts are built as CRM → 1C (per the stock write path), but this direction isn't in the doc yet. Still TODO: `config/one_c.php` field mappings and the company manager mapping from 1C.
- Storefront follow-ups (not user decisions, 2026-10-25; D2/D3 fixed and D5 decided the same day): (D4) office sample lines in `OfferTemplateEditor.php` preview and `EquipmentFactory` (laravel-fullstack-dev); (D6) `LabelSpec` doesn't recompute width on `columns` change or enforce 1–6, fix with the spec editor (laravel-fullstack-dev).
- Katalog mega menu follow-ups (not user decisions, 2026-10-25; ecommerce-frontend-designer; hover-intent time window fixed 2026-10-29): promo placeholder CTA is 44px; mylabel active bar 2.79:1 (not the only signal); level-2 Hammasi full width only below 640px; the pointer trail is recorded only over the group list, not the panel (note, not a defect). Not checked on a real device or real mouse/trackpad.
- Product images follow-ups (not user decisions, 2026-10-30): `DevAutoLoginTest` 4 errors from parallel DevAutoLogin work (missing `EndpointResolver`); 40px search input on the placeholder `/crm/products` list (`section-index.blade.php`); 16 orphan placeholder files in `products/1..8/` from an old seeder run (developer may delete).
- Storefront catalog: the SaaS calculator isn't built (Phase 2c).
- Shop SEO (pm/user, 2026-10-30): product `seo_title` is Uzbek on ru/en pages.
- Test infra (low, laravel-fullstack-dev, 2026-10-30): parallel test runs share the `Storage::fake('public')` folder, so `ProductImagesTest` is flaky when suites run concurrently.
- Storefront Phase 2a follow-ups (not user decisions, 2026-10-30): filter price inputs 44px at 1024 and breadcrumb "Home" 39px wide on en at 360 (ecommerce-frontend-designer); slugs drop "×" (58×40 → 5840) (content-manager); mega menu counts lag up to 300 s after 1C bulk writes (laravel-fullstack-dev); SaaS JSON-LD `unitText` is "oy" in every language (minor). Not checked on a real device.
- uz wording of the Backorder label ("Buyurtma asosida") is under review (pm/user).
- 1C follow-ups (not user decisions): sync error text is stored in the language of the run; payments from 1C aren't linked to invoices yet.
- **Known gaps to handle when the service layer is built** (not user decisions):
  - sales-manager holds `price-agreements.manage`, so it can activate agreements, but the review says admin activates. Enforce this in the service layer.
  - "Nobody approves their own PO" isn't enforced in code yet.
  - `CompanyUser` primary-company hooks don't fire on bulk `detach()` or company cascade deletes.
  - MariaDB is untested (production is MySQL).
  - Optional seeder cleanup: date columns use `now()->subDays()` instead of `today()`.

## References

- `PROGRESS.md` (repo root) — the running, append-only QA record of what's actually been built and verified; more authoritative than this file for "is X done".
- `.claude/agents/` — the specialist subagent team and house rules for each.
- `.claude/crm/index.html`, `.claude/web/index.html`, `.claude/web/shop.html`, `.claude/web/commercial-offer.html`, `.claude/crm/offers-and-templates.html`, `.claude/crm/orders-and-contracts.html` — approved UI/IA mockups (see Design System & Mockups above).

