# Parked: Partner price API (2026-10-29)

Built, then parked by the user's decision (2026-10-29): the Partner price API moves to the last phase of the
project. Nothing here is loaded by the app. Files keep their original relative paths; copy them back to restore.
Product images (`product_images`, `ProductImage`, `App\Services\Products\ProductImages`, the CRM photos pages) were
kept in the app and are what the generator's `images` field uses.

The tests were written against the decisions of 2026-10-29 (see the user's spec: one hashed token per company,
admin + own-manager sales-manager, single products, daily 06:00 rebuild, `generated_at` + `Last-Modified` +
`X-Generated-At`). They had not been run when the work was parked.

## Files

| File | What it is |
| --- | --- |
| `database/migrations/2026_10_29_200259_create_partner_feeds_table.php` | One row per partner company: token (sha256, hint, created/revoked/last used), stored JSON payload, etag, generated_at, product_count, skipped_product_ids. Re-date the file when restoring so it runs after the tables it references. |
| `database/migrations/2026_10_29_200300_create_partner_feed_products_table.php` | Products picked for a partner (unique per feed + product). |
| `app/Models/PartnerFeed.php`, `app/Models/PartnerFeedProduct.php` | Models; `PartnerFeed::issueToken()/revokeToken()/findByToken()`. |
| `database/factories/PartnerFeedFactory.php`, `database/factories/PartnerFeedProductFactory.php` | Factories. |
| `database/seeders/PartnerFeedSeeder.php` | Local demo data: two partners, one with a token printed to the console. |
| `app/Services/PartnerApi/PartnerFeedGenerator.php` | Builds and stores the JSON (PriceResolver::resolveMany, StockAvailability flag, uz/ru/en spec labels incl. typed label/ribbon/printer specs, image URLs main first; skips inactive and unpriced products). |
| `app/Jobs/BuildPartnerFeed.php` | Queued, unique per feed. |
| `app/Console/Commands/RebuildPartnerFeeds.php` | `partner-feeds:rebuild`: one job per partner. |
| `app/Http/Middleware/AuthenticatePartnerToken.php` | Bearer token check: 401 unknown/revoked (same body), 403 company not an active approved client. |
| `app/Http/Controllers/Api/PartnerProductsController.php` | Serves the stored file; ETag, Last-Modified, X-Generated-At; 404 when not generated; records last used. |
| `app/Policies/CompanyPolicy.php` | `managePartnerApi`: `partner-api.manage` + (admin, or `companies.manager_id` = user); else 403. |
| `app/Livewire/Crm/Clients/PartnerApi.php`, `resources/views/livewire/crm/clients/partner-api.blade.php` | CRM page `/crm/clients/{company}/partner-api`: token create/regenerate/revoke (confirm modals, shown once, crmCopyText), endpoint URL copy, product picker (name/SKU/barcode), Save (generates), Rebuild now. |
| `client-card-snippet.blade.php` | The "Partner API" summary card for `resources/views/livewire/crm/clients/show.blade.php` (insert before `@php($registration = $this->registration)`). |
| `lang/{en,ru,uz}/partner_api.php` | Translations. |
| `tests/Feature/PartnerApi/PartnerApiEndpointTest.php`, `tests/Feature/PartnerApi/PartnerFeedGeneratorTest.php` | Endpoint and generator tests. Still to write when restoring: CRM page/policy tests and the schedule registration test. |

## Wiring to re-add

1. **API route** (`routes/api.php`):
   ```php
   Route::prefix('v1/partner')->name('partner-api.')->middleware([AuthenticatePartnerToken::class, 'throttle:partner-api'])->group(function () {
       Route::get('products', PartnerProductsController::class)->name('products');
   });
   ```
2. **Middleware priority** (`bootstrap/app.php`, so the limit keys on the partner):
   `$middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: AuthenticatePartnerToken::class);`
3. **Rate limiter** (`AppServiceProvider::configureTelegramRateLimits()` or its own method):
   `RateLimiter::for('partner-api', fn (Request $request) => Limit::perMinute(1)->by('partner-feed:'.($request->attributes->get('partner_feed')?->id ?? 'ip:'.$request->ip())));`
4. **Schedule** (`routes/console.php`):
   `Schedule::command('partner-feeds:rebuild')->dailyAt('06:00')->timezone('Asia/Tashkent')->withoutOverlapping();`
5. **CRM route** (`routes/web.php`, inside the `crm.access` group, import `App\Livewire\Crm\Clients\PartnerApi as ClientPartnerApi`):
   ```php
   Route::livewire('clients/{company}/partner-api', ClientPartnerApi::class)
       ->middleware('can:partner-api.manage')
       ->name('clients.partner-api');
   ```
6. **Permission** (`RolePermissionSeeder`): `'partner-api' => ['manage']` in PERMISSIONS and `'partner-api.manage'` for sales-manager. Counts become 56 total, admin 56, sales-manager 29 (`RolesAndPermissionsTest::test_permission_counts_per_role`).
7. **Visibility config** (`config/crm.php` `document_visibility`): `'partner_api' => ['admin'],`.
8. **Morph aliases** (`AppServiceProvider`): `'partner_feed' => Models\PartnerFeed::class, 'partner_feed_product' => Models\PartnerFeedProduct::class,` (SchemaIntegrityTest requires one per model).
9. **Company relation** (`App\Models\Company`): `public function partnerFeed(): HasOne { return $this->hasOne(PartnerFeed::class); }`.
10. **Client card** (`App\Livewire\Crm\Clients\Show::render()`), then include `client-card-snippet.blade.php`:
    ```php
    'partnerFeed' => ($canManagePartnerApi = auth()->user()->can('managePartnerApi', $this->company)) ? $this->company->partnerFeed()->withCount('feedProducts')->first() : null,
    'canManagePartnerApi' => $canManagePartnerApi,
    ```
11. **Seeder**: `$this->call(PartnerFeedSeeder::class);` in `DatabaseSeeder` (local, after SampleDataSeeder).
12. **Product photos link**: the partner product list linked each product to `crm.products.images` when the user has `products.manage` (already in the view).
13. **Drawn images (S11b, user 2026-11-14, Q12)**: since S11b, `product_images` also holds auto-drawn rows (`source = auto`,
    `view` front | side | roll, SVG in `path`, PNG in `raster_path`). When restoring, `PartnerFeedGenerator`'s `images`
    list must: keep uploads first, then the drawn ones (front, side, roll; `$product->images` already orders them so),
    use the **PNG** for drawn images (`ProductImage::rasterUrl()`, never the SVG), and mark each drawn entry
    `drawn: true` with its `view` (uploads `drawn: false`, no `view`). Add a generator test for both kinds.

## Decisions taken while building (to confirm with the user when restoring)

- A blocked, unapproved, non-client or deleted company's token gets **403** (`Partner access is suspended`), not 401.
- Prices are resolved at **qty 1**, so agreement lines with `min_qty` > 1 don't apply.
- "No resolvable price" = resolved price ≤ 0 (the resolver always falls back to the 1C base price).
- Save and "Rebuild now" generate **synchronously** in the request; only the daily run is queued.
- Top level also carries `api_version` ("v1"), `company` as `{name, tax_id}` and `product_count`; products carry `unit` (code) plus `unit_name` {uz, ru, en}.
- Token format `mlp_` + 48 random characters; the last 4 are kept as a hint.
- Unknown-token requests are not rate limited (401 before the limiter); tokens are 48 random characters.
