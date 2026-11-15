<?php

namespace Tests\Feature\CustomerLink;

use App\Models\User;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfferDocumentPdfTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
    }

    public function test_the_public_link_downloads_a_pdf_named_after_the_offer(): void
    {
        $offer = $this->sentOffer(['language' => 'uz']);

        $response = $this->get($this->linkUrl($offer, '/pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame('attachment; filename="'.$offer->number.'.pdf"', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_the_page_counter_label_is_in_the_offer_language_with_both_placeholders(): void
    {
        foreach (['uz' => '{PAGE_NUM}-bet / {PAGE_COUNT}', 'ru' => 'Страница {PAGE_NUM} из {PAGE_COUNT}', 'en' => 'Page {PAGE_NUM} of {PAGE_COUNT}'] as $language => $expected) {
            $offer = $this->sentOffer(['language' => $language]);

            $this->assertSame($expected, OfferDocument::inLanguage($offer, fn (): string => OfferDocument::pageCounterText()));
            $this->get($this->linkUrl($offer, '/pdf'))->assertOk();
        }
    }

    public function test_crm_pdf_and_print_follow_the_offer_policy(): void
    {
        $draft = $this->draftOffer();

        $this->actingAs($this->operator)->get(route('crm.offers.pdf', $draft))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->operator)->get(route('crm.offers.print', $draft))->assertOk()
            ->assertSee('ЧЕРНОВИК')
            ->assertSee('Коммерческое предложение')
            ->assertDontSee($draft->priceType->name);

        // A sales-manager who is neither the manager nor the author: out of scope = 404.
        $stranger = User::factory()->create()->assignRole('sales-manager');
        $this->actingAs($stranger)->get(route('crm.offers.pdf', $draft))->assertNotFound();
        $this->actingAs($stranger)->get(route('crm.offers.print', $draft))->assertNotFound();

        // No offers.view at all.
        $delivery = User::factory()->create()->assignRole('delivery');
        $this->actingAs($delivery)->get(route('crm.offers.pdf', $draft))->assertForbidden();

        auth()->logout();
        $this->get(route('crm.offers.pdf', $draft))->assertRedirect(route('crm.login'));
    }

    public function test_the_crm_document_is_rendered_in_the_offer_language_not_the_viewer_language(): void
    {
        $offer = $this->draftOffer(['language' => 'en']);
        $this->operator->forceFill(['locale' => 'uz'])->save();

        $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()->assertSee('Commercial offer')->assertSee('DRAFT');
    }

    public function test_rejected_offers_carry_a_status_watermark(): void
    {
        $offer = $this->sentOffer(['language' => 'en']);
        app(OfferWorkflow::class)->reject($offer, $this->operator);

        $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))->assertOk()->assertSee('REJECTED');
    }
}
