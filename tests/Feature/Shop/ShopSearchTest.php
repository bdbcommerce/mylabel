<?php

namespace Tests\Feature\Shop;

use App\Models\Brand;
use App\Models\Category;
use App\Models\LabelPrinterSpec;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Services\Shop\ShopLocale;
use App\Services\Shop\ShopSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * Shop search (Storefront Phase 2b): header suggestions and /search. Products by name, SKU, barcode and brand (plus
 * category names per word), categories by uz/ru/en name, printer models from product_compatibility; SearchTerm rules
 * (3 characters, oʻ/gʻ variants, Cyrillic case, ё = е, % and _ literal); visible products only; bounded queries.
 */
class ShopSearchTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-search-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        $this->category = Category::factory()->create(['name' => 'Aksessuarlar', 'slug' => 'accessories']);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(array $attributes): Product
    {
        return Product::factory()->create([
            'category_id' => $this->category->id,
            'brand_id' => Brand::factory()->create(['name' => 'Noname '.fake()->unique()->numberBetween(1, 99999)])->id,
            ...$attributes,
        ]);
    }

    /**
     * @return list<string>
     */
    private function productNames(string $term): array
    {
        return app(ShopSearch::class)->productQuery($term)->pluck('name')->all();
    }

    public function test_products_match_name_sku_barcode_and_brand_and_every_word_must_match(): void
    {
        $zebra = Brand::factory()->create(['name' => 'Zebra']);
        $this->product(['name' => 'Termoprinter ZD421t', 'sku' => 'ZD4A042', 'brand_id' => $zebra->id]);
        $this->product(['name' => 'Skaner Voyager', 'sku' => 'VG-1470', 'barcode' => '4601234567890']);
        $this->product(['name' => 'Kabel USB', 'sku' => 'CBL-001']);

        $this->assertSame(['Termoprinter ZD421t'], $this->productNames('zd421'));
        $this->assertSame(['Termoprinter ZD421t'], $this->productNames('zd4a042'));
        $this->assertSame(['Skaner Voyager'], $this->productNames('4601234'));
        $this->assertSame(['Termoprinter ZD421t'], $this->productNames('zebra'));
        $this->assertSame(['Termoprinter ZD421t'], $this->productNames('zebra termoprinter'));
        $this->assertSame([], $this->productNames('zebra voyager'));
    }

    public function test_search_rules_apostrophes_cyrillic_case_yo_and_literal_wildcards(): void
    {
        $this->product(['name' => 'Oʻlchov tarozisi', 'sku' => 'SC-1']);
        $this->product(['name' => 'Ёмкость для чеков', 'sku' => 'SC-2']);
        $this->product(['name' => 'Rulon 100% paxta', 'sku' => 'SC-3']);
        $this->product(['name' => 'Rulon 100 mm', 'sku' => 'A_B-1']);

        $this->assertSame(['Oʻlchov tarozisi'], $this->productNames("o'lchov"));
        $this->assertSame(['Oʻlchov tarozisi'], $this->productNames('O‘LCHOV'));
        $this->assertSame(['Ёмкость для чеков'], $this->productNames('емкость'));
        $this->assertSame(['Ёмкость для чеков'], $this->productNames('ЧЕКОВ'));
        $this->assertSame(['Rulon 100% paxta'], $this->productNames('100%'));
        $this->assertSame(['Rulon 100 mm'], $this->productNames('a_b'));
    }

    public function test_only_visible_products_are_found(): void
    {
        $hidden = Category::factory()->create(['is_active' => false]);
        $underHidden = Category::factory()->childOf($hidden)->create();

        $this->product(['name' => 'Printhead visible']);
        $this->product(['name' => 'Printhead draft', 'status' => 'draft']);
        $this->product(['name' => 'Printhead archived', 'status' => 'archived']);
        $this->product(['name' => 'Printhead deleted'])->delete();
        $this->product(['name' => 'Printhead hidden', 'category_id' => $underHidden->id]);

        $this->assertSame(['Printhead visible'], $this->productNames('printhead'));

        $this->get(route('shop.search', ['q' => 'printhead']))->assertOk()
            ->assertSee('Printhead visible')
            ->assertDontSee(['Printhead draft', 'Printhead archived', 'Printhead deleted', 'Printhead hidden']);
    }

    public function test_categories_match_their_name_in_every_language_and_a_category_word_narrows_products(): void
    {
        $printers = Category::factory()->create(['name' => 'Etiketka printerlari', 'name_translations' => ['ru' => 'Принтеры этикеток', 'en' => 'Label printers'], 'slug' => 'label-printers']);
        Category::factory()->create(['name' => 'Yashirin printerlar', 'is_active' => false]);
        Product::factory()->equipment()->create(['name' => 'Zebra ZD421t', 'category_id' => $printers->id]);
        $this->product(['name' => 'Zebra kabel']);

        $search = app(ShopSearch::class);
        $this->assertSame(['label-printers'], $search->categories('принтеры', 5)->pluck('slug')->all());
        $this->assertSame(['label-printers'], $search->categories('LABEL PRINT', 5)->pluck('slug')->all());
        $this->assertSame([], $search->categories('pr', 5)->all());
        $this->assertSame(['Zebra ZD421t'], $this->productNames('zebra printers'));

        $this->get(ShopLocale::url('shop.search', ['q' => 'этикеток'], 'ru'))->assertOk()
            ->assertSee('Принтеры этикеток')
            ->assertSee(url('/ru/catalog/label-printers'));
    }

    public function test_printer_models_come_from_printers_we_sell_and_free_text_compatibility(): void
    {
        $printer = Product::factory()->equipment()->create(['name' => 'Zebra ZD421t', 'category_id' => $this->category->id]);
        LabelPrinterSpec::factory()->create(['product_id' => $printer->id]);
        $head = $this->product(['name' => 'Printhead 203 dpi']);
        $head->compatibilities()->create(['model_name' => 'Zebra ZD-420t']);
        $head->compatibilities()->create(['model_name' => 'Zebra ZD421t']);
        $hiddenPart = $this->product(['name' => 'Draft roller', 'status' => 'draft']);
        $hiddenPart->compatibilities()->create(['model_name' => 'Zebra ZD888']);

        $models = app(ShopSearch::class)->models('zd42', 10);
        $this->assertSame(['Zebra ZD421t', 'Zebra ZD-420t'], array_column($models, 'name'));
        $this->assertTrue($models[0]['product']->is($printer));
        $this->assertNull($models[1]['product']);

        // "zd 420" and "zd-420" normalise to the same key; a model only fitted by a hidden product is left out.
        $this->assertSame(['Zebra ZD-420t'], array_column(app(ShopSearch::class)->models('zd 420', 10), 'name'));
        $this->assertSame([], app(ShopSearch::class)->models('zd888', 10));
    }

    public function test_suggestions_show_the_printer_and_a_consumables_for_link_and_start_at_3_characters(): void
    {
        $printer = Product::factory()->equipment()->create(['name' => 'Zebra ZD421t', 'sku' => 'ZD4A042', 'category_id' => $this->category->id]);
        LabelPrinterSpec::factory()->create(['product_id' => $printer->id]);

        $this->getJson(route('shop.search.suggest', ['q' => 'zd']))->assertOk()->assertJsonPath('items', []);

        $response = $this->getJson(route('shop.search.suggest', ['q' => 'ZD421']))->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex');
        $items = collect($response->json('items'));

        $this->assertSame(__('shop.search_page.consumables_for', ['model' => 'Zebra ZD421t']), $items->firstWhere('type', 'model')['label']);
        $this->assertSame(route('shop.find', ['model' => 'Zebra ZD421t']), $items->firstWhere('type', 'model')['url']);
        $this->assertSame(route('shop.product', $printer), $items->firstWhere('type', 'product')['url']);
        $this->assertSame(route('shop.search', ['q' => 'ZD421']), $response->json('all_url'));

        // Russian page → Russian suggestions and URLs; models only for the finder box; arrays are ignored.
        $this->getJson(ShopLocale::url('shop.search.suggest', ['q' => 'zd421'], 'ru'))
            ->assertJsonPath('items.0.label', 'Расходники для Zebra ZD421t')
            ->assertJsonPath('items.0.url', url('/ru/find?model=Zebra%20ZD421t'));
        $this->assertSame(['model'], collect($this->getJson(route('shop.search.suggest', ['q' => 'zd421', 'only' => 'models']))->json('items'))->pluck('type')->unique()->values()->all());
        $this->getJson(route('shop.search.suggest').'?q[]=zebra')->assertOk()->assertJsonPath('items', []);
    }

    public function test_sold_devices_match_by_the_normalised_model_key_like_free_text_models(): void
    {
        $printer = Product::factory()->equipment()->create(['name' => 'Zebra ZD421t', 'category_id' => $this->category->id]);
        LabelPrinterSpec::factory()->create(['product_id' => $printer->id]);
        $part = $this->product(['name' => 'Platen roller']);
        $part->compatibilities()->create(['model_name' => 'Zebra ZD421d']);

        $search = app(ShopSearch::class);

        // "ZD-421T" (hyphen, capitals) finds the printer as a model and as a product.
        $this->assertSame(['Zebra ZD421t'], array_column($search->models('ZD-421T', 10), 'name'));
        $this->assertSame(['Zebra ZD421t'], $this->productNames('ZD-421T'));

        // "zd-421" and "zd 421" offer both the printer we sell and the free-text model, ours first.
        foreach (['zd-421', 'zd 421', 'ZD421'] as $term) {
            $this->assertSame(['Zebra ZD421t', 'Zebra ZD421d'], array_column($search->models($term, 10), 'name'), $term);
        }
    }

    public function test_suggestions_start_no_session_and_every_response_is_noindex_even_when_rate_limited(): void
    {
        $response = $this->getJson(route('shop.search.suggest', ['q' => 'zebra']))->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        $this->assertNull(collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === config('session.cookie')));

        foreach (range(1, 120) as $i) {
            $this->getJson(route('shop.search.suggest', ['q' => 'ab']));
        }

        $this->getJson(route('shop.search.suggest', ['q' => 'zebra']))->assertStatus(429)->assertHeader('X-Robots-Tag', 'noindex');
    }

    public function test_the_js_plural_forms_have_a_count_placeholder_per_plural_category(): void
    {
        foreach (['shop.compare_list.count', 'shop.search_page.suggestions_count'] as $key) {
            $ru = trans($key, [], 'ru');
            $this->assertSame(['zero', 'one', 'few', 'many', 'other'], array_keys($ru), $key);
            $this->assertStringContainsString(':count', $ru['one']);

            foreach (['uz', 'en'] as $locale) {
                $this->assertSame(['zero', 'one', 'other'], array_keys(trans($key, [], $locale)), "{$key} {$locale}");
            }
        }

        $this->get(route('shop.home'))->assertOk()->assertSee(e(json_encode(trans('shop.compare_list.count'), JSON_UNESCAPED_UNICODE)), false);
    }

    public function test_the_results_page_is_noindex_shows_models_categories_and_products_and_handles_short_terms(): void
    {
        $printer = Product::factory()->equipment()->create(['name' => 'Zebra ZD421t', 'category_id' => $this->category->id]);
        LabelPrinterSpec::factory()->create(['product_id' => $printer->id]);

        $this->get(route('shop.search', ['q' => 'zd421']))->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false)
            ->assertSee('data-shop-search-models', false)
            ->assertSee(route('shop.find', ['model' => 'Zebra ZD421t']))
            ->assertSee('data-product-card="'.$printer->id.'"', false);

        $this->get(route('shop.search', ['q' => 'zd']))->assertOk()->assertSee(__('shop.search_page.min_length'));
        $this->get(route('shop.search', ['q' => 'nothing-like-this']))->assertOk()->assertSee('data-shop-no-results', false);
    }

    public function test_query_count_does_not_grow_with_the_catalog(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app()->forgetScopedInstances();
            app(ShopSearch::class)->suggestions('termo');
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        foreach (range(1, 3) as $i) {
            $this->product(['name' => "Termo rulon {$i}"]);
        }
        $small = $count();

        foreach (range(1, 30) as $i) {
            $this->product(['name' => "Termo etiketka {$i}"]);
        }
        $this->assertSame($small, $count());
        $this->assertLessThanOrEqual(8, $small);
    }

    public function test_a_label_roll_is_found_by_its_name_and_its_spec_does_not_matter(): void
    {
        $label = $this->product(['name' => 'Termoetiketka 58×40']);
        LabelSpec::factory()->create(['product_id' => $label->id]);

        $this->assertSame(['Termoetiketka 58×40'], $this->productNames('58×40'));
    }
}
