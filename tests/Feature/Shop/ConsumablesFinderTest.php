<?php

namespace Tests\Feature\Shop;

use App\Enums\LabelMaterial;
use App\Enums\RibbonType;
use App\Enums\RibbonWinding;
use App\Models\LabelPrinterSpec;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\RibbonSpec;
use App\Services\Shop\ConsumablesFinder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * Consumables finder (Storefront Phase 2b; mockup 5a/5b): by printer model, label rolls by ONE label's width × height
 * (any number of columns; exact ±1 mm, near ±5 mm; core must match; with a printer only rolls that fit it), ribbons by
 * width (exact ±1 mm, wider up to +40 mm), shareable GET URLs, input checks.
 */
class ConsumablesFinderTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-finder-vite.hot');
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
     * @param  array<string, mixed>  $spec
     */
    private function label(string $name, array $spec, string $status = 'active'): Product
    {
        $product = Product::factory()->consumable()->create(['name' => $name, 'status' => $status]);
        LabelSpec::factory()->create(['product_id' => $product->id, 'roll_width_mm' => null, ...$spec]);

        return $product;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function printer(string $name, array $spec = [], bool $directThermal = false): Product
    {
        $product = Product::factory()->equipment()->create(['name' => $name]);
        $factory = LabelPrinterSpec::factory();
        ($directThermal ? $factory->directThermal() : $factory)->create(['product_id' => $product->id, ...$spec]);

        return $product->load('labelPrinterSpec');
    }

    /**
     * @param  array{exact: Collection<int, Product>, near: Collection<int, Product>}  $result
     * @return array{exact: list<string>, near: list<string>}
     */
    private function names(array $result): array
    {
        return ['exact' => $result['exact']->pluck('name')->all(), 'near' => $result['near']->pluck('name')->all()];
    }

    public function test_label_geometry_rolls_split_into_columns_are_found_by_one_labels_size(): void
    {
        $single = $this->label('58×40 bir ustun', ['width_mm' => 58, 'height_mm' => 40, 'columns' => 1]);
        $double = $this->label('58×40 ikki ustun', ['width_mm' => 58, 'height_mm' => 40, 'columns' => 2]);

        // Roll width = N × label + (N − 1) × 2 mm gap + 2 × 1.5 mm side margin (config shop.label_geometry).
        $this->assertSame(61.0, (float) $single->labelSpec->roll_width_mm);
        $this->assertSame(121.0, (float) $double->labelSpec->roll_width_mm);
        $this->assertSame(58.0, LabelSpec::labelWidthFor(121, 2));

        $result = app(ConsumablesFinder::class)->labels(58, 40);
        $this->assertSame(['58×40 bir ustun', '58×40 ikki ustun'], $this->names($result)['exact']);
    }

    public function test_exact_is_within_1_mm_near_within_5_mm_closest_first(): void
    {
        $this->label('57×40', ['width_mm' => 57, 'height_mm' => 40]);
        $this->label('58×41', ['width_mm' => 58, 'height_mm' => 41]);
        $this->label('60×40', ['width_mm' => 60, 'height_mm' => 40]);
        $this->label('58×45', ['width_mm' => 58, 'height_mm' => 45]);
        $this->label('63×45', ['width_mm' => 63, 'height_mm' => 45]);
        $this->label('64×40', ['width_mm' => 64, 'height_mm' => 40]);
        $this->label('58×40 qoralama', ['width_mm' => 58, 'height_mm' => 40], status: 'draft');

        $names = $this->names(app(ConsumablesFinder::class)->labels(58, 40));

        $this->assertEqualsCanonicalizing(['57×40', '58×41'], $names['exact']);
        $this->assertSame(['60×40', '58×45', '63×45'], $names['near']);

        // Width only: height doesn't matter.
        $this->assertEqualsCanonicalizing(['57×40', '58×41', '58×45'], $this->names(app(ConsumablesFinder::class)->labels(58, null))['exact']);
    }

    public function test_core_and_material_must_match_when_given(): void
    {
        $this->label('core 40 termo', ['width_mm' => 58, 'height_mm' => 40, 'core_mm' => 40]);
        $this->label('core 25 termo', ['width_mm' => 58, 'height_mm' => 40, 'core_mm' => 25]);
        $this->label('core 40 PP', ['width_mm' => 58, 'height_mm' => 40, 'core_mm' => 40, 'material' => LabelMaterial::Polypropylene]);

        $finder = app(ConsumablesFinder::class);
        $this->assertEqualsCanonicalizing(['core 40 termo', 'core 40 PP'], $this->names($finder->labels(58, 40, 40))['exact']);
        $this->assertSame(['core 40 PP'], $this->names($finder->labels(58, 40, 40, LabelMaterial::Polypropylene))['exact']);
        $this->assertSame([25.0, 40.0], $finder->coreOptions());
    }

    public function test_with_a_printer_only_rolls_that_fit_it(): void
    {
        $printer = $this->printer('Desktop 4"', ['max_media_width_mm' => 118, 'accepted_core_mm' => [25, 40], 'max_roll_diameter_mm' => 127]);
        $directThermal = $this->printer('Xprinter XP-365B', ['max_media_width_mm' => 80, 'accepted_core_mm' => [25, 40]], directThermal: true);

        $this->label('58×40 1 ustun', ['width_mm' => 58, 'height_mm' => 40, 'columns' => 1]);
        $this->label('58×40 2 ustun', ['width_mm' => 58, 'height_mm' => 40, 'columns' => 2]); // roll 121 mm: too wide
        $this->label('58×40 vtulka 76', ['width_mm' => 58, 'height_mm' => 40, 'core_mm' => 76]);
        $this->label('58×40 katta rulon', ['width_mm' => 58, 'height_mm' => 40, 'roll_diameter_mm' => 150]);
        $this->label('58×40 PP', ['width_mm' => 58, 'height_mm' => 40, 'material' => LabelMaterial::Polypropylene]);

        $finder = app(ConsumablesFinder::class);
        $this->assertEqualsCanonicalizing(['58×40 1 ustun', '58×40 PP'], $this->names($finder->labels(58, 40, printer: $printer->labelPrinterSpec))['exact']);
        // Direct thermal: no ribbon-printed materials either.
        $this->assertSame(['58×40 1 ustun'], $this->names($finder->labels(58, 40, printer: $directThermal->labelPrinterSpec))['exact']);
    }

    public function test_ribbons_by_width_type_winding_and_printer(): void
    {
        $make = function (string $name, array $spec): void {
            $product = Product::factory()->consumable()->create(['name' => $name]);
            RibbonSpec::factory()->create(['product_id' => $product->id, ...$spec]);
        };
        $make('Wax 110 OUT', ['width_mm' => 110]);
        $make('Wax 110 IN', ['width_mm' => 110, 'winding' => RibbonWinding::In]);
        $make('Resin 110 OUT', ['width_mm' => 110, 'type' => RibbonType::Resin]);
        $make('Wax 140 OUT', ['width_mm' => 140]);
        $make('Wax 160 OUT', ['width_mm' => 160]);
        $make('Wax 60 OUT', ['width_mm' => 60]);

        $finder = app(ConsumablesFinder::class);
        $result = $this->names($finder->ribbons(110, RibbonType::Wax, RibbonWinding::Out));
        $this->assertSame(['Wax 110 OUT'], $result['exact']);
        $this->assertSame(['Wax 140 OUT'], $result['near']);

        $printer = $this->printer('Zebra ZD421t', ['ribbon_max_width_mm' => 110, 'ribbon_windings' => ['out']]);
        $this->assertEqualsCanonicalizing(['Wax 110 OUT', 'Resin 110 OUT', 'Wax 60 OUT'], $finder->ribbonsForPrinter($printer->labelPrinterSpec)->pluck('name')->all());

        $directThermal = $this->printer('XP-365B', directThermal: true);
        $this->assertSame([], $this->names($finder->ribbons(110, printer: $directThermal->labelPrinterSpec))['exact']);
    }

    public function test_the_labels_page_reads_the_url_and_shows_columns_and_roll_width(): void
    {
        $printer = $this->printer('Zebra ZD421t', ['max_media_width_mm' => 118]);
        $this->label('MyLabel 58×40 ikki ustun', ['width_mm' => 58, 'height_mm' => 40, 'columns' => 2]);
        $this->label('MyLabel 58×40', ['width_mm' => 58, 'height_mm' => 40, 'columns' => 1]);

        $this->get(route('shop.find.labels', ['w' => '58', 'h' => '40', 'core' => '40']))
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, follow">', false)
            ->assertSee(['MyLabel 58×40 ikki ustun', 'MyLabel 58×40'])
            ->assertSee(__('shop.finder.roll_note', ['width' => '58', 'height' => '40', 'columns' => 2, 'roll' => '121', 'core' => '40']))
            ->assertSee(__('shop.finder.roll_note', ['width' => '58', 'height' => '40', 'columns' => 1, 'roll' => '61', 'core' => '40']))
            ->assertSee('value="58"', false);

        $this->get(route('shop.find.labels', ['w' => '58', 'h' => '40', 'printer' => $printer->slug]))
            ->assertOk()
            ->assertSee('MyLabel 58×40')
            ->assertDontSee('MyLabel 58×40 ikki ustun')
            ->assertSee('data-shop-printer-media', false);

        // The empty finder page is indexable.
        $this->get(route('shop.find.labels'))->assertOk()->assertSee('<meta name="robots" content="index, follow">', false);
    }

    public function test_bad_sizes_show_a_message_and_unknown_values_are_ignored(): void
    {
        $narrow = $this->printer('Mini printer', ['max_media_width_mm' => 60]);
        $this->label('58×40', ['width_mm' => 58, 'height_mm' => 40]);

        $this->get(route('shop.find.labels', ['w' => 'abc']))->assertOk()->assertSee('data-shop-finder-errors', false)->assertDontSee('data-finder-group', false);
        $this->get(route('shop.find.labels', ['w' => '5']))->assertOk()->assertSee('data-shop-finder-errors', false);
        $this->get(route('shop.find.labels', ['w' => '58,5', 'h' => '40']))->assertOk()->assertDontSee('data-shop-finder-errors', false)->assertSee('58×40');
        $this->get(route('shop.find.labels', ['w' => '100', 'printer' => $narrow->slug]))->assertOk()
            ->assertSee('data-shop-finder-errors', false)->assertSee('Mini printer');
        $this->get(route('shop.find.labels', ['w' => '58', 'mat' => 'gold', 'printer' => 'no-such-printer']))->assertOk()
            ->assertDontSee('data-shop-finder-errors', false)->assertSee('58×40');
        $this->get(route('shop.find.labels', ['w' => '200', 'h' => '300']))->assertOk()->assertSee('data-shop-finder-nothing', false);
    }

    public function test_by_model_a_printer_we_sell_lists_labels_ribbons_and_parts(): void
    {
        $printer = $this->printer('Zebra ZD421t', ['max_media_width_mm' => 118]);
        $this->label('Termo 58×40', ['width_mm' => 58, 'height_mm' => 40]);
        $ribbon = Product::factory()->consumable()->create(['name' => 'Wax 110×300']);
        RibbonSpec::factory()->create(['product_id' => $ribbon->id]);
        $part = Product::factory()->sparePart()->create(['name' => 'Printhead ZD421']);
        $part->compatibilities()->create(['compatible_product_id' => $printer->id]);
        $freeTextPart = Product::factory()->sparePart()->create(['name' => 'Platen roller ZD421']);
        $freeTextPart->compatibilities()->create(['model_name' => 'Zebra ZD-421t']);

        $this->get(route('shop.find', ['model' => 'zebra zd421t']))
            ->assertOk()
            ->assertSee('data-shop-found-model', false)
            ->assertSee(['Termo 58×40', 'Wax 110×300', 'Printhead ZD421', 'Platen roller ZD421'])
            ->assertSee(route('shop.product', $printer))
            ->assertSee(route('shop.find.labels', ['printer' => $printer->slug]));
    }

    public function test_by_model_a_free_text_model_lists_its_parts_and_ambiguous_or_unknown_models(): void
    {
        $head = Product::factory()->sparePart()->create(['name' => 'Printhead TE200']);
        $head->compatibilities()->create(['model_name' => 'TSC TE200']);
        $roller = Product::factory()->sparePart()->create(['name' => 'Roller TE210']);
        $roller->compatibilities()->create(['model_name' => 'TSC TE210']);

        $this->get(route('shop.find', ['model' => 'TSC TE200']))->assertOk()
            ->assertSee('Printhead TE200')->assertDontSee('Roller TE210')->assertSee(__('shop.finder.not_sold'));

        $this->get(route('shop.find', ['model' => 'TE2']))->assertOk()
            ->assertSee('data-shop-model-choices', false)->assertSee(['TSC TE200', 'TSC TE210']);

        $this->get(route('shop.find', ['model' => 'Nothing 9000']))->assertOk()->assertSee('data-shop-model-not-found', false);
    }

    public function test_by_model_the_printer_we_sell_is_found_by_its_normalised_key_and_offered_next_to_free_text(): void
    {
        $printer = $this->printer('Zebra ZD421t');
        $part = Product::factory()->sparePart()->create(['name' => 'Platen roller ZD421d']);
        $part->compatibilities()->create(['model_name' => 'Zebra ZD421d']);

        $this->assertTrue(app(ConsumablesFinder::class)->resolveModel('ZD-421T')['model']['product']->is($printer));

        $this->get(route('shop.find', ['model' => 'ZD-421T']))->assertOk()->assertSee('data-shop-found-model', false)->assertSee(route('shop.product', $printer));
        $this->get(route('shop.find', ['model' => 'zd-421']))->assertOk()
            ->assertSee('data-shop-model-choices', false)
            ->assertSeeInOrder(['Zebra ZD421t', 'Zebra ZD421d']);
    }

    public function test_size_errors_are_linked_to_their_fields(): void
    {
        $this->get(route('shop.find.labels', ['w' => 'abc', 'h' => '40']))->assertOk()
            ->assertSee('aria-describedby="pf-hint  pf-w-error "', false)
            ->assertSee('aria-invalid="true"', false)
            ->assertSee('<p class="field-error" id="pf-w-error">', false)
            ->assertSee('<a href="#pf-w">', false)
            ->assertSee('x-init="$el.focus()"', false);
    }

    public function test_the_home_page_finder_block_posts_into_the_finder(): void
    {
        $printer = $this->printer('Zebra ZD421t');
        $this->label('Termo 58×40', ['width_mm' => 58, 'height_mm' => 40, 'core_mm' => 40]);

        $this->get(route('shop.home'))->assertOk()
            ->assertSee('data-shop-home-finder', false)
            ->assertSee('action="'.route('shop.find.labels').'"', false)
            ->assertSee('action="'.route('shop.find').'"', false)
            ->assertSee('<option value="'.$printer->slug.'">Zebra ZD421t</option>', false)
            ->assertSee('<option value="40">', false);
    }
}
