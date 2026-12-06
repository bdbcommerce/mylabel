<?php

namespace Tests\Feature\Drawings;

use App\Enums\DrawingStatus;
use App\Enums\DrawingView;
use App\Enums\ImageSource;
use App\Enums\OneCSyncType;
use App\Enums\SyncTrigger;
use App\Jobs\DrawProductImages;
use App\Livewire\Crm\Products\Images;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ReceiptRollSpec;
use App\Models\RibbonSpec;
use App\Models\Setting;
use App\Models\User;
use App\Services\Categories\CategoryManager;
use App\Services\OneC\SyncRunner;
use App\Services\Products\Drawings\DrawingSettings;
use App\Services\Products\Drawings\FakeSvgRasterizer;
use App\Services\Products\Drawings\ProductDrawings;
use App\Services\Products\Drawings\RasterizerUnavailable;
use App\Services\Products\Drawings\SvgRasterizer;
use App\Services\Products\ProductEditor;
use App\Services\Products\ProductImages;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S11b auto-drawn images: the job creates, redraws and removes them (rows + files), the gallery order and main-photo
 * rules with uploads, the category / product / spec triggers, failures keep the old set, the 1C sync never touches the
 * drawing columns, and the Photos page can't change drawn images.
 */
class ProductDrawingsTest extends TestCase
{
    use RefreshDatabase;

    private FakeSvgRasterizer $rasterizer;

