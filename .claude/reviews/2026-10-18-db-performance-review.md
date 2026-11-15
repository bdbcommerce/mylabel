# DB performance review — 2026-10-18

Author: database-engineer. **Read-only review.** No project file, migration or local DB was changed. laravel-fullstack-dev was editing migrations, models and offer code at the same time, so every fix below is a recommendation to apply **after** that build lands. The create_* migrations get edited in place, per the pre-production convention.

## Method

- I read the migrations (including the in-progress offers / offer_templates / company_user / users / history edits), the models, `PriceResolver`, `StockAvailability`, `Documents/*`, `HasStaffVisibility`, the policies, `Livewire/Crm/**`, both offer commands, the session config and the two specs under `.claude/reviews/`.
- On OSPanel **MySQL 8.4.4** I created a throwaway database, `perfreview_tmp_20261018`. I ran `migrate` + `db:seed` on it, then bulk-loaded it to roughly 3–10× realistic multi-year volume:
  - 300k offers / 900k offer_items / 900k history rows / 100k orders
  - 5k companies / 20k products (60k product_prices)
  - 2k price agreements × 50 items, 200k stock_reservations, 300k sessions
  - 30 sales managers
- I captured real query logs by driving the Livewire components (`Livewire::actingAs()->test()`, `DB::enableQueryLog()`), then ran EXPLAIN / EXPLAIN ANALYZE and timings, then re-timed with candidate indexes. **The throwaway DB has been dropped.** `mylabel`/`henex` and the local SQLite were never touched.
- Caveats:
  - The synthetic data is uniform, e.g. 15% of offers are `sent` and every one of them is overdue. That is worse than reality for the expiry scan.
  - The buffer pool is 256 MB.
  - **Absolute numbers are indicative.** The before/after ratios are what count. At a realistic ~10–30k offers, every number below shrinks about 10×. Nothing here is an emergency today. Most of it is cheap to do now, while the migrations can still be edited in place.

## Summary table (priority = impact × effort)

| # | Finding | Impact | Effort | When |
|---|---|---|---|---|
| P1 | Offers list: no index serves `archived_at IS NULL … ORDER BY created_at DESC`. It does a full scan + filesort | High | Low (migration only) | after current build |
| P2 | Sales-manager `manager_id OR created_by` count/chips: the planner misplans to row lookups (2.8 s) | High | Low (same indexes) | with P1 |
| P3 | Search: `orWhereHas('company')` is a correlated EXISTS per offer (1.9–2.6 s) | High | Low (1 line) | after build |
| P4 | Sessions never expire (10-year lifetime). Storefront/bot guests will grow the table without bound | High (future) | Low | before storefront goes live |
| P5 | PriceResolver N+1 on `product_prices`, and it's not shared per request (agreement re-queried) | Medium | Low–Med | after build |
| P6 | `public_code` (and ULIDs) use a case-insensitive utf8mb4 collation | Medium (correctness + size) | Low | **now-ish**, before data exists |
| P7 | Polymorphic `*_type` columns are `varchar(255)`, but the morph map is enforced (aliases ≤ 20 chars) | Low–Med | Low | after build |
| P8 | `Setting::lookup()` is uncached (3 queries per offer Show render, more on Form) | Low–Med | Low | after build |
| P9 | `offers:expire` uses `whereDate()` on a `date` column, which is non-sargable. Redundant `status` index | Low | Trivial | after build |
| P10 | integration_logs retention + index for pruning | Medium (future) | Low | with 1C phase |
| P11 | `DocumentSequence::next()` row lock held for the whole create transaction; first-of-year insert race | Low (perf) / Low-prob correctness | Low | after build |
| P12 | Product search: leading-wildcard LIKE (88 ms at 20k products) | Low now | Med | storefront phase |
| P13 | Orders (Piece B) and other documents: copy the P1/P2 index pattern | — | Low | when Orders list is built |

---

## 1. Hot query paths — measured

### Query counts per page (Livewire, real query log)

