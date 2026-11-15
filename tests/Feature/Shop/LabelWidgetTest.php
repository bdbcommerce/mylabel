<?php

namespace Tests\Feature\Shop;

use App\Enums\LabelMaterial;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\PriceType;
use App\Models\Product;
use App\Services\Shop\ShopLocale;
use App\Services\Shop\Storefront;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * S2 custom-label widget (user, 2026-10-31): roll width, height, columns 1–6, material, core and a live preview per
 * config('shop.label_geometry'); "Find this size in stock" → /find/labels, "Order a custom print" → the shop phone; no
 * /custom page or links. Placement: home banner (full), label + ribbon category pages incl. sub-categories (compact
 * strip), label product pages (small strip, prefilled with the roll). The live behaviour is Alpine shopLabelWidget.
 */
class LabelWidgetTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-label-widget-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_the_home_page_has_the_banner_with_the_full_widget(): void
    {
        $phone = app(Storefront::class)->phoneDigits();

        $html = $this->get(route('shop.home'))
            ->assertOk()
            ->assertSee('data-shop-label-widget="banner"', false)
            ->assertSee([__('shop.label_widget.banner_title'), __('shop.label_widget.card_title'), __('shop.label_widget.roll_width'),
                __('shop.label_widget.height'), __('shop.label_widget.columns'), __('shop.label_widget.material'), __('shop.label_widget.core')])
            ->assertSee('<form class="lw" method="get" action="'.route('shop.find.labels').'"', false)
            ->assertSee(__('shop.label_widget.find'))
            // S5: "Order a custom print" opens the custom-label page with the widget's size.
            ->assertSee('href="'.route('shop.custom').'?roll=61&amp;h=40&amp;cols=1&amp;mat=thermal"', false)
            ->assertSee('data-shop-label-order', false)
            ->assertSee(__('shop.label_widget.order'))
            ->assertSee('data-shop-label-preview', false)
            ->getContent();

        foreach (range(1, 6) as $columns) {
            $this->assertStringContainsString('<option value="'.$columns.'"', $html);
        }
        $this->assertStringNotContainsString('<option value="7"', $html);

        foreach (LabelMaterial::cases() as $material) {
            $this->assertStringContainsString('<option value="'.$material->value.'"', $html);
        }
    }

    public function test_the_widget_gets_the_label_geometry_limits_and_defaults(): void
    {
        $config = $this->widgetConfig($this->get(route('shop.home'))->assertOk()->getContent());

        $this->assertSame('lw-home', $config['id']);
        $this->assertSame(route('shop.find.labels'), $config['findUrl']);
        $this->assertEquals(['gap' => 2, 'side' => 1.5, 'rowGap' => 3, 'minWidth' => 10, 'minColumns' => 1, 'maxColumns' => 6], $config['geometry']);
        // The smallest roll holds one 10 mm label (10 + 2 x 1.5); the finder's label ranges apply.
        $this->assertEquals(['rollMin' => 13, 'rollMax' => 250, 'heightMin' => 5, 'heightMax' => 500], $config['limits']);
        $this->assertSame(['roll' => '61', 'height' => '40', 'columns' => '1', 'material' => 'thermal', 'core' => ''], $config['values']);
        $this->assertSame(',', $config['decimal']);
        $this->assertStringContainsString('2', $config['strings']['outMany']);
    }

    public function test_errors_are_announced_through_a_linked_summary_and_the_fields(): void
    {
        $this->get(route('shop.home'))
            ->assertOk()
            ->assertSee('class="err-summary" tabindex="-1" x-ref="summary" x-show="hasErrors()" x-cloak aria-labelledby="lw-home-errors-title"', false)
            ->assertSee('<p class="err-summary-title" id="lw-home-errors-title">'.__('shop.label_widget.check_title').'</p>', false)
            ->assertSee(':aria-invalid="errors.roll ? \'true\' : null"', false)
            ->assertSee(':aria-describedby="describedBy(\'roll\')"', false)
            ->assertSee('id="lw-home-roll-error"', false)
            ->assertSee('<p class="lc-out" id="lw-home-out" aria-live="polite"', false);
    }

    public function test_label_and_ribbon_category_pages_have_the_compact_strip(): void
    {
        $group = Category::factory()->create(['icon' => 'label']);
        $labels = Category::factory()->childOf($group)->create(['icon' => 'label']);
        $ribbons = Category::factory()->childOf($group)->create(['icon' => 'ribbon']);
        $scanners = Category::factory()->create(['icon' => 'scan']);
        Product::factory()->create(['category_id' => $labels->id]);

        foreach ([$group, $labels, $ribbons] as $category) {
            $this->get(route('shop.category', $category))
                ->assertOk()
                ->assertSee('data-shop-label-widget="compact"', false)
                ->assertSee(__('shop.label_widget.strip_title'))
                ->assertSee('aria-controls="lw-cat-body"', false);
        }

        $this->get(route('shop.category', $scanners))->assertOk()->assertDontSee('data-shop-label-widget', false);
    }

    public function test_label_product_pages_have_the_small_strip_prefilled_with_the_roll(): void
    {
        $label = Product::factory()->create();
        LabelSpec::factory()->create([
            'product_id' => $label->id, 'width_mm' => 47.5, 'height_mm' => 30, 'columns' => 2,
            'material' => LabelMaterial::Polypropylene, 'core_mm' => 76,
        ]);

        $html = $this->get(route('shop.product', $label))
            ->assertOk()
            ->assertSee('data-shop-label-widget="small"', false)
            ->assertSee(__('shop.label_widget.small_title'))
            ->getContent();

        $config = $this->widgetConfig($html);
        $this->assertSame(['roll' => '100', 'height' => '30', 'columns' => '2', 'material' => 'polypropylene', 'core' => '76'], $config['values']);
        $this->assertStringContainsString('<option value="76" selected', $html);

        $printer = Product::factory()->equipment()->create();
        $this->get(route('shop.product', $printer))->assertOk()->assertDontSee('data-shop-label-widget', false);
    }

    public function test_the_widget_is_translated(): void
    {
        $this->get(ShopLocale::url('shop.home', [], 'ru'))->assertOk()
            ->assertSee(['Закажите этикетки своего размера', 'Ширина рулона, мм', 'Найти этот размер на складе', 'Заказать печать']);

        $html = $this->get(ShopLocale::url('shop.home', [], 'en'))->assertOk()
            ->assertSee(['Order labels in your own size', 'Roll width, mm', 'Find this size in stock', 'Order a custom print'])
            ->getContent();
        $this->assertSame('.', $this->widgetConfig($html)['decimal']);
    }

    public function test_the_script_works_out_one_labels_width_and_opens_the_finder(): void
    {
        $js = File::get(resource_path('js/shop.js'));

        $this->assertStringContainsString("window.Alpine.data('shopLabelWidget'", $js);
        $this->assertStringContainsString('(roll - 2 * geometry.side - (columns - 1) * geometry.gap) / columns', $js);
        $this->assertStringContainsString('fill="#FFD84A"', $js);
        $this->assertStringContainsString('fill="#FFFFFF"', $js);
        $this->assertStringContainsString('window.location.assign(`${config.findUrl}?${params.toString()}`);', $js);
    }

    /**
     * The first widget's Alpine config (x-data="shopLabelWidget(@js(...))").
     *
     * @return array<string, mixed>
     */
    private function widgetConfig(string $html): array
    {
        $this->assertSame(1, preg_match("/shopLabelWidget\\(JSON\\.parse\\('(.*?)'\\)\\)/", $html, $match), 'No label widget config.');

        return json_decode(json_decode('"'.$match[1].'"', true), true, flags: JSON_THROW_ON_ERROR);
    }
}
