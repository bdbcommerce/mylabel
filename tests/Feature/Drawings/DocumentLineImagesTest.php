<?php

namespace Tests\Feature\Drawings;

use App\Jobs\DrawProductImages;
use App\Livewire\Crm\Settings\OfferTemplateEditor;
use App\Models\Category;
use App\Models\LabelSpec;
use App\Models\OfferTemplate;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Documents\LineImages;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OrderDocument;
use App\Services\Products\ProductImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\CustomerLink\CustomerLinkFixtures;
use Tests\TestCase;

/**
 * S11b Q7: the offer template's "Mahsulot rasmlari" tick (off by default) adds a small product image per line to the
 * CRM print / PDF, the customer PDF and page and the order print: the uploaded photo, else the drawn front PNG.
 */
class DocumentLineImagesTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->setUpCustomerLink();
    }

    private function tick(bool $on): void
    {
        $this->template->update(['columns' => [...OfferTemplate::COLUMNS, 'images' => $on]]);
    }

    private function drawnProduct(): void
    {
        $category = Category::factory()->create(['draw_images' => true]);
        $this->product->update(['category_id' => $category->id]);
        LabelSpec::factory()->create(['product_id' => $this->product->id]);
        DrawProductImages::dispatchSync($this->product->id);
    }

    public function test_the_tick_is_off_by_default_and_documents_have_no_images_then(): void
    {
        $this->drawnProduct();
        $this->assertFalse(OfferTemplate::COLUMNS['images']);
        $offer = $this->sentOffer();

        $data = OfferDocument::data($offer, forPdf: true);
        $this->assertNotContains('image', $data['lineColumns']);
        $this->assertSame([], $data['lineImages']);

        $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()->assertDontSee('class="d-thumb"', false);
        $this->get($this->linkUrl($offer))->assertOk()->assertDontSee('class="lt-img"', false);
    }

    public function test_with_the_tick_the_pdf_gets_the_drawn_front_as_a_png_data_uri(): void
    {
        $this->drawnProduct();
        $this->tick(true);
        $offer = $this->sentOffer();
        $item = $offer->items->first();

        $pdfData = OfferDocument::data($offer, forPdf: true);
        $this->assertSame(['n', 'image'], array_slice($pdfData['lineColumns'], 0, 2));
        $this->assertStringStartsWith('data:image/png;base64,', $pdfData['lineImages'][$item->id]);
        $this->assertNotFalse(@imagecreatefromstring(base64_decode(substr($pdfData['lineImages'][$item->id], 22))), 'A real PNG thumbnail.');

        $webData = OfferDocument::data($offer);
        $this->assertStringEndsWith('.svg', $webData['lineImages'][$item->id], 'Web pages use the image URL.');

        $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()->assertSee('class="d-thumb"', false)->assertSee('Фото');
        $pdf = $this->actingAs($this->operator)->get(route('crm.offers.pdf', $offer))->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        auth()->logout();
        $this->get($this->linkUrl($offer))->assertOk()->assertSee('class="lt-img"', false);
        $this->assertStringStartsWith('%PDF-', $this->get($this->linkUrl($offer, '/pdf'))->assertOk()->getContent());
    }

    public function test_an_uploaded_photo_wins_and_a_line_without_an_image_stays_empty(): void
    {
        $this->drawnProduct();
        $this->tick(true);
        $upload = app(ProductImages::class)->upload($this->product, UploadedFile::fake()->image('photo.jpg', 300, 200));
        $offer = $this->sentOffer();
        $item = $offer->items->first();

        $this->assertStringContainsString($upload->path, OfferDocument::data($offer)['lineImages'][$item->id]);
        $this->assertStringStartsWith('data:image/png;base64,', OfferDocument::data($offer, forPdf: true)['lineImages'][$item->id]);
        $this->assertNotNull(LineImages::thumbnail($upload->fresh()));

        $item->update(['product_id' => null]);
        $this->assertSame([], OfferDocument::data($offer->fresh(), forPdf: true)['lineImages']);
    }

    public function test_the_order_print_follows_the_same_tick(): void
    {
        $this->drawnProduct();
        $order = Order::factory()->create(['company_id' => $this->company->id]);
        $item = OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $this->product->id]);

        $this->assertSame([], OrderDocument::data($order->fresh(), true)['lineImages']);

        $this->tick(true);
        $data = OrderDocument::data($order->fresh(), true);
        $this->assertContains('image', $data['lineColumns']);
        $this->assertStringStartsWith('data:image/png;base64,', $data['lineImages'][$item->id]);
    }

    public function test_the_template_editor_saves_the_tick(): void
    {
        $admin = User::factory()->create()->assignRole('admin');

        Livewire::actingAs($admin)->test(OfferTemplateEditor::class, ['template' => $this->template])
            ->assertSee(__('crm.settings.editor.column.images'))
            ->set('columns.images', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($this->template->fresh()->showsColumn('images'));
    }
}
