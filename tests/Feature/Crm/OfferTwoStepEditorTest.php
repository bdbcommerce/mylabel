<?php

namespace Tests\Feature\Crm;

use App\Enums\ContactRole;
use App\Enums\PriceSource;
use App\Enums\SyncState;
use App\Jobs\PushOfferToOneC;
use App\Livewire\Crm\Offers\Create;
use App\Livewire\Crm\Offers\Form;
use App\Models\Company;
use App\Models\Offer;
use App\Models\OfferTemplate;
use App\Models\PriceAgreement;
use App\Models\PriceAgreementItem;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\CustomerLink\CustomerLinkFixtures;
use Tests\TestCase;

/**
 * The two-step New offer (user decisions 2026-10-18…20): step 1 "Offer header" creates the numbered draft on
 * Continue; step 2 is the draft's editor (header in the panel, product search, one-row lines, sticky bar).
 */
class OfferTwoStepEditorTest extends TestCase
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

    private function emptyDraft(array $header = []): Offer
    {
        return app(OfferWorkflow::class)->create($this->operator, ['company_id' => $this->company->id, ...$header], []);
    }

    public function test_step_one_has_every_field_defaulted_and_validates_with_a_summary(): void
    {
        $this->travelTo(now()->setTime(10, 0));

        Livewire::actingAs($this->operator)->test(Create::class)
            ->assertSet('validUntil', today()->addDays(14)->toDateString())
            ->assertSet('templateId', $this->template->id)
            ->set('validUntil', today()->subDay()->toDateString())
            ->set('notes', str_repeat('x', 2001))
            ->call('continueToLines')
            ->assertHasErrors(['companyId' => 'required', 'validUntil' => 'after_or_equal', 'notes' => 'max'])
            ->assertSee(['data-error-summary', 'role="alert"', 'href="#c-client-search"', 'href="#c-valid-until"', 'href="#c-notes"', 'aria-invalid=true aria-describedby=c-valid-until-error', 'id="c-valid-until-error"'], false)
            ->assertSee([__('crm.offer_editor.error_summary'), __('crm.offer_editor.errors.client_required'), __('crm.offers.form.valid_until_past')]);

        $this->assertSame(0, Offer::count());
    }

    public function test_a_missing_contact_or_template_language_warns_but_does_not_block_continue(): void
    {
        $noContacts = Company::factory()->create(['legal_name' => 'Kontaktsiz MChJ', 'price_type_id' => $this->company->price_type_id]);
        $uzOnly = OfferTemplate::factory()->onlyLanguages(['uz'])->create(['name' => 'Servis']);

        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('selectClient', $noContacts->id)
            ->assertSee('data-no-contacts', false)
            ->set('templateId', $uzOnly->id)
            ->set('language', 'ru')
            ->assertSee('data-template-warning', false)
            ->call('continueToLines')
            ->assertHasNoErrors();

        $this->assertSame(1, Offer::count());
    }

    public function test_the_draft_is_created_and_numbered_only_on_continue_and_the_create_url_is_replaced(): void
    {
        $component = Livewire::actingAs($this->operator)->test(Create::class)
            ->call('selectClient', $this->company->id);
        $this->assertSame(0, Offer::count(), 'Picking the client saves nothing.');

        $component->call('continueToLines')->assertHasNoErrors();

        $offer = Offer::sole();
        $component->assertReturned(route('crm.offers.edit', $offer));
        $this->assertMatchesRegularExpression('/^OFR-\d{4}-\d{6}$/', $offer->number);
        $this->assertSame('draft', $offer->status->value);
        $this->assertSame(0, $offer->items()->count());
        $this->assertSame($this->contact->id, $offer->contact_user_id);
        $this->assertSame('ru', $offer->language);
        $this->assertSame($this->company->price_type_id, $offer->price_type_id);

        // The page swaps the create URL for the draft's ?step=header URL, then opens step 2.
        $page = html_entity_decode($this->actingAs($this->operator)->get(route('crm.offers.create'))->getContent());
        $this->assertStringContainsString("history.replaceState(null, '', url + '?step=header');", $page);
        $this->assertStringContainsString('window.location.assign(url);', $page);
        $this->assertStringContainsString('if (event.persisted) { window.location.reload(); }', $page);
    }

    public function test_step_two_after_continue_announces_the_draft_and_focuses_the_product_search(): void
    {
        $offer = $this->emptyDraft();

        $this->actingAs($this->operator)->withSession(['offer_created' => $offer->number])
            ->get(route('crm.offers.edit', $offer))
            ->assertOk()
            ->assertSee(__('crm.offer_editor.created', ['number' => $offer->number]))
            ->assertSee('id="product-search" x-ref="productSearch"', false)
            ->assertSee('autofocus', false)
            ->assertSeeInOrder(['data-stepper', __('crm.offer_editor.step_done'), 'aria-current="step"', __('crm.offer_editor.step_lines')], false);
    }

    public function test_editing_an_existing_draft_skips_step_one(): void
    {
        $offer = $this->draftOffer();

        $this->actingAs($this->operator)->get(route('crm.offers.show', $offer))->assertSee(route('crm.offers.edit', $offer), false);

        $this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))
            ->assertOk()
            ->assertSee(['data-header-summary', 'data-lines="editor"', 'data-sticky-bar'], false)
            ->assertDontSee(['id="c-client-search"', __('crm.offer_editor.continue')], false)
            ->assertSee('data-panel-open="false"', false);
    }

    public function test_an_invalid_saved_header_opens_the_panel_on_the_header_with_the_errors(): void
    {
        $offer = $this->draftOffer();
        $offer->forceFill(['valid_until' => today()->subDays(2)])->saveQuietly();

        $this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))
            ->assertOk()
            ->assertSee(['x-init="openPanel(false)"', 'x-init="sectionOpen = true"', 'data-header-errors', 'id="h-valid-until-error"'], false)
            ->assertSee(__('crm.offers.form.valid_until_past'));
    }

    public function test_step_two_prices_with_the_offer_price_type_and_the_client_agreement(): void
    {
        $dealerOffer = $this->emptyDraft(['price_type_id' => $this->dealer->id]);
        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $dealerOffer])
            ->call('addProduct', $this->product->id)
            ->assertSet('lines.0.unit_price', '1000000')
            ->assertSet('lines.0.price_source', PriceSource::PriceType->value);

        $cardOffer = $this->emptyDraft();
        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $cardOffer])
            ->call('addProduct', $this->product->id)
            ->assertSet('lines.0.unit_price', '1200000');

        $agreement = PriceAgreement::factory()->active()->create(['company_id' => $this->company->id, 'valid_from' => today()->subDay(), 'valid_to' => today()->addYear()]);
        PriceAgreementItem::factory()->create(['price_agreement_id' => $agreement->id, 'product_id' => $this->product->id, 'price' => 900_000]);
        app()->forgetScopedInstances(); // PriceResolver caches agreements per request; this is a new "request".

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $this->emptyDraft(['price_type_id' => $this->dealer->id])])
            ->set('productSearch', 'CF259A')
            ->assertSee(__('crm.documents.price_source.agreement'))
            ->call('addProduct', $this->product->id)
            ->assertSet('lines.0.unit_price', '900000')
            ->assertSet('lines.0.price_source', PriceSource::Agreement->value)
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_adding_a_product_already_on_the_offer_increases_its_qty(): void
    {
        $offer = $this->draftOffer();
        $other = Product::factory()->create(['name' => 'Toner Canon 725', 'sku' => 'CAN-725', 'base_price' => 300_000]);

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->set('productSearch', 'CF259A')
            ->assertSee(__('crm.offer_editor.on_offer', ['qty' => '10 '.Product::unitLabel($this->product->unit)]))
            ->call('addProduct', $this->product->id)
            ->assertCount('lines', 1)
            ->assertSet('lines.0.qty', '11')
            ->assertSet('dirty', true)
            ->assertSee(__('crm.offer_editor.qty_increased', ['qty' => '11 '.Product::unitLabel($this->product->unit), 'line' => 1, 'name' => $this->product->name]))
            ->assertSee(['line-flash', 'data-line-flash'], false)
            ->call('addProduct', $other->id)
            ->assertCount('lines', 2)
            ->assertSee(__('crm.offer_editor.line_added', ['line' => 2, 'name' => 'Toner Canon 725']))
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([11.0, 1.0], $offer->items()->orderBy('line_no')->pluck('qty')->map(fn ($qty) => (float) $qty)->all());
    }

    public function test_client_search_starts_after_three_characters_and_matches_cyrillic_and_uzbek_apostrophes(): void
    {
        $farg = Company::factory()->create(['legal_name' => '"FARGʻONA TEKSTIL" MChJ', 'tax_id' => '301112233']);
        $cyr = Company::factory()->create(['legal_name' => 'ООО Ташкент Принт', 'tax_id' => '302223344']);

        $component = Livewire::actingAs($this->operator)->test(Create::class)
            ->set('clientSearch', 'Fa')
            ->assertSee(['data-min-chars', __('crm.offer_editor.min_chars')], false)
            ->assertDontSee('FARGʻONA');
        $this->assertCount(0, $component->instance()->clients);

        $component->set('clientSearch', "farg'ona")->assertSee('FARGʻONA TEKSTIL')->assertDontSee('data-min-chars', false);
        $component->set('clientSearch', 'ташкент')->assertSee('ООО Ташкент Принт');
        $component->set('clientSearch', '3022')->assertSee('ООО Ташкент Принт')->assertDontSee('FARGʻONA');

        Company::factory()->count(22)->create(['legal_name' => 'Bulk Client MChJ']);
        $this->assertCount(20, $component->set('clientSearch', 'Bulk')->instance()->clients);

        foreach (['uz' => 'Kamida 3 ta belgi kiriting', 'ru' => 'Введите не менее 3 символов', 'en' => 'Type at least 3 characters'] as $locale => $text) {
            $this->assertSame($text, __('crm.offer_editor.min_chars', [], $locale));
        }
    }

    public function test_search_treats_yo_and_ye_as_the_same_letter(): void
    {
        Company::factory()->create(['legal_name' => 'ООО Зелёный сад']);
        Company::factory()->create(['legal_name' => 'ООО Темный лес']);
        $product = Product::factory()->create(['name' => 'Тёмный тонер', 'sku' => 'TT-1']);

        Livewire::actingAs($this->operator)->test(Create::class)
            ->set('clientSearch', 'зеленый')->assertSee('ООО Зелёный сад')
            ->set('clientSearch', 'тёмный')->assertSee('ООО Темный лес');

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $this->emptyDraft()])
            ->set('productSearch', 'темный')->assertSee($product->name);
    }

    public function test_stale_search_results_are_greyed_and_not_clickable_while_loading(): void
    {
        Livewire::actingAs($this->operator)->test(Create::class)
            ->set('clientSearch', 'SAMARQAND')
            ->assertSee(['id="c-client-results"', 'data-term="SAMARQAND"', 'wire:loading.attr="data-stale" wire:target="clientSearch"', 'data-stale:pointer-events-none data-stale:opacity-40'], false);

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $this->emptyDraft()])
            ->set('productSearch', 'CF259A')
            ->assertSee(['data-term="CF259A"', 'wire:loading.attr="data-stale" wire:target="productSearch"', '$el.dataset.term !== $refs.productSearch.value'], false);
    }

    public function test_the_leave_prompt_focuses_keep_editing(): void
    {
        $page = html_entity_decode($this->actingAs($this->operator)->get(route('crm.offers.edit', $this->draftOffer()))->getContent());

        $this->assertStringContainsString('x-trap.inert.noscroll.noautofocus.noreturn="$store.confirm.open"', $page);
        $this->assertStringContainsString("modal?.querySelector('[data-confirm-cancel]')) : null)", $page);
        $this->assertStringContainsString('<span x-text="$store.confirm.cancelLabel">', $page);
    }

    public function test_product_search_starts_after_three_characters_by_name_or_sku(): void
    {
        $component = Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $this->emptyDraft()])
            ->set('productSearch', 'HP')
            ->assertSee('data-min-chars', false)
            ->assertSee('aria-expanded="false"', false);
        $this->assertSame([], $component->instance()->productResults);

        $component->set('productSearch', 'картридж')
            ->assertSee(['role="combobox"', 'role="listbox"', 'id="product-option-0"', 'aria-expanded="true"'], false)
            ->assertSee($this->product->name);
        $component->set('productSearch', 'HP-CF')->assertSee($this->product->name);

        Product::factory()->count(22)->create(['name' => 'Paper A4 ream']);
        $this->assertCount(20, $component->set('productSearch', 'Paper')->instance()->productResults);
    }

    public function test_changing_the_client_with_lines_shows_the_new_recipient_and_language_before_re_pricing(): void
    {
        $offer = $this->draftOffer();
        $otherClient = Company::factory()->create(['legal_name' => 'Boshqa Mijoz MChJ', 'price_type_id' => $this->dealer->id]);
        $contact = User::factory()->create(['name' => 'Nodira Yusupova', 'locale' => 'en'])->assignRole('customer');
        $otherClient->contacts()->attach($contact->id, ['contact_role' => ContactRole::Owner->value]);
        $otherClient->makeDefaultContact($contact);

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->call('changeClient')
            ->set('clientSearch', 'Boshqa')
            ->call('selectClient', $otherClient->id)
            ->assertSet('contactUserId', $contact->id)
            ->assertSet('language', 'en')
            ->assertSet('priceTypeId', $this->dealer->id)
            ->assertSet('applied.companyId', $this->company->id)
            ->call('applyHeader');

        $summary = collect($component->effects['returns'][0]['summary'])->mapWithKeys(fn ($row) => [$row[0] => $row[1]]);
        $this->assertSame('Nodira Yusupova ★', $summary[__('crm.offer_ui.recipient')]);
        $this->assertSame('English', $summary[__('crm.offer_ui.language')]);

        $component->call('applyHeader', true)
            ->assertSet('applied.companyId', $otherClient->id)
            ->assertSet('lines.0.unit_price', '1000000')
            ->call('save')
            ->assertHasNoErrors();

        $offer->refresh();
        $this->assertSame($otherClient->id, $offer->company_id);
        $this->assertSame($contact->id, $offer->contact_user_id);
        $this->assertSame('en', $offer->language);
    }

    public function test_unapplied_header_edits_are_not_saved(): void
    {
        $offer = $this->draftOffer();

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->set('notes', 'Not applied')
            ->assertSee('data-unsaved="true"', false)
            ->call('save')
            ->assertSet('notes', 'Not applied')
            ->assertSee('data-header-not-applied', false);

        $this->assertNull($offer->fresh()->notes);
    }

    public function test_save_and_send_live_only_in_the_sticky_bar(): void
    {
        $offer = $this->draftOffer();
        $page = $this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))->assertOk()->getContent();

        $bar = substr($page, strpos($page, 'data-sticky-bar'));
        $bar = substr($bar, 0, strpos($bar, '<aside id="doc-panel"') ?: strlen($bar));
        $this->assertStringContainsString('data-action="save"', $bar);
        $this->assertStringContainsString('data-action="send"', $bar);
        $this->assertStringContainsString(__('crm.offer_editor.send'), $bar);

        $panel = substr($page, strpos($page, '<aside id="doc-panel"'));
        $this->assertStringNotContainsString('data-action="save"', $panel);
        $this->assertStringNotContainsString('data-action="send"', $panel);
        $this->assertStringContainsString('data-action="print"', $panel);
        $this->assertStringContainsString('data-action="delete"', $panel);
        $this->assertStringContainsString('x-on:keydown.ctrl.s.window.prevent="$wire.save()"', $page);
    }

    public function test_send_is_disabled_with_the_reason(): void
    {
        $empty = $this->emptyDraft();
        $page = $this->actingAs($this->operator)->get(route('crm.offers.edit', $empty))->getContent();
        $this->assertMatchesRegularExpression('/<button[^>]*data-action="send"[^>]*disabled aria-describedby="send-blocked-reason"/s', $page);
        $this->assertStringContainsString(__('crm.offer_editor.send_blocked.no_lines'), $page);

        $noContacts = Company::factory()->create(['price_type_id' => $this->company->price_type_id]);
        $offer = app(OfferWorkflow::class)->create($this->operator, ['company_id' => $noContacts->id], [['product_id' => $this->product->id, 'qty' => 1]]);
        $this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))->assertSee(__('crm.offer_editor.send_blocked.no_contacts'));

        // The template lacks the chosen language (A6): the blocking reason with its fixes, in the bar.
        $uzOnly = OfferTemplate::factory()->onlyLanguages(['uz'])->create(['name' => 'Servis']);
        $blocked = $this->draftOffer(['offer_template_id' => $uzOnly->id, 'language' => 'ru']);
        $page = $this->actingAs($this->operator)->get(route('crm.offers.edit', $blocked))
            ->assertSee(['data-send-blocked', 'data-cant-send', 'role="alert"'], false)
            ->assertSee(__('crm.offer_ui.fix_switch_language', ['language' => 'Oʻzbekcha']))
            ->getContent();
        $this->assertMatchesRegularExpression('/<button[^>]*data-action="send"[^>]*disabled aria-describedby="send-blocked-reason"/s', $page);

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $blocked])
            ->assertSet('sendBlockedReason', fn ($reason) => str_contains((string) $reason, 'Servis'))
            ->call('useLanguage', 'uz')
            ->assertDontSee('data-send-blocked', false)
            ->assertSet('dirty', true)
            ->call('save');
        $this->assertSame('uz', $blocked->fresh()->language);
    }

    public function test_unsaved_changes_guard_markup(): void
    {
        $offer = $this->draftOffer();

        $page = html_entity_decode($this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))->getContent());
        $this->assertStringContainsString('data-unsaved-guard data-unsaved="false"', $page);
        $this->assertStringContainsString("window.addEventListener('beforeunload', this.onUnload)", $page);
        $this->assertStringContainsString("document.addEventListener('click', this.onClick, true)", $page);
        $this->assertStringContainsString(__('crm.offer_editor.keep_editing'), $page);
        $this->assertStringContainsString(__('crm.offer_editor.discard'), $page);
        $this->assertStringContainsString(__('crm.offer_editor.leave_body', ['number' => $offer->number]), $page);

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->assertSee('data-unsaved="false"', false)
            ->set('lines.0.qty', '12')
            ->assertSee('data-unsaved="true"', false)
            ->assertSee(__('crm.offer_editor.unsaved'))
            ->call('save')
            ->assertSee('data-unsaved="false"', false)
            ->assertDispatched('crm-guard-clean');

        // Step 1 asks only once a field differs from its default.
        Livewire::actingAs($this->operator)->test(Create::class)
            ->assertSee('data-unsaved="false"', false)
            ->call('selectClient', $this->company->id)
            ->assertSee('data-unsaved="true"', false)
            ->assertSee(__('crm.offer_editor.discard_new_title'));
    }

    public function test_continue_and_save_mark_the_offer_waiting_for_1c(): void
    {
        Livewire::actingAs($this->operator)->test(Create::class)
            ->call('selectClient', $this->company->id)
            ->call('continueToLines');

        $offer = Offer::sole();
        $this->assertSame(SyncState::Pending, $offer->sync_state);

        $offer->forceFill(['sync_state' => SyncState::Synced, 'synced_version' => $offer->sync_version])->saveQuietly();
        $version = (int) $offer->fresh()->sync_version;

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer->fresh()])
            ->call('addProduct', $this->product->id)
            ->call('save')
            ->assertHasNoErrors();

        $offer->refresh();
        $this->assertSame(SyncState::Pending, $offer->sync_state);
        $this->assertGreaterThan($version, (int) $offer->sync_version);
    }

    public function test_a_notes_only_save_from_the_editor_keeps_the_offer_synced_and_a_line_change_does_not(): void
    {
        Queue::fake();
        config(['one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret', 'one_c.endpoints.offers.method' => 'POST', 'one_c.endpoints.offers.path' => '/offers']);
        $offer = $this->draftOffer();
        Offer::whereKey($offer->id)->toBase()->update(['sync_state' => 'synced', 'sync_version' => 5, 'synced_version' => 5, 'external_1c_id' => 'KP-9']);
        $itemIds = $offer->items()->pluck('id')->all();
        Queue::fake();

        $component = Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer->fresh()])
            ->set('notes', 'Faqat ichki izoh')
            ->call('applyHeader')
            ->call('save')
            ->assertHasNoErrors();

        $offer->refresh();
        $this->assertSame('Faqat ichki izoh', $offer->notes);
        $this->assertSame(SyncState::Synced, $offer->sync_state);
        $this->assertSame(5, (int) $offer->sync_version);
        $this->assertSame($itemIds, $offer->items()->pluck('id')->all(), 'Unchanged lines are not re-created.');
        Queue::assertNothingPushed();

        $component->set('lines.0.qty', '12')->call('save')->assertHasNoErrors();

        $offer->refresh();
        $this->assertSame(SyncState::Pending, $offer->sync_state);
        $this->assertGreaterThan(5, (int) $offer->sync_version);
        Queue::assertPushed(PushOfferToOneC::class);
    }

    public function test_print_and_pdf_from_the_editor_carry_the_draft_watermark(): void
    {
        $offer = $this->draftOffer();

        $this->actingAs($this->operator)->get(route('crm.offers.edit', $offer))
            ->assertSee([route('crm.offers.print', $offer), route('crm.offers.pdf', $offer)], false);

        $this->actingAs($this->operator)->get(route('crm.offers.print', $offer))
            ->assertOk()
            ->assertSee(['d-watermark', __('offer_document.watermark.draft', [], $offer->language)], false);

        $this->actingAs($this->operator)->get(route('crm.offers.pdf', $offer))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_a_sales_manager_edits_only_their_own_drafts(): void
    {
        $foreign = $this->emptyDraft();
        $stranger = User::factory()->create()->assignRole('sales-manager');

        $this->actingAs($stranger)->get(route('crm.offers.edit', $foreign))->assertNotFound();
        $this->actingAs($this->manager)->get(route('crm.offers.edit', $foreign))->assertOk();
    }
}
