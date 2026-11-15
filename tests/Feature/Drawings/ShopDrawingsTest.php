<?php

namespace Tests\Feature\Drawings;

use App\Jobs\DrawProductImages;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ReceiptRollSpec;
use App\Models\RibbonSpec;
use App\Models\Setting;
use App\Services\Products\Drawings\DrawingSettings;
use App\Services\Products\ProductImages;
use App\Services\Shop\ProductSpecs;
use App\Services\Shop\ShopLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * S11b Part B on the shop: gallery order and main image (uploads first, the drawn front is main only without an
 * upload), SVG on the page with alt text per language and the "Drawing · sizes in mm" caption, cards, the specs rows
 * (liner / ribbon colour, notch, ≈ calculated diameter, coreless, ≈ calculated length) and og:image / JSON-LD using
 * the PNG.
 */
class ShopDrawingsTest extends TestCase
{
    use RefreshDatabase;

    private Category $labels;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('public');
        $parent = Category::factory()->create(['slug' => 'labels-ribbons', 'draw_images' => true]);
        $this->labels = Category::factory()->childOf($parent)->create(['slug' => 'thermal-labels']);
    }

    private function label(array $spec = []): Product
    {
        $product = Product::factory()->consumable()->create(['category_id' => $this->labels->id, 'name' => 'Termoetiketka 58×40', 'slug' => 'termoetiketka-58x40']);
        LabelSpec::factory()->create(['product_id' => $product->id, 'roll_width_mm' => 61, 'columns' => 1, 'height_mm' => 40, 'core_mm' => 40, 'roll_diameter_mm' => 90, ...$spec]);
        DrawProductImages::dispatchSync($product->id);

        return $product->fresh();
    }

    private function productPage(Product $product, string $locale = 'uz'): TestResponse
    {
        return $this->get(ShopLocale::url('shop.product', ['product' => $product->slug], $locale));
    }

    /**
     * @return list<string> src of every gallery main image, in order
     */
    private function gallerySources(string $html): array
    {
        preg_match_all('/<img class="gallery-main" src="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    public function test_without_uploads_the_drawn_front_view_is_the_main_image_on_the_page(): void
    {
        $product = $this->label();
        $html = $this->productPage($product)->assertOk()->getContent();

        $sources = $this->gallerySources($html);
        $this->assertCount(3, $sources);
        $this->assertStringContainsString("/products/{$product->id}/auto/front-", $sources[0]);
        $this->assertStringContainsString('/auto/side-', $sources[1]);
        $this->assertStringContainsString('/auto/roll-', $sources[2]);
        $this->assertStringEndsWith('.svg', $sources[0], 'The shop shows the SVG.');

        $this->assertStringContainsString('data-drawing-caption', $html);
        $this->assertStringContainsString('Chizma · oʻlchamlar mm da', $html);
        $this->assertStringNotContainsString('diametr taxminiy', $html, 'An entered diameter is not approximate.');
        $this->assertStringContainsString('aria-describedby="shop-drawing-caption"', $html);
        $this->assertStringContainsString('3 tadan 1-rasm (chizma)', (string) preg_replace('/<!--.*?-->/', '', $html));
    }

    public function test_uploaded_photos_come_first_and_take_the_main_image(): void
    {
        $product = $this->label();
        $upload = app(ProductImages::class)->upload($product, UploadedFile::fake()->image('photo.jpg', 800, 600), 'Rulon surati');

        $sources = $this->gallerySources($this->productPage($product)->assertOk()->getContent());
        $this->assertCount(4, $sources);
        $this->assertStringContainsString($upload->path, $sources[0]);
        $this->assertStringContainsString('/auto/front-', $sources[1]);

        $html = $this->productPage($product)->getContent();
        $this->assertStringContainsString('alt="Rulon surati"', $html, 'Uploads keep their stored alt.');
        $this->assertMatchesRegularExpression('/<p class="drawn-cap"[^>]*style="display: none"/', $html, 'The caption starts hidden on a photo.');
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function languages(): array
    {
        return [
            'uz' => ['uz', 'Termoetiketka 58×40 — chizma, old tomondan: etiketka 58×40 mm, qatorda 1 ta, rulon eni 61 mm, asos och sariq', 'Termoetiketka 58×40 — rulonning umumiy koʻrinishi (chizma)'],
            'ru' => ['ru', 'Termoetiketka 58×40 — схема, вид спереди: этикетка 58×40 мм, 1 в ряд, ширина рулона 61 мм, подложка светло-жёлтая', 'Termoetiketka 58×40 — общий вид рулона (схема)'],
            'en' => ['en', 'Termoetiketka 58×40 — drawing, front view: label 58×40 mm, 1 across, roll width 61 mm, light yellow liner', 'Termoetiketka 58×40 — roll, overall view (drawing)'],
        ];
    }

    #[DataProvider('languages')]
    public function test_drawn_images_get_alt_text_in_the_page_language(string $locale, string $front, string $roll): void
    {
        $product = $this->label();

        $this->productPage($product, $locale)->assertOk()
            ->assertSee('alt="'.$front.'"', false)
            ->assertSee('alt="'.$roll.'"', false);
    }

    public function test_alt_text_uses_the_language_number_format_and_marks_a_calculated_diameter(): void
    {
        Setting::create(['key' => DrawingSettings::thicknessKey('ribbon', 'wax'), 'value' => 8.4]);
        Setting::create(['key' => DrawingSettings::wallKey('ribbon'), 'value' => 1.5]);
        $product = Product::factory()->consumable()->create(['category_id' => $this->labels->id, 'name' => 'Ribbon wax']);
        RibbonSpec::factory()->create(['product_id' => $product->id, 'width_mm' => 110, 'core_mm' => 25.4, 'colour' => 'gold', 'core_notch' => 'one']);
        DrawProductImages::dispatchSync($product->id);
        $side = $product->fresh()->autoImages()->where('view', 'side')->sole();
        $front = $product->fresh()->autoImages()->where('view', 'front')->sole();

        $this->assertSame('Ribbon wax — chizma, yon tomondan: vtulka 25,4 mm, rulon diametri taxminan 63 mm, boʻyoq tashqarida (OUT)', $side->altFor('uz'));
        $this->assertSame('Ribbon wax — drawing, side view: core 25.4 mm, roll diameter about 63 mm, ink outside (OUT)', $side->altFor('en'));
        $this->assertSame('Ribbon wax — схема, вид спереди: риббон шириной 110 мм, цвет золотой, вырез втулки с одной стороны', $front->altFor('ru'));

        $this->productPage($product->fresh())->assertSee('Chizma · oʻlchamlar mm da, diametr taxminiy');
    }

    public function test_cards_use_the_main_image_drawn_or_uploaded(): void
    {
        $drawnOnly = $this->label();
        $withPhoto = Product::factory()->consumable()->create(['category_id' => $this->labels->id, 'slug' => 'with-photo']);
        LabelSpec::factory()->create(['product_id' => $withPhoto->id]);
        DrawProductImages::dispatchSync($withPhoto->id);
        $upload = app(ProductImages::class)->upload($withPhoto, UploadedFile::fake()->image('p.jpg'));

        $html = $this->get(ShopLocale::url('shop.category', ['category' => $this->labels->slug], 'uz'))->assertOk()->getContent();
        preg_match_all('/<img class="card-photo" src="([^"]+)" alt="" loading="lazy" decoding="async">/', $html, $cards);

        $this->assertCount(2, $cards[1], 'Both cards have an image, lazy-loaded and decorative.');
        $this->assertTrue(collect($cards[1])->contains(fn (string $src): bool => str_contains($src, "/products/{$drawnOnly->id}/auto/front-") && str_ends_with($src, '.svg')));
        $this->assertTrue(collect($cards[1])->contains(fn (string $src): bool => str_contains($src, $upload->path)));
    }

    public function test_og_image_and_json_ld_use_the_png_of_the_drawn_main_image(): void
    {
        config(['app.url' => 'https://shop.example.uz']);
        $product = $this->label();
        $html = $this->productPage($product)->assertOk()->getContent();
        $front = $product->autoImages()->where('view', 'front')->sole();

        $this->assertMatchesRegularExpression('#<meta property="og:image" content="https?://[^"]+/storage/'.preg_quote($front->raster_path, '#').'"#', $html);
        $this->assertStringContainsString($front->raster_path, $front->rasterUrl());
        $this->assertStringEndsWith('.png', $front->rasterUrl());

        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $jsonLd);
        $images = json_decode($jsonLd[1], true)['image'];
        $this->assertCount(3, $images);
        foreach ($images as $image) {
            $this->assertStringEndsWith('.png', $image, 'JSON-LD never lists the SVG.');
            $this->assertMatchesRegularExpression('#^https?://#', $image);
        }

        $upload = app(ProductImages::class)->upload($product, UploadedFile::fake()->image('photo.jpg'));
        $html = $this->productPage($product)->getContent();
        $this->assertStringContainsString($upload->path.'"', $html);
        $this->assertMatchesRegularExpression('#<meta property="og:image" content="[^"]+'.preg_quote($upload->path, '#').'"#', $html, 'An upload wins.');
    }

    public function test_the_specs_rows_show_the_drawing_fields_in_every_language(): void
    {
        Setting::create(['key' => DrawingSettings::thicknessKey('label', 'thermal'), 'value' => 80]);
        Setting::create(['key' => DrawingSettings::wallKey('label'), 'value' => 3]);
        $label = $this->label(['roll_diameter_mm' => null, 'labels_per_roll' => 1000, 'liner_colour' => 'blue']);
        $ribbon = Product::factory()->consumable()->create();
        RibbonSpec::factory()->create(['product_id' => $ribbon->id, 'colour' => 'red', 'core_notch' => 'both', 'roll_diameter_mm' => null]);

        $expected = [
            'uz' => ['Asos (podlojka) rangi' => 'Koʻk', 'Rulon diametri' => '≈ 81 mm (taxminan)', 'Ribbon rangi' => 'Qizil', 'Vtulka kesigi' => 'Ikki tomonda'],
            'ru' => ['Цвет подложки' => 'Синяя', 'Диаметр рулона' => '≈ 81 мм (примерно)', 'Цвет риббона' => 'Красный', 'Вырез втулки' => 'С двух сторон'],
            'en' => ['Liner colour' => 'Blue', 'Roll diameter' => '≈ 81 mm (approx.)', 'Ribbon colour' => 'Red', 'Core notch' => 'Both sides'],
        ];

        foreach ($expected as $locale => $rows) {
            App::setLocale($locale);
            $specs = app(ProductSpecs::class);
            $all = collect([...$specs->extraRows($label->fresh()->load('labelSpec')), ...$specs->extraRows($ribbon->fresh()->load('ribbonSpec'))])
                ->mapWithKeys(fn (array $row): array => [$row['label'] => $row['value']]);

            foreach ($rows as $rowLabel => $value) {
                $this->assertSame($value, str_replace("\u{00A0}", ' ', (string) ($all[$rowLabel] ?? '')), "{$locale}: {$rowLabel}");
            }
        }

        App::setLocale('ru');
        $ribbon->ribbonSpec()->update(['roll_diameter_mm' => 70]);
        $this->assertSame('70 мм', str_replace("\u{00A0}", ' ', collect(app(ProductSpecs::class)->extraRows($ribbon->fresh()->load('ribbonSpec')))->firstWhere('key', 'roll_diameter')['value']), 'An entered diameter is plain.');
    }

    public function test_receipt_rolls_show_coreless_and_a_calculated_length(): void
    {
        Setting::create(['key' => DrawingSettings::thicknessKey('paper', 'thermal'), 'value' => 60]);
        $roll = Product::factory()->consumable()->create();
        ReceiptRollSpec::factory()->coreless()->create(['product_id' => $roll->id, 'length_m' => null, 'outer_diameter_mm' => 80]);

        $rows = collect(app(ProductSpecs::class)->extraRows($roll->fresh()->load('receiptRollSpec')))->keyBy('key');

        $this->assertSame('Vtulkasiz', $rows['receipt_core']['value']);
        $this->assertSame('≈ 84 m (taxminan)', str_replace("\u{00A0}", ' ', $rows['roll_length']['value']));
        $this->assertArrayNotHasKey('roll_diameter', $rows->all(), 'The entered diameter is shown by its own attribute row.');
    }

    public function test_the_compare_table_and_quote_list_still_render_with_drawn_images(): void
    {
        $product = $this->label();

        $this->get(ShopLocale::url('shop.compare', [], 'uz').'?ids='.$product->id)->assertOk()->assertSee("/products/{$product->id}/auto/front-", false);
        $this->assertSame(1, ProductImage::where('product_id', $product->id)->where('is_main', true)->count());
    }
}
