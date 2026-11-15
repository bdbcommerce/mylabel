<?php

namespace Tests\Feature\Shop;

use App\Enums\CaseIndustry;
use App\Enums\PageStatus;
use App\Enums\ProductBadge;
use App\Models\Banner;
use App\Models\Page;
use App\Models\PageTranslation;
use App\Models\Post;
use App\Models\PostTranslation;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Website\RichText;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S6 pass 2 — the shop side of CRM → Website: the home hero slider (standard hero when nothing is live), the badge
 * product tabs, home cases / news blocks, /news and /cases lists and posts, the 5 fixed pages, per-language rules
 * (404 + hreflang limited to complete languages), header/footer links, the consent privacy link, the staff-only theme
 * preview bar, and the neutral dealer band without a bot.
 */
class WebsiteContentPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['services.telegram.assistant.bot_username' => null, 'services.telegram.bot_username' => null]);
    }

    private function makePost(array $state = [], array $locales = ['uz'], string $title = 'Yangi partiya'): Post
    {
        $post = Post::factory()->published(2)->create($state);

        foreach ($locales as $locale) {
            PostTranslation::factory()->for($post)->create([
                'locale' => $locale,
                'title' => "{$title} {$locale}",
                'summary' => "Qisqa {$locale}",
                'body' => app(RichText::class)->sanitize('<h2>Bo‘lim</h2><p>Matn <a href="https://zebra.com">Zebra</a></p>'),
            ]);
        }

        return $post;
    }

    // ---- Home ---------------------------------------------------------------------------------------------------

    public function test_home_keeps_the_standard_hero_without_live_slides(): void
    {
        Banner::factory()->off()->create();
        Banner::factory()->create(['title' => ['ru' => 'Только русский']]);

        $this->get('/')->assertOk()
            ->assertSee('id="shop-home-title"', false)
            ->assertDontSee('data-shop-hero-slider', false);
    }

    public function test_home_slider_shows_live_slides_of_the_language_in_order(): void
    {
        Banner::factory()->translated('/catalog/ribbons')->create(['position' => 2, 'phone_image' => 'website/banners/1/p.jpg']);
        Banner::factory()->create(['position' => 1, 'title' => ['uz' => 'Birinchi slayd'], 'button_text' => ['uz' => 'Koʻrish'], 'link' => 'https://zebra.com']);
        Banner::factory()->scheduled()->create(['title' => ['uz' => 'Kelajakdagi']]);

        $this->get('/')->assertOk()
            ->assertSee('data-shop-hero-slider', false)
            ->assertSeeInOrder(['Birinchi slayd', 'Termoetiketkalar zaxirada'])
            ->assertDontSee('Kelajakdagi')
            ->assertSee('href="https://zebra.com"', false)->assertSee('target="_blank" rel="noopener"', false)
            ->assertSee('href="/catalog/ribbons"', false)
            ->assertSee('media="(max-width: 700px)"', false)
            ->assertSee('aria-roledescription="slide"', false)
            ->assertSee(__('site.slider.pause'));

        $this->get('/ru')->assertOk()
            ->assertSee('Термоэтикетки в наличии')
            ->assertSee('href="/ru/catalog/ribbons"', false)
            ->assertDontSee('Birinchi slayd')
            ->assertDontSee('data-shop-slider-pause', false);
    }

    public function test_home_badge_tabs_follow_badges_and_hide_when_empty(): void
    {
        $this->get('/')->assertOk()->assertDontSee('data-shop-badge-tabs', false);

        Product::factory()->badge(ProductBadge::New)->create(['name' => 'Yangi printer']);
        Product::factory()->badge(ProductBadge::Hit)->draft()->create(['name' => 'Qoralama printer']);

        $this->get('/')->assertOk()
            ->assertSee('data-shop-badge-tabs', false)
            ->assertSee('data-shop-pick-tab="new"', false)
            ->assertDontSee('data-shop-pick-tab="hit"', false)
            ->assertSee('Yangi printer')
            ->assertDontSee('Qoralama printer');
    }

    public function test_home_cases_and_news_blocks(): void
    {
        $this->get('/')->assertDontSee('data-shop-home-cases', false)->assertDontSee('data-shop-home-news', false);

        $this->makePost(['type' => 'case', 'client_name' => 'Logistika MChJ', 'industry' => CaseIndustry::Warehouse], title: 'Ombor');
        $this->makePost(title: 'Yangilik');

        $this->get('/')->assertOk()
            ->assertSee('data-shop-home-cases', false)
            ->assertSee('Logistika MChJ — Ombor uz')
            ->assertSee('data-shop-home-news', false)
            ->assertSee('Yangilik uz')
            ->assertDontSee('Video');
    }

    public function test_dealer_band_does_not_mention_telegram_without_a_bot(): void
    {
        $this->get('/')->assertOk()
            ->assertSee(__('forms.dealer.button_callback'))
            ->assertDontSee(__('forms.dealer.button'))
            ->assertDontSee(__('forms.dealer.points')[2]);
    }

    // ---- Posts --------------------------------------------------------------------------------------------------

    public function test_a_post_page_in_its_languages_with_seo(): void
    {
        $post = $this->makePost(['slug' => 'zebra-partiya'], ['uz', 'ru']);

        $this->get('/news/zebra-partiya')->assertOk()
            ->assertSee('Yangi partiya uz')
            ->assertSee('<h2>Bo‘lim</h2>', false)
            ->assertSee('rel="noopener nofollow" target="_blank"', false)
            ->assertSee(trans_choice('site.minutes', 1, ['count' => 1]))
            ->assertSee('<link rel="canonical" href="'.url('/news/zebra-partiya').'">', false)
            ->assertSee('hreflang="ru" href="'.url('/ru/news/zebra-partiya').'"', false)
            ->assertDontSee('rel="alternate" hreflang="en"', false)
            ->assertSee('"@type":"NewsArticle"', false);

        $this->get('/ru/news/zebra-partiya')->assertOk()->assertSee('Yangi partiya ru');
        $this->get('/en/news/zebra-partiya')->assertNotFound();
        $this->get('/cases/zebra-partiya')->assertNotFound();
        $this->assertNotNull($post);
    }

    /**
     * QA D3: a missing translation sends the language switch and the language bar to that language's list (posts) or
     * home (pages), never to a 404.
     */
    public function test_language_switch_and_bar_skip_untranslated_posts_and_pages(): void
    {
        $this->makePost(['slug' => 'faqat-uz'], ['uz']);
        $this->makePost(['type' => 'case', 'slug' => 'loyiha-uz'], ['uz', 'en']);
        Page::factory()->key('delivery')->published()->translated(['uz'])->create();

        $this->get('/news/faqat-uz')->assertOk()
            ->assertSee('href="'.url('/ru/news').'" lang="ru"', false)
            ->assertSee('href="'.url('/en/news').'" lang="en"', false)
            ->assertDontSee(url('/ru/news/faqat-uz'), false);

        $this->get('/cases/loyiha-uz')->assertOk()
            ->assertSee('href="'.url('/ru/cases').'" lang="ru"', false)
            ->assertSee('href="'.url('/en/cases/loyiha-uz').'" lang="en"', false);

        $this->get('/delivery')->assertOk()
            ->assertSee('href="'.url('/ru').'" lang="ru"', false)
            ->assertDontSee(url('/ru/delivery'), false);

        // The "other language" bar (a Russian browser on an Uzbek-only post) offers the Russian list.
        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')->get('/news/faqat-uz')->assertOk()
            ->assertSee('data-lang-bar', false)
            ->assertSee('<a href="'.url('/ru/news').'" hreflang="ru" data-shop-locale="ru">', false);
    }

    /**
     * QA D2: on tablets (701–960px) a fixed aspect ratio plus a min-height forced the slide wider than the screen.
     * The desktop slide rule must not set an aspect ratio.
     */
    public function test_the_desktop_slide_rule_has_no_aspect_ratio(): void
    {
        $css = (string) file_get_contents(resource_path('css/shop.css'));

        $this->assertSame(1, preg_match('~@media \(min-width: 701px\) \{\s*(?:/\*.*?\*/\s*)?\.hs-slide \{([^}]*)\}~s', $css, $rule));
        $this->assertStringNotContainsString('aspect-ratio', $rule[1]);
        $this->assertStringContainsString('minmax(0,', $rule[1]);
    }

    public function test_drafts_scheduled_and_deleted_posts_are_not_found(): void
    {
        $draft = Post::factory()->create(['slug' => 'qoralama']);
        PostTranslation::factory()->for($draft)->create();
        $scheduled = Post::factory()->scheduled()->create(['slug' => 'keyin']);
        PostTranslation::factory()->for($scheduled)->create();
        $deleted = $this->makePost(['slug' => 'ochirilgan']);
        $deleted->delete();

        foreach (['qoralama', 'keyin', 'ochirilgan', 'yoq'] as $slug) {
            $this->get("/news/{$slug}")->assertNotFound();
        }
    }

    public function test_a_case_page_and_the_cases_list_with_industry_chips(): void
    {
        $this->makePost(['type' => 'case', 'slug' => 'ombor', 'client_name' => 'Logistika MChJ', 'industry' => CaseIndustry::Warehouse], title: 'Ombor');
        $this->makePost(['type' => 'case', 'slug' => 'dorixona', 'industry' => CaseIndustry::Pharmacy], title: 'Dorixona');
        $this->makePost(['slug' => 'yangilik'], title: 'Yangilik');

        $this->get('/cases/ombor')->assertOk()->assertSee('data-shop-case-meta', false)->assertSee('Logistika MChJ')->assertSee('"@type":"Article"', false);

        $this->get('/cases')->assertOk()
            ->assertSee('Ombor uz')->assertSee('Dorixona uz')->assertDontSee('Yangilik uz')
            ->assertSee(__('site.industries.pharmacy'))
            ->assertSee('<meta name="robots" content="index, follow">', false);

        $this->get('/cases?industry=pharmacy')->assertOk()
            ->assertSee('Dorixona uz')->assertDontSee('Ombor uz')
            ->assertSee('noindex, follow', false);

        $this->get('/cases?industry=space')->assertOk()->assertSee('Ombor uz');
    }

    public function test_the_news_list_with_type_tabs_and_show_more(): void
    {
        $this->makePost(['slug' => 'n1'], title: 'Yangilik');
        $this->makePost(['type' => 'article', 'slug' => 'a1'], title: 'Maqola');

        $this->get('/news')->assertOk()->assertSee('Yangilik uz')->assertSee('Maqola uz');
        $this->get('/news?type=article')->assertOk()->assertSee('Maqola uz')->assertDontSee('Yangilik uz')->assertSee('noindex, follow', false);
        $this->get('/ru/news')->assertOk()->assertSee(__('site.news.empty', [], 'ru'));

        Post::factory()->count(13)->published()->translated(['uz'])->create();
        $this->get('/news')->assertSee('data-shop-posts-more', false);
    }

    // ---- Pages --------------------------------------------------------------------------------------------------

    public function test_fixed_pages_follow_status_and_language(): void
    {
        $about = Page::factory()->key('about')->published()->translated(['uz', 'ru'])->create();
        Page::factory()->key('warranty')->translated(['uz'])->create();

        $this->get('/about')->assertOk()->assertSee($about->load('translations')->translation('uz')->title)
            ->assertSee('<link rel="canonical" href="'.url('/about').'">', false)
            ->assertDontSee('rel="alternate" hreflang="en"', false);
        $this->get('/ru/about')->assertOk();
        $this->get('/en/about')->assertNotFound();
        $this->get('/warranty')->assertNotFound();
        $this->get('/uz/about')->assertNotFound();
    }

    public function test_contacts_page_shows_the_company_details_above_its_text(): void
    {
        $contacts = Page::factory()->key('contacts')->published()->create();
        PageTranslation::factory()->for($contacts)->create(['title' => 'Kontaktlar', 'body' => '<p>Yozing</p>']);

        $this->get('/contacts')->assertOk()
            ->assertSee('data-shop-contacts', false)
            ->assertSeeInOrder(['data-shop-contacts', 'Yozing'], false);
    }

    public function test_header_footer_and_consent_links_follow_visible_pages(): void
    {
        $this->get('/service')->assertOk()
            ->assertSee('data-shop-nav="news"', false)
            ->assertSee('data-shop-nav="cases"', false)
            ->assertDontSee('data-shop-nav="about"', false)
            ->assertDontSee('data-shop-footer-link="privacy"', false)
            ->assertDontSee('data-shop-privacy-link', false);

        Page::factory()->key('about')->published()->translated(['uz'])->create();
        Page::factory()->key('privacy')->published()->translated(['uz'])->create();

        $this->get('/service')->assertOk()
            ->assertSee('data-shop-nav="about"', false)
            ->assertSee('data-shop-footer-link="privacy"', false)
            ->assertSee('data-shop-privacy-link', false);

        $this->get('/ru/service')->assertOk()->assertDontSee('data-shop-nav="about"', false);

        Page::query()->where('key', 'about')->update(['status' => PageStatus::Hidden]);
        $this->get('/service')->assertDontSee('data-shop-nav="about"', false);
    }

    // ---- Theme preview ------------------------------------------------------------------------------------------

    public function test_theme_preview_bar_only_for_staff_and_never_cached(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Setting::query()->create(['key' => 'shop.theme', 'value' => 'mylabel']);

        $this->get('/?theme_preview=slate')->assertOk()
            ->assertSee('data-theme="mylabel"', false)
            ->assertDontSee('data-shop-theme-preview', false);

        $this->actingAs(User::factory()->create()->assignRole('admin'));

        $preview = $this->get('/?theme_preview=slate');
        $preview->assertOk()
            ->assertSee('data-theme="slate"', false)
            ->assertSee('data-shop-theme-preview="slate"', false)
            ->assertSee(__('site.theme_preview.close'));
        $this->assertStringContainsString('no-store', (string) $preview->headers->get('Cache-Control'));
        $this->assertSame('mylabel', Setting::lookup('shop.theme'));
    }
}
