<?php

namespace Tests\Feature;

use App\Enums\PageStatus;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OfferTemplate;
use App\Models\Page;
use App\Models\PageTranslation;
use App\Models\Post;
use App\Models\Setting;
use App\Models\User;
use App\Services\Settings\CompanyDetails;
use App\Services\Website\RichText;
use Database\Seeders\AdminSeeder;
use Database\Seeders\BaseDataSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\WebsitePageSeeder;
use Faker\Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * User 2026-12-05: outside local / testing the seeders write base data only (roles, the admin, shop pages, categories
 * with their spec attributes, brands, the number settings, one standard offer template, the website slides and posts),
 * without Faker and without SEED_PASSWORD. Local / testing keep the full demo (SampleDataSeederTest).
 */
class ProductionSeedTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_PASSWORD = 'Admin-Secret-2026-abc';

    /**
     * Every table the demo fills and production must leave empty.
     */
    private const EMPTY_TABLES = [
        'products', 'product_prices', 'price_types', 'warehouses', 'stock_balances', 'stock_reservations', 'product_images',
        'product_attribute_values', 'label_printer_specs', 'label_specs', 'ribbon_specs', 'receipt_roll_specs', 'product_compatibility',
        'companies', 'company_user', 'company_addresses', 'company_bank_accounts', 'company_registrations',
        'offers', 'orders', 'deliveries', 'price_agreements', 'sales_contracts', 'client_invoices', 'payments', 'refunds',
        'purchase_orders', 'goods_receipts', 'goods_receipt_expenses', 'supplier_invoices', 'supplier_product_aliases',
        'service_tickets', 'equipment', 'investment_agreements', 'investment_payouts', 'investment_settlements', 'e_documents',
        'leads', 'tasks', 'tenders', 'telegram_conversations', 'telegram_messages', 'telegram_accounts',
        'kpi_sources', 'kpi_entries', 'kpi_months', 'kpi_plans', 'integration_logs', 'document_status_history', 'attachments',
    ];

    private function production(): void
    {
        $this->app['env'] = 'production';
        config(['seeding' => [
            'password' => '',
            'min_length' => 12,
            'admin' => ['name' => 'Bosh Admin', 'email' => 'boss@mylabel.uz', 'password' => self::ADMIN_PASSWORD],
        ]]);
    }

    /**
     * Run a seeder directly (db:seed would ask for confirmation in production).
     */
    private function runSeeder(string $class): void
    {
        $this->app->make($class)->setContainer($this->app)->__invoke();
    }

    /**
     * Make every Faker use fail, as on a `composer install --no-dev` server.
     */
    private function withoutFaker(): void
    {
        $refuse = fn () => throw new RuntimeException('Faker is not installed on this server.');
        $this->app->bind(Generator::class, $refuse);
        $this->app->bind(Generator::class.':'.config('app.faker_locale'), $refuse);
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach ([...self::EMPTY_TABLES, 'users', 'categories', 'brands', 'product_attributes', 'category_product_attribute', 'settings', 'offer_templates', 'pages', 'page_translations', 'banners', 'posts', 'post_translations', 'roles', 'permissions'] as $table) {
            $counts[$table] = $this->app['db']->table($table)->count();
        }

        return $counts;
    }

    public function test_production_seeds_base_data_only_without_faker_or_seed_password(): void
    {
        Storage::fake('public');
        $this->production();
        $this->withoutFaker();

        $this->runSeeder(DatabaseSeeder::class);

        foreach (self::EMPTY_TABLES as $table) {
            $this->assertSame(0, $this->app['db']->table($table)->count(), "{$table} must stay empty in production.");
        }

        $admin = User::query()->sole();
        $this->assertSame('boss@mylabel.uz', $admin->email);
        $this->assertTrue($admin->hasRole('admin'));
        $this->assertTrue(Hash::check(self::ADMIN_PASSWORD, $admin->password));
        $this->assertSame(68, $this->app['db']->table('permissions')->count());

        $this->assertSame(59, Category::query()->count());
        $this->assertSame(16, Category::query()->whereNull('parent_id')->count());
        $this->assertSame('Чековые принтеры', Category::query()->where('slug', 'receipt')->sole()->displayName('ru'));
        $this->assertTrue(Category::query()->where('slug', 'thermal-labels')->sole()->drawsImages());
        $this->assertSame(count(BaseDataSeeder::ATTRIBUTES), $this->app['db']->table('product_attributes')->count());
        $this->assertSame(collect(BaseDataSeeder::CATEGORY_ATTRIBUTES)->flatten()->count(), $this->app['db']->table('category_product_attribute')->count());
        $this->assertSame(30, Brand::query()->count());

        $this->assertEqualsCanonicalizing([...array_keys(BaseDataSeeder::SETTINGS), CompanyDetails::SETTING_KEY], Setting::query()->pluck('key')->all());
        $this->assertSame(50_000_000, Setting::lookup('purchase_orders.approval_threshold_uzs'));
        $this->assertNull(Setting::lookup('stock.default_warehouse_id'));
        $this->assertNull(Setting::lookup('kpi.start_month'));
        // User 2026-12-06: our real legal entity in every environment; no director.
        $details = CompanyDetails::current();
        foreach (BaseDataSeeder::COMPANY_DETAILS as $field => $value) {
            $this->assertSame($value, $details->get($field), $field);
        }
        $this->assertSame('"BDB COMMERCE AND SERVICE" MChJ', $details->get('legal_name'));
        $this->assertNull($details->get('director_name'));

        $template = OfferTemplate::query()->sole();
        $this->assertSame('Standart tijorat taklifi', $template->name);
        $this->assertTrue($template->is_default);
        $this->assertTrue($template->is_active);
        $this->assertNull($template->signatory_name);
        $this->assertSame(['uz', 'ru', 'en'], $template->completeLanguages());

        $this->assertPagesSeeded();
        $this->assertSame(6, Banner::query()->count());
        $this->assertSame(9, Post::query()->count());
        Storage::disk('public')->assertExists(Banner::query()->orderBy('id')->first()->desktop_image);
    }

    /**
     * The six fixed pages (user 2026-12-06): complete in uz / ru / en with SEO fields within their limits; About,
     * Delivery, Contacts and Career published, Warranty and Privacy hidden.
     */
    private function assertPagesSeeded(): void
    {
        $this->assertSame(Page::KEYS, Page::query()->orderBy('id')->pluck('key')->all());
        $this->assertSame(18, PageTranslation::query()->where('is_complete', true)->count());

        foreach (Page::query()->with('translations')->get() as $page) {
            $this->assertSame(WebsitePageSeeder::STATUSES[$page->key], $page->status, $page->key);
            $this->assertEqualsCanonicalizing(['uz', 'ru', 'en'], $page->translations->pluck('locale')->all());

            foreach ($page->translations as $translation) {
                $this->assertTrue($translation->is_complete);
                $this->assertNotEmpty($translation->seo_title);
                // QA 2026-12-07: the layout appends " — MyLabel"; the whole <title> stays within 60 characters.
                $this->assertStringNotContainsStringIgnoringCase('mylabel', $translation->seo_title, 'the brand comes from the layout');
                $this->assertLessThanOrEqual(60, mb_strlen($translation->seo_title.' — MyLabel'), "{$page->key} {$translation->locale}");
                $this->assertNotEmpty($translation->seo_description);
                $this->assertLessThanOrEqual(160, mb_strlen($translation->seo_description), "{$page->key} {$translation->locale}");
                $this->assertSame(app(RichText::class)->sanitize($translation->body), $translation->body, 'the body is what a CRM save keeps');
            }
        }
    }

    public function test_a_rerun_keeps_edited_page_texts_statuses_and_company_details_and_fills_only_gaps(): void
    {
        Storage::fake('public');
        $this->production();
        $this->runSeeder(DatabaseSeeder::class);

        $about = Page::query()->where('key', 'about')->sole();
        $about->update(['status' => PageStatus::Hidden]);
        $about->translations()->where('locale', 'ru')->sole()->update(['title' => 'О нас (изменено)', 'seo_title' => null]);
        Page::query()->where('key', 'privacy')->sole()->update(['status' => PageStatus::Published]);
        Page::query()->where('key', 'career')->sole()->translations()->where('locale', 'en')->delete();
        $details = CompanyDetails::current()->values;
        CompanyDetails::save([...$details, 'phone' => '998901112233', 'email' => null]);

        $this->runSeeder(DatabaseSeeder::class);

        $about->refresh();
        $ru = $about->translations()->where('locale', 'ru')->sole();
        $this->assertSame(PageStatus::Hidden, $about->status, 'a status is set only when the page is created');
        $this->assertSame('О нас (изменено)', $ru->title);
        $this->assertSame(WebsitePageSeeder::texts()['about']['ru'][1], $ru->seo_title, 'an emptied field is filled again');
        $this->assertSame(PageStatus::Published, Page::query()->where('key', 'privacy')->sole()->status);
        $this->assertTrue(Page::query()->where('key', 'career')->sole()->translations()->where('locale', 'en')->sole()->is_complete, 'a missing language is added');
        $this->assertSame('998901112233', CompanyDetails::current()->get('phone'), 'an edited value is kept');
        $this->assertSame('info@mylabel.uz', CompanyDetails::current()->get('email'), 'an emptied value is filled again');
    }

    public function test_a_second_production_run_adds_nothing_and_keeps_edited_values(): void
    {
        Storage::fake('public');
        $this->production();
        $this->runSeeder(DatabaseSeeder::class);

        Setting::query()->where('key', 'offers.default_validity_days')->sole()->update(['value' => 21]);
        Category::query()->where('slug', 'scanners')->sole()->update(['name' => 'Skanerlar']);
        OfferTemplate::query()->sole()->update(['signatory_name' => 'Aziz Karimov', 'name' => 'Asosiy shablon']);
        $before = $this->counts();

        $this->runSeeder(DatabaseSeeder::class);

        $this->assertSame($before, $this->counts());
        $this->assertSame(21, Setting::query()->where('key', 'offers.default_validity_days')->sole()->value);
        $this->assertSame('Skanerlar', Category::query()->where('slug', 'scanners')->sole()->name);
        $this->assertSame('Aziz Karimov', OfferTemplate::query()->sole()->signatory_name, 'A renamed template is not seeded again.');

        OfferTemplate::query()->sole()->delete();
        $this->runSeeder(DatabaseSeeder::class);
        $this->assertSame(0, OfferTemplate::query()->count(), 'A deleted template counts as existing: nothing is re-created.');
        $this->assertSame(1, OfferTemplate::withTrashed()->count());
    }

    /**
     * QA: every internal link of a seeded slide opens (200) in uz / ru / en.
     */
    public function test_every_seeded_slide_link_opens_after_a_production_seed(): void
    {
        Storage::fake('public');
        $this->production();
        $this->runSeeder(DatabaseSeeder::class);
        $this->app['env'] = 'testing';

        $this->assertSlideLinksOpen();
    }

    public function test_every_seeded_slide_link_opens_after_a_local_seed(): void
    {
        Storage::fake('public');
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, $this->app['db']->table('products')->count(), 'The local seed is the full demo.');
        $this->assertSlideLinksOpen();
    }

    private function assertSlideLinksOpen(): void
    {
        $links = Banner::query()->whereNotNull('link')->pluck('link')->filter(fn (string $link): bool => str_starts_with($link, '/'));
        $this->assertNotEmpty($links);

        foreach ($links as $link) {
            foreach (['', '/ru', '/en'] as $prefix) {
                $this->get($prefix.$link)->assertOk();
            }
        }
    }

    public function test_production_needs_only_the_admin_values(): void
    {
        $this->production();
        config(['seeding.admin.password' => 'password']);

        try {
            $this->runSeeder(DatabaseSeeder::class);
            $this->fail('A weak admin password must be refused.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('SEED_ADMIN_PASSWORD', $exception->getMessage());
            $this->assertStringNotContainsString('SEED_PASSWORD ', $exception->getMessage(), 'SEED_PASSWORD is no longer required.');
        }

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, Category::query()->count());
    }

    public function test_without_gd_the_website_pictures_are_a_placeholder_file_and_the_seed_finishes(): void
    {
        Storage::fake('public');
        $this->production();
        $this->app->instance('seeding.without_gd', true);

        $this->runSeeder(DatabaseSeeder::class);

        $this->assertSame(6, Banner::query()->count());
        $path = Banner::query()->orderBy('id')->first()->desktop_image;
        Storage::disk('public')->assertExists($path);
        $this->assertStringStartsWith("\x89PNG", Storage::disk('public')->get($path));
    }

    public function test_the_admin_seeder_still_runs_alone(): void
    {
        $this->production();
        $this->runSeeder(RolePermissionSeeder::class);
        $this->runSeeder(AdminSeeder::class);

        $this->assertTrue(User::query()->where('email', 'boss@mylabel.uz')->sole()->hasRole('admin'));
        $this->assertSame(0, Category::query()->count());
    }
}
