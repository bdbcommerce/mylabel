<?php

namespace Tests\Feature\Shop;

use App\Enums\ProductStatus;
use App\Livewire\Shop\Category as CategoryPage;
use App\Models\Category;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Warehouse;
use App\Services\Pricing\SaasCalculator;
use App\Services\Shop\ShopLocale;
use App\Services\Shop\Storefront;
use Database\Seeders\SampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * S3 SaaS calculator on the shop (user, 2026-10-31): the product-page calculator for calculable SaaS products (the
 * three seeded ones, in uz/ru/en), rendered with the server's default quote; Call as the main button; "from X / oy"
 * on cards and the product header; the home banner (featured product config shop.saas_banner_sku) and the SaaS
 * category strip with their show/hide rules; servers and SaaS products without rates stay as before.
 */
class SaasCalculatorPageTest extends TestCase
{
    use RefreshDatabase;

    /** The seeded default monthly prices (default configuration, 1 month). */
    private const SEEDED_FROM = ['SAAS-VPS' => 286_000, 'SAAS-1C' => 590_000, 'SAAS-BKP' => 180_000];

    private string $hotFile;

    private Category $saasRoot;

    private Category $vpsCategory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/saas-calculator-page-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => Warehouse::factory()->create()->id]);

        $this->saasRoot = Category::factory()->create(['name' => 'SaaS bulut', 'slug' => 'saas', 'icon' => SaasCalculator::CATEGORY_ICON]);
        $this->vpsCategory = Category::factory()->childOf($this->saasRoot)->create(['name' => 'Bulutli VPS', 'slug' => 'cloud-servers', 'icon' => SaasCalculator::CATEGORY_ICON]);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_the_calculator_is_on_every_seeded_saas_product_in_every_language_with_the_default_quote(): void
    {
        $calculator = app(SaasCalculator::class);

        foreach (self::SEEDED_FROM as $sku => $monthly) {
            $product = $this->seededProduct($sku);

            foreach (['uz', 'ru', 'en'] as $locale) {
                $html = $this->get(ShopLocale::url('shop.product', [$product], $locale))->assertOk()->getContent();
                app()->setLocale($locale);
                $payload = $calculator->shopPayload($product, $locale);
                $money = __('shop.money', ['amount' => number_format($monthly, 0, '', "\u{00A0}")]);

                $this->assertStringContainsString('data-shop-saas-calc', $html, "{$sku} {$locale}");
                $this->assertSame($monthly, $payload['quote']['monthly_price'], "{$sku} default monthly");
                $this->assertSame($money, $this->text($html, 'data-saas-monthly'), "{$sku} {$locale} monthly");
                $this->assertSame(__('shop.money', ['amount' => number_format($payload['quote']['total'], 0, '', "\u{00A0}")]), $this->text($html, 'data-saas-total'));
                $this->assertSame(__('shop.money', ['amount' => number_format($payload['quote']['vat_amount'], 0, '', "\u{00A0}")]), $this->text($html, 'data-saas-vat'));
                $this->assertSame($payload['quote']['configuration'], $this->text($html, 'data-saas-config'), "{$sku} {$locale} configuration");

                foreach ($payload['resources'] as $resource) {
                    $this->assertStringContainsString('data-saas-resource="'.$resource['key'].'"', $html);
                    $this->assertStringContainsString(e($resource['label']), $html);
                }
                $this->assertStringContainsString('<legend class="sc-label">'.__('shop.saas.period').'</legend>', $html);
                $this->assertStringContainsString(__('shop.saas.calc_title'), $html);
            }
        }
    }

    public function test_the_rendered_controls_start_at_the_server_default(): void
    {
        $product = $this->seededProduct('SAAS-VPS');
        $quote = app(SaasCalculator::class)->defaultQuote($product);
        $html = $this->get(route('shop.product', $product))->assertOk()->getContent();

        // Ranges: slider and number box at the default value.
        $this->assertMatchesRegularExpression('#id="sc-vcpu-r" min="1" max="32" step="1"\s+value="2"#', $html);
        $this->assertMatchesRegularExpression('#id="sc-ram-n" value="4"#', $html);
        $this->assertMatchesRegularExpression('#id="sc-ssd-n" value="80"#', $html);
        // Toggle off, Linux chosen, 1 month chosen.
        $this->assertDoesNotMatchRegularExpression('#id="sc-backup"[^>]*checked#', $html);
        $this->assertMatchesRegularExpression('#value="linux" x-model="values\[[^\]]+\]" checked#', $html);
        $this->assertMatchesRegularExpression('#name="sc-period" value="1" x-model.number="months" checked#', $html);
        $this->assertDoesNotMatchRegularExpression('#name="sc-period" value="12" x-model.number="months" checked#', $html);
        // No preset is pressed for the default configuration; the presets that fit are offered.
        $this->assertStringContainsString('data-saas-preset="office"', $html);
        $this->assertStringNotContainsString('aria-pressed="true" :aria-pressed="isPreset', $html);

        // The browser starts from exactly the server's values.
        preg_match("#x-data=\"shopSaasCalc\(JSON\.parse\('(.+?)'\)\)\" @shop-saas-add\.window=\"addToQuote\(\)\" data-shop-saas-calc#s", $html, $match);
        $config = json_decode(json_decode('"'.$match[1].'"', flags: JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($product->id, $config['productId']);
        $this->assertSame($quote->values, $config['values']);
        $this->assertSame(1, $config['months']);
        $this->assertSame(['vcpu', 'ram', 'ssd', 'backup', 'os'], array_column($config['resources'], 'key'));
    }

    /**
     * The figures the browser calculator showed for hand-picked configurations (manual check, 360 and 1280 px) are
     * exactly SaasCalculator::quote(): monthly price, period total, VAT and configuration text.
     */
    public function test_hand_picked_browser_configurations_match_the_server_quote(): void
    {
        $cases = [
            ['SAAS-VPS', ['vcpu' => 4, 'ram' => 16, 'ssd' => 160, 'backup' => true, 'os' => 'win'], 12, 910_800, 10_929_600, 1_171_029, 'uz', '4 vCPU · 16 GB RAM · 160 GB SSD · Backup · Windows Server · 12 oy (−10%)'],
            ['SAAS-VPS', ['vcpu' => 4, 'ram' => 16, 'ssd' => 200, 'backup' => true, 'os' => 'win'], 6, 1_007_000, 6_042_000, 647_357, 'uz', '4 vCPU · 16 GB RAM · 200 GB SSD · Backup · Windows Server · 6 oy (−5%)'],
            ['SAAS-VPS', ['vcpu' => 4, 'ram' => 16, 'ssd' => 200, 'backup' => true, 'os' => 'win'], 12, 954_000, 11_448_000, 1_226_571, 'uz', null],
            ['SAAS-VPS', ['vcpu' => 2, 'ram' => 4, 'ssd' => 60, 'backup' => false, 'os' => 'linux'], 1, 262_000, 262_000, 28_071, 'uz', '2 vCPU · 4 GB RAM · 60 GB SSD · Linux · 1 oy'],
            ['SAAS-VPS', ['vcpu' => 3, 'ram' => 4, 'ssd' => 80, 'backup' => true, 'os' => 'linux'], 1, 391_000, 391_000, 41_893, 'uz', null],
            ['SAAS-VPS', ['vcpu' => 32, 'ram' => 128, 'ssd' => 2000, 'backup' => true, 'os' => 'linux'], 1, 7_100_000, 7_100_000, 760_714, 'uz', "32 vCPU · 128 GB RAM · 2\u{00A0}000 GB SSD · Backup · Linux · 1 oy"],
            ['SAAS-VPS', ['vcpu' => 1], 1, 241_000, 241_000, 25_821, 'ru', '1 vCPU · 4 ГБ ОЗУ · 80 ГБ SSD · Linux · 1 мес.'],
            ['SAAS-1C', ['users' => 12, 'bases' => 3, 'disk' => 100, 'backup' => true], 6, 1_372_750, 8_236_500, 882_482, 'uz', '12 foydalanuvchi · 3 baza · 100 GB Disk · Backup · 6 oy (−5%)'],
            ['SAAS-1C', ['users' => 12, 'bases' => 3, 'disk' => 100, 'backup' => false], 12, 1_255_500, 15_066_000, 1_614_214, 'uz', null],
            ['SAAS-1C', ['users' => 1, 'bases' => 1, 'disk' => 10, 'backup' => false], 1, 145_000, 145_000, 15_536, 'uz', '1 foydalanuvchi · 1 baza · 10 GB Disk · 1 oy'],
            ['SAAS-1C', ['users' => 21, 'bases' => 2], 12, 1_930_500, 23_166_000, 2_482_071, 'ru', '21 пользователь · 2 базы · 20 ГБ Диск · Бэкап · 12 мес. (−10%)'],
            ['SAAS-1C', ['users' => 22, 'bases' => 5], 12, 2_110_500, 25_326_000, 2_713_500, 'en', '22 users · 5 databases · 20 GB Disk · Backup · 12 months (−10%)'],
            ['SAAS-BKP', ['storage' => 1000, 'retention' => '30d'], 12, 846_000, 10_152_000, 1_087_714, 'uz', "1\u{00A0}000 GB Zaxira hajmi · 30 kun · 12 oy (−10%)"],
            ['SAAS-BKP', ['storage' => 5000, 'retention' => '90d'], 12, 4_131_000, 49_572_000, 5_311_286, 'uz', null],
            ['SAAS-BKP', ['storage' => 50, 'retention' => '7d'], 1, 45_000, 45_000, 4_821, 'uz', '50 GB Zaxira hajmi · 7 kun · 1 oy'],
        ];
        $products = [];
        $calculator = app(SaasCalculator::class);

        foreach ($cases as [$sku, $values, $months, $monthly, $total, $vat, $locale, $text]) {
            $products[$sku] ??= $this->seededProduct($sku, Category::factory()->childOf($this->saasRoot)->create(['icon' => SaasCalculator::CATEGORY_ICON]));
            $quote = $calculator->quote($products[$sku], $values, $months);

            $this->assertSame([$monthly, $total, $vat], [$quote->monthlyPrice, $quote->total, $quote->vatAmount], "{$sku} ".json_encode($values)." {$months}");
            if ($text !== null) {
                $this->assertSame($text, $quote->configurationText($locale));
            }
        }
    }

    public function test_a_preset_and_period_in_the_url_are_applied_on_the_server_and_bad_values_are_ignored(): void
    {
        $product = $this->seededProduct('SAAS-VPS');

        $html = $this->get(route('shop.product', $product).'?preset=one_c_10&months=12')->assertOk()->getContent();
        $this->assertSame("954\u{00A0}000 soʻm", $this->text($html, 'data-saas-monthly'));
        $this->assertSame("11\u{00A0}448\u{00A0}000 soʻm", $this->text($html, 'data-saas-total'));
        $this->assertSame('4 vCPU · 16 GB RAM · 200 GB SSD · Backup · Windows Server · 12 oy (−10%)', $this->text($html, 'data-saas-config'));
        $this->assertMatchesRegularExpression('#data-saas-preset="one_c_10"\s+aria-pressed="true"#', $html);
        $this->assertMatchesRegularExpression('#name="sc-period" value="12" x-model.number="months" checked#', $html);
        $this->assertStringContainsString("954\u{00A0}000 soʻm / oy", $this->between($html, 'data-shop-pdp-bar', '</a>'));

        $office = $this->get(route('shop.product', $product).'?months=6&preset=office')->assertOk()->getContent();
        $this->assertSame("328\u{00A0}700 soʻm", $this->text($office, 'data-saas-monthly'));
        $this->assertSame(328_700, app(SaasCalculator::class)->quote($product, ['backup' => true], 6)->monthlyPrice);
        $months = $this->get(route('shop.product', $product).'?months=12')->assertOk()->getContent();
        $this->assertSame("257\u{00A0}400 soʻm", $this->text($months, 'data-saas-monthly'), 'A period alone applies too.');

        foreach (['?preset=nope&months=7', '?months=12abc', '?months=-1'] as $query) {
            $html = $this->get(route('shop.product', $product).$query)->assertOk()->getContent();
            $this->assertSame("286\u{00A0}000 soʻm", $this->text($html, 'data-saas-monthly'), $query);
        }
    }

    public function test_the_card_amount_never_breaks_and_the_per_month_part_may_wrap(): void
    {
        $this->seededProduct('SAAS-1C');
        $html = $this->get(ShopLocale::url('shop.category', [$this->vpsCategory], 'en'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<span class="price-val"><span class="price-amt" data-shop-price>from UZS 590\x{00A0}000</span>(<!--.*?-->)*<span class="price-per"> / month</span>#u', $html);
        $css = File::get(resource_path('css/shop.css'));
        $this->assertMatchesRegularExpression('#\.price-val \{[^}]*white-space: normal;#', $css);
        $this->assertStringContainsString('.price-amt { white-space: nowrap; }', $css);
    }

    /**
     * S4: "Add to quote" replaces Call on the buy box, the calculator summary and the phone bar; the buy box and bar
     * ask the calculator (event shop-saas-add) so the line carries the chosen configuration.
     */
    public function test_add_to_quote_is_the_main_button_and_the_phone_bar_shows_the_monthly_price(): void
    {
        $product = $this->seededProduct('SAAS-VPS');
        $phone = app(Storefront::class)->phoneDigits();
        $html = $this->get(route('shop.product', $product))->assertOk()->getContent();

        $buyBox = $this->between($html, 'data-shop-buy-box', 'class="facts"');
        $this->assertStringContainsString('data-shop-add-to-quote="'.$product->id.'"', $buyBox);
        $this->assertStringContainsString('@click="$dispatch(\'shop-saas-add\')"', $buyBox);
        $this->assertSame(1, substr_count($buyBox, 'btn-primary'), 'Add to quote is the only main button.');
        $this->assertStringNotContainsString('data-shop-main-call', $html);
        $this->assertStringContainsString('href="#shop-sec-calc"', $buyBox);
        $this->assertStringContainsString("286\u{00A0}000 soʻmdan", $buyBox);

        $summary = $this->between($html, 'data-saas-summary', '</aside>');
        $this->assertStringContainsString('@click="addToQuote()"', $summary);
        $this->assertStringContainsString('data-saas-add', $summary);
        $this->assertStringNotContainsString('href="tel:+'.$phone.'"', $summary);
        $this->assertStringContainsString('aria-live="polite"', $summary);

        $bar = $this->between($html, 'data-shop-pdp-bar', '</button>');
        $this->assertStringContainsString("286\u{00A0}000 soʻm / oy", $bar);
        $this->assertStringContainsString('taxminiy, QQS bilan', $bar);
        $this->assertStringContainsString('@shop-saas-quote.window', $bar);
        $this->assertStringContainsString('@click="$dispatch(\'shop-saas-add\')"', $bar);
    }

    public function test_servers_and_saas_products_without_rates_look_as_before(): void
    {
        $plain = Product::factory()->service()->create(['name' => 'Oddiy hosting', 'unit' => 'month', 'category_id' => $this->vpsCategory->id, 'base_price' => 250_000]);
        $servers = Category::factory()->create(['icon' => 'server']);
        $server = Product::factory()->equipment()->saas()->create(['name' => 'Rack server', 'category_id' => $servers->id, 'base_price' => 9_000_000]);

        foreach ([$plain, $server] as $product) {
            $html = $this->get(route('shop.product', $product))->assertOk()->getContent();

            $this->assertStringNotContainsString('data-shop-saas-calc', $html);
            $this->assertStringNotContainsString('shop-sec-calc', $html);
            $this->assertStringNotContainsString('shop-saas-add', $html);
            $this->assertStringContainsString('@click="$store.quote.add(quoteId, qty)"', $html);
            $this->assertStringNotContainsString('soʻmdan', $html);
            $this->assertStringNotContainsString('@shop-saas-quote.window', $html);
        }
    }

    public function test_cards_and_the_product_header_say_from_per_month_in_every_language(): void
    {
        $this->seededProduct('SAAS-VPS');
        Product::factory()->service()->create(['name' => 'Oddiy hosting', 'unit' => 'month', 'category_id' => $this->vpsCategory->id, 'base_price' => 250_000]);

        $expected = ['uz' => "286\u{00A0}000 soʻmdan / oy", 'ru' => "от 286\u{00A0}000 сум / мес.", 'en' => "from UZS 286\u{00A0}000 / month"];

        foreach ($expected as $locale => $price) {
            $html = $this->get(ShopLocale::url('shop.category', [$this->vpsCategory], $locale))->assertOk()->getContent();
            $this->assertStringContainsString($price, $this->plain($html), $locale);
        }

        app()->setLocale('uz');
        $html = Livewire::test(CategoryPage::class, ['category' => $this->vpsCategory])->html();
        $this->assertSame(1, preg_match_all('#data-shop-price>[^<]*soʻmdan#u', html_entity_decode($html, ENT_QUOTES)), 'Only the calculable product card says "from".');
        $this->assertSame(2, preg_match_all('#data-shop-price>#', $html));
        $this->assertStringContainsString("250\u{00A0}000 soʻm / oy", $this->plain($html));
    }

    public function test_the_home_banner_shows_the_featured_product_with_presets_and_periods(): void
    {
        $product = $this->seededProduct('SAAS-VPS');
        $html = $this->get(route('shop.home'))->assertOk()->getContent();

        $banner = $this->between($html, 'data-shop-saas-banner', '</section>');
        $this->assertStringContainsString(e($product->name), $banner);
        $this->assertSame(3, substr_count($banner, 'data-saas-preset='));
        $this->assertStringContainsString('data-saas-periods', $banner);
        $this->assertStringNotContainsString('data-saas-resource', $banner, 'The banner has presets and period only.');
        $this->assertSame("286\u{00A0}000 soʻm", $this->text($banner, 'data-saas-monthly'));
        $this->assertMatchesRegularExpression('#<a class="btn btn-primary" href="'.preg_quote(route('shop.product', $product), '#').'" :href="calculateUrl\(\)" data-saas-calculate>#', $banner);
        $this->assertStringContainsString(__('shop.saas.calculate'), $banner);

        $ru = $this->get(ShopLocale::url('shop.home', [], 'ru'))->assertOk()->getContent();
        $this->assertStringContainsString(__('shop.saas.banner_title', [], 'ru'), $ru);
        $this->assertStringContainsString('Небольшой офис', $ru);
    }

    public function test_the_home_banner_hides_when_the_featured_product_cannot_show_its_calculator(): void
    {
        // Missing.
        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-shop-saas-banner', false);

        // Not visible (draft), then visible but its category hidden.
        $product = $this->seededProduct('SAAS-VPS');
        $product->update(['status' => ProductStatus::Draft]);
        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-shop-saas-banner', false);
        $product->update(['status' => ProductStatus::Active]);
        $this->saasRoot->update(['is_active' => false]);
        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-shop-saas-banner', false);
        $this->saasRoot->update(['is_active' => true]);
        $this->get(route('shop.home'))->assertOk()->assertSee('data-shop-saas-banner', false);

        // No preset fits.
        $pricing = $product->saas_pricing;
        $pricing['presets'] = [];
        $product->update(['saas_pricing' => $pricing]);
        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-shop-saas-banner', false);

        // No rates (not calculable).
        $product->update(['saas_pricing' => null, 'saas_from_price' => null]);
        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-shop-saas-banner', false);
    }

    public function test_the_category_strip_links_to_the_featured_product_or_the_sub_category_s_first_calculable_product(): void
    {
        $vps = $this->seededProduct('SAAS-VPS');
        $hosting = Category::factory()->childOf($this->saasRoot)->create(['name' => '1C hosting', 'slug' => 'one-c-hosting', 'icon' => SaasCalculator::CATEGORY_ICON]);
        $oneC = $this->seededProduct('SAAS-1C', $hosting);
        Product::factory()->service()->create(['name' => 'AAA hosting without rates', 'unit' => 'month', 'category_id' => $hosting->id, 'base_price' => 100_000]);

        $root = $this->get(route('shop.category', $this->saasRoot))->assertOk()->getContent();
        $strip = $this->between($root, 'data-shop-saas-strip', '</section>');
        $this->assertStringContainsString('href="'.route('shop.product', $vps).'#shop-sec-calc"', $strip);
        $this->assertStringContainsString(__('shop.saas.strip_cta'), $strip);
        $this->assertStringContainsString("286\u{00A0}000 soʻmdan / oy", $strip);

        $sub = $this->between($this->get(route('shop.category', $hosting))->assertOk()->getContent(), 'data-shop-saas-strip', '</section>');
        $this->assertStringContainsString('href="'.route('shop.product', $oneC).'#shop-sec-calc"', $sub);

        // The featured product hidden: the top level falls back to the tree's first calculable product.
        $vps->update(['status' => ProductStatus::Draft]);
        $root = $this->between($this->get(route('shop.category', $this->saasRoot))->assertOk()->getContent(), 'data-shop-saas-strip', '</section>');
        $this->assertStringContainsString('href="'.route('shop.product', $oneC).'#shop-sec-calc"', $root);
        $this->get(route('shop.category', $this->vpsCategory))->assertOk()->assertDontSee('data-shop-saas-strip', false);
    }

    public function test_the_category_strip_hides_without_a_calculable_product_and_outside_the_saas_tree(): void
    {
        $backup = Category::factory()->childOf($this->saasRoot)->create(['name' => 'Backup', 'slug' => 'cloud-backup', 'icon' => SaasCalculator::CATEGORY_ICON]);
        Product::factory()->service()->create(['name' => 'Backup without rates', 'unit' => 'month', 'category_id' => $backup->id, 'base_price' => 100_000]);
        $this->get(route('shop.category', $backup))->assertOk()->assertDontSee('data-shop-saas-strip', false);
        $this->get(route('shop.category', $this->saasRoot))->assertOk()->assertDontSee('data-shop-saas-strip', false);

        $servers = Category::factory()->create(['icon' => 'server']);
        Product::factory()->equipment()->saas()->create(['category_id' => $servers->id]);
        $this->get(route('shop.category', $servers))->assertOk()->assertDontSee('data-shop-saas-strip', false);
    }

    /**
     * A product with the seeded rates of $sku (SampleDataSeeder::SAAS_PRICING), active in the VPS category or $category.
     */
    private function seededProduct(string $sku, ?Category $category = null): Product
    {
        $pricing = (new ReflectionClassConstant(SampleDataSeeder::class, 'SAAS_PRICING'))->getValue()[$sku];
        $names = ['SAAS-VPS' => 'Bulutli server (VPS)', 'SAAS-1C' => '1C hosting', 'SAAS-BKP' => 'Bulutli zaxira nusxa'];

        return Product::factory()->saas($pricing)->create([
            'sku' => $sku,
            'name' => $names[$sku],
            'slug' => strtolower($sku),
            'category_id' => ($category ?? $this->vpsCategory)->id,
            'base_price' => 290_000,
        ]);
    }

    /**
     * The text of the first element carrying $attribute.
     */
    private function text(string $html, string $attribute): string
    {
        $this->assertMatchesRegularExpression('#'.$attribute.'[^>]*>([^<]*)<#', $html);
        preg_match('#'.$attribute.'[^>]*>([^<]*)<#', $html, $match);

        return html_entity_decode(trim($match[1]), ENT_QUOTES);
    }

    /**
     * The page as text: tags and Livewire markers removed, entities decoded.
     */
    private function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES);
    }

    private function between(string $html, string $start, string $end): string
    {
        $from = strpos($html, $start);
        $this->assertNotFalse($from, "Missing {$start}");
        $to = strpos($html, $end, $from);

        return substr($html, $from, ($to === false ? strlen($html) : $to) - $from);
    }
}
