<?php

namespace Tests\Feature\Shop;

use App\Models\PriceType;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Shop\QuoteList;
use App\Services\Shop\ShopLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * S4b compact header (user, 2026-11-03): one row (logo, Katalog with its word, search, icon buttons), the icon buttons
 * named by aria-label / sr-only text with a tooltip, Quote List and Compare keep their counts, Call is a tel: link with
 * the number as text (shown from 1280px) and the working hours in its tooltip. S5: "Get a quote" opens the
 * commercial-offer modal, and the focus order follows the screen at both widths (two icon groups, one shown at a time).
 */
class ShopHeaderTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-header-vite.hot');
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

    public function test_the_header_is_one_row_with_the_shell_hooks_in_reading_order(): void
    {
        $html = $this->get(route('shop.home'))->assertOk()->getContent();
        $header = $this->header($html);

        $this->assertStringNotContainsString('hdr-b', $html);
        $this->assertStringContainsString('<header class="hdr" x-ref="searchRow" data-shop-header>', $header);
        $this->assertSame(1, substr_count($header, 'class="wrap hdr-in"'));

        $this->assertMatchesRegularExpression('#x-ref="catalogButton" data-shop-catalog-toggle[^>]*aria-controls="shop-catalog">#', $header);
        $this->assertMatchesRegularExpression('#x-ref="menuButton"[^>]*aria-controls="shop-menu">#', $header);

        // Phones (<901px, S5): the top line first — logo, Call, Quote List, Menu — then Katalog and search.
        $top = $this->group($header, 'top');
        $this->assertInOrder($header, ['class="logo"', 'data-shop-header-group="top"', 'data-shop-header-call="top"', 'data-shop-quote-link', 'x-ref="menuButton"',
            'data-shop-catalog-toggle', '<span>Katalog</span>', 'id="shop-search"']);
        $this->assertStringNotContainsString('data-shop-open="offer"', $top);
        $this->assertStringNotContainsString('data-shop-compare-link', $top);

        // From 901px: logo, Katalog, search, Get a quote, Call, Quote List, Compare (the top group is hidden there).
        $main = $this->group($header, 'main');
        $this->assertInOrder($header, ['class="logo"', 'data-shop-catalog-toggle', 'id="shop-search"', 'data-shop-header-group="main"']);
        $this->assertInOrder($main, ['data-shop-open="offer"', 'data-shop-header-call="main"', 'data-shop-quote-link', 'data-shop-compare-link']);
        $this->assertStringNotContainsString('menuButton', $main);

        // Only one group is ever displayed (CSS), so nothing is read or reached twice.
        $css = File::get(resource_path('css/shop.css'));
        $this->assertStringContainsString('.hdr-acts-main { display: none; }', $css);
        $this->assertMatchesRegularExpression('#@media \(min-width: 901px\) \{[^@]*\.hdr-acts-top \{ display: none; \}\s*\.hdr-acts-main \{ display: flex; \}#', $css);
    }

    /**
     * @param  list<string>  $needles
     */
    private function assertInOrder(string $haystack, array $needles): void
    {
        $positions = array_map(fn (string $needle): int|false => strpos($haystack, $needle), $needles);
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    private function group(string $header, string $name): string
    {
        $start = strpos($header, 'data-shop-header-group="'.$name.'"');
        $this->assertNotFalse($start);

        return substr($header, $start, strpos($header, '</div>', $start) - $start);
    }

    #[DataProvider('locales')]
    public function test_icon_buttons_are_named_and_have_tooltips_in_each_language(string $locale): void
    {
        $header = $this->header($this->get(ShopLocale::url('shop.home', [], $locale))->assertOk()->getContent());
        $phone = '+998 71 200 00 00';

        // Get a quote (S5): opens the commercial-offer dialog; named by aria-label, its tooltip repeats the name.
        $this->assertMatchesRegularExpression(
            '#<button type="button" class="hdr-ic has-tip hdr-offer" aria-label="'.preg_quote(e(trans('shop.cta.offer', [], $locale)), '#').'" aria-haspopup="dialog"\s+aria-controls="shop-offer-modal" data-shop-open="offer">#',
            $header,
        );
        $this->assertStringContainsString('<span class="tip" aria-hidden="true">'.e(trans('shop.cta.offer', [], $locale)).'</span>', $header);
        $this->assertStringNotContainsString('aria-disabled', $header);

        // Call: a working tel: link; the name contains the visible number; the hours are the tooltip + description.
        $this->assertStringContainsString('href="tel:+998712000000" aria-label="'.e(trans('shop.header.call', ['phone' => $phone], $locale)).'"', $header);
        $this->assertStringContainsString('aria-describedby="hdr-tip-hours" data-shop-header-call="main"', $header);
        $this->assertSame(2, substr_count($header, 'href="tel:+998712000000" aria-label="'.e(trans('shop.header.call', ['phone' => $phone], $locale)).'"'));
        $this->assertStringContainsString('<span class="hdr-tel-num" aria-hidden="true">'.$phone.'</span>', $header);
        $this->assertStringContainsString('<strong>'.e(trans('shop.header.call_tip', [], $locale)).'</strong><span id="hdr-tip-hours">'.e(trans('shop.hours', [], $locale)).'</span>', $header);

        // Quote List and Compare: sr-only names + counts, visible tooltips hidden from screen readers.
        foreach (['shop.quote.list', 'shop.compare'] as $key) {
            $label = e(trans($key, [], $locale));
            $this->assertStringContainsString('<span class="sr-only">'.$label.'</span>', $header);
            $this->assertStringContainsString('<span class="tip" aria-hidden="true">'.$label.'</span>', $header);
        }
        $this->assertStringContainsString('x-text="$store.compare.countLabel()"', $header);

        // Every tooltip is aria-hidden; no visible text label on an icon button but the phone number.
        $this->assertSame(substr_count($header, 'class="tip"'), substr_count($header, 'class="tip" aria-hidden="true"'));
        $this->assertSame(4, substr_count($header, 'class="tip" aria-hidden="true"'));
        $this->assertStringNotContainsString('class="tip"', $this->group($header, 'top'));
        $this->assertStringNotContainsString(e(trans('shop.cta.call', [], $locale)), $header);
    }

    public function test_the_call_link_follows_the_company_phone(): void
    {
        Setting::create(['key' => 'company', 'value' => ['phone' => '998712004545']]);

        $header = $this->header($this->get(ShopLocale::url('shop.home', [], 'ru'))->assertOk()->getContent());

        $this->assertSame(2, substr_count($header, 'href="tel:+998712004545" aria-label="Позвонить: +998 71 200 45 45"'));
    }

    public function test_the_quote_list_badge_counts_lines_and_the_compare_badge_starts_empty(): void
    {
        $client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $products = Product::factory()->count(2)->create(['base_price' => 1_000_000, 'vat_rate' => 12]);
        $products->each(fn (Product $product) => $product->prices()->create(['price_type_id' => $client->id, 'price' => 1_120_000]));

        $empty = $this->header($this->get(ShopLocale::url('shop.home', [], 'en'))->assertOk()->getContent());
        $this->assertMatchesRegularExpression('#data-quote-count\s+data-zero\s+:data-zero="\$store.quote.count === 0"\s+x-text="\$store.quote.count" aria-hidden="true">0</span>#', $empty);
        $this->assertStringContainsString('x-text="$store.quote.itemsLabel()">, empty</span>', $empty);
        $this->assertMatchesRegularExpression('#data-compare-count\s+data-zero\s+:data-zero="\$store.compare.items.length === 0"\s+x-text="\$store.compare.items.length" aria-hidden="true">0</span>#', $empty);

        app(QuoteList::class)->add($products[0]->id, 3);
        app(QuoteList::class)->add($products[1]->id, 1);

        $filled = $this->header($this->get(ShopLocale::url('shop.home', [], 'en'))->assertOk()->getContent());
        $this->assertMatchesRegularExpression('#data-quote-count\s+:data-zero="\$store.quote.count === 0"\s+x-text="\$store.quote.count" aria-hidden="true">2</span>#', $filled);
        $this->assertStringContainsString('x-text="$store.quote.itemsLabel()">, 2 items</span>', $filled);
    }

    public function test_the_quote_list_icon_is_marked_current_on_the_quote_list_page(): void
    {
        $this->assertSame(2, preg_match_all('#data-shop-quote-link\s+aria-current="page"#', $this->header($this->get(route('shop.quote'))->assertOk()->getContent())));
        $this->assertStringNotContainsString('aria-current="page"', $this->header($this->get(route('shop.home'))->assertOk()->getContent()));
    }

    private function header(string $html): string
    {
        $start = strpos($html, '<header class="hdr"');
        $this->assertNotFalse($start, 'The page has no shop header.');

        return substr($html, $start, strpos($html, '</header>', $start) - $start);
    }
}
