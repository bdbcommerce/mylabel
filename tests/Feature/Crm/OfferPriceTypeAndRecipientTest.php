<?php

namespace Tests\Feature\Crm;

use App\Enums\ContactRole;
use App\Enums\PriceSource;
use App\Livewire\Crm\Offers\Create;
use App\Livewire\Crm\Offers\Form;
use App\Models\Company;
use App\Models\Offer;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\CustomerLink\CustomerLinkFixtures;
use Tests\TestCase;

class OfferPriceTypeAndRecipientTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    private PriceType $dealer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();

        $this->dealer = PriceType::factory()->create(['name' => 'Diler']);
        ProductPrice::factory()->create(['product_id' => $this->product->id, 'price_type_id' => $this->company->price_type_id, 'price' => 1_200_000]);
        ProductPrice::factory()->create(['product_id' => $this->product->id, 'price_type_id' => $this->dealer->id, 'price' => 1_000_000]);
    }

    public function test_the_offer_takes_the_client_card_price_type_and_prices_with_it(): void
    {
        $offer = $this->draftOffer();

        $this->assertSame($this->company->price_type_id, $offer->price_type_id);
        $this->assertSame(1_200_000.0, (float) $offer->items->first()->unit_price);
        $this->assertSame(PriceSource::PriceType, $offer->items->first()->price_source);
    }

    public function test_the_offer_price_type_can_differ_from_the_card_and_the_order_carries_it(): void
    {
        $offer = $this->draftOffer(['price_type_id' => $this->dealer->id]);

        $this->assertSame(1_000_000.0, (float) $offer->items->first()->unit_price);
        $this->assertNotSame($this->dealer->id, $this->company->fresh()->price_type_id, 'the client card stays as it is');

        $order = app(OfferWorkflow::class)->accept(app(OfferWorkflow::class)->send($offer, $this->operator), $this->operator);
        $this->assertSame($this->dealer->id, $order->price_type_id);
    }

    public function test_a_client_without_a_price_type_requires_one_with_no_fallback(): void
    {
        PriceType::factory()->create(['is_default' => true]);
        $client = Company::factory()->create(['price_type_id' => null]);

        try {
            app(OfferWorkflow::class)->create($this->operator, ['company_id' => $client->id], []);
            $this->fail('A price type should be required.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertSame(__('crm.offers.errors.price_type_required'), $exception->getMessage());
        }

        // Step 1: the field is empty and required, with a link to the client card; Continue refuses.
        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('selectClient', $client->id)
            ->assertSet('priceTypeId', null)
            ->assertSee('data-price-type-required', false)
            ->call('continueToLines')
            ->assertHasErrors(['priceTypeId' => 'required'])
            ->assertSee('data-error-summary', false)
            ->assertSee('href="#c-price-type"', false)
            ->set('priceTypeId', $this->dealer->id)
            ->call('continueToLines')
            ->assertHasNoErrors();

        $offer = Offer::sole();
        $this->assertSame($this->dealer->id, $offer->price_type_id);

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->call('addProduct', $this->product->id)
            ->assertSet('lines.0.unit_price', '1000000');
    }

    public function test_changing_the_price_type_in_the_header_asks_then_re_prices_only_automatic_lines(): void
    {
        $other = Product::factory()->create(['base_price' => 500_000]);
        ProductPrice::factory()->create(['product_id' => $other->id, 'price_type_id' => $this->company->price_type_id, 'price' => 480_000]);
        ProductPrice::factory()->create(['product_id' => $other->id, 'price_type_id' => $this->dealer->id, 'price' => 400_000]);
        $offer = app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->company->id], []);

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->call('addProduct', $this->product->id)
            ->call('addProduct', $other->id)
            ->set('lines.1.unit_price', '450000')
            ->set('priceTypeId', $this->dealer->id)
            ->assertSee(__('crm.offer_editor.header_pending'))
            ->assertSee('data-header-not-applied', false)
            ->assertSet('lines.0.unit_price', '1200000')
            ->call('applyHeader');

        $preview = $component->effects['returns'][0];
        $this->assertTrue($preview['confirm']);
        $this->assertSame([__('crm.offer_ui.confirm.reprice_lines'), '1'], $preview['summary'][0]);
        $this->assertSame([__('crm.offer_ui.confirm.reprice_kept'), '1'], $preview['summary'][1]);
        $this->assertStringContainsString('1 650 000', $preview['summary'][2][1]);
        $this->assertStringContainsString('1 450 000', $preview['summary'][2][1]);

        // Not applied until confirmed; the lines are untouched by the preview.
        $component->assertSet('applied.priceTypeId', $this->company->price_type_id)
            ->assertSet('lines.0.unit_price', '1200000')
            ->call('applyHeader', true)
            ->assertSet('applied.priceTypeId', $this->dealer->id)
            ->assertSet('lines.0.unit_price', '1000000')
            ->assertSet('lines.1.unit_price', '450000')
            ->assertSet('dirty', true)
            ->assertSee(trans_choice('crm.offer_editor.header_applied_repriced', 1, ['count' => 1]))
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($this->dealer->id, $offer->fresh()->price_type_id);
    }

    public function test_cancelling_the_re_price_puts_the_applied_header_back(): void
    {
        $offer = $this->draftOffer();

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->assertSee('data-header-state', false)
            ->assertSee(__('crm.offer_editor.no_header_changes'))
            ->set('priceTypeId', $this->dealer->id)
            ->call('applyHeader')
            ->call('cancelHeader')
            ->assertSet('priceTypeId', $this->company->price_type_id)
            ->assertSet('dirty', false)
            ->assertSee(__('crm.offer_editor.no_header_changes'));
    }

    public function test_agreement_prices_are_kept_on_a_price_type_change(): void
    {
        $agreement = PriceAgreement::factory()->active()->create(['company_id' => $this->company->id, 'valid_from' => today()->subDay(), 'valid_to' => today()->addYear()]);
        PriceAgreementItem::factory()->create(['price_agreement_id' => $agreement->id, 'product_id' => $this->product->id, 'price' => 900_000]);
        $offer = app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->company->id], []);

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->call('addProduct', $this->product->id)
            ->assertSet('lines.0.price_source', PriceSource::Agreement->value)
            ->set('priceTypeId', $this->dealer->id)
            ->call('applyHeader');

        $summary = $component->effects['returns'][0]['summary'];
        $this->assertSame('0', $summary[0][1]);
        $this->assertSame('1', $summary[1][1]);
    }

    public function test_the_default_contact_is_preselected_and_sets_the_document_language(): void
    {
        $other = User::factory()->create(['name' => 'Aaron Accountant', 'locale' => 'en'])->assignRole('customer');
        $this->company->contacts()->attach($other->id, ['contact_role' => ContactRole::Accountant->value]);

        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('selectClient', $this->company->id)
            ->assertSet('contactUserId', $this->contact->id)
            ->assertSet('language', 'ru')
            ->assertSee([ContactRole::Supply->label(), __('crm.offer_editor.default_contact'), __('crm.offer_editor.language_follows')])
            ->set('contactUserId', $other->id)
            ->assertSet('language', 'en')
            ->set('language', 'uz')
            ->assertSee(__('crm.offer_editor.language_chosen'))
            ->set('contactUserId', $this->contact->id)
            ->assertSet('language', 'uz');
    }

    public function test_the_default_contact_must_be_a_company_contact(): void
    {
        $stranger = User::factory()->create()->assignRole('customer');

        $this->expectException(\InvalidArgumentException::class);
        $this->company->makeDefaultContact($stranger);
    }

    public function test_sending_records_the_chosen_recipient(): void
    {
        $other = User::factory()->create(['name' => 'Kamola Saidova'])->assignRole('customer');
        $this->company->contacts()->attach($other->id, ['contact_role' => ContactRole::Owner->value]);

        $offer = app(OfferWorkflow::class)->send($this->draftOffer(), $this->operator, $other->id);

        $this->assertSame($other->id, $offer->contact_user_id);
        $sentRow = $offer->statusHistory()->where('to_status', 'sent')->sole();
        $this->assertEquals(['recipient_name' => 'Kamola Saidova', 'recipient_role' => 'owner'], $sentRow->meta);

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))
            ->assertSee(__('crm.offer_ui.history.sent_to', ['name' => 'Kamola Saidova ('.ContactRole::Owner->label().')']));
    }

    public function test_a_recipient_who_is_not_a_company_contact_is_refused(): void
    {
        $stranger = User::factory()->create()->assignRole('customer');

        $this->expectException(TransitionNotAllowed::class);
        app(OfferWorkflow::class)->send($this->draftOffer(), $this->operator, $stranger->id);
    }

    public function test_send_from_the_editor_sends_to_the_chosen_recipient_and_the_page_copies_the_link(): void
    {
        $offer = $this->draftOffer();

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->assertSee('data-send-dialog', false)
            ->call('sendDraft', $this->contact->id)
            ->assertNotDispatched('crm-copy');

        $offer->refresh();
        $component->assertReturned(['url' => $offer->publicUrl(), 'redirect' => route('crm.offers.show', $offer)]);
        $this->assertSame('sent', $offer->status->value);
        $this->assertTrue($offer->is_public);
        $this->assertNotNull($offer->public_code);

        // The copy runs in the page right after the click, via crmCopyText, and is carried to the offer page.
        $page = html_entity_decode($this->actingAs($this->operator)->get(route('crm.offers.edit', $this->draftOffer()))->getContent());
        $this->assertStringContainsString('const copied = await window.crmCopyText(sent.url);', $page);
        $this->assertStringContainsString("Alpine.store('copyResult').carry(sent.url, copied);", $page);
    }
}
