<?php

namespace Tests\Feature\Website;

use App\Enums\OrderStatus;
use App\Enums\PageStatus;
use App\Enums\PostStatus;
use App\Enums\PostType;
use App\Enums\ProductBadge;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Page;
use App\Models\PageTranslation;
use App\Models\Post;
use App\Models\PostTranslation;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Shop\Storefront;
use App\Services\Website\BannerSlider;
use App\Services\Website\ContentEditor;
use App\Services\Website\HomeBadgeTabs;
use App\Services\Website\PublishedPosts;
use App\Services\Website\ShopPages;
use App\Services\Website\SliderFull;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\WebsiteContentSeeder;
use Database\Seeders\WebsitePageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * The data side of the CRM Website group (S6) and the read services the shop uses in pass 2: the home slider (max 5
 * on, order, live slides per language), published posts by type/slug, pages by key, the home badge tabs, the staff
 * theme preview, and the seeders.
 */
class WebsiteContentServicesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
    }

    // ---- Banners ------------------------------------------------------------------------------------------------

    public function test_live_slides_follow_dates_order_and_language(): void
    {
        $second = Banner::factory()->translated()->create(['position' => 2]);
        $first = Banner::factory()->create(['position' => 1, 'title' => ['uz' => 'Faqat oʻzbekcha']]);
        Banner::factory()->scheduled()->create(['position' => 3]);
        Banner::factory()->ended()->create(['position' => 4]);
        Banner::factory()->off()->create(['position' => 5]);
        Banner::factory()->create(['position' => 6, 'starts_on' => today(), 'ends_on' => today()]);

        $slider = app(BannerSlider::class);

        $this->assertSame([$first->id, $second->id, Banner::query()->where('position', 6)->value('id')], $slider->liveFor('uz')->pluck('id')->all());
        $this->assertSame([$second->id], $slider->liveFor('ru')->pluck('id')->all(), 'a slide without a Russian title is hidden in Russian');
        $this->assertSame(4, $slider->placesUsed(), 'live + scheduled take a place; ended and off do not');
    }

    public function test_banner_state_and_language_completeness(): void
    {
        $this->assertSame('live', Banner::factory()->make()->state()->value);
        $this->assertSame('scheduled', Banner::factory()->scheduled()->make()->state()->value);
        $this->assertSame('ended', Banner::factory()->ended()->make()->state()->value);
        $this->assertSame('off', Banner::factory()->off()->make()->state()->value);

        $banner = Banner::factory()->make([
            'link' => '/catalog/ribbons',
            'title' => ['uz' => 'A', 'ru' => 'Б'],
            'button_text' => ['uz' => 'Koʻrish'],
        ]);

        $this->assertSame('complete', $banner->languageState('uz'));
        $this->assertSame('partial', $banner->languageState('ru'));
        $this->assertSame('missing', $banner->languageState('en'));
        $this->assertSame('/catalog/ribbons', $banner->href('uz'));
        $this->assertSame('/ru/catalog/ribbons', $banner->href('ru'));
        $this->assertFalse($banner->opensInNewTab());

        $external = Banner::factory()->make(['link' => 'https://zebra.com']);
        $this->assertSame('https://zebra.com', $external->href('ru'));
        $this->assertTrue($external->opensInNewTab());
    }

    public function test_a_sixth_slide_turned_on_is_refused_but_saving_it_off_works(): void
    {
        Storage::fake('public');
        Banner::factory()->count(4)->create();
        Banner::factory()->scheduled()->create();
        Banner::factory()->ended()->create();

        $slider = app(BannerSlider::class);

        try {
            $slider->save(new Banner, ['title' => ['uz' => 'Oltinchi'], 'is_enabled' => true], $this->admin, UploadedFile::fake()->image('d.jpg', 2400, 800));
            $this->fail('A 6th slide on the slider must be refused.');
        } catch (SliderFull $full) {
            $this->assertCount(5, $full->onSlider);
        }

        $this->assertSame(6, Banner::query()->count());

        $off = $slider->save(new Banner, ['title' => ['uz' => 'Oltinchi'], 'is_enabled' => false], $this->admin, UploadedFile::fake()->image('d.jpg', 2400, 800));
        $this->assertTrue($off->exists);
        Storage::disk('public')->assertExists($off->desktop_image);
        $this->assertStringStartsWith('website/banners/'.$off->id.'/', $off->desktop_image);

        // Turning the off slide on later is refused too; an ended one can be re-enabled without a new place only if it ends in the future.
        $this->expectException(SliderFull::class);
        $slider->save($off, ['is_enabled' => true], $this->admin);
    }

    public function test_an_enabled_slide_joins_the_end_and_moves_swap_places(): void
    {
        Storage::fake('public');
        $a = Banner::factory()->create(['position' => 1]);
        $b = Banner::factory()->create(['position' => 2]);

        $slider = app(BannerSlider::class);
        $c = $slider->save(new Banner, ['title' => ['uz' => 'C'], 'is_enabled' => true], $this->admin, UploadedFile::fake()->image('d.jpg', 2400, 800));

        $this->assertSame([$a->id, $b->id, $c->id], $slider->onSlider()->pluck('id')->all());

        $this->assertTrue($slider->move($c, -1));
        $this->assertSame([$a->id, $c->id, $b->id], $slider->onSlider()->pluck('id')->all());
        $this->assertFalse($slider->move($a, -1), 'the first slide cannot move up');
    }

    public function test_replacing_and_deleting_a_slide_removes_its_files(): void
    {
        Storage::fake('public');
        $slider = app(BannerSlider::class);
        $banner = $slider->save(new Banner, ['title' => ['uz' => 'A'], 'is_enabled' => true], $this->admin,
            UploadedFile::fake()->image('d.jpg', 2400, 800), UploadedFile::fake()->image('p.jpg', 1200, 900));
        $oldDesktop = $banner->desktop_image;
        $oldPhone = $banner->phone_image;

        $slider->save($banner, ['title' => ['uz' => 'A']], $this->admin, UploadedFile::fake()->image('d2.jpg', 2400, 800), null, removePhone: true);

        Storage::disk('public')->assertMissing($oldDesktop);
        Storage::disk('public')->assertMissing($oldPhone);
        $this->assertNull($banner->fresh()->phone_image);

        $slider->delete($banner);

        $this->assertModelMissing($banner);
        $this->assertSame([], Storage::disk('public')->allFiles('website/banners/'.$banner->id));
    }

    // ---- Posts --------------------------------------------------------------------------------------------------

    public function test_published_posts_need_a_passed_date_and_a_complete_language(): void
    {
        $news = Post::factory()->published(2)->translated(['uz', 'ru'])->create();
        $article = Post::factory()->article()->published(5)->translated(['uz'])->create();
        $case = Post::factory()->clientCase()->published(1)->translated(['uz'])->create();
        Post::factory()->scheduled()->translated(['uz'])->create();
        Post::factory()->translated(['uz'])->create();
        $deleted = Post::factory()->published()->translated(['uz'])->create();
        $deleted->delete();
        $ruTitleOnly = Post::factory()->published(3)->translated(['uz'])->create();
        PostTranslation::factory()->titleOnly()->for($ruTitleOnly)->create(['locale' => 'ru']);

        $posts = app(PublishedPosts::class);

        $this->assertSame([$case->id, $news->id, $ruTitleOnly->id, $article->id], $posts->latest('uz')->pluck('id')->all());
        $this->assertSame([$news->id], $posts->latest('ru')->pluck('id')->all());
        $this->assertSame([$news->id, $ruTitleOnly->id, $article->id], $posts->latest('uz', [PostType::News, PostType::Article])->pluck('id')->all());

        $found = $posts->find('news', $article->slug, 'uz');
        $this->assertTrue($found?->is($article));
        $this->assertSame(['uz'], $found->translations->pluck('locale')->all(), 'only the visitor language is loaded');
        $this->assertNull($posts->find('cases', $article->slug, 'uz'), 'an article is not a case');
        $this->assertTrue($posts->find('cases', $case->slug, 'uz')?->is($case));
        $this->assertNull($posts->find('news', $ruTitleOnly->slug, 'ru'), 'an incomplete language is a 404');
        $this->assertNull($posts->find('blog', $news->slug, 'uz'));
    }

    public function test_publishing_needs_a_complete_uzbek_text_after_sanitizing(): void
    {
        $editor = app(ContentEditor::class);

        try {
            $editor->savePost(new Post, ['type' => PostType::News, 'slug' => 'x', 'status' => PostStatus::Published, 'published_at' => null],
                ['uz' => ['title' => 'Sarlavha', 'body' => '<p><script>x</script></p>']], $this->admin);
            $this->fail('Publishing without uz text must be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('texts.uz.body', $exception->errors());
        }

        $post = $editor->savePost(new Post, ['type' => PostType::News, 'slug' => 'x', 'status' => PostStatus::Published, 'published_at' => null],
            ['uz' => ['title' => 'Sarlavha', 'body' => '<p>Matn <b>bor</b></p>'], 'ru' => ['title' => '', 'body' => ''], 'en' => ['title' => 'Only title']], $this->admin);

        $this->assertNotNull($post->published_at, 'an empty publish date means now');
        $this->assertNotNull($post->first_published_at);
        $this->assertSame($this->admin->id, $post->created_by);
        $this->assertSame(['en', 'uz'], $post->translations->pluck('locale')->sort()->values()->all(), 'an all-empty language gets no row');
        $this->assertSame('<p>Matn <strong>bor</strong></p>', $post->translation('uz')->body, 'pasted <b> becomes <strong>');
        $this->assertTrue($post->translation('uz')->is_complete);
        $this->assertFalse($post->translation('en')->is_complete);
    }

    public function test_case_fields_are_kept_only_for_cases(): void
    {
        $post = app(ContentEditor::class)->savePost(new Post, ['type' => PostType::News, 'slug' => 'n', 'status' => PostStatus::Draft, 'published_at' => null,
            'client_name' => 'Logistika MChJ', 'industry' => 'warehouse'], ['uz' => ['title' => 'T']], $this->admin);

        $this->assertNull($post->client_name);
        $this->assertNull($post->industry);
    }

    // ---- Pages --------------------------------------------------------------------------------------------------

    public function test_pages_are_found_only_when_published_and_complete(): void
    {
        $about = Page::factory()->key('about')->published()->translated(['uz', 'ru'])->create();
        $privacy = Page::factory()->key('privacy')->translated(['uz'])->create();
        $contacts = Page::factory()->key('contacts')->published()->translated(['uz'])->create();
        PageTranslation::factory()->for($contacts)->create(['locale' => 'ru', 'body' => null]);

        $pages = app(ShopPages::class);

        $this->assertTrue($pages->find('about', 'ru')?->is($about));
        $this->assertNull($pages->find('privacy', 'uz'), 'a hidden page is a 404');
        $this->assertNull($pages->find('contacts', 'ru'), 'an incomplete language is a 404');
        $this->assertNull($pages->find('unknown', 'uz'));
        $this->assertSame(['about', 'contacts'], $pages->footer('uz')->pluck('key')->all(), 'footer order is Page::KEYS');
        $this->assertSame(['about'], $pages->footer('ru')->pluck('key')->all());
        $this->assertNull($pages->privacyUrl('uz'), 'no dead link to a hidden privacy policy');

        $privacy->update(['status' => PageStatus::Published]);
        $this->assertSame('/ru/privacy', Page::query()->where('key', 'privacy')->first()->shopPath('ru'));
        $this->assertSame('/privacy', $pages->privacyUrl('uz'));
    }

    public function test_page_seeder_creates_the_fixed_set_once_and_never_overwrites(): void
    {
        $this->seed(WebsitePageSeeder::class);

        $this->assertSame(Page::KEYS, Page::query()->orderBy('id')->pluck('key')->all());
        $this->assertSame(PageStatus::Published, Page::query()->where('key', 'contacts')->first()->status);
        // User 2026-12-06: About, Delivery, Contacts and Career published; Warranty and Privacy hidden; all in uz / ru / en.
        $this->assertSame(PageStatus::Published, Page::query()->where('key', 'about')->first()->status);
        $this->assertSame(PageStatus::Hidden, Page::query()->where('key', 'warranty')->first()->status);
        $this->assertTrue(Page::query()->with('translations')->where('key', 'career')->first()->isCompleteIn('en'));
        $this->assertTrue(Page::query()->with('translations')->where('key', 'about')->first()->isCompleteIn('uz'));

        $about = Page::query()->where('key', 'about')->first();
        $about->translations()->where('locale', 'uz')->first()->update(['title' => 'Edited']);

        $this->seed(WebsitePageSeeder::class);

        $this->assertSame(6, Page::query()->count());
        $this->assertSame('Edited', $about->translations()->where('locale', 'uz')->value('title'));
    }

    public function test_demo_content_seeder_fills_slides_posts_and_pages(): void
    {
        Storage::fake('public');
        $this->seed(WebsitePageSeeder::class);
        $this->seed(WebsiteContentSeeder::class);

        $this->assertSame(4, app(BannerSlider::class)->placesUsed());
        $this->assertSame(9, Post::query()->count());
        $this->assertGreaterThan(0, app(PublishedPosts::class)->latest('ru')->count());
        $this->assertTrue(app(ShopPages::class)->find('about', 'ru') !== null);

        $this->seed(WebsiteContentSeeder::class);
        $this->assertSame(9, Post::query()->count(), 'a no-op once content exists');
    }

    // ---- Home badge tabs ------------------------------------------------------------------------------------------

    public function test_badge_tabs_show_visible_products_popular_first_at_most_twelve(): void
    {
        $quiet = Product::factory()->badge(ProductBadge::Hit)->create();
        $popular = Product::factory()->badge(ProductBadge::Hit)->create();
        Product::factory()->badge(ProductBadge::Hit)->draft()->create();
        Product::factory()->badge(ProductBadge::Hit)->create(['category_id' => Category::factory()->create(['is_active' => false])->id]);
        Product::factory()->count(13)->badge(ProductBadge::New)->create();

        $order = Order::factory()->create();
        OrderItem::factory()->count(3)->create(['order_id' => $order->id, 'product_id' => $popular->id]);
        OrderItem::factory()->create(['order_id' => Order::factory()->status(OrderStatus::Cancelled)->create()->id, 'product_id' => $quiet->id]);
        OrderItem::factory()->count(5)->create(['order_id' => Order::factory()->status(OrderStatus::Cancelled)->create()->id, 'product_id' => $quiet->id]);

        $tabs = app(HomeBadgeTabs::class)->tabs();

        $this->assertSame(['hit', 'new'], array_keys($tabs), 'the empty "recommended" tab is left out');
        $this->assertSame([$popular->id, $quiet->id], $tabs['hit']->pluck('id')->all());
        $this->assertCount(12, $tabs['new']);
        $this->assertNotNull($tabs['hit']->first()->shop_price ?? $tabs['hit']->first()->getAttributes()['shop_price'] ?? null);

        $summary = collect(app(HomeBadgeTabs::class)->summary())->mapWithKeys(fn (array $row): array => [$row['badge']->value => [$row['count'], $row['shown']]])->all();
        $this->assertSame(['hit' => [2, 2], 'new' => [13, 12], 'recommended' => [0, 0]], $summary);
    }

    public function test_no_badges_means_no_tabs(): void
    {
        Product::factory()->count(2)->create();

        $this->assertSame([], app(HomeBadgeTabs::class)->tabs());
    }

    // ---- Theme preview --------------------------------------------------------------------------------------------

    public function test_theme_preview_is_honoured_only_for_staff_with_website_view(): void
    {
        Setting::query()->create(['key' => 'shop.theme', 'value' => 'slate']);

        $this->get('/?theme_preview=charcoal')->assertOk()->assertSee('data-theme="slate"', false);

        $this->actingAs(User::factory()->create()->assignRole('sales-manager'))
            ->get('/?theme_preview=charcoal')->assertSee('data-theme="slate"', false);

        $this->actingAs($this->admin)->get('/?theme_preview=charcoal')->assertSee('data-theme="charcoal"', false);
        $this->actingAs($this->admin)->get('/?theme_preview=unknown')->assertSee('data-theme="slate"', false);

        $this->assertSame('slate', app(Storefront::class)->savedTheme(), 'a preview is never stored');
        $this->assertSame('slate', Setting::lookup('shop.theme'));
    }
}