| Page / action | Queries | DB time (300k offers, current schema) |
|---|---|---|
| Offers Index, admin, no filter | 7 (4 = permission load, cold cache) | **1005 ms** (count 224 + list 775) |
| Offers Index, sales-manager (10k own offers) | 5 | 308 ms |
| Offers Index, admin, search "Samarqand" | 3 | **4574 ms** (count 1946 + list 2627) |
| Offers Index, admin, Archived filter | 3 | 576 ms |
| Offer Show (accepted) | 10 | 5 ms (3 of them are `settings` lookups) |
| Offer Form edit, 3-line draft | 5 | 3 ms |
| Form: select client (with agreement) → search "Toner" → add 1 product | **40** | 111 ms (88 ms of that is the product LIKE) |

There is no N+1 on Index (`company` is eager-loaded) or on Show (`items.product`, `statusHistory.user`, `order` are eager-loaded). The policies and the `@can` calls cost no queries, because Spatie permissions are memoised per request.

### 1.1 Offers list — P1 / P2 (index fix, measured)

Current plans (`App\Livewire\Crm\Offers\Index::offers()`, `app/Livewire/Crm/Offers/Index.php:65-78`):

- Admin, no filter: `Table scan on offers` → `Sort: created_at DESC`. No index starts with `archived_at`, and `->latest()` sorts on `created_at`, which no index covers.
- Status chip: uses `(status, archived_at, updated_at)`, then a filesort on `created_at`.
- Sales manager (`HasStaffVisibility::visibleTo()`, `app/Models/Concerns/HasStaffVisibility.php:34-36`): index-merge `(manager_id,status)` ∪ `created_by_foreign`, then sort-dedupe and filesort.

Candidate index sets, timed on the same data (rows: before → after):

| Query | Before | After (recommended set) |
|---|---|---|
| admin list, page 1 | 760 ms | **<5 ms** (reverse index walk, no sort) |
| admin list, page 500 | 810 ms | 90 ms |
| admin count | 120–224 ms | 110–250 ms (O(n), covering index scan) |
| admin `status=sent` list | 540 ms | **<5 ms** |
| admin `status=sent` count | 450 ms | **40 ms** |
| manager list (OR), page 1 | 180 ms | **10 ms** |
| manager count (OR) | 170 ms → **2.8 s** with a *narrow* list index (planner trap, see below) | **120 ms** |
| manager + `status=accepted` count (OR) | — | 140 ms |
| status chips `GROUP BY status`, admin | 3.0 s (narrow index) | **340 ms** |
| status chips, manager | — | 60 ms |
| `offers:prune-drafts` scan | uses `status` index, scans all drafts | 20 ms |

**The planner trap.** With a narrow `(archived_at, deleted_at, created_at)` index, MySQL used it for the OR-filtered `count(*)` and did 290k row lookups to evaluate `manager_id OR created_by`, which took 2.8 s. Histograms didn't change the plan. Two other approaches were tested and rejected:
- `IN (SELECT … UNION SELECT …)`: **8.2 s**, a dependent subquery. Do not use it.
- Summing a split count: 10 ms, but it needs custom pagination.

Adding `status, manager_id, created_by` as trailing columns makes the index **covering** for every list-page predicate. The OR is then evaluated inside the index whichever plan MySQL picks, so `HasStaffVisibility` can keep its simple OR. No query rewrite is needed.

**Recommended `offers` indexes** in `database/migrations/2026_10_15_172425_create_offers_table.php`:

```php
// line 17: drop ->index() on status (it's a left prefix of offers_status_list_index)
$table->string('status', 32);

// replace lines 53 and 55 ((manager_id,status) and (status,archived_at,updated_at)) with:
// List page, all-visible roles: WHERE archived_at IS NULL AND deleted_at IS NULL ORDER BY created_at DESC.
// Trailing status/manager_id/created_by make counts, chips and the sales-manager OR index-only.
$table->index(['archived_at', 'deleted_at', 'created_at', 'status', 'manager_id', 'created_by'], 'offers_list_index');
// Status chip / filter list + count; prefix also serves offers:expire and offers:prune-drafts.
$table->index(['status', 'archived_at', 'deleted_at', 'created_at', 'manager_id', 'created_by'], 'offers_status_list_index');
// Sales-manager scope (both OR branches get a usable index; also the FK indexes for manager_id / created_by).
$table->index(['manager_id', 'archived_at', 'deleted_at', 'created_at'], 'offers_manager_list_index');
$table->index(['created_by', 'archived_at', 'deleted_at', 'created_at'], 'offers_creator_list_index');
// keep: $table->index(['company_id', 'status']);  (FK + future company page)
```

