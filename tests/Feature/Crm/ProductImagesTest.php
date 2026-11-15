<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Products\Images;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Services\Products\ProductImages;
use Database\Seeders\ProductImageSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\FileUploadController;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Product photos (2026-10-29): products.manage only; upload jpg/png/webp up to 5 MB; exactly one main photo; reorder;
 * delete promotes the next main and removes the file. Public disk, absolute URLs.
 */
class ProductImagesTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');
        $this->seed(RolePermissionSeeder::class);
        $this->operator = User::factory()->create()->assignRole('operator');
        $this->product = Product::factory()->create(['sku' => 'ZD-421']);
    }

    private function upload(int $count = 1): void
    {
        $files = array_map(fn (int $i): UploadedFile => UploadedFile::fake()->image("photo-{$i}.jpg", 800, 600), range(1, $count));

        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])
            ->set('photos', $files)
            ->call('savePhotos')
            ->assertHasNoErrors();
    }

    /**
     * @return list<int>
     */
    private function orderedIds(): array
    {
        return ProductImage::where('product_id', $this->product->id)->orderBy('sort_order')->pluck('id')->all();
    }

    public function test_the_pages_need_products_manage(): void
    {
        $this->actingAs($this->operator)->get(route('crm.products.images', $this->product))->assertOk()->assertSee('ZD-421');
        $this->actingAs($this->operator)->get(route('crm.products.photos'))->assertOk()->assertSee('data-product-picker', false);
        $this->actingAs($this->operator)->get(route('crm.products'))->assertSee('data-product-photos-link', false);

        foreach (['sales-manager', 'finance', 'purchase-manager'] as $role) {
            $user = User::factory()->create()->assignRole($role);
            $this->actingAs($user)->get(route('crm.products.images', $this->product))->assertForbidden();
            $this->actingAs($user)->get(route('crm.products.photos'))->assertForbidden();
        }
    }

    public function test_the_picker_finds_products_by_name_sku_or_barcode(): void
    {
        $this->product->update(['barcode' => '4600000000017']);

        foreach (['ZD-4', '46000000', mb_substr($this->product->name, 0, 6)] as $term) {
            Livewire::actingAs($this->operator)->test(Images::class)
                ->set('productSearch', $term)
                ->assertSee(route('crm.products.images', $this->product));
        }
    }

    public function test_upload_stores_files_and_the_first_photo_is_main(): void
    {
        $this->upload(3);

        $images = ProductImage::where('product_id', $this->product->id)->orderBy('sort_order')->get();
        $this->assertCount(3, $images);
        $this->assertSame([true, false, false], $images->pluck('is_main')->all());
        $this->assertSame([0, 1, 2], $images->pluck('sort_order')->all());
        $images->each(fn (ProductImage $image) => Storage::disk('public')->assertExists($image->path));
        $this->assertStringStartsWith('http', $images->first()->url());

        $this->upload();
        $this->assertSame(1, ProductImage::where('product_id', $this->product->id)->where('is_main', true)->count());
    }

    /**
     * @return array<string, array{0: UploadedFile}>
     */
    public static function invalidFiles(): array
    {
        return [
            'pdf' => [UploadedFile::fake()->create('spec.pdf', 100, 'application/pdf')],
            'gif' => [UploadedFile::fake()->image('anim.gif')],
            'over 5 MB' => [UploadedFile::fake()->image('big.jpg')->size(5121)],
        ];
    }

    #[DataProvider('invalidFiles')]
    public function test_only_jpg_png_webp_up_to_5_mb_are_accepted(UploadedFile $file): void
    {
        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])
            ->set('photos', [$file])
            ->call('savePhotos')
            ->assertHasErrors('photos.0');

        $this->assertSame(0, ProductImage::count());
    }

    public function test_png_and_webp_are_accepted(): void
    {
        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])
            ->set('photos', [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.webp')])
            ->call('savePhotos')
            ->assertHasNoErrors();

        $this->assertSame(2, ProductImage::count());
    }

    public function test_set_main_moves_the_single_main_flag(): void
    {
        $this->upload(3);
        [, $second] = $this->orderedIds();

        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])->call('setMain', $second);

        $this->assertSame([$second], ProductImage::where('is_main', true)->pluck('id')->all());
        $this->assertSame($second, $this->product->images()->first()->id);
    }

    public function test_the_database_refuses_a_second_main_photo(): void
    {
        ProductImage::factory()->for($this->product)->main()->create();

        $this->expectException(QueryException::class);
        ProductImage::factory()->for($this->product)->main()->create();
    }

    public function test_reorder_moves_one_place_and_stops_at_the_ends(): void
    {
        $this->upload(3);
        [$first, $second, $third] = $this->orderedIds();
        $page = Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product]);

        $page->call('move', $third, -1);
        $this->assertSame([$first, $third, $second], $this->orderedIds());

        $page->call('move', $first, -1);
        $page->call('move', $second, 1);
        $this->assertSame([$first, $third, $second], $this->orderedIds());
    }

    public function test_deleting_the_main_photo_promotes_the_next_and_removes_the_file(): void
    {
        $this->upload(2);
        [$first, $second] = $this->orderedIds();
        $path = ProductImage::find($first)->path;

        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])->call('delete', $first);

        $this->assertNull(ProductImage::find($first));
        Storage::disk('public')->assertMissing($path);
        $this->assertTrue(ProductImage::find($second)->is_main);
        $this->assertSame(0, ProductImage::find($second)->sort_order);
    }

    public function test_alt_text_is_saved(): void
    {
        $this->upload();
        [$id] = $this->orderedIds();

        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])
            ->set("alts.{$id}", 'Zebra ZD421 front')
            ->call('saveAlt', $id)
            ->assertHasNoErrors();

        $this->assertSame('Zebra ZD421 front', ProductImage::find($id)->alt);
    }

    public function test_another_products_photo_is_a_404(): void
    {
        $foreign = ProductImage::factory()->main()->create();

        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])
            ->call('delete', $foreign->id)
            ->assertNotFound();

        $this->assertNotNull($foreign->fresh());
    }

    public function test_admin_may_manage_photos_other_roles_get_403_and_guests_the_login(): void
    {
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin)->get(route('crm.products.images', $this->product))->assertOk();
        $this->actingAs($admin)->get(route('crm.products.photos'))->assertOk();

        foreach (['delivery', 'technical-service'] as $role) {
            $user = User::factory()->create()->assignRole($role);
            $this->actingAs($user)->get(route('crm.products.images', $this->product))->assertForbidden();
            $this->actingAs($user)->get(route('crm.products.photos'))->assertForbidden();
        }

        auth()->logout();
        $this->get(route('crm.products.images', $this->product))->assertRedirect(route('crm.login'));
        $this->get(route('crm.products.photos'))->assertRedirect(route('crm.login'));
    }

    public function test_a_user_without_products_manage_cannot_call_the_actions(): void
    {
        $this->upload(2);
        [$first, $second] = $this->orderedIds();
        $salesManager = User::factory()->create()->assignRole('sales-manager');
        foreach ([['setMain', [$second]], ['delete', [$first]], ['move', [$second, -1]], ['saveAlt', [$first]]] as [$action, $arguments]) {
            $page = Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product]);
            $this->actingAs($salesManager);
            $page->call($action, ...$arguments)->assertForbidden();
        }

        $this->assertSame([$first], ProductImage::where('is_main', true)->pluck('id')->all());
        $this->assertSame(2, ProductImage::count());
    }

    public function test_more_than_20_files_in_one_upload_are_refused(): void
    {
        $files = array_map(fn (int $i): UploadedFile => UploadedFile::fake()->image("p{$i}.jpg", 10, 10), range(1, 21));

        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])
            ->set('photos', $files)
            ->call('savePhotos')
            ->assertHasErrors('photos');

        $this->assertSame(0, ProductImage::count());
    }

    public function test_deleting_a_non_main_photo_keeps_the_main_and_renumbers(): void
    {
        $this->upload(3);
        [$first, $second, $third] = $this->orderedIds();

        Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product])->call('delete', $second);

        $this->assertSame([$first], ProductImage::where('is_main', true)->pluck('id')->all());
        $this->assertSame([0, 1], ProductImage::whereIn('id', [$first, $third])->orderBy('sort_order')->pluck('sort_order')->all());
    }

    public function test_deleting_the_last_photo_leaves_none_and_reorder_keeps_the_main(): void
    {
        $this->upload(2);
        [$first, $second] = $this->orderedIds();
        $page = Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product]);

        $page->call('move', $second, -1);
        $this->assertSame([$first], ProductImage::where('is_main', true)->pluck('id')->all());

        $page->call('delete', $first);
        $page->call('delete', $second);
        $this->assertSame(0, ProductImage::count());
    }

    public function test_force_deleting_a_product_cascades_to_its_photo_rows(): void
    {
        $this->upload(2);
        $this->product->delete();
        $this->assertSame(2, ProductImage::count());

        $this->product->forceDelete();
        $this->assertSame(0, ProductImage::count());
    }

    public function test_force_deleting_a_product_removes_its_photo_files(): void
    {
        $this->upload(2);
        $paths = ProductImage::pluck('path')->all();
        $other = Product::factory()->create();
        app(ProductImages::class)->upload($other, UploadedFile::fake()->image('keep.jpg'));

        $this->product->delete();
        foreach ($paths as $path) {
            Storage::disk('public')->assertExists($path);
        }

        $this->product->forceDelete();
        Storage::disk('public')->assertMissing("products/{$this->product->id}");
        Storage::disk('public')->assertExists(ProductImage::where('product_id', $other->id)->value('path'));
    }

    /**
     * QA 2026-10-29: `upload` is a $wire helper in Livewire 4 (`$upload`), so wire:submit="upload" never reached the
     * server. The form must call savePhotos, and no action of the component may share a name with a $wire alias.
     */
    public function test_the_upload_form_submits_save_photos_and_no_action_is_a_reserved_wire_name(): void
    {
        $this->actingAs($this->operator)->get(route('crm.products.images', $this->product))
            ->assertOk()
            ->assertSee('wire:submit="savePhotos"', false)
            ->assertDontSee('wire:submit="upload"', false);

        $script = (string) file_get_contents(base_path('vendor/livewire/livewire/dist/livewire.js'));
        $this->assertSame(1, preg_match('/var aliases = \{(.*?)\};/s', $script, $match));
        preg_match_all('/"([A-Za-z]+)":/', $match[1], $aliases);
        $this->assertContains('upload', $aliases[1]);

        $actions = collect((new \ReflectionClass(Images::class))->getMethods(\ReflectionMethod::IS_PUBLIC))
            ->filter(fn (\ReflectionMethod $method): bool => $method->class === Images::class)
            ->map(fn (\ReflectionMethod $method): string => $method->name);

        $this->assertSame([], $actions->intersect($aliases[1])->values()->all());
    }

    /**
     * QA 2026-10-30: with wire:model, Livewire 4 adds a second file pick to the first one. The input uploads with
     * append = false instead, so the newest pick replaces the earlier one.
     */
    public function test_a_second_file_selection_replaces_the_first(): void
    {
        $this->actingAs($this->operator)->get(route('crm.products.images', $this->product))
            ->assertOk()
            ->assertSee("\$wire.\$uploadMultiple('photos', files, done, done, () => {}, done, false)", false)
            ->assertDontSee('wire:model="photos"', false);

        $page = Livewire::actingAs($this->operator)->test(Images::class, ['product' => $this->product]);
        $this->pickFiles($page, ['b2.jpg', 'c1.png']);
        $this->pickFiles($page, ['a1.jpg', 'a2.png']);
        $this->assertCount(2, $page->get('photos'));
        $this->assertSame(['a1.jpg', 'a2.png'], array_map(fn ($file): string => $file->getClientOriginalName(), $page->get('photos')));

        $page->call('savePhotos')->assertHasNoErrors()->assertSet('photos', [])->assertDispatched('product-photos-saved');

        $this->assertSame(2, ProductImage::count());
    }

    /**
     * What the page's file input does on a pick: the same calls as Livewire's JS upload ($wire.$uploadMultiple), with
     * append = false (the Livewire test helper always appends).
     *
     * @param  list<string>  $names
     */
    private function pickFiles(Testable $page, array $names): void
    {
        $files = array_map(fn (string $name): UploadedFile => UploadedFile::fake()->image($name), $names);
        $page->call('_startUpload', 'photos', array_map(fn (UploadedFile $file): array => ['name' => $file->name, 'size' => $file->getSize(), 'type' => $file->getMimeType()], $files), true);
        FileUploadConfiguration::storage();
        $paths = (new FileUploadController)->validateAndStore($files, FileUploadConfiguration::disk());
        $page->call('_finishUpload', 'photos', $paths, true, false);
    }

    public function test_the_demo_seeder_never_deletes_files_and_reuses_its_own_names(): void
    {
        Product::factory()->count(2)->create();
        Storage::disk('public')->put('products/999/someone-elses.jpg', 'x');

        $this->seed(ProductImageSeeder::class);

        Storage::disk('public')->assertExists('products/999/someone-elses.jpg');
        $paths = ProductImage::orderBy('id')->pluck('path')->all();
        $this->assertCount(6, $paths);
        $this->assertSame(["products/{$this->product->id}/seed-1.png", "products/{$this->product->id}/seed-2.png"], array_slice($paths, 0, 2));

        ProductImage::query()->delete();
        $this->seed(ProductImageSeeder::class);

        // Reseeded over the same 6 names: no new files, and the other file is still there.
        $this->assertCount(7, Storage::disk('public')->allFiles('products'));
    }

    public function test_the_service_keeps_one_main_when_called_directly(): void
    {
        $service = app(ProductImages::class);
        $service->upload($this->product, UploadedFile::fake()->image('a.jpg'));
        $service->upload($this->product, UploadedFile::fake()->image('b.jpg'));

        $this->assertSame(1, $this->product->images()->where('is_main', true)->count());
    }
}