    private Category $labels;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->rasterizer = new FakeSvgRasterizer;
        $this->app->instance(SvgRasterizer::class, $this->rasterizer);
        $parent = Category::factory()->create(['slug' => 'labels-ribbons', 'draw_images' => true]);
        $this->labels = Category::factory()->childOf($parent)->create(['slug' => 'thermal-labels']);
    }

    private function labelProduct(array $spec = [], ?Category $category = null): Product
    {
        $product = Product::factory()->consumable()->create(['category_id' => ($category ?? $this->labels)->id]);
        LabelSpec::factory()->create(['product_id' => $product->id, ...$spec]);

        return $product->fresh();
    }

    private function draw(Product $product): Product
    {
        DrawProductImages::dispatchSync($product->id);

        return $product->fresh();
    }

    /**
     * @return list<string>
     */
    private function autoFiles(Product $product): array
    {
        return Storage::disk('public')->files(ProductDrawings::directory($product->id));
    }

    public function test_the_job_draws_three_views_as_svg_and_png_after_the_uploads(): void
    {
        $product = $this->draw($this->labelProduct());

        $this->assertSame(DrawingStatus::Ready, $product->drawing_status);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $product->drawing_hash);
        $this->assertNull($product->drawing_error);
        $images = $product->autoImages;
        $this->assertSame(['front', 'side', 'roll'], $images->map(fn (ProductImage $image): string => $image->view->value)->all());
        $this->assertTrue($images[0]->is_main, 'Without uploads the front view is main.');
        $this->assertFalse($images[1]->is_main);

        foreach ($images as $image) {
            $this->assertSame(ImageSource::Auto, $image->source);
            $this->assertSame("products/{$product->id}/auto/{$image->view->value}-{$product->drawing_hash}.svg", $image->path);
            $this->assertSame("products/{$product->id}/auto/{$image->view->value}-{$product->drawing_hash}.png", $image->raster_path);
            Storage::disk('public')->assertExists([$image->path, $image->raster_path]);
            $this->assertStringStartsWith('<svg', Storage::disk('public')->get($image->path));
            $this->assertSame(FakeSvgRasterizer::png(), Storage::disk('public')->get($image->raster_path));
        }

        $this->assertSame(3, $this->rasterizer->count());
        $this->assertStringEndsWith('.png', $images[0]->rasterUrl());
    }

    public function test_unchanged_inputs_write_nothing_new_and_a_change_replaces_the_files(): void
    {
        $product = $this->draw($this->labelProduct());
        $oldHash = $product->drawing_hash;
        $oldFiles = $this->autoFiles($product);

        $product = $this->draw($product);
        $this->assertSame(3, $this->rasterizer->count(), 'Same hash and files present: nothing drawn again.');
        $this->assertSame($oldFiles, $this->autoFiles($product));
        $this->assertFalse(app(ProductDrawings::class)->needsRedraw($product));

        $product->labelSpec->update(['liner_colour' => 'blue']);
        $this->assertTrue(app(ProductDrawings::class)->needsRedraw($product->fresh()));
        $product = $this->draw($product);

        $this->assertNotSame($oldHash, $product->drawing_hash);
        $this->assertSame(6, $this->rasterizer->count());
        $this->assertCount(6, $this->autoFiles($product), 'Old files deleted, new ones written.');
        $this->assertSame([], array_intersect($oldFiles, $this->autoFiles($product)));
        $this->assertSame(3, $product->autoImages()->count());
    }

    public function test_missing_files_are_redrawn_even_with_the_same_hash(): void
    {
        $product = $this->draw($this->labelProduct());
        Storage::disk('public')->delete($product->autoImages()->first()->raster_path);

        $this->draw($product);

        $this->assertSame(6, $this->rasterizer->count());
        $this->assertCount(6, $this->autoFiles($product));
    }

    public function test_a_failure_keeps_the_old_rows_and_files_and_says_why(): void
    {
        $product = $this->draw($this->labelProduct());
        $files = $this->autoFiles($product);
        $rows = $product->autoImages()->pluck('path')->all();

        $this->rasterizer->failing();
        $product->labelSpec->update(['height_mm' => 30]);
        $product = $this->draw($product);

        $this->assertSame(DrawingStatus::Failed, $product->drawing_status);
        $this->assertSame('resvg not found', $product->drawing_error);
        $this->assertSame($rows, $product->autoImages()->pluck('path')->all());
        $this->assertSame($files, $this->autoFiles($product), 'Nothing half-written is left.');
        $this->assertTrue(app(ProductDrawings::class)->needsRedraw($product), 'A failed product is retried.');
    }

    public function test_without_a_diameter_only_the_front_view_is_drawn(): void
    {
        $product = $this->draw($this->labelProduct(['roll_diameter_mm' => null]));

        $this->assertSame(DrawingStatus::Ready, $product->drawing_status);
        $this->assertSame([DrawingView::Front], $product->autoImages->pluck('view')->all());

        Setting::create(['key' => DrawingSettings::thicknessKey('label', 'thermal'), 'value' => 80]);
        Setting::create(['key' => DrawingSettings::wallKey('label'), 'value' => 3]);
        $this->assertSame(1, app(ProductDrawings::class)->queueTypes(['label']), 'The Settings change queues the label products.');
        $this->assertCount(3, $product->fresh()->autoImages);
    }

    public function test_ribbons_and_receipt_rolls_are_drawn_from_their_specs(): void
    {
        $ribbon = Product::factory()->consumable()->create(['category_id' => $this->labels->id]);
        RibbonSpec::factory()->create(['product_id' => $ribbon->id, 'colour' => 'gold', 'core_notch' => 'both', 'roll_diameter_mm' => 70]);
        $receiptCategory = Category::factory()->create(['draw_images' => true]);
        $receipt = Product::factory()->consumable()->create(['category_id' => $receiptCategory->id]);
        ReceiptRollSpec::factory()->coreless()->create(['product_id' => $receipt->id, 'outer_diameter_mm' => 80]);

        $this->assertCount(3, $this->draw($ribbon)->autoImages);
        $this->assertStringContainsString('#E9C96B', Storage::disk('public')->get($ribbon->autoImages()->first()->path), 'Gold front strip.');
        $this->assertCount(3, $this->draw($receipt)->autoImages);
    }

    public function test_an_upload_takes_main_and_deleting_the_last_upload_gives_it_back(): void
    {
        $product = $this->draw($this->labelProduct());
        $images = app(ProductImages::class);
        $front = $product->autoImages()->where('view', 'front')->sole();

        $first = $images->upload($product, UploadedFile::fake()->image('a.jpg'));
        $second = $images->upload($product, UploadedFile::fake()->image('b.jpg'));
        $this->assertTrue($first->fresh()->is_main);
        $this->assertFalse($front->fresh()->is_main);
        $this->assertSame([$first->id, $second->id, ...$product->autoImages()->pluck('id')->all()], $product->images()->pluck('id')->all(), 'Uploads first, then front, side, 3D.');
        $this->assertSame([0, 1], [$first->fresh()->sort_order, $second->fresh()->sort_order]);

        $images->delete($first->fresh());
        $this->assertTrue($second->fresh()->is_main, 'The next upload is promoted.');

        $images->delete($second->fresh());
        $this->assertTrue($front->fresh()->is_main, 'No upload left: the drawn front is main again.');

        $images->upload($product, UploadedFile::fake()->image('c.jpg'));
        $this->assertSame(1, ProductImage::where('product_id', $product->id)->where('is_main', true)->count());

        // A redraw while an upload exists keeps the upload as main.
        $product->labelSpec->update(['height_mm' => 30]);
        $product = $this->draw($product);
        $this->assertSame(ImageSource::Upload, $product->images()->where('is_main', true)->sole()->source);
    }

    public function test_drawn_images_cannot_be_changed_one_by_one(): void
    {
        $front = $this->draw($this->labelProduct())->autoImages()->first();
        $images = app(ProductImages::class);

        foreach ([fn () => $images->delete($front), fn () => $images->setMain($front), fn () => $images->move($front, 1), fn () => $images->updateAlt($front, 'x')] as $action) {
            try {
                $action();
                $this->fail('A drawn image was changed.');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        $this->seed(RolePermissionSeeder::class);
        $operator = User::factory()->create()->assignRole('operator');
        $page = Livewire::actingAs($operator)->test(Images::class, ['product' => $front->product]);
        $page->assertSee(__('products.drawings.images.title'))->assertDontSee('wire:click="setMain('.$front->id.')"', false);
        $this->assertCount(0, $page->instance()->images, 'Drawn images are not in the editable list.');

        $page->call('delete', $front->id)->assertNotFound();
        $this->assertNotNull($front->fresh());
    }

    public function test_the_category_setting_inherits_and_turning_it_off_removes_the_drawings(): void
    {
        $product = $this->draw($this->labelProduct());
        $this->assertTrue($this->labels->drawsImages(), 'The sub-category inherits "on".');
        $this->assertSame('parent', $this->labels->fresh()->drawImagesSource());

        $parent = $this->labels->parent;
        app(CategoryManager::class)->save($parent, [
            'name_translations' => ['uz' => $parent->name], 'slug' => $parent->slug, 'icon' => null, 'parent_id' => null,
            'is_active' => true, 'draw_images' => false, 'description' => null, 'seo_title' => null, 'seo_description' => null, 'seo_keywords' => null,
        ], []);

        $product->refresh();
        $this->assertNull($product->drawing_status);
        $this->assertNull($product->drawing_hash);
        $this->assertSame(0, $product->autoImages()->count());
        $this->assertSame([], $this->autoFiles($product), 'The auto/ folder is gone.');

        // The sub-category's own "on" wins over the parent's "off".
        $this->labels->update(['draw_images' => true]);
        $this->assertSame(1, app(ProductDrawings::class)->queueCategory($this->labels->fresh()));
        $this->assertCount(3, $product->fresh()->autoImages);
    }

    public function test_the_product_tick_and_removing_the_spec_remove_the_drawings_but_never_uploads(): void
    {
        $product = $this->draw($this->labelProduct());
        $upload = app(ProductImages::class)->upload($product, UploadedFile::fake()->image('a.jpg'));
        $editor = app(ProductEditor::class);

        $editor->save($product, ['draw_images_off' => true], []);
        $product->refresh();
        $this->assertSame(0, $product->autoImages()->count());
        $this->assertNotNull($upload->fresh());
        Storage::disk('public')->assertExists($upload->path);

        $editor->save($product, ['draw_images_off' => false], []);
        $this->assertCount(3, $product->fresh()->autoImages, 'Unticking draws them again.');

        $editor->save($product->fresh(), [], [], [], ['label' => null]);
        $this->assertSame(0, $product->fresh()->autoImages()->count(), 'Spec removed: no drawings.');
        $this->assertTrue($upload->fresh()->is_main);
    }

    public function test_a_spec_save_through_the_editor_queues_one_redraw_and_an_unrelated_save_none(): void
    {
        $product = $this->draw($this->labelProduct());
        Queue::fake();

        app(ProductEditor::class)->save($product, ['badge' => 'hit'], []);
        Queue::assertNothingPushed();

        app(ProductEditor::class)->save($product->fresh(), [], [], [], ['label' => [...ProductDrawings::labelValues($product->labelSpec), 'liner_colour' => 'white']]);
        Queue::assertPushed(DrawProductImages::class, 1);
        $this->assertSame(DrawingStatus::Queued, $product->fresh()->drawing_status);
    }

    public function test_moving_a_product_to_an_off_category_queues_the_removal(): void
    {
        $product = $this->draw($this->labelProduct());
        $other = Category::factory()->create();

        app(ProductEditor::class)->save($product, ['category_id' => $other->id], []);

        $this->assertSame(0, $product->fresh()->autoImages()->count());
    }

    public function test_the_1c_product_sync_never_writes_the_drawing_columns(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.retries' => 1, 'one_c.retry_sleep_ms' => 0,
            'one_c.endpoints.products.method' => 'GET', 'one_c.endpoints.products.path' => '/products',
        ]);
        $product = $this->draw($this->labelProduct());
        $product->forceFill(['external_1c_id' => 'P-1', 'draw_images_off' => false])->save();
        $columns = array_flip(['draw_images_off', ...Product::DRAWING_STATE_COLUMNS]);
        $before = array_intersect_key($product->fresh()->getRawOriginal(), $columns);
        Queue::fake();

        // S16: the real crm/item reply ({ count, data[] }, 1C field names, crm = 1), still carrying hostile CRM-owned keys.
        Http::fake(['1c.test/*' => Http::response(['count' => 1, 'data' => [[
            'id' => 'P-1', 'code' => $product->sku, 'name' => 'Renamed in 1C', 'crm' => 1, 'draw_images_off' => true,
            'drawing_status' => 'failed', 'drawing_hash' => 'ffffffffffff',
        ]]])]);
        app(SyncRunner::class)->run(OneCSyncType::Products, SyncTrigger::Schedule);

        $product->refresh();
        $this->assertSame('Renamed in 1C', $product->name);
        $this->assertEquals($before, array_intersect_key($product->getRawOriginal(), $columns));
        Queue::assertNotPushed(DrawProductImages::class);
        $this->assertContains('draw_images_off', Product::CRM_OWNED_COLUMNS);
        $this->assertSame([], array_intersect(['draw_images_off', ...Product::DRAWING_STATE_COLUMNS], Product::ONE_C_OWNED_COLUMNS));
    }

    public function test_force_deleting_a_product_removes_its_drawings(): void
    {
        $product = $this->draw($this->labelProduct());
        $product->delete();
        $this->assertCount(6, $this->autoFiles($product), 'Soft delete keeps the files.');

        $product->forceDelete();
        $this->assertSame([], $this->autoFiles($product));
    }

    public function test_products_redraw_checks_the_tool_and_draws_the_selected_products(): void
    {
        $product = $this->labelProduct();
        $other = $this->labelProduct();

        $this->artisan('products:redraw')->assertExitCode(2);

        $this->rasterizer->failing();
        $this->artisan('products:redraw', ['--all' => true])
            ->expectsOutputToContain('resvg was not found or does not run')
            ->doesntExpectOutputToContain('topilmadi')
            ->assertExitCode(1);
        $this->assertNull($product->fresh()->drawing_status);

        $this->rasterizer->fails = false;
        $this->artisan('products:redraw', ['--product' => [$product->sku]])->expectsOutputToContain('Drawn: 1')->assertExitCode(0);
        $this->assertCount(3, $product->fresh()->autoImages);
        $this->assertCount(0, $other->fresh()->autoImages);

        $this->artisan('products:redraw', ['--category' => [$this->labels->parent->slug]])->expectsOutputToContain('Drawn: 2')->assertExitCode(0);
        $this->assertCount(3, $other->fresh()->autoImages);

        $other->labelSpec->update(['height_mm' => 30]);
        $this->rasterizer->fails = true;
        $this->app->instance(SvgRasterizer::class, new class extends FakeSvgRasterizer
        {
            public function problem(): ?string
            {
                return null;
            }

            public function rasterize(string $svg, int $size = 1200): string
            {
                throw new RasterizerUnavailable('resvg topilmadi');
            }
        });
        $this->artisan('products:redraw', ['--product' => [$other->sku]])
            ->expectsOutputToContain("{$other->sku}: drawing failed")
            ->doesntExpectOutputToContain('topilmadi')
            ->assertExitCode(1);
    }
}
