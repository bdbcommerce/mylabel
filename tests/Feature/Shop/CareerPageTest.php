<?php

namespace Tests\Feature\Shop;

use App\Enums\PageStatus;
use App\Models\Page;
use App\Models\User;
use App\Services\Shop\ShopLocale;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\WebsitePageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sixth fixed page "career" (user 2026-12-06): /career, /ru/career, /en/career through shop.page, in the footer when
 * published and translated, hreflang like the others, listed on CRM Website → Pages.
 */
class CareerPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(WebsitePageSeeder::class);
    }

    public function test_career_opens_in_every_language_with_hreflang_and_a_footer_link(): void
    {
        $this->assertContains('career', Page::KEYS);

        foreach (['' => 'uz', '/ru' => 'ru', '/en' => 'en'] as $prefix => $locale) {
            $title = WebsitePageSeeder::texts()['career'][$locale][0];

            $this->get($prefix.'/career')
                ->assertOk()
                ->assertSee($title)
                ->assertSee('mailto:info@mylabel.uz', false)
                ->assertSee('hreflang="ru"', false)
                ->assertSee('data-shop-footer-link="career"', false)
                ->assertSee(__('shop.nav.career', [], $locale));
        }
    }

    public function test_a_hidden_career_page_is_a_404_without_a_footer_link(): void
    {
        Page::query()->where('key', 'career')->update(['status' => PageStatus::Hidden->value]);

        $this->get('/career')->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('data-shop-footer-link="career"', false);
    }

    /**
     * User 2026-12-08: Career is also in the header's top-bar links and the phone menu drawer (data-shop-nav="career"),
     * only while the page is published and translated in the page's language.
     */
    public function test_career_is_in_the_header_and_drawer_when_published_and_translated(): void
    {
        foreach (['' => 'uz', '/ru' => 'ru', '/en' => 'en'] as $prefix => $locale) {
            $html = $this->get($prefix.'/')->assertOk()->getContent();
            $href = 'href="'.ShopLocale::url('shop.page', ['page' => 'career'], $locale).'" data-shop-nav="career"';

            $topbar = substr($html, strpos($html, '<div class="topbar">'), strpos($html, '<header class="hdr"') - strpos($html, '<div class="topbar">'));
            $this->assertStringContainsString($href.'>'.e(__('shop.nav.career', [], $locale)).'</a>', $topbar);
            $this->assertSame(2, substr_count($html, 'data-shop-nav="career"'), "top bar + drawer ({$locale})");
        }
    }

    public function test_career_leaves_the_header_when_hidden_or_untranslated(): void
    {
        $page = Page::query()->where('key', 'career')->firstOrFail();
        $page->translations()->where('locale', 'ru')->delete();

        $this->get('/ru/')->assertOk()->assertDontSee('data-shop-nav="career"', false);
        $this->get('/')->assertOk()->assertSee('data-shop-nav="career"', false);

        $page->update(['status' => PageStatus::Hidden->value]);

        $this->get('/')->assertOk()->assertDontSee('data-shop-nav="career"', false);
        $this->get('/en/')->assertOk()->assertDontSee('data-shop-nav="career"', false);
    }

    public function test_the_crm_pages_list_shows_career(): void
    {
        $admin = User::factory()->create()->assignRole('admin');

        $this->actingAs($admin)->get(route('crm.website.pages'))
            ->assertOk()
            ->assertSee(__('cms.pages.names.career'));
    }
}
