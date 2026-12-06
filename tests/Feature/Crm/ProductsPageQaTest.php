<?php

namespace Tests\Feature\Crm;

use App\Enums\OneCSyncType;
use App\Enums\ProductBadge;
use App\Enums\ProductStatus;
use App\Enums\SyncTrigger;
use App\Livewire\Crm\Products\Form;
use App\Livewire\Crm\Products\Index;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\User;
use App\Services\OneC\SyncRunner;
use App\Services\Products\ProductEditor;
use App\Services\Shop\ShopLocale;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA additions for S7 (CRM Products screen): XSS through every language and the shop render, the 1C product sync
 * leaving every CRM-owned field (texts per language, badge, category, specs) alone, direct Livewire calls by
 * roles without access, bulk edit edge cases and spec values outside the current category.
 */
class ProductsPageQaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Category $category;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->category = Category::factory()->create(['slug' => 'qa-cat']);
        $this->product = Product::factory()->create([
            'sku' => 'QA-1', 'name' => 'QA product', 'category_id' => $this->category->id, 'seo_title' => 'QA sarlavha',
            'external_1c_id' => 'QA-EXT-1',
        ]);
    }

    public function test_xss_in_every_language_is_cleaned_before_save_and_on_the_shop_page(): void
    {
        $payloads = [
            '<p>ok</p><script>alert(1)</script><img src=x onerror=alert(2)><a href="javascript:alert(3)">x</a><svg onload=alert(4)></svg>',
            '<p onclick="alert(5)">ru</p><iframe src="https://evil.test"></iframe><a href="  JaVaScRiPt:alert(6)">y</a>',
            '<p>en</p><style>body{display:none}</style><a href="data:text/html,<script>alert(7)</script>">z</a><math><mi>m</mi></math>',
        ];

        $component = Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product]);
        foreach (['uz', 'ru', 'en'] as $index => $locale) {
            $component->set("texts.{$locale}.description", $payloads[$index]);
        }
        $component->set('texts.ru.seo_title', '"><script>alert(8)</script>')->call('save')->assertHasNoErrors();

        $product = $this->product->fresh();
        foreach (['uz', 'ru', 'en'] as $locale) {
            $html = (string) $product->text('description', $locale, false);
            foreach (['<script', 'onerror', 'onclick', 'onload', 'javascript:', 'data:text', '<iframe', '<style', '<svg', '<math'] as $bad) {
                $this->assertStringNotContainsStringIgnoringCase($bad, $html, "{$locale}: {$bad} survived");
            }
        }

        foreach (['uz', 'ru', 'en'] as $locale) {
            $page = $this->get(ShopLocale::url('shop.product', [$product], $locale))->assertOk()->getContent();
            foreach (['<script>alert', 'onerror=', 'onclick=', 'onload=', 'javascript:', '<iframe', '<svg onload'] as $bad) {
                $this->assertStringNotContainsStringIgnoringCase($bad, $page, "shop {$locale}: {$bad}");
            }
        }

        $this->get(ShopLocale::url('shop.product', [$product], 'ru'))
            ->assertSee('<title>&quot;&gt;&lt;script&gt;alert(8)&lt;/script&gt; — MyLabel</title>', false);
    }

    public function test_structured_data_cannot_break_out_of_its_script_tag(): void
    {
        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->set('structuredData', '{"@type": "Product", "name": "</script><script>alert(9)</script>"}')
            ->call('save')->assertHasNoErrors();

        $page = $this->get(ShopLocale::url('shop.product', [$this->product->fresh()], 'uz'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(9)', $page);
        $this->assertStringContainsString('</script>', $page);
    }

    public function test_the_1c_product_sync_never_overwrites_crm_owned_fields(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.auth_style' => 'bearer', 'one_c.retries' => 1, 'one_c.retry_sleep_ms' => 0,
            'one_c.endpoints.products.method' => 'GET', 'one_c.endpoints.products.path' => '/products',
        ]);
        $brand = Brand::factory()->create();
        $attribute = ProductAttribute::factory()->create(['key' => 'qa_conn']);
        $this->category->specAttributes()->attach($attribute->id, ['is_filterable' => true, 'sort' => 1]);

        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->set('brandId', (string) $brand->id)->set('badge', 'hit')->set('warrantyMonths', '24')
            ->set('texts.uz.description', '<p>Uz tavsif</p>')->set('texts.ru.seo_title', 'Ру')->set('texts.en.description', '<p>En text</p>')
            ->set('texts.uz.seo_keywords', 'uz kw')->set("specs.{$attribute->id}", 'wireless')->set('canonicalUrl', 'https://mylabel.uz/x')
            ->call('save')->assertHasNoErrors();

        $before = $this->product->fresh()->only(Product::CRM_OWNED_COLUMNS);

        // S16: the endpoint reads { count, data[] } with the 1C field names (id, code); the hostile CRM names stay in.
        Http::fake(['1c.test/*' => Http::response(['count' => 1, 'data' => [[
            'id' => 'QA-EXT-1', 'code' => 'QA-1', 'crm' => 1, 'name' => 'Renamed in 1C', 'base_price' => 777000,
            'description' => '<script>alert(1)</script>', 'seo_title' => '1C title', 'translations' => ['ru' => ['seo_title' => '1C']],
            'badge' => 'new', 'category_id' => 999, 'brand_id' => null, 'status' => 'archived', 'slug' => 'from-1c', 'canonical_url' => 'https://evil.test',
        ]]])]);

        $log = app(SyncRunner::class)->run(OneCSyncType::Products, SyncTrigger::Schedule);
        $this->assertSame([0, 1, 0], [$log->records_created, $log->records_updated, $log->records_failed]);

        $product = $this->product->fresh();
        $this->assertSame('Renamed in 1C', $product->name);
        $this->assertSame('777000.00', $product->base_price);
        $this->assertSame($before, $product->only(Product::CRM_OWNED_COLUMNS));
        $this->assertSame(['wireless'], $product->specValues()->pluck('value_text')->all());
    }

    public function test_roles_without_access_cannot_mount_or_call_the_components(): void
    {
        foreach (['finance', 'delivery', 'customer', 'supplier'] as $role) {
            $user = User::factory()->create()->assignRole($role);
            Livewire::actingAs($user)->test(Form::class, ['product' => $this->product])->assertForbidden();
            Livewire::actingAs($user)->test(Index::class)->assertForbidden();
            $this->assertSame(0, app(ProductEditor::class)->bulkUpdate($user, [$this->product->id], 'badge', 'hit')['updated']);
        }

        $viewer = User::factory()->create()->assignRole('sales-manager');
        Livewire::actingAs($viewer)->test(Form::class, ['product' => $this->product])->call('addCompatProduct', $this->product->id)->assertForbidden();
        Livewire::actingAs($viewer)->test(Index::class)->call('togglePage')->assertForbidden();

        $this->assertNull($this->product->fresh()->badge);
    }

    public function test_bulk_edit_ignores_deleted_rows_and_never_writes_one_c_columns(): void
    {
        $other = Product::factory()->create(['sku' => 'QA-2', 'seo_title' => 'x']);
        $deleted = Product::factory()->create(['sku' => 'QA-DEL']);
        $deleted->delete();
        $before = Product::whereKey([$this->product->id, $other->id])->get()->map->only(Product::ONE_C_OWNED_COLUMNS)->all();

        $result = app(ProductEditor::class)->bulkUpdate($this->admin, [$this->product->id, $other->id, $deleted->id], 'badge', 'recommended');

        $this->assertSame(2, $result['updated']);
        $this->assertNull(Product::withTrashed()->find($deleted->id)->badge);
        $this->assertSame([ProductBadge::Recommended, ProductBadge::Recommended], Product::whereKey([$this->product->id, $other->id])->pluck('badge')->all());
        $this->assertSame($before, Product::whereKey([$this->product->id, $other->id])->get()->map->only(Product::ONE_C_OWNED_COLUMNS)->all());
    }

    public function test_bulk_selection_is_capped_at_the_limit(): void
    {
        $ids = Product::factory()->count(ProductEditor::BULK_LIMIT + 5)->create()->pluck('id')->all();

        Livewire::actingAs($this->admin)->test(Index::class)->set('selected', $ids)
            ->assertCount('selected', ProductEditor::BULK_LIMIT);
    }

    public function test_spec_values_outside_the_new_category_are_kept(): void
    {
        $attribute = ProductAttribute::factory()->create(['key' => 'qa_old']);
        $this->category->specAttributes()->attach($attribute->id, ['is_filterable' => true, 'sort' => 1]);
        $this->product->syncSpecValues(['qa_old' => 'wireless']);
        $newCategory = Category::factory()->create();

        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->set('categoryId', (string) $newCategory->id)->call('save')->assertHasNoErrors();

        $this->assertSame($newCategory->id, $this->product->fresh()->category_id);
        $this->assertSame(['wireless'], $this->product->specValues()->pluck('value_text')->all());
    }

    public function test_an_empty_editor_description_does_not_hide_the_uz_fallback(): void
    {
        $this->product->update(['description' => '<p>Uz tavsif</p>']);

        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->set('texts.ru.description', '<p></p>')->set('texts.en.description', '<p> &nbsp; </p>')->call('save')->assertHasNoErrors();

        $product = $this->product->fresh();
        $this->assertNull($product->translations);
        $this->get(ShopLocale::url('shop.product', [$product], 'ru'))->assertSee('<p>Uz tavsif</p>', false);
    }

    public function test_draft_product_without_seo_title_may_be_saved_and_bulk_cannot_publish_it(): void
    {
        $draft = Product::factory()->draft()->create(['seo_title' => null, 'sku' => 'QA-DRAFT']);

        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $draft])->set('badge', 'new')->call('save')->assertHasNoErrors();
        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $draft])->set('status', 'active')->call('save')->assertHasErrors(['texts.uz.seo_title']);

        $result = app(ProductEditor::class)->bulkUpdate($this->admin, [$draft->id], 'status', 'active');
        $this->assertSame([0, 'QA-DRAFT'], [$result['updated'], $result['skipped'][0]['sku']]);
        $this->assertSame(ProductStatus::Draft, $draft->fresh()->status);
    }

    /**
     * QA D1 (S7): a label product whose roll width and columns are left as they are must still save (e.g. a text-only
     * change). Found in the browser as a 500 (NOT NULL label_specs.width_mm).
     */
    public function test_a_label_product_saves_when_the_roll_is_unchanged(): void
    {
        LabelSpec::factory()->create(['product_id' => $this->product->id, 'roll_width_mm' => 61, 'columns' => 1]);

        Livewire::actingAs($this->admin)->test(Form::class, ['product' => $this->product])
            ->set('texts.uz.seo_description', 'Faqat matn oʻzgardi')
            ->call('save')
            ->assertHasNoErrors();

        $spec = $this->product->labelSpec()->first();
        $this->assertSame(['61.0', 1, '58.0'], [$spec->roll_width_mm, $spec->columns, $spec->width_mm]);
        $this->assertSame('Faqat matn oʻzgardi', $this->product->fresh()->seo_description);
    }
}
