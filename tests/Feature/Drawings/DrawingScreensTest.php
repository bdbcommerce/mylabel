<?php

namespace Tests\Feature\Drawings;

use App\Enums\DrawingStatus;
use App\Jobs\DrawProductImages;
use App\Livewire\Crm\Categories\Form as CategoryForm;
use App\Livewire\Crm\Products\Form as ProductForm;
use App\Livewire\Crm\Products\Index as ProductsIndex;
use App\Livewire\Crm\Settings\Drawings;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ProductImage;
use App\Models\Setting;
use App\Models\User;
use App\Services\Products\Drawings\DrawingSettings;
use App\Services\Products\ProductImages;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * S11b CRM screens: the "Drawn images" card on the product page (status, unsaved preview from the server renderer,
 * the tick, Redraw only after a failure), the receipt-roll spec section, Settings → Drawings (admin), the category
 * drawing setting (admin, inherit, confirm before removing drawings) and the "No photo" filter.
 */
class DrawingScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    private Category $labels;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        $this->operator = User::factory()->create()->assignRole('operator');
        $parent = Category::factory()->create(['name' => 'Etiketka va ribbonlar', 'slug' => 'labels-ribbons', 'draw_images' => true]);
        $this->labels = Category::factory()->childOf($parent)->create(['slug' => 'thermal-labels']);
    }

    private function labelProduct(): Product
    {
        $product = Product::factory()->consumable()->draft()->create(['category_id' => $this->labels->id]);
        LabelSpec::factory()->create(['product_id' => $product->id]);

        return $product->fresh();
    }

    public function test_the_product_page_shows_the_card_with_its_status_and_preview(): void
    {
        $product = $this->labelProduct();

        $this->actingAs($this->operator)->get(route('crm.products.show', $product))->assertOk()
            ->assertSee('data-drawings', false)
            ->assertSee('data-drawing-status="pending"', false)
            ->assertSee('data:image/svg+xml;base64,', false)
            ->assertSee(__('products.drawings.tick'));

        DrawProductImages::dispatchSync($product->id);

        $this->actingAs($this->operator)->get(route('crm.products.show', $product))->assertOk()
            ->assertSee('data-drawing-status="ready"', false)
            ->assertSee(__('products.drawings.status.ready_count', ['count' => 3]))
            ->assertDontSee('data-drawing-unsaved', false);

        foreach (['sales-manager', 'technical-service', 'purchase-manager'] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))->get(route('crm.products.show', $product))->assertOk()->assertSee('data-drawings', false);
        }
    }

    public function test_the_preview_follows_unsaved_values_and_writes_nothing(): void
    {
        $product = $this->labelProduct();
        DrawProductImages::dispatchSync($product->id);
        $hash = $product->fresh()->drawing_hash;
        $files = Storage::disk('public')->allFiles();

        $form = Livewire::actingAs($this->operator)->test(ProductForm::class, ['product' => $product]);
        $before = $form->instance()->drawing['previews']['front'];

        $form->set('label.liner_colour', 'blue')->set('label.height_mm', '30');
        $drawing = $form->instance()->drawing;
        $this->assertTrue($drawing['unsaved']);
        $this->assertNotSame($before, $drawing['previews']['front']);
        $this->assertStringContainsString('#8DB8E8', base64_decode(substr($drawing['previews']['front'], strlen('data:image/svg+xml;base64,'))));
        $form->assertSee('data-drawing-unsaved', false);

        $this->assertSame($hash, $product->fresh()->drawing_hash, 'Nothing saved.');
        $this->assertSame($files, Storage::disk('public')->allFiles(), 'Nothing written.');
        $this->assertSame('light_yellow', $product->labelSpec->fresh()->liner_colour->value);

        $form->call('save')->assertHasNoErrors();
        $this->assertSame('blue', $product->labelSpec->fresh()->liner_colour->value);
        $this->assertNotSame($hash, $product->fresh()->drawing_hash, 'Save redrew it.');
    }

    public function test_the_preview_says_what_is_missing_for_the_side_view(): void
    {
        $product = $this->labelProduct();
        $form = Livewire::actingAs($this->operator)->test(ProductForm::class, ['product' => $product])
            ->set('label.roll_diameter_mm', '');

        $this->assertSame(['front'], array_keys($form->instance()->drawing['previews']));
        $form->assertSee('data-drawing-cannot', false)
            ->assertSee(__('products.drawings.missing.core_wall'))
            ->assertSee('data-drawing-hint="label.roll_diameter_mm"', false);

        Setting::create(['key' => DrawingSettings::thicknessKey('label', 'thermal'), 'value' => 80]);
        Setting::create(['key' => DrawingSettings::wallKey('label'), 'value' => 3]);
        $form->set('label.labels_per_roll', '1000');
        $this->assertSame(__('products.drawings.diameter_hint', ['value' => 81]), $form->instance()->diameterHint('label'));
    }

    public function test_the_tick_is_saved_with_the_main_save_and_needs_products_manage(): void
    {
        $product = $this->labelProduct();
        DrawProductImages::dispatchSync($product->id);

        Livewire::actingAs($this->operator)->test(ProductForm::class, ['product' => $product])
            ->set('drawImagesOff', true)
            ->assertSee(__('products.drawings.off.product'))
            ->call('save')->assertHasNoErrors();

        $this->assertTrue($product->fresh()->draw_images_off);
        $this->assertSame(0, $product->fresh()->autoImages()->count());

        Livewire::actingAs(User::factory()->create()->assignRole('sales-manager'))->test(ProductForm::class, ['product' => $product])
            ->set('drawImagesOff', false)
            ->call('save')->assertForbidden();
        $this->assertTrue($product->fresh()->draw_images_off);
    }

    public function test_redraw_is_offered_only_after_a_failure_and_only_with_products_manage(): void
    {
        $product = $this->labelProduct();
        DrawProductImages::dispatchSync($product->id);

        Livewire::actingAs($this->operator)->test(ProductForm::class, ['product' => $product])->assertDontSee('data-action="redraw"', false);

        $product->forceFill(['drawing_status' => DrawingStatus::Failed, 'drawing_error' => 'resvg not found'])->save();
        Queue::fake();

        Livewire::actingAs(User::factory()->create()->assignRole('sales-manager'))->test(ProductForm::class, ['product' => $product])
            ->assertSee('resvg not found')->assertDontSee('data-action="redraw"', false)
            ->call('redraw')->assertForbidden();
        Queue::assertNothingPushed();

        Livewire::actingAs($this->operator)->test(ProductForm::class, ['product' => $product])
            ->assertSee('data-action="redraw"', false)
            ->call('redraw');
        Queue::assertPushed(DrawProductImages::class, 1);
        $this->assertSame(DrawingStatus::Queued, $product->fresh()->drawing_status);
    }

    public function test_the_receipt_roll_section_validates_and_saves(): void
    {
        $category = Category::factory()->create(['draw_images' => true]);
        foreach (['receipt.paper_width_mm', 'receipt.length_m', 'receipt.core_mm', 'receipt.outer_diameter_mm'] as $index => $field) {
            $attribute = ProductAttribute::factory()->create(['key' => "r{$index}", 'type' => 'number', 'spec_field' => $field]);
            $category->specAttributes()->attach($attribute->id, ['is_filterable' => false, 'sort' => $index]);
        }
        $product = Product::factory()->consumable()->draft()->create(['category_id' => $category->id]);

        $form = Livewire::actingAs($this->operator)->test(ProductForm::class, ['product' => $product])
            ->assertSee(__('products.typed.receipt.title'))
            ->set('receipt.paper_width_mm', '200')
            ->set('receipt.core_mm', '12')
            ->call('save')
            ->assertHasErrors(['receipt.paper_width_mm', 'receipt.length_m' => 'required']);
        $this->assertNull($product->fresh()->receiptRollSpec);

        $form->set('receipt.paper_width_mm', '80')->set('receipt.outer_diameter_mm', '10')->call('save')->assertHasErrors(['receipt.outer_diameter_mm']);

        $form->set('receipt.outer_diameter_mm', '80')->call('save')->assertHasNoErrors();
        $spec = $product->fresh()->receiptRollSpec;
        $this->assertSame(['80.0', '12.0', null, '80.0', 'thermal'], [$spec->paper_width_mm, $spec->core_mm, $spec->length_m, $spec->outer_diameter_mm, $spec->paper_type->value]);
        $this->assertCount(3, $product->fresh()->autoImages, 'Diameter entered: all three views.');

        $form->set('receipt.core_mm', '')->call('save')->assertHasNoErrors();
        $this->assertNull($product->fresh()->receiptRollSpec->core_mm, 'Empty core = coreless.');
    }

    public function test_settings_drawings_is_admin_only_validates_and_queues_redraws(): void
    {
        $this->actingAs($this->admin)->get(route('crm.settings.drawings'))->assertOk()->assertSee(__('products.drawings.settings.title'));

        foreach (['operator', 'sales-manager', 'finance'] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))->get(route('crm.settings.drawings'))->assertForbidden();
        }

        Livewire::actingAs($this->admin)->test(Drawings::class)
            ->set('thickness.label.thermal', '0')
            ->set('walls.label', '25')
            ->call('save')
            ->assertHasErrors(['thickness.label.thermal', 'walls.label']);
        $this->assertNull(Setting::lookup(DrawingSettings::thicknessKey('label', 'thermal')));

        $product = $this->labelProduct();
        $product->labelSpec->update(['roll_diameter_mm' => null]);
        DrawProductImages::dispatchSync($product->id);
        $this->assertCount(1, $product->fresh()->autoImages);

        Livewire::actingAs($this->admin)->test(Drawings::class)
            ->set('thickness.label.thermal', '80,5')
            ->set('walls.label', '3')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee(__('products.drawings.settings.saved'));

        $this->assertSame(80.5, (float) Setting::lookup(DrawingSettings::thicknessKey('label', 'thermal')));
        $this->assertCount(3, $product->fresh()->autoImages, 'The label products were redrawn.');

        Livewire::actingAs($this->admin)->test(Drawings::class)->assertSet('thickness.label.thermal', '80.5')->set('walls.label', '')->call('save');
        $this->assertNull(Setting::query()->where('key', DrawingSettings::wallKey('label'))->first(), 'Empty = not set.');
    }

    public function test_the_category_form_sets_inherits_and_confirms_before_removing_drawings(): void
    {
        $product = $this->labelProduct();
        DrawProductImages::dispatchSync($product->id);

        $this->actingAs($this->admin)->get(route('crm.categories.edit', $this->labels))->assertOk()
            ->assertSee(__('products.drawings.category.inherit', ['state' => __('products.drawings.category.on'), 'parent' => 'Etiketka va ribbonlar']));

        $form = Livewire::actingAs($this->admin)->test(CategoryForm::class, ['category' => $this->labels])->assertSet('drawImages', '')->set('drawImages', '0');
        $result = $form->instance()->save();
        $this->assertTrue($result['confirm']);
        $this->assertStringContainsString('1', $result['body']);
        $this->assertNull($this->labels->fresh()->draw_images, 'Nothing saved before the confirm.');

        Livewire::actingAs($this->admin)->test(CategoryForm::class, ['category' => $this->labels])->set('drawImages', '0')->call('save', true)->assertHasNoErrors();
        $this->assertFalse($this->labels->fresh()->draw_images);
        $this->assertSame(0, $product->fresh()->autoImages()->count());

        Livewire::actingAs($this->admin)->test(CategoryForm::class, ['category' => $this->labels])->set('drawImages', '')->call('save')->assertHasNoErrors();
        $this->assertNull($this->labels->fresh()->draw_images);
        $this->assertCount(3, $product->fresh()->autoImages, 'Inheriting "on" again draws them.');

        $topLevel = Livewire::actingAs($this->admin)->test(CategoryForm::class, ['category' => Category::factory()->create()]);
        $topLevel->assertSet('drawImages', '0');

        $this->actingAs($this->operator)->get(route('crm.categories.edit', $this->labels))->assertForbidden();
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function photoStates(): array
    {
        return ['drawn only' => [false], 'with an upload' => [true]];
    }

    #[DataProvider('photoStates')]
    public function test_the_no_photo_filter_ignores_drawn_images(bool $withUpload): void
    {
        $product = $this->labelProduct();
        DrawProductImages::dispatchSync($product->id);

        if ($withUpload) {
            app(ProductImages::class)->upload($product, UploadedFile::fake()->image('a.jpg'));
        }

        $this->assertSame(1, ProductImage::where('product_id', $product->id)->where('is_main', true)->count());
        $list = Livewire::actingAs($this->operator)->test(ProductsIndex::class)->set('noPhoto', true);

        $withUpload ? $list->assertDontSee($product->sku) : $list->assertSee($product->sku);
    }
}
