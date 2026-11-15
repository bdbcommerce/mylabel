<?php

namespace Tests\Feature\Shop;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Shop\ShopLocale;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Storefront Phase 1 (user, 2026-10-25): the public shell at / — no login, its own layout and asset bundle, the
 * catalog menu from the CRM's categories, the theme from the shop.theme setting, uz/ru/en through the guest locale.
 */
class ShopLayoutTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();

        // Render @vite as dev-server tags, so the test sees which entry points a page asks for without a build.
        $this->hotFile = storage_path('framework/testing/shop-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function locales(): array
    {
        return ['uz' => ['uz'], 'ru' => ['ru'], 'en' => ['en']];
    }

    #[DataProvider('locales')]
    public function test_a_guest_sees_the_home_page_in_each_language(string $locale): void
    {
        $this->get(ShopLocale::url('shop.home', [], $locale))
            ->assertOk()
            ->assertSee('<html lang="'.$locale.'"', false)
            ->assertSee([
                trans('shop.cta.offer', [], $locale),
                trans('shop.cta.call', [], $locale),
                trans('shop.quote.list', [], $locale),
                trans('shop.home.title', [], $locale),
                trans('shop.search_placeholder', [], $locale),
            ])
            ->assertSee('href="'.ShopLocale::url('shop.home', [], 'ru').'"', false)
            ->assertSee('data-shop-locale="'.$locale.'"'."\n".'           aria-current="true"', false);

        $this->assertGuest();
    }

    public function test_the_session_language_no_longer_decides_the_shop_language(): void
    {
        $this->from(ShopLocale::url('shop.home', [], 'uz'))->get(route('locale', 'en'))->assertRedirect();

        $this->get(ShopLocale::url('shop.home', [], 'uz'))->assertSee('<html lang="uz"', false);
        $this->get(ShopLocale::url('shop.home', [], 'en'))->assertSee('<html lang="en"', false)->assertSee('Get a quote');
    }

    public function test_the_shop_needs_no_login_and_loads_only_its_own_bundle(): void
    {
        $category = Category::factory()->create(['name' => 'Etiketka printerlari', 'slug' => 'label-printers']);

        foreach ([route('shop.home'), route('shop.category', $category)] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('http://vite.test/resources/css/shop.css', false)
                ->assertSee('http://vite.test/resources/js/shop.js', false)
                ->assertDontSee('resources/css/app.css', false)
                ->assertDontSee('resources/js/app.js', false)
                ->assertDontSee('crm-doc-drawer', false)
                ->assertSee('fonts.googleapis.com/css2?family=Inter', false);
        }

        $this->assertGuest();
    }

    public function test_the_catalog_menu_footer_and_tiles_come_from_the_active_categories(): void
    {
        $scanners = Category::factory()->create(['name' => 'Shtrix-kod skanerlari', 'slug' => 'scanners', 'icon' => 'scan', 'sort' => 10]);
        $printers = Category::factory()->create(['name' => 'Etiketka printerlari', 'slug' => 'label-printers', 'icon' => 'lprinter', 'sort' => 20]);
        $handheld = Category::factory()->childOf($scanners)->create(['name' => 'Qoʻl skanerlari', 'slug' => 'handheld-scanners']);
        Category::factory()->childOf($scanners)->create(['name' => 'Yashirin boʻlim', 'is_active' => false]);
        Category::factory()->create(['name' => 'Eski katalog', 'is_active' => false]);
        Product::factory()->count(2)->create(['category_id' => $handheld->id]);
        Product::factory()->draft()->create(['category_id' => $handheld->id]);

        $this->get(route('shop.home'))
            ->assertOk()
            ->assertSeeInOrder(['data-shop-category-tiles', 'Shtrix-kod skanerlari', trans_choice('shop.products_count', 2), 'Etiketka printerlari'], false)
            ->assertSeeInOrder(['data-shop-catalog-menu', 'Shtrix-kod skanerlari', route('shop.category', $handheld), 'Qoʻl skanerlari', 'Etiketka printerlari'], false)
            ->assertSeeInOrder(['data-shop-footer-catalog', 'Shtrix-kod skanerlari', 'Etiketka printerlari'], false)
            ->assertSee('href="#i-scan"', false)
            ->assertDontSee('Yashirin boʻlim')
            ->assertDontSee('Eski katalog');

        $this->get(route('shop.category', $printers))->assertOk()->assertSee('Etiketka printerlari');
    }

    public function test_a_category_page_lists_its_sub_categories_and_an_inactive_one_is_not_found(): void
    {
        $scanners = Category::factory()->create(['name' => 'Shtrix-kod skanerlari', 'slug' => 'scanners']);
        $handheld = Category::factory()->childOf($scanners)->create(['name' => 'Qoʻl skanerlari', 'slug' => 'handheld-scanners']);
        $hidden = Category::factory()->create(['slug' => 'hidden', 'is_active' => false]);
        $underHidden = Category::factory()->childOf($hidden)->create(['slug' => 'under-hidden']);

        $this->get('/catalog/scanners')->assertOk()->assertSee(['Shtrix-kod skanerlari', 'Qoʻl skanerlari']);
        $this->get(route('shop.category', $handheld))->assertOk()->assertSeeInOrder(['Shtrix-kod skanerlari', 'Qoʻl skanerlari']);
        $this->get(route('shop.category', $hidden))->assertNotFound();
        $this->get(route('shop.category', $underHidden))->assertNotFound();
        $this->get('/catalog/no-such-category')->assertNotFound();
    }

    public function test_the_theme_comes_from_the_setting(): void
    {
        $this->get(route('shop.home'))->assertSee('data-theme="mylabel"', false);

        $setting = Setting::create(['key' => 'shop.theme', 'value' => 'charcoal']);
        $this->get(route('shop.home'))->assertSee('data-theme="charcoal"', false);

        $setting->update(['value' => 'slate']);
        $this->get(route('shop.home'))->assertSee('data-theme="slate"', false);
    }

    public function test_an_unknown_theme_falls_back_to_mylabel(): void
    {
        $setting = Setting::create(['key' => 'shop.theme', 'value' => 'neon']);
        $this->get(route('shop.home'))->assertSee('data-theme="mylabel"', false)->assertDontSee('data-theme="neon"', false);

        $setting->update(['value' => ['not' => 'a string']]);
        $this->get(route('shop.home'))->assertSee('data-theme="mylabel"', false);
    }

    public function test_the_header_shows_the_company_phone_and_an_empty_quote_list(): void
    {
        $this->get(route('shop.home'))
            ->assertSee('href="tel:+998712000000"', false)
            ->assertSee('+998 71 200 00 00')
            ->assertSee('href="'.route('shop.quote').'" data-shop-quote-link', false)
            ->assertSeeInOrder(['data-quote-count', 'data-zero', '>0<'], false);

        Setting::create(['key' => 'company', 'value' => ['phone' => '998712004545', 'legal_name' => '"MYLABEL TRADE" MChJ', 'tax_id' => '305987654']]);

        $this->get(route('shop.home'))
            ->assertSee('href="tel:+998712004545"', false)
            ->assertSee(['"MYLABEL TRADE" MChJ', '305987654']);
    }

    public function test_dev_auto_login_leaves_the_storefront_to_guests(): void
    {
        $this->seed(RolePermissionSeeder::class);
        User::factory()->create(['email' => 'test@example.com'])->assignRole('admin');
        $this->app->detectEnvironment(fn () => 'local');
        config(['crm.dev_autologin' => true]);

        $this->get(route('shop.home'))->assertOk();
        $this->assertGuest();

        $this->get(route('crm.dashboard'))->assertOk();
        $this->assertAuthenticated();
    }
}
