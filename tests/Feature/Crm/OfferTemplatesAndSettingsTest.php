<?php

namespace Tests\Feature\Crm;

use App\Livewire\Crm\Offers\Form;
use App\Livewire\Crm\Offers\Show;
use App\Livewire\Crm\Settings\CompanyDetails;
use App\Livewire\Crm\Settings\OfferTemplateEditor;
use App\Livewire\Crm\Settings\OfferTemplates;
use App\Models\OfferTemplate;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Settings\CompanyDetails as CompanyDetailsSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\CustomerLink\CustomerLinkFixtures;
use Tests\TestCase;

class OfferTemplatesAndSettingsTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
        $this->admin = User::factory()->create()->assignRole('admin');
    }

    public function test_a_language_is_complete_only_with_title_payment_terms_and_position(): void
    {
        $template = OfferTemplate::factory()->create(['texts' => [
            'uz' => ['title' => 'Tijorat taklifi', 'payment_terms' => '100%', 'position' => 'Direktor'],
            'ru' => ['title' => 'КП', 'payment_terms' => ' ', 'position' => 'Директор', 'intro' => 'Привет'],
        ]]);

        $this->assertTrue($template->isLanguageComplete('uz'));
        $this->assertFalse($template->isLanguageComplete('ru'));
        $this->assertSame(2, $template->filledRequiredCount('ru'));
        $this->assertTrue($template->isLanguageEmpty('en'));
        $this->assertSame(['uz'], $template->completeLanguages());
    }

    public function test_sending_is_blocked_when_the_template_language_is_not_filled(): void
    {
        $uzOnly = OfferTemplate::factory()->onlyLanguages(['uz'])->create(['name' => 'Servis']);
        $offer = $this->draftOffer(['offer_template_id' => $uzOnly->id, 'language' => 'ru']);

        try {
            app(OfferWorkflow::class)->send($offer, $this->operator);
            $this->fail('Sending should have been refused.');
        } catch (TransitionNotAllowed $exception) {
            $this->assertStringContainsString('Servis', $exception->getMessage());
        }

        $this->assertSame('draft', $offer->fresh()->status->value);

        // The page warns early, with fix links, and the Send button is disabled and points at the reason.
        $page = $this->actingAs($this->admin)->get(route('crm.offers.show', $offer))
            ->assertSee('data-send-blocked', false)
            ->assertSee(route('crm.settings.offer-templates.edit', $uzOnly), false)
            ->getContent();
        $this->assertMatchesRegularExpression('/<button[^>]*data-action="send"[^>]*disabled[^>]*aria-describedby="send-blocked-p"/s', $page);
        $this->assertStringNotContainsString('$wire.send(', $page);

        // Once the language is complete, Send is live again.
        $uzOnly->update(['texts' => [...$uzOnly->texts, 'ru' => $this->template->texts['ru']]]);
        $page = $this->actingAs($this->admin)->get(route('crm.offers.show', $offer))->assertDontSee('data-send-blocked', false)->getContent();
        $this->assertStringContainsString('$wire.send(', $page);
        $uzOnly->update(['texts' => collect($uzOnly->texts)->except('ru')->all()]);

        Livewire::actingAs($this->operator)->test(Form::class, ['offer' => $offer])
            ->assertSee('data-template-warning', false)
            ->assertSee(__('crm.offer_ui.fix_switch_language', ['language' => 'Oʻzbekcha']))
            ->set('language', 'uz')
            ->assertDontSee('data-template-warning', false);
    }

    public function test_a_hidden_template_blocks_sending_and_no_templates_at_all_does_not(): void
    {
        $offer = $this->draftOffer();
        $this->template->update(['is_active' => false]);

        $this->expectException(TransitionNotAllowed::class);
        app(OfferWorkflow::class)->send($offer, $this->operator);
    }

    public function test_without_any_template_the_offer_is_sent_without_template_texts(): void
    {
        $offer = $this->draftOffer();
        OfferTemplate::query()->forceDelete();

        $this->assertSame('sent', app(OfferWorkflow::class)->send($offer->fresh(), $this->operator)->status->value);
    }

    public function test_settings_pages_need_settings_manage(): void
    {
        foreach (['crm.settings', 'crm.settings.offer-templates', 'crm.settings.offer-templates.create'] as $route) {
            $this->actingAs($this->operator)->get(route($route))->assertForbidden();
            $this->actingAs($this->admin)->get(route($route))->assertOk();
        }

        $this->actingAs($this->operator)->get(route('crm.settings.offer-templates.edit', $this->template))->assertForbidden();
    }

    public function test_company_details_are_validated_and_saved(): void
    {
        Livewire::actingAs($this->admin)->test(CompanyDetails::class)
            ->set('details.tax_id', '12345')
            ->set('details.bank_account', '2020')
            ->call('save')
            ->assertHasErrors(['details.tax_id', 'details.bank_account'])
            ->set('details.tax_id', '305 987 654')
            ->set('details.bank_account', '2020 8000 9051 2345 6001')
            ->set('details.bank_mfo', '01158')
            ->set('details.phone', '+998 71 200-45-45')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('settings-clean');

        $details = CompanyDetailsSettings::current();
        $this->assertSame('305987654', $details->get('tax_id'));
        $this->assertSame('998712004545', $details->get('phone'));
    }

    public function test_upload_errors_name_the_field_in_russian_and_uzbek(): void
    {
        Storage::fake('public');
        $notAnImage = UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf');

        app()->setLocale('ru');
        Livewire::actingAs($this->admin)->test(OfferTemplateEditor::class, ['template' => $this->template])
            ->set('stamp', $notAnImage)
            ->call('save')
            ->assertHasErrors(['stamp' => ['image', 'mimes']])
            ->assertSee('Файл «Печать» должен быть изображением.')
            ->assertSee('Файл «Печать» должен быть одного из типов: png, jpg, jpeg.');

        app()->setLocale('uz');
        Livewire::actingAs($this->admin)->test(CompanyDetails::class)
            ->set('logo', UploadedFile::fake()->image('logo.png')->size(3000))
            ->call('save')
            ->assertHasErrors(['logo' => 'max'])
            ->assertSee('«Logotip» fayli 2048 KB dan oshmasligi kerak.');

        $this->assertSame('«Havola koʻrinishi uchun rasm» faylini yuklab boʻlmadi. Qaytadan urinib koʻring.', __('validation.uploaded', ['attribute' => __('validation.attributes.previewImage')]));
    }

    /**
     * A non-image picked as the company logo must not break the page (no preview), only fail validation
     * (browser check 2026-10-19: temporaryUrl() threw on a non-previewable file).
     */
    public function test_a_non_image_company_logo_shows_an_error_instead_of_breaking_the_page(): void
    {
        Storage::fake('public');
        app()->setLocale('uz');

        Livewire::actingAs($this->admin)->test(CompanyDetails::class)
            ->set('logo', UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'))
            ->assertOk()
            ->call('save')
            ->assertHasErrors(['logo' => ['image', 'mimes']])
            ->assertSee('«Logotip» fayli rasm boʻlishi kerak.');
    }

    public function test_the_editor_refuses_an_accent_with_low_contrast_and_saves_a_dark_one(): void
    {
        $this->assertGreaterThan(4.5, OfferTemplate::contrastWithWhite('#1E3A8A'));
        $this->assertLessThan(4.5, OfferTemplate::contrastWithWhite('#FDE68A'));

        Livewire::actingAs($this->admin)->test(OfferTemplateEditor::class)
            ->set('name', 'Yangi shablon')
            ->set('accentColor', '#FDE68A')
            ->assertSee('data-contrast', false)
            ->call('save')
            ->assertHasErrors('accentColor')
            ->set('accentColor', '#0f766e')
            ->set('texts.uz.title', 'Tijorat taklifi')
            ->set('texts.uz.payment_terms', '100% oldindan')
            ->set('texts.uz.position', 'Direktor')
            ->set('columns.sku', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('crm.settings.offer-templates'));

        $saved = OfferTemplate::where('name', 'Yangi shablon')->sole();
        $this->assertSame('#0F766E', $saved->accent_color);
        $this->assertTrue($saved->isLanguageComplete('uz'));
        $this->assertFalse($saved->showsColumn('sku'));
    }

    public function test_the_editor_preview_renders_the_selected_language_and_flags_missing_required_texts(): void
    {
        Livewire::actingAs($this->admin)->test(OfferTemplateEditor::class, ['template' => $this->template])
            ->assertSee('Tijorat taklifi')
            ->set('tab', 'en')
            ->assertSee('Commercial offer')
            ->set('texts.en.payment_terms', '')
            ->assertSee('d-missing', false)
            ->assertSee(__('crm.settings.editor.empty_required'));
    }

    public function test_saving_a_template_used_by_sent_offers_asks_first(): void
    {
        $this->sentOffer();

        $this->actingAs($this->admin)->get(route('crm.settings.offer-templates.edit', $this->template))
            ->assertSee('data-used-warning', false)
            ->assertSee(__('crm.settings.templates.confirm.save_body', ['count' => 1]));
    }

    public function test_one_default_template_and_used_templates_cannot_be_deleted(): void
    {
        $other = OfferTemplate::factory()->create();
        $this->sentOffer();

        Livewire::actingAs($this->admin)->test(OfferTemplates::class)
            ->call('makeDefault', $other->id)
            ->call('delete', $this->template->id)
            ->assertReturned(__('crm.settings.templates.flash.in_use'))
            ->call('setActive', $this->template->id, false);

        $this->assertTrue($other->fresh()->is_default);
        $this->assertFalse($this->template->fresh()->is_default);
        $this->assertFalse($this->template->fresh()->is_active);
        $this->assertNotSoftDeleted($this->template);

        Livewire::actingAs($this->admin)->test(OfferTemplates::class)->call('duplicate', $other->id)->call('delete', $other->id);
        $this->assertSoftDeleted($other);
    }

    public function test_offers_render_the_current_template_texts_not_a_snapshot(): void
    {
        $offer = $this->sentOffer(['language' => 'en']);
        $texts = $this->template->texts;
        $texts['en']['payment_terms'] = 'Net 30 days from delivery.';
        $this->template->update(['texts' => $texts]);

        $this->get($this->linkUrl($offer))->assertSee('Net 30 days from delivery.');
    }

    public function test_show_page_links_print_and_pdf_for_every_status(): void
    {
        $offer = $this->draftOffer();

        Livewire::actingAs($this->operator)->test(Show::class, ['offer' => $offer])
            ->assertSee(route('crm.offers.print', $offer), false)
            ->assertSee(route('crm.offers.pdf', $offer), false);
    }

    public function test_the_editor_saves_the_price_and_amount_vat_display_and_validates_it(): void
    {
        Livewire::actingAs($this->admin)->test(OfferTemplateEditor::class, ['template' => $this->template])
            ->assertSet('priceVat', 'incl')
            ->assertSet('amountVat', 'incl')
            ->assertSee(['data-vat-display="price_vat"', 'data-vat-display="amount_vat"'], false)
            ->set('priceVat', 'gross')
            ->set('amountVat', '')
            ->call('save')
            ->assertHasErrors(['priceVat', 'amountVat'])
            ->set('priceVat', 'both')
            ->set('amountVat', 'excl')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('crm.settings.offer-templates'));

        $saved = $this->template->fresh();
        $this->assertSame('both', $saved->vatDisplay('price_vat')->value);
        $this->assertSame('excl', $saved->vatDisplay('amount_vat')->value);
        $this->assertTrue($saved->showsColumn('sku'));

        // Reopened: the selects show the saved values, the column toggles stay booleans.
        Livewire::actingAs($this->admin)->test(OfferTemplateEditor::class, ['template' => $saved])
            ->assertSet('priceVat', 'both')
            ->assertSet('amountVat', 'excl')
            ->assertSet('columns', OfferTemplate::COLUMNS);
    }

    public function test_the_editor_preview_follows_the_vat_display_selects(): void
    {
        Livewire::actingAs($this->admin)->test(OfferTemplateEditor::class, ['template' => $this->template])
            ->set('tab', 'en')
            ->assertSee('data-line-columns="n,sku,name,unit,qty,price,discount,sum"', false)
            ->set('priceVat', 'both')
            ->set('amountVat', 'excl')
            ->assertSee(['data-line-columns="n,sku,name,unit,qty,price_excl,price,discount,sum_excl"', 'Price excl. VAT, UZS', 'Amount excl. VAT, UZS'], false);
    }
}
