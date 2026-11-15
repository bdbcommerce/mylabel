<?php

namespace Tests\Feature\Shop;

use App\Models\Brand;
use App\Models\Category;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * S2 (user, 2026-10-31): list-shaped shop query params (?brand[]=x, ?f[dpi][]=203) turned into junk keys
 * (?brand.=x) after a Livewire update. Shop pages now redirect them to the comma-joined form the filters use.
 */
class ShopQueryFlattenTest extends TestCase
{
    use RefreshDatabase;

    private string $hotFile;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hotFile = storage_path('framework/testing/shop-query-flatten-vite.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://vite.test');
        Vite::useHotFile($this->hotFile);

        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz', 'is_default' => true]);
        Setting::create(['key' => 'stock.default_warehouse_id', 'value' => Warehouse::factory()->create()->id]);
        $this->category = Category::factory()->create(['slug' => 'labels']);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);

        parent::tearDown();
    }

    public function test_list_shaped_filters_redirect_to_the_comma_joined_url(): void
    {
        $this->get('/catalog/labels?brand[]=zebra&brand[]=tsc&f[dpi][]=203&f[dpi][]=300&sort=price_asc')
            ->assertStatus(301)
            ->assertRedirect(url('/catalog/labels?brand=zebra,tsc&f%5Bdpi%5D=203,300&sort=price_asc'));
    }

    public function test_the_redirect_keeps_the_language_prefix(): void
    {
        $this->get('/ru/catalog/labels?brand[]=zebra')->assertRedirect(url('/ru/catalog/labels?brand=zebra'));
        $this->get('/en/search?q[]=zebra')->assertRedirect(url('/en/search?q=zebra'));
    }

    public function test_the_redirected_url_applies_the_filter(): void
    {
        $zebra = Brand::factory()->create(['name' => 'Zebra', 'slug' => 'zebra']);
        $tsc = Brand::factory()->create(['name' => 'TSC', 'slug' => 'tsc']);
        Product::factory()->create(['category_id' => $this->category->id, 'brand_id' => $zebra->id, 'name' => 'Zebra ZD421t']);
        Product::factory()->create(['category_id' => $this->category->id, 'brand_id' => $tsc->id, 'name' => 'TSC TE200']);

        $this->followingRedirects()->get('/catalog/labels?brand[]=zebra')
            ->assertOk()
            ->assertSee('Zebra ZD421t')
            ->assertDontSee('TSC TE200');
    }

    public function test_clean_urls_and_deeper_nesting(): void
    {
        $this->get('/catalog/labels?brand=zebra,tsc&f[dpi]=203')->assertOk();
        $this->get('/catalog/labels?brand[a][b]=x&stock=in')->assertRedirect(url('/catalog/labels?stock=in'));
    }
}
