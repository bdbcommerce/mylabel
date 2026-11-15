<?php

namespace Tests\Feature\Shop;

use App\Http\Middleware\SetShopLocale;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Shop\ShopLocale;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Per-language shop URLs (user, 2026-10-30): uz at /, ru at /ru/…, en at /en/…; the URL decides the page language
 * (not the session), route('shop.*') follows the current language, hreflang + x-default + a canonical per language,
 * no automatic redirect (a dismissible "other language" bar instead), and Livewire updates keep the page language.
 */
class ShopLocaleUrlsTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-locale-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_every_shop_route_exists_once_per_language_and_route_follows_the_current_language(): void
    {
        $category = Category::factory()->create(['slug' => 'receipt']);

        App::setLocale('uz');
        $this->assertSame(url('/catalog/receipt'), route('shop.category', $category));
        $this->assertSame(url('/'), route('shop.home'));

        App::setLocale('ru');
        $this->assertSame(url('/ru/catalog/receipt'), route('shop.category', $category));
        $this->assertSame(url('/ru/search?q=zebra'), route('shop.search', ['q' => 'zebra']));

        App::setLocale('en');
        $this->assertSame(url('/en'), route('shop.home'));
        $this->assertSame(url('/en/find/labels?w=58'), route('shop.find.labels', ['w' => 58]));

        // An explicit language, whatever the current one.
        $this->assertSame(url('/ru/compare'), ShopLocale::url('shop.compare', [], 'ru'));
        $this->assertSame(url('/compare'), ShopLocale::url('shop.compare', [], 'uz'));
        $this->assertSame('shop.category', ShopLocale::baseName('ru.shop.category'));
        $this->assertNull(ShopLocale::baseName('crm.offers'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function pages(): array
    {
        return ['uz' => ['', 'uz'], 'ru' => ['/ru', 'ru'], 'en' => ['/en', 'en']];
    }

    #[DataProvider('pages')]
    public function test_the_url_decides_the_language_not_the_session_or_profile(string $prefix, string $locale): void
    {
        $category = Category::factory()->create(['slug' => 'scanners', 'name' => 'Skanerlar', 'name_translations' => ['ru' => 'Сканеры', 'en' => 'Scanners']]);
        $user = User::factory()->create(['locale' => 'ru']);

        $this->withSession(['locale' => 'en'])->get($prefix.'/catalog/scanners')
            ->assertOk()
            ->assertSee('<html lang="'.$locale.'"', false)
            ->assertSee('<h1 id="shop-category-title">'.$category->displayName($locale).'</h1>', false);

        $this->actingAs($user)->get($prefix.'/catalog/scanners')->assertOk()->assertSee('<html lang="'.$locale.'"', false);
    }

    public function test_the_default_language_has_no_prefix_and_unknown_prefixes_are_not_found(): void
    {
        Category::factory()->create(['slug' => 'scanners']);

        $this->get('/uz/catalog/scanners')->assertNotFound();
        $this->get('/de/catalog/scanners')->assertNotFound();
        $this->get('/ru/catalog/scanners')->assertOk();
    }

    public function test_indexable_pages_carry_hreflang_for_every_language_x_default_and_a_canonical_per_language(): void
    {
        $category = Category::factory()->create(['slug' => 'scanners']);

        $html = $this->get(ShopLocale::url('shop.category', [$category], 'ru'))->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="'.url('/ru/catalog/scanners').'">', $html);
        foreach (['uz' => '/catalog/scanners', 'ru' => '/ru/catalog/scanners', 'en' => '/en/catalog/scanners'] as $locale => $path) {
            $this->assertStringContainsString('<link rel="alternate" hreflang="'.$locale.'" href="'.url($path).'">', $html);
        }
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="'.url('/catalog/scanners').'">', $html);

        $home = $this->get('/en')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/en').'">', $home);
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="'.url('/').'">', $home);

        // A filtered (noindex) state and the search page get no hreflang.
        $this->assertStringNotContainsString('hreflang="x-default"', $this->get('/ru/catalog/scanners?sort=newest')->getContent());
        $this->assertStringNotContainsString('hreflang="x-default"', $this->get('/ru/search?q=zebra')->getContent());
    }

    public function test_the_language_switch_links_to_the_same_page_in_each_language_with_the_query_string(): void
    {
        $product = Product::factory()->create(['slug' => 'zebra-zd421t']);

        $this->get('/en/product/zebra-zd421t?ref=1')
            ->assertOk()
            ->assertSee('href="'.url('/product/zebra-zd421t?ref=1').'" lang="uz"', false)
            ->assertSee('href="'.url('/ru/product/zebra-zd421t?ref=1').'" lang="ru"', false)
            ->assertSee('href="'.url('/en/product/zebra-zd421t?ref=1').'" lang="en"', false);

        $this->assertNotNull($product);
    }

    public function test_no_redirect_a_visitor_preferring_another_language_gets_a_bar(): void
    {
        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9,en;q=0.8')->get('/')
            ->assertOk()
            ->assertSee('<html lang="uz"', false)
            ->assertSee('data-lang-bar', false)
            ->assertSee('Русская версия →')
            ->assertSee('href="'.url('/ru').'" hreflang="ru"', false);

        // The saved shop choice (cookie) beats Accept-Language; the same language as the page shows no bar.
        $this->withUnencryptedCookie(ShopLocale::COOKIE, 'en')->withHeader('Accept-Language', 'ru')->get('/')
            ->assertOk()->assertSee('English version →')->assertDontSee('Русская версия');
        $this->withUnencryptedCookie(ShopLocale::COOKIE, 'ru')->get('/ru')->assertOk()->assertDontSee('data-lang-bar', false);

        // A language we don't have, or none at all: no bar.
        $this->withUnencryptedCookie(ShopLocale::COOKIE, 'xx')->withHeader('Accept-Language', 'de-DE,fr;q=0.8')->get('/')
            ->assertOk()->assertDontSee('data-lang-bar', false);
    }

    public function test_the_crm_login_language_switch_still_works_and_other_areas_have_no_prefix(): void
    {
        $this->from(route('crm.login'))->get(route('locale', 'ru'))->assertRedirect(route('crm.login'));
        $this->get(route('crm.login'))->assertOk()->assertSee('<html lang="ru"', false);

        $this->get('/ru/crm/login')->assertNotFound();
        $this->get('/ru/mini-app')->assertNotFound();
    }

    public function test_a_livewire_update_keeps_the_language_of_the_page_it_came_from(): void
    {
        $this->assertContains(SetShopLocale::class, Livewire::getPersistentMiddleware());

        $category = Category::factory()->create(['slug' => 'scanners', 'name' => 'Skanerlar']);
        Product::factory()->count(30)->create(['category_id' => $category->id]);

        $html = $this->withSession(['locale' => 'uz'])->get('/ru/catalog/scanners')->assertOk()->getContent();
        preg_match('/wire:snapshot="([^"]+)"/', $html, $match);
        $snapshot = html_entity_decode($match[1], ENT_QUOTES);

        $this->withoutMiddleware(PreventRequestForgery::class);
        $response = $this->withSession(['locale' => 'uz'])->postJson(EndpointResolver::updatePath(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'loadMore', 'params' => []]],
        ]]], ['X-Livewire' => '1'])->assertOk();

        $rendered = $response->json('components.0.effects.html');
        $this->assertStringContainsString(trans('shop.home_crumb', [], 'ru'), $rendered);
        $this->assertStringContainsString('<a href="'.url('/ru').'">', $rendered);
        $this->assertStringContainsString('href="'.url('/ru/product/'), $rendered);
        $this->assertStringNotContainsString(trans('shop.home_crumb', [], 'uz').'</a>', $rendered);
    }
}
