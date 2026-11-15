<?php

namespace Tests\Feature\CustomerLink;

use App\Livewire\Crm\Settings\OfferTemplateEditor;
use App\Models\User;
use App\Services\Documents\OfferDocument;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Date wording on the customer document (QA 2026-10-19): no doubled period after a Russian "г." date, Uzbek month
 * names lowercase inside sentences with the suffix attached, and the Russian label "Действует до".
 */
class OfferDocumentWordingTest extends TestCase
{
    use CustomerLinkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCustomerLink();
    }

    public function test_a_russian_date_ending_a_sentence_has_one_period(): void
    {
        $offer = $this->sentOffer(['language' => 'ru']);
        $offer->forceFill(['valid_until' => Carbon::create(2026, 10, 15)])->save();
        $this->travelTo(Carbon::create(2026, 10, 20, 12));

        $this->get($this->linkUrl($offer))->assertOk()
            ->assertSee('Предложение больше не действует')
            ->assertSee('действовало до <b>15 октября 2026 г.</b> Цены', false)
            ->assertDontSee('г..')
            ->assertDontSee('г.</b>.', false);
    }

    public function test_uzbek_month_names_are_lowercase_inside_sentences(): void
    {
        $offer = $this->sentOffer(['language' => 'uz']);
        $offer->forceFill(['valid_until' => Carbon::create(2026, 10, 15)])->save();
        $this->travelTo(Carbon::create(2026, 10, 20, 12));

        $this->get($this->linkUrl($offer))->assertOk()
            ->assertSee('<b>2026-yil 15-oktabr</b>gacha amal qilgan', false)
            ->assertDontSee('Oktabr');

        App::setLocale('uz');
        $this->assertSame('15 okt 2026', OfferDocument::sentenceDate(Carbon::create(2026, 10, 15)));
        $this->assertSame('Taklifning muddati 15 okt 2026 kuni tugagan, uni qabul qilib boʻlmaydi.', __('crm.offers.errors.expired_on', ['date' => OfferDocument::sentenceDate(Carbon::create(2026, 10, 15))]));
    }

    public function test_the_russian_valid_until_label_is_used_everywhere(): void
    {
        $offer = $this->sentOffer(['language' => 'ru']);

        $this->get($this->linkUrl($offer))->assertOk()->assertSee('Действует до')->assertDontSee('Срок действия')->assertDontSee('Действительно до');

        App::setLocale('ru');
        Livewire::actingAs(User::factory()->create()->assignRole('admin'))
            ->test(OfferTemplateEditor::class, ['template' => $this->template])
            ->assertSee('Действует до')
            ->assertDontSee('Срок действия');
    }
}
