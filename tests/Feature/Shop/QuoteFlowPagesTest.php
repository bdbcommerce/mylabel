<?php

namespace Tests\Feature\Shop;

use App\Enums\OfferSource;
use App\Livewire\Shop\Quote;
use App\Livewire\Shop\QuoteHub;
use App\Livewire\Shop\RequestDetails;
use App\Livewire\Shop\RequestSent;
use App\Models\Offer;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Shop\QuoteList;
use App\Services\Shop\ShopLocale;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S4 storefront pages (user, 2026-10-31): "Add to quote" on cards, the product page, its phone bar and the SaaS
 * calculator (QuoteHub), the header counter, the Quote List page (qty stepper, remove, clear, price needed, SaaS line,
 * dropped notice, empty state), Request details (validation summary, delivery fields, honeypot, throttle, happy path →
 * draft offer) and the Sent screen; every page per language and never indexed.
 */
class QuoteFlowPagesTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private PriceType $client;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/quote-flow-pages-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        $this->seed(RolePermissionSeeder::class);
        Queue::fake();
        $this->client = PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->product = Product::factory()->create(['name' => 'Zebra ZD421t', 'base_price' => 1_000_000, 'vat_rate' => 12]);
        $this->product->prices()->create(['price_type_id' => $this->client->id, 'price' => 1_120_000]);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    private function quoteList(): QuoteList
    {
        return app(QuoteList::class);
    }

    public function test_the_hub_adds_a_product_and_tells_the_page_the_new_count(): void
    {
        Livewire::test(QuoteHub::class)
            ->dispatch('shop-quote-add', productId: $this->product->id, qty: 3)
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['ok'] === true
                && $params['count'] === 1
                && $params['ids'] === [$this->product->id]
                && $params['message'] === 'Taklif roʻyxatiga qoʻshildi: Zebra ZD421t')
            ->dispatch('shop-quote-add', productId: $this->product->id, qty: 2)
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['count'] === 1
                && str_starts_with($params['message'], 'Roʻyxatdagi miqdor oshirildi'));

        $this->assertSame(5, $this->quoteList()->summary()->lines[0]->qty);
    }

    public function test_price_on_request_products_can_be_added_and_unavailable_ones_are_refused(): void
    {
        $noPrice = Product::factory()->create(['base_price' => 0]);
        $archived = Product::factory()->archived()->create();

        Livewire::test(QuoteHub::class)
            ->dispatch('shop-quote-add', productId: $noPrice->id)
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['ok'] === true && $params['count'] === 1)
            ->dispatch('shop-quote-add', productId: $archived->id)
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['ok'] === false
                && $params['count'] === 1
                && $params['message'] === __('website.quote_list.errors.product_unavailable'))
            ->dispatch('shop-quote-add', productId: $noPrice->id, qty: 10_000)
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['ok'] === false);

        $this->assertTrue($this->quoteList()->summary()->lines[0]->needsPrice());
    }

    public function test_the_hub_adds_the_chosen_saas_configuration_once(): void
    {
        $saas = Product::factory()->saas()->create(['name' => 'Bulutli VPS']);

        Livewire::test(QuoteHub::class)
            ->dispatch('shop-quote-add-saas', productId: $saas->id, values: ['vcpu' => 4, 'ram' => 8, 'backup' => true, 'os' => 'linux'], months: 1)
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['ok'] === true && $params['count'] === 1)
            ->dispatch('shop-quote-add-saas', productId: $saas->id, values: ['vcpu' => 4, 'ram' => 8, 'backup' => true, 'os' => 'linux'], months: 1)
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['count'] === 1
                && str_starts_with($params['message'], 'Bu konfiguratsiya roʻyxatda allaqachon bor'))
            ->dispatch('shop-quote-add-saas', productId: $saas->id, values: ['vcpu' => 99], months: 1)
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['ok'] === false);

        $line = $this->quoteList()->summary()->lines[0];
        $this->assertTrue($line->isSaas());
        $this->assertSame(['vcpu' => 4, 'ram' => 8, 'backup' => true, 'os' => 'linux'], $line->saasValues);
    }

    public function test_cards_and_the_product_page_offer_add_to_quote_and_the_header_counts_lines(): void
    {
        $saas = Product::factory()->saas()->create();

        $this->get(route('shop.category', $this->product->category))->assertOk()
            ->assertSee('data-shop-add-to-quote="'.$this->product->id.'"', false)
            ->assertSee('@click="$store.quote.add(quoteId, 1)"', false)
            ->assertSee('Taklifga qoʻshish');
        $this->get(route('shop.category', $saas->category))->assertOk()
            ->assertSee('data-card-calc', false)
            ->assertDontSee('data-shop-add-to-quote="'.$saas->id.'"', false);

        $this->quoteList()->add($this->product->id, 2);

        $html = $this->get(route('shop.product', $this->product))->assertOk()
            ->assertSee('data-shop-buy-qty', false)
            ->getContent();

        $this->assertStringContainsString('data-quote="{&quot;count&quot;:1,&quot;ids&quot;:['.$this->product->id.']}"', $html);
        $this->assertMatchesRegularExpression('#data-quote-count\s+:data-zero[^>]*>1</span>#', $html);
        $this->assertStringContainsString(', 1 ta qator', $html);
        // "In your list" is rendered by the server (shown), and the phone Quote List bar is off on product pages.
        $this->assertMatchesRegularExpression('#<p class="in-quote" x-show="\$store.quote.has\(quoteId\)"\s+data-shop-in-quote>#', $html);
        $this->assertStringContainsString('data-quote-bar-off', $html);

        $home = $this->get(route('shop.home'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-quote-bar-off', $home);
        $this->assertStringContainsString('data-shop-quote-bar', $home);
        $this->assertStringContainsString('href="'.route('shop.quote').'" data-shop-quote-link', $home);
    }

    public function test_the_quote_pages_exist_in_every_language_and_are_never_indexed(): void
    {
        $this->quoteList()->add($this->product->id);

        foreach (['uz' => '/quote', 'ru' => '/ru/quote', 'en' => '/en/quote'] as $locale => $path) {
            $this->assertSame(url($path), ShopLocale::url('shop.quote', [], $locale));
            $this->assertSame(url($path.'/request'), ShopLocale::url('shop.quote.request', [], $locale));
            $this->assertSame(url($path.'/sent'), ShopLocale::url('shop.quote.sent', [], $locale));

            foreach (['shop.quote', 'shop.quote.request'] as $name) {
                $this->get(ShopLocale::url($name, [], $locale))
                    ->assertOk()
                    ->assertHeader('X-Robots-Tag', 'noindex')
                    ->assertSee('<meta name="robots" content="noindex, follow">', false)
                    ->assertDontSee('rel="alternate" hreflang', false)
                    ->assertSee('<html lang="'.$locale.'"', false);
            }
        }

        $this->get('/ru/quote')->assertSee('Список для КП')->assertSee('Далее: данные запроса');
        $this->get('/en/quote/request')->assertSee('Request details')->assertSee('Send the request');
        $this->get('/uz/quote')->assertNotFound();
    }

    public function test_the_quote_list_shows_lines_estimate_price_needed_and_saas_configuration(): void
    {
        $noPrice = Product::factory()->create(['name' => 'Maxsus kiosk', 'base_price' => 0]);
        $saas = Product::factory()->saas()->create(['name' => 'Bulutli VPS']);
        $this->quoteList()->add($this->product->id, 2);
        $this->quoteList()->add($noPrice->id);
        $this->quoteList()->addSaas($saas->id, ['vcpu' => 4], 1);
        $summary = $this->quoteList()->summary();

        $html = $this->get(route('shop.quote'))->assertOk()->getContent();

        $this->assertStringContainsString('Bu savat emas — toʻlov olinmaydi.', $html);
        $this->assertStringContainsString("2\u{00A0}240\u{00A0}000 soʻm", $html);
        $this->assertStringContainsString('data-quote-price-needed', $html);
        $this->assertStringContainsString('Narx kerak', $html);
        $this->assertStringContainsString(e($summary->lines[2]->configuration), $html);
        $this->assertStringContainsString('Kalkulyatorda oʻzgartirish', $html);
        $this->assertStringContainsString('Taxminiy jami', $html);
        $this->assertStringContainsString('<span class="est-tag">taxminiy</span>', $html);
        $this->assertMatchesRegularExpression('#data-quote-total>'.preg_quote(__('shop.money', ['amount' => number_format($summary->total, 0, '', "\u{00A0}")]), '#').'<#u', $html);
        $this->assertStringContainsString('aria-current="step"', $html);
        $this->assertStringContainsString('href="'.route('shop.quote.request').'" data-quote-continue', $html);
        // The phone Quote List bar is off on the flow pages.
        $this->assertStringContainsString('data-quote-bar-off', $html);
    }

    public function test_the_stepper_changes_quantity_within_1_to_9999_and_reports_bad_values(): void
    {
        $key = $this->quoteList()->add($this->product->id, 2);

        $page = Livewire::test(Quote::class)
            ->assertSet("quantities.{$key}", 2)
            ->call('increment', $key)
            ->assertSet("quantities.{$key}", 3)
            ->assertDispatched('shop-quote-updated')
            ->call('decrement', $key)
            ->call('decrement', $key)
            ->call('decrement', $key)
            ->assertSet("quantities.{$key}", 1)
            ->set("quantities.{$key}", '250')
            ->call('saveQty', $key)
            ->assertSet("quantities.{$key}", 250)
            ->assertSet('lineError', null);

        $page->set("quantities.{$key}", '10000')
            ->call('saveQty', $key)
            ->assertSet("quantities.{$key}", 250)
            ->assertSet('lineError.key', $key)
            ->assertSee('data-quote-qty-error', false)
            ->assertSee('aria-invalid="true" aria-describedby="qty-err-'.$key.'"', false);

        $page->set("quantities.{$key}", 'abc')->call('saveQty', $key)->assertSet('lineError.key', $key);

        $this->assertSame(250, $this->quoteList()->summary()->lines[0]->qty);
    }

    public function test_remove_and_clear_empty_the_list_and_tell_the_header(): void
    {
        $other = Product::factory()->create(['name' => 'Honeywell 1470g']);
        $key = $this->quoteList()->add($this->product->id);
        $this->quoteList()->add($other->id);

        Livewire::test(Quote::class)
            ->call('remove', $key, 'Zebra ZD421t')
            ->assertSet('status', 'Roʻyxatdan olib tashlandi: Zebra ZD421t')
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['count'] === 1)
            ->assertDispatched('shop-quote-focus-title')
            ->assertSee('data-quote-clear', false)
            ->assertSee('role="alertdialog"', false)
            ->assertDontSee('confirm(', false)
            ->call('clear')
            ->assertDispatched('shop-quote-updated', fn (string $name, array $params): bool => $params['count'] === 0)
            ->assertSee('data-shop-quote-empty', false)
            ->assertSee('Roʻyxat hozircha boʻsh');

        $this->assertTrue($this->quoteList()->isEmpty());
    }

    public function test_products_no_longer_shown_are_dropped_with_a_notice(): void
    {
        $gone = Product::factory()->create(['name' => 'Eski printer']);
        $this->quoteList()->add($this->product->id);
        $this->quoteList()->add($gone->id);
        $gone->delete();

        Livewire::test(Quote::class)
            ->assertSee('data-shop-quote-dropped', false)
            ->assertSee('Eski printer')
            ->call('increment', $this->quoteList()->summary()->lines[0]->key)
            ->assertSee('Eski printer');

        $this->assertSame(1, $this->quoteList()->count());
    }

    public function test_the_empty_list_page_and_request_page_redirect(): void
    {
        $this->get(route('shop.quote'))->assertOk()->assertSee('data-shop-quote-empty', false)->assertSee('Katalogga oʻtish');
        $this->get(route('shop.quote.request'))->assertRedirect(route('shop.quote'));
        $this->get(route('shop.quote.sent'))->assertRedirect(route('shop.quote'));
    }

    public function test_request_details_shows_an_error_summary_linked_to_the_fields(): void
    {
        $this->quoteList()->add($this->product->id);

        Livewire::test(RequestDetails::class)
            ->set('phone', '12345')
            ->set('stir', '1234')
            ->call('submit')
            ->assertHasErrors(['name', 'phone', 'stir', 'delivery', 'consent'])
            ->assertDispatched('shop-request-errors')
            ->assertSee('id="rq-errors" role="alert" tabindex="-1"', false)
            ->assertSee('href="#rq-name"', false)
            ->assertSee('href="#rq-phone"', false)
            ->assertSee('href="#rq-stir"', false)
            ->assertSee('href="#rq-delivery-address"', false)
            ->assertSee('href="#rq-consent"', false)
            ->assertSeeHtmlInOrder(['id="rq-phone"', 'aria-invalid="true"', 'aria-describedby="rq-phone-hint rq-phone-err"'])
            ->assertSee('id="rq-phone-err"', false);

        $this->assertSame(0, Offer::count());
    }

    public function test_request_details_shows_region_and_address_only_for_delivery_and_the_pickup_address(): void
    {
        Setting::create(['key' => 'company', 'value' => ['address' => 'Toshkent, Chilonzor 9']]);
        $this->quoteList()->add($this->product->id);

        $page = Livewire::test(RequestDetails::class)
            ->assertSee('placeholder="+998 90 123 45 67"', false)
            ->assertSee('Toshkent, Chilonzor 9')
            ->assertDontSee('data-shop-address-fields', false)
            ->assertSee('class="hp-field" aria-hidden="true"', false)
            ->assertSee('tabindex="-1" autocomplete="off"', false);

        $page->set('delivery', 'address')
            ->assertSee('data-shop-address-fields', false)
            ->assertSee('Toshkent shahri')
            ->assertSee('Qoraqalpogʻiston Respublikasi');

        $page->set('delivery', 'address')->set('name', 'Aziz')->set('phone', '+998901234567')->set('consent', true)
            ->call('submit')
            ->assertHasErrors(['region', 'address'])
            ->assertSee('href="#rq-region"', false);

        $page->set('delivery', 'pickup')->assertDontSee('data-shop-address-fields', false)->assertSee('data-shop-pickup-note', false);
    }

    public function test_a_complete_request_creates_a_draft_offer_and_shows_the_sent_screen(): void
    {
        $noPrice = Product::factory()->create(['base_price' => 0]);
        $this->quoteList()->add($this->product->id, 2);
        $this->quoteList()->add($noPrice->id);

        Livewire::test(RequestDetails::class)
            ->set('name', 'Aziz Karimov')
            ->set('phone', '+998 90 123 45 67')
            ->set('company_name', 'Yangi Savdo MChJ')
            ->set('delivery', 'address')
            ->set('region', 'samarkand')
            ->set('address', 'Registon 1')
            ->set('contact_preference', 'telegram')
            ->set('note', 'Tezroq')
            ->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('shop.quote.sent'));

        $offer = Offer::sole();
        $this->assertSame(OfferSource::Website, $offer->source);
        $this->assertTrue($this->quoteList()->isEmpty());

        $html = $this->get(route('shop.quote.sent'))->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee('<meta name="robots" content="noindex, follow">', false)
            ->assertSee('Soʻrovingiz yuborildi')
            ->assertSee($offer->number)
            ->assertSee("2\u{00A0}240\u{00A0}000 soʻm")
            ->assertSee('Keyin nima boʻladi')
            ->getContent();

        $this->assertMatchesRegularExpression('#data-shop-sent-lines>2 ta qator<#u', $html);
        $this->assertMatchesRegularExpression('#data-shop-sent-price-needed>1 ta qator<#u', $html);
        $this->assertSame(3, substr_count($html, '<h3>'), 'Three "what happens next" steps.');
        $this->assertStringNotContainsString('/offer/', $html);
        $this->assertStringNotContainsString('t.me/', $html);
    }

    public function test_the_honeypot_gets_a_fake_success_and_nothing_is_saved(): void
    {
        $this->quoteList()->add($this->product->id);

        Livewire::test(RequestDetails::class)
            ->set('name', 'Bot')
            ->set('phone', '+998901234567')
            ->set('delivery', 'pickup')
            ->set('consent', true)
            ->set('website', 'http://spam.example')
            ->call('submit')
            ->assertRedirect(route('shop.quote.sent'));

        $this->assertSame(0, Offer::count());
        $this->get(route('shop.quote.sent'))->assertOk()->assertSee('Soʻrovingiz yuborildi');
    }

    public function test_too_many_requests_show_the_throttle_message_with_the_shop_phone(): void
    {
        $this->quoteList()->add($this->product->id);
        $phone = '998901234567';

        for ($i = 0; $i < 3; $i++) {
            RateLimiter::hit('quote-request:phone:'.$phone, 3600);
        }

        Livewire::test(RequestDetails::class)
            ->set('name', 'Aziz')
            ->set('phone', '+'.$phone)
            ->set('delivery', 'agree')
            ->set('consent', true)
            ->call('submit')
            ->assertHasErrors(['throttle'])
            ->assertSee('id="rq-errors" role="alert"', false)
            ->assertSee('href="tel:+', false);

        $this->assertSame(0, Offer::count());
    }

    public function test_the_sent_page_reads_the_last_result_in_the_visitors_language(): void
    {
        session()->put(RequestDetails::SESSION_KEY, [
            'offer_number' => 'TK-2026-000148', 'total' => 1_120_000, 'vat_total' => 120_000,
            'line_count' => 1, 'price_needed_count' => 0, 'dropped' => ['Eski printer'],
        ]);

        Livewire::test(RequestSent::class)->assertSee('TK-2026-000148')->assertSee('Eski printer')->assertDontSee('data-shop-sent-price-needed', false);

        $this->get('/ru/quote/sent')->assertOk()->assertSee('Запрос отправлен')->assertSee('TK-2026-000148');
        $this->get('/en/quote/sent')->assertOk()->assertSee('Your request has been sent')->assertSee('What happens next');
    }
}
