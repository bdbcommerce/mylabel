<?php

namespace Tests\Feature;

use App\Enums\AttributeType;
use App\Enums\LabelMaterial;
use App\Enums\OneCSyncType;
use App\Enums\RibbonWinding;
use App\Enums\SyncTrigger;
use App\Models\Category;
use App\Models\LabelPrinterSpec;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductCompatibility;
use App\Models\RibbonSpec;
use App\Services\OneC\SyncRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * CRM-owned catalog specs (Phase 1 storefront foundation): per-category attribute definitions with uz/ru/en labels,
 * per-product values, the typed label printer / label / ribbon specs with the mockup's fit rules, and the explicit
 * compatibility list. The 1C product sync never writes any of them.
 */
class ProductSpecsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sub_categories_inherit_their_parents_attributes_and_keep_their_own_order(): void
    {
        $scanners = Category::factory()->create();
        $handheld = Category::factory()->childOf($scanners)->create();
        $connection = ProductAttribute::factory()->create(['key' => 'connection']);
        $ipRating = ProductAttribute::factory()->create(['key' => 'ip_rating']);
        $scanners->specAttributes()->attach($connection->id, ['sort' => 20, 'is_filterable' => true]);
        $handheld->specAttributes()->attach($ipRating->id, ['sort' => 10, 'is_filterable' => false]);

        $effective = $handheld->effectiveSpecAttributes();

        $this->assertSame(['ip_rating', 'connection'], $effective->pluck('key')->all());
        $this->assertFalse($effective->first()->pivot->is_filterable);
        $this->assertSame(['connection'], $scanners->effectiveSpecAttributes()->pluck('key')->all());
        $this->assertTrue($handheld->children()->doesntExist() && $scanners->children->contains($handheld));
    }

    public function test_attribute_labels_and_option_labels_follow_the_locale(): void
    {
        $attribute = ProductAttribute::factory()->create();

        $this->assertSame('Ulanish', $attribute->label('uz'));
        $this->assertSame('Подключение', $attribute->label('ru'));
        $this->assertSame('Wireless', $attribute->optionLabel('wireless', 'en'));
        $this->assertSame('Ulanish', $attribute->label('de'), 'An unknown locale falls back to uz.');
        $this->assertSame('unknown', $attribute->optionLabel('unknown'));
    }

    public function test_spec_values_are_stored_typed_and_replaced_per_attribute(): void
    {
        $product = Product::factory()->equipment()->create();
        ProductAttribute::factory()->create(['key' => 'connection']);
        ProductAttribute::factory()->multiselect()->create(['key' => 'interfaces']);
        ProductAttribute::factory()->boolean()->create(['key' => 'cutter']);
        ProductAttribute::factory()->number('inch')->create(['key' => 'screen_inch']);

        $product->syncSpecValues(['connection' => 'wireless', 'interfaces' => ['usb', 'bluetooth'], 'cutter' => true, 'screen_inch' => 5.5]);
        $product->syncSpecValues(['interfaces' => ['ethernet']]);

        $values = $product->specValues()->with('productAttribute')->get()->groupBy(fn ($value) => $value->productAttribute->key);

        $this->assertSame('wireless', $values['connection']->sole()->value_text);
        $this->assertSame(['ethernet'], $values['interfaces']->pluck('value_text')->all(), 'Re-syncing an attribute replaces its values.');
        $this->assertTrue($values['cutter']->sole()->value());
        $this->assertSame(5.5, $values['screen_inch']->sole()->value());
        $this->assertNull($values['screen_inch']->sole()->value_text);
    }

    public function test_spec_values_refuse_unknown_keys_options_and_typed_spec_fields(): void
    {
        $product = Product::factory()->create();
        ProductAttribute::factory()->create(['key' => 'connection']);
        ProductAttribute::factory()->number()->create(['key' => 'label_core', 'spec_field' => 'label.core_mm']);

        foreach ([['nope' => 'x'], ['connection' => 'infrared'], ['label_core' => 40]] as $values) {
            try {
                $product->syncSpecValues($values);
                $this->fail('Accepted '.json_encode($values));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, $product->specValues()->count());
    }

    public function test_spec_field_attributes_point_at_existing_typed_columns(): void
    {
        foreach (ProductAttribute::SPEC_FIELDS as $field => [$model, $column]) {
            $this->assertTrue(Schema::hasColumn((new $model)->getTable(), $column), "{$field} → missing column {$column}");
        }
    }

    public function test_label_width_is_the_roll_width_split_between_columns(): void
    {
        $this->assertSame(47.5, LabelSpec::labelWidthFor(100, 2));
        $this->assertSame(61.0, LabelSpec::rollWidthFor(58, 1));
        $this->assertSame(97.0, LabelSpec::rollWidthFor(30, 3));
        $this->assertTrue(LabelSpec::isValidSplit(100, 2));
        $this->assertFalse(LabelSpec::isValidSplit(30, 3), 'Each label would be under the 10 mm minimum.');
        $this->assertFalse(LabelSpec::isValidSplit(200, 7), 'At most 6 columns.');

        $fromLabel = LabelSpec::factory()->create(['width_mm' => 30, 'columns' => 3, 'roll_width_mm' => null]);
        $fromRoll = LabelSpec::factory()->create(['width_mm' => null, 'columns' => 2, 'roll_width_mm' => 100]);

        $this->assertSame('97.0', $fromLabel->roll_width_mm);
        $this->assertSame('47.5', $fromRoll->width_mm);
        $this->assertSame(1, LabelSpec::factory()->create()->fresh()->columns, 'Columns default to 1.');
    }

    public function test_label_and_ribbon_fit_follows_the_printer_media_limits(): void
    {
        $desktopTransfer = LabelPrinterSpec::factory()->create();
        $directThermal = LabelPrinterSpec::factory()->directThermal()->create(['max_media_width_mm' => 82]);

        $label = LabelSpec::factory()->create();
        $wideThreeAcross = LabelSpec::factory()->create(['width_mm' => 40, 'columns' => 3, 'roll_width_mm' => null]);
        $transferLabel = LabelSpec::factory()->material(LabelMaterial::ThermalTransferPaper)->create();
        $bigCore = LabelSpec::factory()->create(['core_mm' => 76]);

        $this->assertTrue($label->fitsPrinter($desktopTransfer));
        $this->assertTrue($label->fitsPrinter($directThermal));
        $this->assertSame('127.0', $wideThreeAcross->roll_width_mm);
        $this->assertFalse($wideThreeAcross->fitsPrinter($desktopTransfer), 'A 127 mm roll is wider than 118 mm media.');
        $this->assertFalse($transferLabel->fitsPrinter($directThermal), 'Thermal transfer labels need a ribbon.');
        $this->assertTrue($transferLabel->fitsPrinter($desktopTransfer));
        $this->assertFalse($bigCore->fitsPrinter($desktopTransfer));

        $ribbon = RibbonSpec::factory()->create();
        $this->assertTrue($ribbon->fitsPrinter($desktopTransfer));
        $this->assertFalse($ribbon->fitsPrinter($directThermal));
        $this->assertFalse(RibbonSpec::factory()->create(['winding' => RibbonWinding::In])->fitsPrinter($desktopTransfer));
        $this->assertFalse(RibbonSpec::factory()->create(['length_m' => 450])->fitsPrinter($desktopTransfer));
        $this->assertFalse(RibbonSpec::factory()->create(['core_mm' => 25.4])->fitsPrinter($desktopTransfer));
    }

    public function test_compatibility_lists_products_we_sell_and_models_we_dont(): void
    {
        $printer = Product::factory()->equipment()->create(['name' => 'Zebra ZD421t']);
        $printhead = Product::factory()->sparePart()->create();

        $printhead->compatibilities()->create(['compatible_product_id' => $printer->id]);
        $named = $printhead->compatibilities()->create(['model_name' => ' Zebra ZD-420t ']);

        $this->assertSame('Zebra ZD-420t', $named->model_name);
        $this->assertSame('zebrazd420t', $named->model_key);
        $this->assertTrue($printhead->compatibleModels->contains($printer), 'Free-text rows are not product links.');
        $this->assertCount(1, $printhead->compatibleModels);
        $this->assertTrue($printer->compatibleSupplies->contains($printhead));
        $this->assertSame(['Zebra ZD421t', 'Zebra ZD-420t'], $printhead->compatibilities()->with('compatibleProduct')->orderBy('id')->get()->map->modelLabel()->all());
        $this->assertTrue(ProductCompatibility::where('model_key', ProductCompatibility::modelKey('zebra zd420T'))->exists());
    }

    public function test_a_compatibility_row_needs_exactly_one_target(): void
    {
        $part = Product::factory()->sparePart()->create();

        foreach ([[], ['compatible_product_id' => Product::factory()->create()->id, 'model_name' => 'Zebra ZD420t']] as $attributes) {
            try {
                $part->compatibilities()->create($attributes);
                $this->fail('Accepted '.json_encode($attributes));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_1c_product_sync_never_writes_specs_or_compatibility(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.retries' => 1,
            'one_c.retry_sleep_ms' => 0,
            'one_c.endpoints.products.method' => 'GET',
            'one_c.endpoints.products.path' => '/products',
        ]);

        $printer = Product::factory()->equipment()->create(['external_1c_id' => 'P-1', 'sku' => 'ZD421T', 'name' => 'Old name']);
        $label = Product::factory()->consumable()->create(['external_1c_id' => 'P-2', 'sku' => 'ML-5840']);
        $printerSpec = LabelPrinterSpec::factory()->create(['product_id' => $printer->id]);
        $labelSpec = LabelSpec::factory()->create(['product_id' => $label->id]);
        $attribute = ProductAttribute::factory()->create(['key' => 'connection', 'type' => AttributeType::Select]);
        $printer->syncSpecValues(['connection' => 'wired']);
        $label->compatibilities()->create(['model_name' => 'Zebra ZD420t']);
        $before = [$printerSpec->fresh()->toArray(), $labelSpec->fresh()->toArray()];

        // S16: the real crm/item reply ({ count, data[] }, 1C field names, crm = 1), still carrying hostile spec keys.
        Http::fake(['1c.test/*' => Http::response(['count' => 2, 'data' => [
            ['id' => 'P-1', 'code' => 'ZD421T', 'name' => 'Zebra ZD421t', 'crm' => 1, 'dpi' => 300, 'specs' => ['connection' => 'wireless'], 'print_method' => 'direct_thermal'],
            ['id' => 'P-2', 'code' => 'ML-5840', 'name' => 'Termoetiketka 58×40', 'crm' => 1, 'width_mm' => 100, 'columns' => 4, 'compatible' => ['Godex G500']],
        ]])]);

        app(SyncRunner::class)->run(OneCSyncType::Products, SyncTrigger::Schedule);

        $this->assertSame('Zebra ZD421t', $printer->fresh()->name, 'The sync ran.');
        $this->assertSame($before, [$printerSpec->fresh()->toArray(), $labelSpec->fresh()->toArray()]);
        $this->assertSame('wired', $printer->specValues()->where('product_attribute_id', $attribute->id)->sole()->value_text);
        $this->assertSame(['Zebra ZD420t'], $label->compatibilities()->pluck('model_name')->all());
        $this->assertEmpty(array_intersect(Product::ONE_C_OWNED_COLUMNS, ['dpi', 'print_method', 'width_mm', 'columns', 'specs']));
    }
}
