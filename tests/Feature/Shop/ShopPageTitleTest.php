<?php

namespace Tests\Feature\Shop;

use App\Models\Page;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\WebsitePageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * QA 2026-12-07: the browser <title> of the seeded pages names the brand once, in every language; a staff-typed SEO
 * title that already ends with the brand is not given a second one.
 */
class ShopPageTitleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(WebsitePageSeeder::class);
    }

    private function title(string $html): string
    {
        preg_match('#<title>(.*?)</title>#s', $html, $match);

        return html_entity_decode(trim($match[1] ?? ''), ENT_QUOTES | ENT_HTML5);
    }

    public function test_every_published_page_names_the_brand_once_in_every_language(): void
    {
        foreach (WebsitePageSeeder::texts() as $key => $languages) {
            if (WebsitePageSeeder::STATUSES[$key]->value !== 'published') {
                continue;
            }

            foreach (['uz' => '', 'ru' => '/ru', 'en' => '/en'] as $locale => $prefix) {
                $title = $this->title($this->get("{$prefix}/{$key}")->assertOk()->getContent());

                $this->assertSame($languages[$locale][1].' — MyLabel', $title, "{$key} {$locale}");
                $this->assertSame(1, mb_substr_count(mb_strtolower($title), 'mylabel'), "{$key} {$locale}: {$title}");
                $this->assertLessThanOrEqual(60, mb_strlen($title));
            }
        }
    }

    public function test_contacts_text_does_not_repeat_the_company_card_and_addresses_read_naturally(): void
    {
        foreach (['uz', 'ru', 'en'] as $locale) {
            $body = WebsitePageSeeder::texts()['contacts'][$locale][3];
            $this->assertStringNotContainsString('141 20 40', $body);
            $this->assertStringNotContainsString('info@mylabel.uz', $body);
            $this->assertStringNotContainsString('Navnihol', $body);
        }

        $this->assertStringContainsString('7, 3rd Navnihol Street', WebsitePageSeeder::texts()['delivery']['en'][3]);
        $this->assertStringContainsString('3-я улица Навнихол, дом 7', WebsitePageSeeder::texts()['delivery']['ru'][3]);
        $this->assertStringContainsString('Telegram', WebsitePageSeeder::texts()['privacy']['en'][3]);
    }

    public function test_a_title_that_already_ends_with_the_brand_is_kept(): void
    {
        Page::query()->where('key', 'delivery')->sole()->translations()->where('locale', 'en')->sole()->update(['seo_title' => 'Delivery across Uzbekistan — MyLabel']);

        $this->assertSame('Delivery across Uzbekistan — MyLabel', $this->title($this->get('/en/delivery')->assertOk()->getContent()));
    }
}
