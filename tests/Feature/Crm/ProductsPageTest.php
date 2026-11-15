<?php

namespace Tests\Feature\Crm;

use App\Enums\AttributeType;
use App\Enums\LabelMaterial;
use App\Enums\ProductBadge;
use App\Enums\ProductStatus;
use App\Livewire\Crm\Products\Form;
use App\Livewire\Crm\Products\Index;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LabelPrinterSpec;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductCompatibility;
use App\Models\ProductImage;
use App\Models\RibbonSpec;
use App\Models\User;
use App\Services\Products\ProductEditor;
use App\Services\Shop\ShopLocale;
use App\Services\Shop\Storefront;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * CRM Products screen (S7, user 2026-11-04): list with search, filters and bulk edit; the product page editing only
 * CRM-owned columns (texts per language, specs, typed specs, compatibility, advanced SEO); permissions (admin and
 * operator manage; sales-manager, technical-service and purchase-manager view only); the shop's per-language texts.
 */
class ProductsPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    private Category $labels;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->operator = User::factory()->create()->assignRole('operator');
        $this->labels = Category::factory()->create(['name' => 'Termoetiketkalar', 'slug' => 'termo']);
        $this->product = Product::factory()->create([
            'sku' => 'ML-58-40', 'name' => 'Termoetiketka 58×40', 'barcode' => '4780000000017', 'category_id' => $this->labels->id,
            'seo_title' => 'Termoetiketka 58×40 — narxi', 'description' => '<p>Oʻzbekcha tavsif</p>',
        ]);
    }

    private function staff(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    /**
     * @return array<string, array{string, int, bool}>
     */
    public static function roles(): array
    {
        return [
            'admin' => ['admin', 200, true],
            'operator' => ['operator', 200, true],
            'sales-manager' => ['sales-manager', 200, false],
            'technical-service' => ['technical-service', 200, false],
            'purchase-manager' => ['purchase-manager', 200, false],
            'finance' => ['finance', 403, false],
            'delivery' => ['delivery', 403, false],
        ];
    }

    #[DataProvider('roles')]
    public function test_who_sees_and_who_edits_products(string $role, int $status, bool $manages): void
    {
        $user = $this->staff($role);

        $list = $this->actingAs($user)->get(route('crm.products'))->assertStatus($status);
        $page = $this->actingAs($user)->get(route('crm.products.show', $this->product))->assertStatus($status);

        if ($status !== 200) {
            return;
        }

        $list->assertSee('ML-58-40');

        if ($manages) {
            $list->assertSee('data-select-row="'.$this->product->id.'"', false)->assertSee('data-photos-link', false);
            $page->assertSee('data-action="save"', false)->assertSee('data-unsaved-guard', false)->assertDontSee('data-view-only', false);
        } else {
            $list->assertDontSee('data-select-row', false)->assertDontSee('data-photos-link', false);
            $page->assertSee('data-view-only', false)->assertDontSee('data-action="save"', false)->assertSee('disabled', false);
        }
    }

    public function test_view_only_roles_cannot_run_any_action(): void
    {
        foreach (['sales-manager', 'technical-service', 'purchase-manager'] as $role) {
            $user = $this->staff($role);

            Livewire::actingAs($user)->test(Form::class, ['product' => $this->product])->call('save')->assertForbidden();
            Livewire::actingAs($user)->test(Form::class, ['product' => $this->product])->set('compatModel', 'Zebra ZD420')->call('addCompatModel')->assertForbidden();
            Livewire::actingAs($user)->test(Form::class, ['product' => $this->product])->call('removeCompat', 0)->assertForbidden();
            Livewire::actingAs($user)->test(Index::class)->set('selected', [$this->product->id])->set('bulkValue', 'archived')->call('applyBulk')->assertForbidden();
        }

        $this->assertSame(ProductStatus::Active, $this->product->fresh()->status);
    }

    public function test_the_list_searches_name_sku_and_barcode_from_three_characters(): void
    {
        $other = Product::factory()->create(['sku' => 'ZB-ZD421', 'name' => 'Zebra ZD421t printer', 'barcode' => '5000000000001']);

        $component = Livewire::actingAs($this->admin)->test(Index::class);

        $component->set('search', 'ze')->assertSee('ML-58-40')->assertSee('ZB-ZD421');
        $component->set('search', 'zebra')->assertSee('ZB-ZD421')->assertDontSee('ML-58-40');
        $component->set('search', 'ml-58')->assertSee('ML-58-40')->assertDontSee('ZB-ZD421');
        $component->set('search', '478000')->assertSee('ML-58-40')->assertDontSee('ZB-ZD421');
        $component->set('search', '%%%')->assertDontSee('ML-58-40')->assertDontSee($other->sku);
    }

    public function test_the_list_filters(): void
    {
        $child = Category::factory()->childOf($this->labels)->create(['name' => 'Kichik']);
        $brand = Brand::factory()->create(['name' => 'Zebra']);
        $inChild = Product::factory()->create(['sku' => 'CHILD-1', 'category_id' => $child->id, 'brand_id' => $brand->id, 'badge' => ProductBadge::Hit]);
        $noBrand = Product::factory()->draft()->create(['sku' => 'NOBRAND-1', 'brand_id' => null, 'category_id' => null]);
        $translated = Product::factory()->create(['sku' => 'FULL-1', 'seo_title' => 'Uz', 'translations' => ['ru' => ['seo_title' => 'Ru'], 'en' => ['seo_title' => 'En']]]);
        ProductImage::factory()->create(['product_id' => $translated->id]);

        $component = Livewire::actingAs($this->admin)->test(Index::class);

        $component->set('category', (string) $this->labels->id)->assertSee(['ML-58-40', 'CHILD-1'])->assertDontSee('NOBRAND-1');
        $component->set('category', (string) $child->id)->assertSee('CHILD-1')->assertDontSee('ML-58-40');
        $component->set('category', '')->set('brand', (string) $brand->id)->assertSee('CHILD-1')->assertDontSee('ML-58-40');
        $component->set('brand', 'none')->assertSee('NOBRAND-1')->assertDontSee('CHILD-1');
        $component->set('brand', '')->set('status', 'draft')->assertSee('NOBRAND-1')->assertDontSee('ML-58-40');
        $component->set('status', '')->set('badge', 'hit')->assertSee('CHILD-1')->assertDontSee('ML-58-40');
        $component->set('badge', 'none')->assertSee('ML-58-40')->assertDontSee('CHILD-1');
        $component->set('badge', '')->set('missingTranslation', true)->assertSee('ML-58-40')->assertDontSee('FULL-1')->assertDontSee('NOBRAND-1');
        $component->set('missingTranslation', false)->set('noPhoto', true)->assertSee('ML-58-40')->assertDontSee('FULL-1');
        $component->call('clearFilters')->assertSet('noPhoto', false)->assertSee(['ML-58-40', 'FULL-1', 'CHILD-1', 'NOBRAND-1']);

        $this->actingAs($this->admin)->get(route('crm.products', ['missing' => 1, 'brand' => 'none']))->assertOk()->assertDontSee('FULL-1');
        $this->assertSame([$this->product->id], Product::query()->whereKey([$this->product->id, $translated->id, $inChild->id])->missingTranslation()->pluck('id')->all());
    }

    public function test_row_links_follow_permissions_and_shop_visibility(): void
    {
        $saasCategory = Category::factory()->create(['icon' => 'cloud']);
        $vps = Product::factory()->saas()->create(['sku' => 'SAAS-VPS', 'category_id' => $saasCategory->id]);
        $draft = Product::factory()->draft()->create(['sku' => 'DRAFT-1']);

        $this->actingAs($this->admin)->get(route('crm.products'))->assertOk()
            ->assertSee('data-saas-pricing-link="'.$vps->id.'"', false)
            ->assertDontSee('data-saas-pricing-link="'.$this->product->id.'"', false)
            ->assertSee('data-shop-link="'.$this->product->id.'"', false)
            ->assertDontSee('data-shop-link="'.$draft->id.'"', false)
            ->assertSee(route('crm.products.images', $this->product), false);

        $this->actingAs($this->operator)->get(route('crm.products'))->assertOk()
            ->assertDontSee('data-saas-pricing-link', false)
            ->assertSee('data-photos-link="'.$this->product->id.'"', false);
    }

    public function test_bulk_edit_sets_each_field_and_reports_the_count(): void
    {
        $second = Product::factory()->create(['seo_title' => 'Ikkinchi']);
        $brand = Brand::factory()->create();
        $category = Category::factory()->create();
        $ids = [$this->product->id, $second->id];

        $component = Livewire::actingAs($this->operator)->test(Index::class)->set('selected', array_map('strval', $ids));

        $component->set('bulkField', 'badge')->set('bulkValue', 'new')->call('applyBulk')->assertReturned(null);
        $this->assertSame([ProductBadge::New, ProductBadge::New], Product::whereKey($ids)->get()->pluck('badge')->all());

        $component->set('selected', $ids)->set('bulkField', 'brand')->set('bulkValue', (string) $brand->id)->call('applyBulk');
        $component->set('selected', $ids)->set('bulkField', 'category')->set('bulkValue', (string) $category->id)->call('applyBulk');
        $component->set('selected', $ids)->set('bulkField', 'status')->set('bulkValue', 'archived')->call('applyBulk')
            ->assertSet('notice', trans_choice('products.bulk.done', 2, ['count' => 2]));

        foreach (Product::whereKey($ids)->get() as $product) {
            $this->assertSame([$brand->id, $category->id, ProductStatus::Archived], [$product->brand_id, $product->category_id, $product->status]);
        }

        $component->set('selected', $ids)->set('bulkField', 'brand')->set('bulkValue', '')->call('applyBulk');
        $component->set('selected', $ids)->set('bulkField', 'badge')->set('bulkValue', '')->call('applyBulk');
        $this->assertSame([[null, null], [null, null]], Product::whereKey($ids)->get()->map(fn ($p) => [$p->brand_id, $p->badge])->all());
    }

    public function test_bulk_edit_rechecks_every_row(): void
    {
        $noSeo = Product::factory()->draft()->create(['sku' => 'NOSEO-1', 'seo_title' => null]);
        $ready = Product::factory()->draft()->create(['sku' => 'READY-1', 'seo_title' => 'Tayyor']);

        Livewire::actingAs($this->admin)->test(Index::class)
            ->set('selected', [$noSeo->id, $ready->id])->set('bulkField', 'status')->set('bulkValue', 'active')
            ->call('applyBulk')
            ->assertSet('notice', trans_choice('products.bulk.done', 1, ['count' => 1]))
            ->assertSee('NOSEO-1')
            ->assertSet('selected', [$noSeo->id]);

        $this->assertSame(ProductStatus::Draft, $noSeo->fresh()->status);
        $this->assertSame(ProductStatus::Active, $ready->fresh()->status);

        // Unknown values, unknown fields and too many rows are refused before anything is written.
        $component = Livewire::actingAs($this->admin)->test(Index::class)->set('selected', [$ready->id]);
        $this->assertIsString($component->set('bulkField', 'category')->set('bulkValue', '999999')->call('applyBulk')->effects['returns'][0] ?? null);
        $this->assertIsString($component->set('bulkField', 'badge')->set('bulkValue', 'bogus')->call('applyBulk')->effects['returns'][0] ?? null);
        $this->assertIsString($component->set('bulkField', 'name')->set('bulkValue', 'x')->call('applyBulk')->effects['returns'][0] ?? null);

        $this->expectException(ValidationException::class);
        app(ProductEditor::class)->bulkUpdate($this->admin, range(1, ProductEditor::BULK_LIMIT + 1), 'status', 'draft');
    }

    public function test_bulk_edit_refuses_a_user_without_manage_on_every_row(): void
    {
        $result = app(ProductEditor::class)->bulkUpdate($this->staff('sales-manager'), [$this->product->id], 'status', 'archived');

        $this->assertSame(0, $result['updated']);
        $this->assertSame('ML-58-40', $result['skipped'][0]['sku']);
        $this->assertSame(ProductStatus::Active, $this->product->fresh()->status);
    }

    public function test_the_page_saves_crm_owned_fields_and_never_one_c_ones(): void
    {
        $brand = Brand::factory()->create();
        $before = $this->product->only(Product::ONE_C_OWNED_COLUMNS);

        Livewire::actingAs($this->operator)->test(Form::class, ['product' => $this->product])
            ->assertSee('data-one-c-fields', false)
            ->set('brandId', (string) $brand->id)
            ->set('kind', 'equipment')
            ->set('isSerialized', true)
            ->set('warrantyMonths', '12')
            ->set('minOrderQty', '2,5')
            ->set('packQty', '10')
            ->set('countryOfOrigin', 'jp')
            ->set('badge', 'recommended')
            ->set('canonicalUrl', 'https://mylabel.uz/product/x')
            ->set('ogImage', '/storage/og/x.png')
            ->set('robotsMeta', 'noindex, follow')
            ->set('structuredData', '{"@type": "Product", "name": "X"}')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('saved', __('products.form.saved'));

        $product = $this->product->fresh();
        $this->assertSame($before, $product->only(Product::ONE_C_OWNED_COLUMNS));
        $this->assertSame([$brand->id, 'equipment', true, 12, '2.500', '10.000', 'JP', ProductBadge::Recommended, 'noindex, follow', ['@type' => 'Product', 'name' => 'X']],
            [$product->brand_id, $product->kind->value, $product->is_serialized, $product->warranty_months, $product->min_order_qty, $product->pack_qty, $product->country_of_origin, $product->badge, $product->robots_meta, $product->structured_data]);
    }

    public function test_the_editor_refuses_one_c_owned_and_unknown_columns(): void
    {
        foreach (['name' => 'Boshqa', 'sku' => 'X-1', 'base_price' => 1, 'seo_title' => 'via columns', 'translations' => []] as $column => $value) {
            try {
                app(ProductEditor::class)->save($this->product, [$column => $value], []);
                $this->fail("{$column} was written.");
            } catch (InvalidArgumentException) {
                $this->assertSame('Termoetiketka 58×40', $this->product->fresh()->name);
            }
        }
    }

    public function test_invalid_values_are_refused(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->set('countryOfOrigin', 'QQ')
            ->set('canonicalUrl', 'ftp://example.com')
            ->set('ogImage', 'javascript:alert(1)')
            ->set('structuredData', '{not json')
            ->set('robotsMeta', 'all')
            ->set('minOrderQty', '0')
            ->set('kind', 'weapon')
            ->set('badge', 'sale')
            ->call('save')
            ->assertHasErrors(['countryOfOrigin', 'canonicalUrl', 'ogImage', 'structuredData', 'robotsMeta', 'minOrderQty', 'kind', 'badge']);
    }

    public function test_texts_are_saved_per_language_and_uz_seo_title_is_needed_to_publish(): void
    {
        $component = Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->set('texts.uz.seo_title', '')
            ->call('save')
            ->assertHasErrors(['texts.uz.seo_title' => 'required']);

        $component->set('status', 'draft')->call('save')->assertHasNoErrors();
        $this->assertNull($this->product->fresh()->seo_title);

        $component->set('status', 'active')
            ->set('texts.uz.seo_title', 'Uz sarlavha')
            ->set('texts.ru.seo_title', 'Ру заголовок')
            ->set('texts.ru.description', '<p>Русское <strong>описание</strong></p><script>alert(1)</script>')
            ->set('texts.en.seo_keywords', 'labels, 58x40')
            ->call('save')
            ->assertHasNoErrors();

        $product = $this->product->fresh();
        $this->assertSame('Uz sarlavha', $product->seo_title);
        $this->assertSame('Ру заголовок', $product->text('seo_title', 'ru'));
        $this->assertSame('<p>Русское <strong>описание</strong></p>', $product->text('description', 'ru'));
        $this->assertSame('Uz sarlavha', $product->text('seo_title', 'en'), 'en falls back to uz');
        $this->assertNull($product->text('seo_title', 'en', false));
        $this->assertSame(['ru' => ['description' => '<p>Русское <strong>описание</strong></p>', 'seo_title' => 'Ру заголовок'], 'en' => ['seo_keywords' => 'labels, 58x40']], $product->translations);
        $this->assertSame(['uz' => 'partial', 'ru' => 'complete', 'en' => 'missing'], collect(['uz', 'ru', 'en'])->mapWithKeys(fn ($l) => [$l => $product->textState($l)])->all());
    }

    public function test_the_shop_page_uses_each_languages_texts_with_uz_fallback(): void
    {
        $this->product->update([
            'seo_title' => 'Uz SEO sarlavha', 'seo_description' => 'Uz meta tavsif', 'description' => '<p>Oʻzbekcha <strong>tavsif</strong></p>',
            'translations' => ['ru' => ['seo_title' => 'Ру SEO заголовок', 'description' => '<p>Русское описание</p>']],
        ]);

        $this->get(ShopLocale::url('shop.product', [$this->product], 'ru'))->assertOk()
            ->assertSee('<title>Ру SEO заголовок — MyLabel</title>', false)
            ->assertSee('<p>Русское описание</p>', false)
            ->assertSee('<meta name="description" content="Uz meta tavsif">', false);

        $this->get(ShopLocale::url('shop.product', [$this->product], 'en'))->assertOk()
            ->assertSee('<title>Uz SEO sarlavha — MyLabel</title>', false)
            ->assertSee('<strong>tavsif</strong>', false);

        $this->product->update(['description' => "Birinchi qator\nIkkinchi <qator>", 'translations' => null]);
        $this->get(ShopLocale::url('shop.product', [$this->product], 'uz'))->assertOk()
            ->assertSee('Birinchi qator<br />', false)->assertSee('Ikkinchi &lt;qator&gt;', false);
    }

    public function test_category_spec_values_are_saved(): void
    {
        $select = ProductAttribute::factory()->create(['key' => 'connection']);
        $number = ProductAttribute::factory()->number()->create(['key' => 'speed']);
        $boolean = ProductAttribute::factory()->boolean()->create(['key' => 'cutter']);
        $multi = ProductAttribute::factory()->multiselect()->create(['key' => 'interfaces']);
        $typed = ProductAttribute::factory()->number()->create(['key' => 'dpi_typed', 'spec_field' => 'printer.dpi']);
        foreach ([$select, $number, $boolean, $multi, $typed] as $sort => $attribute) {
            $this->labels->specAttributes()->attach($attribute->id, ['is_filterable' => true, 'sort' => $sort]);
        }

        $component = Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->assertSee('data-spec-field="connection"', false)
            ->assertDontSee('data-spec-field="dpi_typed"', false)
            ->assertSee('data-typed-spec="printer"', false)
            ->set("specs.{$select->id}", 'wireless')
            ->set("specs.{$number->id}", '152,4')
            ->set("specs.{$boolean->id}", '1')
            ->set("specs.{$multi->id}", ['usb', 'bluetooth'])
            ->call('save')
            ->assertHasNoErrors();

        $values = $this->product->specValues()->get();
        $this->assertSame('wireless', $values->firstWhere('product_attribute_id', $select->id)->value_text);
        $this->assertEqualsWithDelta(152.4, $values->firstWhere('product_attribute_id', $number->id)->value_number, 0.001);
        $this->assertEquals(1, $values->firstWhere('product_attribute_id', $boolean->id)->value_number);
        $this->assertEqualsCanonicalizing(['usb', 'bluetooth'], $values->where('product_attribute_id', $multi->id)->pluck('value_text')->all());

        $component->set("specs.{$select->id}", 'carrier-pigeon')->set("specs.{$multi->id}", ['fax'])->call('save')
            ->assertHasErrors(["specs.{$select->id}", "specs.{$multi->id}.0"]);

        $component->set("specs.{$select->id}", '')->set("specs.{$multi->id}", [])->set("specs.{$boolean->id}", '')->call('save')->assertHasNoErrors();
        $this->assertSame([$number->id], $this->product->specValues()->pluck('product_attribute_id')->all());
        $this->assertSame(AttributeType::Number, $number->type);
    }

    public function test_label_spec_editor_computes_width_and_enforces_columns(): void
    {
        LabelSpec::factory()->create(['product_id' => $this->product->id]);

        $component = Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->assertSee('data-typed-spec="label"', false)
            ->assertSet('label.roll_width_mm', '61')
            ->set('label.roll_width_mm', '97')
            ->set('label.columns', '3')
            ->assertSee('30 mm');

        $component->call('save')->assertHasNoErrors();
        $spec = $this->product->labelSpec()->first();
        $this->assertSame(['97.0', 3, '30.0'], [$spec->roll_width_mm, $spec->columns, $spec->width_mm]);

        $component->set('label.columns', '7')->call('save')->assertHasErrors(['label.columns']);
        $component->set('label.columns', '6')->set('label.roll_width_mm', '50')->call('save')->assertHasErrors(['label.roll_width_mm']);
        $component->set('label.roll_width_mm', '')->set('label.columns', '1')->set('label.height_mm', '')->set('label.material', '')
            ->set('label.core_mm', '')->set('label.labels_per_roll', '')->set('label.roll_diameter_mm', '')->call('save')->assertHasNoErrors();
        $this->assertNull($this->product->labelSpec()->first(), 'emptying every field removes the spec');
    }

    public function test_label_spec_model_recomputes_width_and_refuses_bad_columns(): void
    {
        $spec = LabelSpec::factory()->create(['product_id' => $this->product->id, 'width_mm' => 58, 'columns' => 1]);
        $this->assertSame('61.0', $spec->roll_width_mm);

        $spec->update(['columns' => 2]);
        $this->assertSame('28.0', $spec->fresh()->width_mm, 'roll 61 split in two: (61 - 3 - 2) / 2');

        $spec->update(['roll_width_mm' => 100]);
        $this->assertSame('47.5', $spec->fresh()->width_mm);

        $spec->update(['width_mm' => 40]);
        $this->assertSame('85.0', $spec->fresh()->roll_width_mm, 'a label width changed alone moves the roll width');

        foreach ([0, 7] as $columns) {
            try {
                $spec->fresh()->update(['columns' => $columns]);
                $this->fail("{$columns} columns were saved.");
            } catch (InvalidArgumentException) {
                $this->assertSame(2, $spec->fresh()->columns);
            }
        }

        $this->assertSame(LabelMaterial::Thermal, $spec->fresh()->material);
    }

    public function test_printer_spec_needs_ribbon_fields_for_thermal_transfer(): void
    {
        $printer = Product::factory()->equipment()->create(['seo_title' => 'Printer']);
        LabelPrinterSpec::factory()->create(['product_id' => $printer->id]);

        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $printer])
            ->assertSet('printer.accepted_core_mm', '25, 40')
            ->set('printer.ribbon_max_width_mm', '')
            ->call('save')
            ->assertHasErrors(['printer.ribbon_max_width_mm'])
            ->set('printer.print_method', 'direct_thermal')
            ->set('printer.ribbon_windings', [])
            ->set('printer.accepted_core_mm', '25; 40')
            ->call('save')
            ->assertHasErrors(['printer.accepted_core_mm'])
            ->set('printer.accepted_core_mm', '25, 38,1')
            ->set('printer.dpi', '300')
            ->call('save')
            ->assertHasNoErrors();

        $spec = $printer->labelPrinterSpec()->first();
        $this->assertEquals([300, [25, 38.1]], [$spec->dpi, $spec->accepted_core_mm]);
    }

    public function test_compatibility_editor_adds_products_and_models_without_duplicates(): void
    {
        $printer = Product::factory()->equipment()->create(['sku' => 'ZD-421', 'name' => 'Zebra ZD421 printer']);
        $deleted = Product::factory()->equipment()->create(['name' => 'Zebra old deleted']);
        $deleted->delete();
        ProductCompatibility::create(['product_id' => $this->product->id, 'model_name' => 'Godex G500']);

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['product' => $this->product])
            ->assertSee('Godex G500')
            ->set('compatSearch', 'ze')
            ->assertSee(__('products.compat.min_chars'))
            ->set('compatSearch', 'zebra')
            ->assertSee('compat-option-'.$printer->id, false)
            ->assertDontSee('compat-option-'.$deleted->id, false)
            ->call('addCompatProduct', $printer->id)
            ->call('addCompatProduct', $printer->id)
            ->call('addCompatProduct', $this->product->id)
            ->set('compatModel', 'Zebra ZD-420t')
            ->call('addCompatModel')
            ->assertHasNoErrors()
            ->set('compatModel', 'zebra  zd420T')
            ->call('addCompatModel')
            ->assertHasErrors(['compatModel'])
            ->set('compatModel', ' -- ')
            ->call('addCompatModel')
            ->assertHasErrors(['compatModel']);

        $this->assertCount(3, $component->get('compat'));

        $component->call('removeCompat', 0)->call('save')->assertHasNoErrors();

        $rows = $this->product->compatibilities()->orderBy('id')->get();
        $this->assertSame([$printer->id, null], $rows->pluck('compatible_product_id')->all());
        $this->assertSame([null, 'zebrazd420t'], $rows->pluck('model_key')->all());
        $this->assertFalse(ProductCompatibility::where('model_name', 'Godex G500')->exists());
    }

    public function test_saves_clear_the_shop_menu_cache(): void
    {
        $locales = config('crm.locales');
        $stale = fn () => collect($locales)->each(fn ($locale) => Cache::put(Storefront::catalogMenuCacheKey($locale), ['stale'], 300));
        $cleared = fn () => collect($locales)->each(fn ($locale) => $this->assertFalse(Cache::has(Storefront::catalogMenuCacheKey($locale))));

        $stale();
        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])->set('status', 'archived')->call('save')->assertHasNoErrors();
        $cleared();

        $stale();
        Livewire::actingAs($this->admin)->test(Index::class)->set('selected', [$this->product->id])->set('bulkField', 'category')
            ->set('bulkValue', (string) Category::factory()->create()->id)->call('applyBulk');
        $cleared();
    }

    public function test_text_only_saves_keep_label_ribbon_and_printer_specs(): void
    {
        LabelSpec::factory()->create(['product_id' => $this->product->id, 'roll_width_mm' => 97, 'columns' => 3]);
        $ribbon = Product::factory()->create(['seo_title' => 'Ribbon']);
        $ribbonSpec = RibbonSpec::factory()->create(['product_id' => $ribbon->id]);
        $printer = Product::factory()->equipment()->create(['seo_title' => 'Printer']);
        $printerSpec = LabelPrinterSpec::factory()->create(['product_id' => $printer->id]);
        $fields = ['type', 'width_mm', 'length_m', 'core_mm', 'winding'];

        foreach ([$this->product, $ribbon, $printer] as $product) {
            Livewire::actingAs($this->operator)->test(Form::class, ['product' => $product])
                ->set('texts.ru.seo_title', 'Только текст')
                ->call('save')
                ->assertHasNoErrors()
                ->assertSet('saved', __('products.form.saved'));

            $this->assertSame('Только текст', $product->fresh()->text('seo_title', 'ru', false));
        }

        $label = $this->product->labelSpec()->first();
        $this->assertSame(['97.0', 3, '30.0'], [$label->roll_width_mm, $label->columns, $label->width_mm]);
        $this->assertEquals($ribbonSpec->fresh()->only($fields), $ribbon->ribbonSpec()->first()->only($fields));
        $this->assertEquals(
            $printerSpec->fresh()->only(['print_method', 'dpi', 'max_media_width_mm', 'accepted_core_mm', 'ribbon_windings']),
            $printer->labelPrinterSpec()->first()->only(['print_method', 'dpi', 'max_media_width_mm', 'accepted_core_mm', 'ribbon_windings']),
        );
    }

    public function test_a_failed_save_asks_the_view_to_focus_the_error_summary(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->set('structuredData', '{nope')
            ->call('save')
            ->assertHasErrors(['structuredData'])
            ->assertDispatched('product-save-failed')
            ->assertSee('data-error-summary', false);

        $this->actingAs($this->admin)->get(route('crm.products.show', $this->product))
            ->assertSee('x-on:product-save-failed.window', false);
    }

    public function test_a_custom_canonical_applies_to_the_uz_page_only(): void
    {
        $this->product->update(['canonical_url' => 'https://example.uz/original']);

        $this->get(ShopLocale::url('shop.product', [$this->product], 'uz'))->assertOk()
            ->assertSee('<link rel="canonical" href="https://example.uz/original">', false);

        foreach (['ru', 'en'] as $locale) {
            $own = ShopLocale::url('shop.product', [$this->product], $locale);
            $this->get($own)->assertOk()
                ->assertSee('<link rel="canonical" href="'.$own.'">', false)
                ->assertDontSee('https://example.uz/original', false);
        }
    }

    public function test_phone_and_tablet_layout_rules(): void
    {
        $this->actingAs($this->admin)->get(route('crm.products'))->assertOk()
            ->assertSee('@container overflow-hidden', false)
            ->assertSee('divide-y divide-line @4xl:hidden', false)
            ->assertSee('hidden overflow-x-auto @4xl:block', false)
            ->assertSee('flex min-h-11 items-center text-[15px] font-semibold', false);

        $this->actingAs($this->admin)->get(route('crm.products.show', $this->product))->assertOk()
            ->assertDontSee('font-mono text-[13px]', false);
    }

    public function test_unknown_products_are_not_found(): void
    {
        $this->actingAs($this->admin)->get('/crm/products/999999')->assertNotFound();
    }
}