Notes:
- `deleted_at` is in the indexes because SoftDeletes adds `deleted_at IS NULL` to every query. Without it, every count needs a row lookup.
- Index sizes at 300k rows: 16–21 MB each. Write cost is acceptable for a table written at human speed.
- The two FK indexes MySQL would otherwise auto-create for `manager_id`/`created_by` are absorbed by the composite indexes, so there is no duplication.
- Status chip counts don't exist in the UI yet. When they're added, use **one** `GROUP BY status` query on the same scoped builder (`->toBase()->selectRaw('status, count(*) c')->groupBy('status')`), not one count per chip.
- Deep pages (page 100+) stay at ~1 s for a 10k-offer manager, because `select *` + OFFSET does row lookups. That's acceptable. If it ever matters, use a deferred join (select ids, then `whereIn`) or `cursorPaginate`.

### 1.2 Search — P3

`Index.php:70` `->orWhereHas('company', …)` produces a correlated `EXISTS` evaluated per offer row, so the leading-wildcard LIKE on companies runs about 150k times.

Fix (one line, same semantics):

```php
->orWhereIn('company_id', Company::query()->search($search)->select('id'))
```

Measured: list 2627 ms → **10 ms** (with the P1 index), count 1946 ms → 520 ms. The companies LIKE scan runs once, which is cheap at 5k companies.

Optional: when the term matches `^[A-Za-z]{2,4}-?\d` (a document number), use a prefix match `number LIKE 'OFR-2026-00012%'`, which uses `offers_number_unique`, instead of `%…%`. For digits-only terms, match `tax_id LIKE 'term%'` as a prefix.

Full-text indexes were considered and not recommended now. SQLite dev/tests can't run `whereFullText`, and volumes don't need it.

### 1.3 Document Show page

The Show page issues 10 queries, all of them indexed lookups.
- `document_status_history` uses `(documentable_type, documentable_id, created_at)`. With ~3 rows per document, the trailing `id` in `ORDER BY created_at, id` costs nothing.
- `orders.offer_id` is unique.

The one waste is the 3 × `settings` lookups per render (P8).

### 1.4 PriceResolver / Form — P5

Measured on Form (select client → search → add 1 product): **40 queries**, of which:
- **4 × the same `price_agreements` + `price_agreement_items` pair**. `app(PriceResolver::class)` builds a new instance each time (`Form.php:151`, `Form.php:425`; it isn't bound in `AppServiceProvider`), so its per-instance agreement cache never hits across calls.
- **1 `product_prices` query per product**: `PriceResolver.php:49` `$product->prices()->where(...)->value('price')`. That's 8 per search keystroke. In `SalesLineBuilder::build()` it's 1 per line *inside the save transaction*, which holds the offer row lock and, on create, the sequence lock (P11).
- `repriceLine()` (`Form.php:418`) runs `Product::withTrashed()->find()` per line, so `repriceLines()` after a client change costs about 3 queries × lines (around 90 for a 30-line offer).

Fixes:
1. `AppServiceProvider::register()`: `$this->app->scoped(PriceResolver::class);`. Scoped is safe per request/job and Octane-safe. This alone removes the duplicate agreement loads.
2. Add a batch method, e.g. `PriceResolver::resolveMany(Company $company, Collection $products, array $qtyByProductId): array`. It does one `ProductPrice::whereIn('product_id', $ids)->where('price_type_id', $typeId)->pluck('price', 'product_id')` and key-indexes `$agreement->items` once (`groupBy('product_id')`) rather than a linear `->where()` per call. Use it in `Form::productResults()`, `Form::repriceLines()` and `SalesLineBuilder::build()`.
3. `PriceResolver.php:80-81`: `valid_from`/`valid_to` are `date` columns, so use `where('valid_from', '<=', $date)` instead of `whereDate`. It's harmless today (the `(company_id, status)` index narrows to 1–2 rows), but it's the same non-sargable pattern as P9.

The indexes for pricing are already right: `product_prices` unique `(product_id, price_type_id)`, `price_agreements (company_id, status)`, `price_agreement_items (price_agreement_id, product_id)`.

### 1.5 StockAvailability

`stock_balances` unique `(product_id, warehouse_id)` and `stock_reservations (product_id, warehouse_id, status)` give index range scans (EXPLAIN confirmed), about 2.5 ms for 8 products with 200k reservations.

Optional: add `qty` as a 4th column to make the SUM index-only. That's only worth doing once reservations reach the millions.

`defaultWarehouseId()` does a `Setting::lookup` on every call (P8).

### 1.6 Nightly jobs — P9

- `ExpireOffers.php:26` `whereDate('valid_until', '<', today())` compiles to `DATE(valid_until) < ?`, which can't range-scan. Use `where('valid_until', '<', today()->toDateString())`. With the P1 indexes the `status='sent'` prefix does the work. Real `sent ∧ overdue` sets are tiny, so no separate `(status, valid_until)` index is needed. I tested one, and it confused the planner for the chip counts, so I don't recommend it.
- `PruneDraftOffers` scans through `offers_status_list_index (status, archived_at, …)` in 20 ms. Dropping `(status, archived_at, updated_at)` is safe, because `updated_at` is only a post-filter on a small draft set.
- Both jobs process row by row in their own transactions with `lazyById`, which is fine.

### 1.7 Document numbering — P11

`OfferWorkflow::create()` calls `DocumentSequence::next()` **first**, inside the outer transaction. The `lockForUpdate` on the sequence row is then held until the whole create commits: price resolution, line inserts, history. That serialises every offer create across all users, at roughly 50–150 ms per create with N+1 pricing.

Fixes:
- Build the lines first, then take the number as the last step before `Offer::create`. Alternatively, insert with a placeholder and set the number last. Either keeps the "consumed only on commit" property.
- **First-of-year race:** `lockForUpdate()->firstOrCreate()` on a row that doesn't exist yet takes only a gap lock. Two concurrent first creates of the year can deadlock, or one can hit the unique `(document_type, period)` violation. To remove it, pre-create next year's rows (a seeder step plus a yearly scheduled `insertOrIgnore` in December), or catch `UniqueConstraintViolationException` and retry once.

---

## 2. Index coverage — other tables

- **Duplicate FK indexes on MySQL:** I checked every table on the migrated MySQL schema. None were found. MySQL reuses a composite whose left column is the FK, e.g. `(manager_id, status)` and `(price_agreement_id, product_id)`. The only redundant index is `offers.status` (prefix of a composite), covered in P1. The same `status ->index()` + `(manager_id, status)` pattern on the other document tables isn't redundant, because no composite starts with `status`.
- **Missing, for the coming list pages (P13):** each document list gets the same treatment when its screen is built:
  - `orders` (Piece B, `create_orders_table.php`): `['deleted_at','created_at','status','manager_id','created_by']`, `['status','deleted_at','created_at','manager_id','created_by']`, `['manager_id','deleted_at','created_at']`, `['created_by','deleted_at','created_at']`.
  - Keep `(company_id, status)`. Change it to `(company_id, deleted_at, created_at)` if the company page lists a client's order history by date.
  - `deliveries`: `(assigned_user_id, status)` already serves "my deliveries".
- `document_status_history`: the index is right, and it's append-only. No change apart from P7.
- `sessions` (P4): replace `user_id ->index()` with `$table->index(['user_id', 'last_activity'])`. It serves `Users\Show::sessions()` (`where user_id order by last_activity desc`) and a guest prune (`whereNull('user_id')->where('last_activity','<',…)`).

## 3. Column types / sizes

- **ULIDs**: `char(26)` utf8mb4_unicode_ci in MySQL. InnoDB appends the PK to every secondary index, so a ULID PK makes all of them bigger (the offers PK is 43 MB and each secondary index 11–21 MB at 300k rows), and comparisons go through a Unicode collation.
  - Optional (P6b): `->charset('ascii')->collation('ascii_bin')` on every `ulid()`/`foreignUlid()`/`ulidMorphs` column and the string(36) morph-id columns. It's only worth doing **before** production data exists. The FK column definitions must match exactly, so do all of them or none. SQLite ignores charset/collation, so tests are unaffected.
  - Laravel lowercases generated ULIDs. With `_bin`, a hand-typed uppercase ULID in a URL would no longer match, which is fine because URLs come from `route()`.
- **`offers.public_code` (P6, recommended)**: it's a 16-char base62 code (`Str::random`) in a **case-insensitive** collation.
  - The unique index treats `aB…` and `Ab…` as equal. `newCode()`'s uniqueness loop (`OfferPublicLink.php:61-63`) and the route lookup both compare case-insensitively.
  - The effective search space for a guess drops from 62¹⁶ (~95 bits) to 36¹⁶ (~83 bits). That's still unguessable, and `OfferWorkflow.php:209` re-checks with `hash_equals`. But the DB should agree with the app.
  - Fix in `create_offers_table.php:31`: `$table->string('public_code', 16)->charset('ascii')->collation('ascii_bin')->nullable()->unique();`. This also shrinks the index key from 64 to 16 bytes.
- **Decimals**: `decimal(15,2)` money and `decimal(12,3)` qty fit UZS and B2B quantities. `decimal(18,6)` FX rates are fine.
- **Polymorphic types (P7)**: `Relation::enforceMorphMap` is on (`AppServiceProvider.php:38`). Stored values are aliases such as `offer`, `order_item` and `client_invoice` (longest about 20 chars), yet the columns are `string(255)`. Use `string(32)` for:
  - `document_status_history.documentable_type`
  - `attachments.attachable_type`
  - `tasks.taskable_type`
  - `stock_reservations.reservable_type`
  - `integration_logs.entity_type`
  - `payment_allocations` (`ulidMorphs` makes 255; declare `string('allocatable_type', 32)` + `ulid('allocatable_id')` + index by hand)

  This shrinks the composite morph indexes (the history index was 113 MB for 900k rows).
- **JSON**: `integration_logs.request/response`, `supplier_invoices.ocr_payload`, `document_status_history.meta`, `offer_templates.texts/columns`. None are queried by path, so none need indexes or generated columns. Don't filter on `meta` in SQL. If that's ever needed, promote the field to a column.
- `select *` on lists pulls `notes` (text). Product search (`Form.php:143`) `select *` pulls `description` (longText) and `structured_data` (JSON) for 8 rows, so select only the columns the picker renders. This is minor.

## 4. Eager loading / N+1 in Livewire

- Index and Show have no N+1 (see §1).
- The Form N+1 is pricing, covered in P5.
- Form's `#[Computed] offer()` / `company()` / `contacts()` re-query once per Livewire round-trip, which is expected. `rules()` (`Form.php:357`) adds one `offer_items` id query per validation. That's fine.
- Show's `render()` reloads `statusHistory` on every round-trip (`load`, not `loadMissing`). That's intentional, so state stays fresh after actions. It costs 1 cheap query.
- Optional guard: `Model::preventLazyLoading(! app()->isProduction())` in `AppServiceProvider::boot()` would turn any future N+1 into a test failure. Check the test suite stays green before enabling it.

## 5. Columns being added now — index recommendations

What I found in the working tree, and what to do:

| Column | Recommendation |
|---|---|
| `offers.price_type_id` (FK, `create_offers_table.php:25`) and `orders.price_type_id` | The FK auto-index is enough. Nothing filters lists by it. |
| `offers.public_code` string(16) unique + `is_public` bool | The unique index serves the lookup. **Add `ascii_bin`** (P6). No index on `is_public`: it's checked after the unique lookup. |
| `offers.language` string(5) | No index. |
| `offers.offer_template_id` FK nullOnDelete | The FK auto-index is enough. It's also needed for the ON DELETE scan. |
| `offer_templates` | A handful of rows. No extra indexes (the picker's `is_active` / `sort_order` filter on a tiny table). |
| `companies.default_contact_user_id` FK nullOnDelete (`create_companies_table.php:32`) | The FK auto-index is enough. It's needed so deleting a user doesn't scan companies. |
| `company_user.contact_role` string(16) | No index. All access goes through `(company_id, user_id)` unique / `company_id`. |
| `users.work_phone` string(20), not unique | No index **unless** it becomes a search/login key. If Users search adds it, `->index()`. |
| `document_status_history.meta` JSON | No index (§3). |

## 6. Growth, retention, caching

- **Sessions (P4).** `SESSION_LIFETIME=5256000` means the database-driver GC lottery (2/100) only deletes rows older than about 10 years, so in practice **nothing is ever deleted**. Today only staff create sessions, which is fine. Once the storefront and Mini App are live, every guest and crawler visit inserts a row, and every request rewrites its payload. Measured: 300k rows = 153 MB data + 31 MB index with a 400-byte payload. A modest 5k guest sessions a day comes to about 1.8M rows / ~1 GB a year.
  - Fix: a scheduled prune of **guest** sessions only: `DB::table('sessions')->whereNull('user_id')->where('last_activity', '<', now()->subDays(30)->timestamp)->delete()`, daily, chunked. Add the `(user_id, last_activity)` index from §2.
  - Also consider a different session store (redis/file) or a shorter lifetime for the storefront. That is a config/infra decision for pm/user, not schema, so I'm flagging it rather than recommending a dependency.
- **document_status_history**: it's an audit trail, so no retention. About 3–5 rows per document, roughly 1 row ≈ 200–300 bytes + index. It's fine for many years.
- **integration_logs (P10)**: request/response JSON bodies are the biggest future growth. As the supply-chain review §2 already says, "prune bodies after N days". Recommendations:
  - Use the `MassPrunable` trait: delete `success` rows after 90 days, keep `failed` ones longer.
  - Optionally null out the bodies after 30 days.
  - For the pruner and the retry picker, replace `status ->index()` with `$table->index(['status', 'created_at'])`.
  - Narrow `idempotency_key` to `string(100)`; a 255 utf8mb4 unique key is 1 KB.
- **sync_cursors**: unique `(system, entity)` is correct. Its write pattern (one row per entity) has no growth concern. The idempotent-upsert keys exist: `products.sku`/`external_1c_id` unique, `stock_balances (product_id, warehouse_id)` unique, `product_prices (product_id, price_type_id)` unique.
- **jobs / failed_jobs** (database queue): add `queue:prune-failed --hours=720` / `queue:prune-batches` to the schedule when the queue goes live.
- **Caching (P8)**:
  - `Setting::lookup()` (`Setting.php:393-396`) queries every time: 3 per offer Show render, 1 per `StockAvailability` call, and more on Form. Use `Cache::rememberForever("setting.{$key}")` and forget it in a `saved`/`deleted` model hook. Or load all settings once per request with `once()`.
  - The Spatie permission cache uses the default store, which is the **database** cache (`CACHE_STORE=database`). That's one `cache` row read + unserialize per request, which is acceptable. A file/redis store would be faster, but that's infra, so I'm only flagging it.
  - PriceResolver per-request scoping (P5).
- **Pagination counts**: every list round-trip runs `count(*)`. With the P1 covering indexes that's ~100–250 ms at 300k rows (about 10–25 ms at realistic volume). It isn't worth `simplePaginate` while the UI shows "x–y of N".

## 7. Apply-after-build checklist (for laravel-fullstack-dev, in this order)

1. `create_offers_table.php`:
   - P1 index set: drop `status->index()`, `(manager_id,status)` and `(status,archived_at,updated_at)`, then add the 4 composites.
   - `public_code` as `ascii_bin` (P6).
2. `Offers/Index.php:70`: `orWhereHas` → `orWhereIn('company_id', Company::query()->search($search)->select('id'))` (P3).
3. `ExpireOffers.php:26` and `PriceResolver.php:80-81`: `whereDate` → `where` on the date columns (P9).
4. `AppServiceProvider`: `scoped(PriceResolver::class)`. Then add `resolveMany()` and use it in `Form::productResults`, `Form::repriceLines` and `SalesLineBuilder::build` (P5).
5. `Setting::lookup()` cache with invalidation on save (P8).
6. `OfferWorkflow::create()`: take the number after the lines are built. Pre-create next year's `document_sequences` rows, or retry on a unique violation (P11).
7. Morph `*_type` columns → `string(32)` (P7). `create_users_table.php`: `sessions (user_id, last_activity)` index. `integration_logs (status, created_at)` + `idempotency_key` string(100) (P10).
8. Optional, before production data: `ascii_bin` on all ULID columns (P6b), done together on every table or not at all.
9. Later:
   - The guest-session prune when the storefront ships (P4).
   - The orders/other document list indexes when those screens are built (P13).
   - integration_logs `MassPrunable` with the 1C phase.
   - Product search strategy with the storefront (P12).

Then `migrate:fresh --seed` locally and run the full suite. Every change above is portable to SQLite: index definitions, `where` vs `whereDate`, and charset/collation (which SQLite ignores).
