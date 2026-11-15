<?php

namespace Tests\Feature\Shop;

use App\Enums\ContactStatus;
use App\Enums\LeadKind;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\OfferDeliveryChoice;
use App\Enums\OfferSource;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Jobs\NotifyStaffOfWebsiteLead;
use App\Jobs\NotifyStaffOfWebsiteRequest;
use App\Livewire\Shop\CallbackModal;
use App\Livewire\Shop\CustomLabelPage;
use App\Livewire\Shop\OfferModal;
use App\Livewire\Shop\RequestDetails;
use App\Livewire\Shop\ServicePage;
use App\Models\Company;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\Offer;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\User;
use App\Services\Leads\WebsiteLeadIntake;
use App\Services\Shop\QuoteList;
use App\Services\Shop\ShopLocale;
use App\Services\Telegram\BotApi;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Shop forms → Leads (S5, user 2026-11-04): the call-back and offer modals, the repair form on /service and the
 * custom-label form on /custom; spam rules, validation, client matching, the staff notice and the offer modal's
 * Quote List branch.
 */
class WebsiteLeadFormsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return array_merge(['name' => 'Aziz Karimov', 'phone' => '+998 90 123 45 67', 'consent' => true, 'website' => '', 'comment' => 'Skaner kerak'], $overrides);
    }

    private function submit(LeadKind $kind = LeadKind::Callback, array $overrides = [], string $ip = '10.0.0.1'): ?Lead
    {
        return app(WebsiteLeadIntake::class)->submit($kind, $this->input($overrides), $ip, 'uz', '/');
    }

    /**
     * @return array<string, string>
     */
    private function errorsOf(callable $callback): array
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            return array_map(fn (array $messages): string => $messages[0], $exception->errors());
        }

        $this->fail('Expected a validation error.');
    }

    private function staff(string $role, ?int $chatId = null, ?string $locale = null): User
    {
        $user = User::factory()->create(['locale' => $locale]);
        $user->assignRole($role);
        $user->forceFill(['telegram_chat_id' => $chatId])->save();

        return $user;
    }

    // Forms ----------------------------------------------------------------------------------------------------------

    public function test_the_call_back_modal_creates_an_unassigned_website_lead_and_queues_the_notice(): void
    {
        Livewire::test(CallbackModal::class)
            ->set('name', 'Aziz Karimov')
            ->set('phone', '90 123 45 67')
            ->set('comment', 'Skaner tanlashda yordam kerak')
            ->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('sent', true)
            ->assertDispatched('shop-form-sent', form: 'cb')
            ->assertSeeHtml('data-shop-form-done');

        $lead = Lead::sole();
        $this->assertSame([LeadSource::Site, LeadKind::Callback, LeadStatus::New, null, '998901234567', 'Aziz Karimov'], [$lead->source, $lead->kind, $lead->status, $lead->manager_id, $lead->contact_phone, $lead->name]);
        $this->assertSame('Skaner tanlashda yordam kerak', $lead->details['comment']);
        $this->assertSame('uz', $lead->details['language']);
        $this->assertSame([null, null, null], [$lead->company_id, $lead->matched_company_id, $lead->matched_user_id]);
        $history = $lead->statusHistory()->sole();
        $this->assertSame([null, LeadStatus::New->value, StatusChangeSource::Storefront, null], [$history->from_status, $history->to_status, $history->source, $history->user_id]);

        Queue::assertPushed(NotifyStaffOfWebsiteLead::class, fn (NotifyStaffOfWebsiteLead $job): bool => $job->leadId === $lead->id);
    }

    public function test_the_repair_form_needs_a_model_and_a_fault_and_keeps_the_optional_serial(): void
    {
        Livewire::test(ServicePage::class)
            ->set('name', 'Aziz')->set('phone', '+998901234567')->set('consent', true)
            ->call('submit')
            ->assertHasErrors(['device_model', 'fault'])
            ->assertDispatched('shop-form-errors', form: 'rp')
            ->assertSeeHtml('id="rp-errors" role="alert"')
            ->assertSeeHtml('href="#rp-device_model"')
            ->assertSeeHtml('aria-describedby="rp-fault-hint rp-fault-err"');
        $this->assertDatabaseCount('leads', 0);

        Livewire::test(ServicePage::class)
            ->set('name', 'Aziz')->set('phone', '+998901234567')->set('consent', true)
            ->set('device_model', 'Zebra ZD421t')->set('fault', 'Etiketka xira chiqadi')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('sent', true);

        $lead = Lead::sole();
        $this->assertSame(LeadKind::Repair, $lead->kind);
        $this->assertSame(['Zebra ZD421t', 'Etiketka xira chiqadi'], [$lead->details['device_model'], $lead->details['fault']]);
        $this->assertArrayNotHasKey('serial', $lead->details);
        $this->assertStringStartsWith('/', $lead->details['page'] ?? '');
    }

    public function test_the_custom_label_page_opens_with_the_widget_size_and_stores_it(): void
    {
        $this->get(ShopLocale::url('shop.custom', [], 'ru').'?roll=100&h=50&cols=2&core=40&mat=polypropylene')
            ->assertOk()
            ->assertSee('data-shop-label-widget="form"', false)
            ->assertSee('<meta name="robots" content="noindex, follow">', false);

        Livewire::withQueryParams(['roll' => '100', 'h' => '50', 'cols' => '2', 'core' => '40', 'mat' => 'polypropylene'])
            ->test(CustomLabelPage::class)
            ->assertSet('roll_width', '100')->assertSet('label_height', '50')->assertSet('columns', '2')
            ->assertSet('core', '40')->assertSet('material', 'polypropylene')
            ->set('name', 'Igor')->set('phone', '935554433')->set('consent', true)->set('quantity', '20 000')
            ->call('submit')
            ->assertHasNoErrors();

        $details = Lead::sole()->details;
        $this->assertSame(['100', '47.5', '50', '2', '40', 'polypropylene', '20 000'], [
            $details['roll_width'], $details['label_width'], $details['label_height'], $details['columns'], $details['core'], $details['material'], $details['quantity'],
        ]);
    }

    public function test_the_custom_label_size_is_checked_like_the_widget(): void
    {
        Livewire::test(CustomLabelPage::class)
            ->set('name', 'Igor')->set('phone', '935554433')->set('consent', true)
            ->set('roll_width', '30')->set('columns', '3')->set('label_height', '2')
            ->call('submit')
            ->assertHasErrors(['columns', 'label_height'])
            ->assertSeeHtml('href="#cl-columns"')
            ->assertSeeHtml('href="#cl-height"');

        Livewire::test(CustomLabelPage::class)
            ->set('name', 'Igor')->set('phone', '935554433')->set('consent', true)
            ->set('roll_width', '999')->set('core', 'abc')->set('material', 'paper')
            ->call('submit')
            ->assertHasErrors(['roll_width', 'core', 'material']);

        $this->assertDatabaseCount('leads', 0);

        // Comma decimals are fine.
        Livewire::test(CustomLabelPage::class)
            ->set('name', 'Igor')->set('phone', '935554433')->set('consent', true)->set('roll_width', '61,5')
            ->call('submit')->assertHasNoErrors();
        $this->assertSame('61.5', Lead::sole()->details['roll_width']);
    }

    public function test_the_offer_modal_without_quote_list_items_creates_a_lead_with_the_text(): void
    {
        Livewire::test(OfferModal::class)
            ->set('name', 'Kamola')->set('phone', '901112233')->set('company', 'Yunusobod Market')->set('stir', '305 123 456')
            ->set('consent', true)
            ->call('submit')
            ->assertHasErrors(['need']);

        Livewire::test(OfferModal::class)
            ->set('name', 'Kamola')->set('phone', '901112233')->set('company', 'Yunusobod Market')->set('stir', '305 123 456')
            ->set('need', '5 ta skaner')->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('sent', true)
            ->assertNoRedirect();

        $lead = Lead::sole();
        $this->assertSame([LeadKind::OfferRequest, 'Yunusobod Market'], [$lead->kind, $lead->company_name]);
        $this->assertSame(['5 ta skaner', 'Yunusobod Market', '305123456'], [$lead->details['need'], $lead->details['company'], $lead->details['stir']]);
        $this->assertDatabaseCount('offers', 0);
    }

    public function test_the_offer_modal_with_items_ticked_goes_through_the_quote_list_request(): void
    {
        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $product = Product::factory()->create(['base_price' => 100_000, 'vat_rate' => 12]);
        app(QuoteList::class)->add($product->id, 2);

        Livewire::test(OfferModal::class)
            ->assertSeeHtml('data-shop-offer-include')
            ->assertSet('include', true)
            ->set('name', 'Kamola')->set('phone', '901112233')->set('company', 'Yunusobod Market')
            ->set('need', 'Tezroq kerak')->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect(route('shop.quote.sent'));

        $offer = Offer::sole();
        $this->assertSame([OfferSource::Website, OfferDeliveryChoice::Agree, 'Tezroq kerak'], [$offer->source, $offer->delivery_choice, $offer->customer_notes]);
        $this->assertSame(1, $offer->items()->count());
        $this->assertSame($offer->number, session(RequestDetails::SESSION_KEY)['offer_number']);
        // The S4 flow: an unknown visitor's lead belongs to the registration, not a form lead.
        $this->assertNull(Lead::sole()->kind);
        Queue::assertPushed(NotifyStaffOfWebsiteRequest::class);
        Queue::assertNotPushed(NotifyStaffOfWebsiteLead::class);
        $this->assertTrue(app(QuoteList::class)->isEmpty());
    }

    public function test_the_offer_modal_maps_quote_request_errors_to_its_own_fields(): void
    {
        $product = Product::factory()->create(['base_price' => 100_000, 'vat_rate' => 12]);
        app(QuoteList::class)->add($product->id, 1);

        Livewire::test(OfferModal::class)
            ->set('name', 'Kamola')->set('phone', '901112233')->set('company', str_repeat('x', 300))->set('consent', true)
            ->call('submit')
            ->assertHasErrors(['company'])
            ->assertSeeHtml('href="#om-company"');
        $this->assertDatabaseCount('offers', 0);
    }

    public function test_the_offer_modal_with_items_unticked_creates_only_a_lead(): void
    {
        $product = Product::factory()->create(['base_price' => 100_000, 'vat_rate' => 12]);
        app(QuoteList::class)->add($product->id, 1);

        Livewire::test(OfferModal::class)
            ->set('include', false)
            ->set('name', 'Kamola')->set('phone', '901112233')->set('need', 'Faqat maslahat')->set('consent', true)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('sent', true);

        $this->assertSame(LeadKind::OfferRequest, Lead::sole()->kind);
        $this->assertDatabaseCount('offers', 0);
        $this->assertFalse(app(QuoteList::class)->isEmpty());
    }

    public function test_a_sent_modal_starts_over_but_keeps_the_contact_details(): void
    {
        Livewire::test(CallbackModal::class)
            ->set('name', 'Aziz')->set('phone', '901234567')->set('comment', 'Salom')->set('consent', true)
            ->call('submit')->assertSet('sent', true)
            ->call('again')
            ->assertSet('sent', false)->assertSet('comment', '')->assertSet('consent', false)
            ->assertSet('name', 'Aziz')->assertSet('phone', '901234567');
    }

    // Spam ------------------------------------------------------------------------------------------------------------

    public function test_a_filled_honeypot_gets_a_fake_success_and_saves_nothing(): void
    {
        $this->assertNull($this->submit(overrides: ['website' => 'http://spam.example']));

        Livewire::test(CallbackModal::class)
            ->set('name', 'Bot')->set('phone', '901234567')->set('consent', true)->set('website', 'x')
            ->call('submit')
            ->assertSet('sent', true);

        $this->assertDatabaseCount('leads', 0);
        Queue::assertNothingPushed();
    }

    public function test_five_forms_per_ten_minutes_per_ip(): void
    {
        foreach (range(1, 5) as $index) {
            $this->submit(overrides: ['phone' => '99890000000'.$index]);
        }

        $errors = $this->errorsOf(fn () => $this->submit(overrides: ['phone' => '998900000009']));
        $this->assertArrayHasKey('throttle', $errors);
        $this->assertDatabaseCount('leads', 5);

        $this->assertInstanceOf(Lead::class, $this->submit(overrides: ['phone' => '998900000009'], ip: '10.0.0.2'));

        $this->travel(11)->minutes();
        $this->assertInstanceOf(Lead::class, $this->submit(overrides: ['phone' => '998900000008']));
    }

    public function test_three_forms_per_hour_per_phone(): void
    {
        foreach (range(1, 3) as $index) {
            $this->submit(ip: '10.0.1.'.$index);
        }

        $this->assertArrayHasKey('throttle', $this->errorsOf(fn () => $this->submit(ip: '10.0.1.9')));
        $this->assertDatabaseCount('leads', 3);
    }

    public function test_the_form_counters_are_not_shared_with_the_quote_list_request(): void
    {
        foreach (range(1, 5) as $index) {
            RateLimiter::hit('quote-request:ip:10.0.0.1', 600);
        }

        $this->assertInstanceOf(Lead::class, $this->submit());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidInput(): array
    {
        return [
            'phone without 9 digits' => [['phone' => '+998 90 123 45'], 'phone'],
            'foreign phone' => [['phone' => '+7 901 234 56 78'], 'phone'],
            'no consent' => [['consent' => false], 'consent'],
            'no name' => [['name' => ' '], 'name'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidInput')]
    public function test_contact_rules(array $overrides, string $field): void
    {
        $this->assertArrayHasKey($field, $this->errorsOf(fn () => $this->submit(overrides: $overrides)));
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_an_offer_request_stir_must_be_9_or_14_digits(): void
    {
        $errors = $this->errorsOf(fn () => $this->submit(LeadKind::OfferRequest, ['need' => 'x', 'stir' => '12345']));

        $this->assertSame(__('website.request.errors.stir'), $errors['stir']);
    }

    // Matching --------------------------------------------------------------------------------------------------------

    public function test_a_known_contact_phone_links_the_lead_to_their_company_without_changing_anything(): void
    {
        $company = Company::factory()->create(['legal_name' => 'Toshkent Ofis Servis MChJ']);
        $person = User::factory()->create(['name' => 'Nodira Rahimova']);
        $person->forceFill(['phone' => '998901234567'])->save();
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $person->id, 'status' => ContactStatus::Active]);
        $before = [$company->fresh()->toArray(), $person->fresh()->toArray()];

        $lead = $this->submit(overrides: ['name' => 'Someone Else']);

        $this->assertSame([$company->id, $person->id, null], [$lead->matched_company_id, $lead->matched_user_id, $lead->company_id]);
        $this->assertSame('Toshkent Ofis Servis MChJ', $lead->company_name);
        $this->assertSame('Someone Else', $lead->name);
        $this->assertSame($before, [$company->fresh()->toArray(), $person->fresh()->toArray()]);
        $this->assertDatabaseCount('company_registrations', 0);
    }

    public function test_an_approved_company_stir_is_matched_and_a_pending_one_is_not(): void
    {
        $approved = Company::factory()->create(['tax_id' => '305123456']);
        Company::factory()->create(['tax_id' => '305999999', 'registration_status' => RegistrationStatus::Pending]);

        $lead = $this->submit(LeadKind::OfferRequest, ['need' => 'Skanerlar', 'stir' => '305123456']);
        $this->assertSame($approved->id, $lead->matched_company_id);

        $other = $this->submit(LeadKind::OfferRequest, ['need' => 'Skanerlar', 'stir' => '305999999', 'phone' => '998901112233']);
        $this->assertNull($other->matched_company_id);
    }

    public function test_a_staff_phone_is_never_matched(): void
    {
        $staff = $this->staff('sales-manager');
        $staff->forceFill(['phone' => '998901234567'])->save();

        $lead = $this->submit();

        $this->assertNull($lead->matched_user_id);
        $this->assertNull($lead->matched_company_id);
    }

    // Notice ----------------------------------------------------------------------------------------------------------

    public function test_the_notice_goes_to_admins_and_sales_managers_with_telegram_in_their_language(): void
    {
        $this->staff('admin', 111, 'ru');
        $this->staff('sales-manager', 222);
        $this->staff('sales-manager');
        $this->staff('operator', 333);
        $company = Company::factory()->create(['legal_name' => 'Toshkent Ofis Servis MChJ']);
        $person = User::factory()->create();
        $person->forceFill(['phone' => '998901234567'])->save();
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $person->id, 'status' => ContactStatus::Active]);

        $lead = $this->submit(LeadKind::Repair, ['device_model' => 'Zebra ZD421t', 'fault' => 'Etiketka <xira>']);

        $this->assertSame([111, 222], NotifyStaffOfWebsiteLead::recipients()->pluck('telegram_chat_id')->map(fn ($id) => (int) $id)->all());

        $sent = [];
        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->twice()->andReturnUsing(function (int $chatId, string $text) use (&$sent) {
            $sent[$chatId] = $text;

            return null;
        });

        (new NotifyStaffOfWebsiteLead($lead->id))->handle($bot);

        $this->assertStringContainsString(LeadKind::Repair->label('ru'), $sent[111]);
        $this->assertStringContainsString(LeadKind::Repair->label('uz'), $sent[222]);
        $this->assertStringContainsString('Etiketka &lt;xira&gt;', $sent[222]);
        $this->assertStringContainsString('Toshkent Ofis Servis MChJ', $sent[222]);
        $this->assertStringContainsString(route('crm.leads.show', $lead), $sent[222]);
    }

    public function test_a_failed_notice_is_logged_and_the_others_still_go(): void
    {
        $this->staff('admin', 111);
        $this->staff('admin', 222);
        $lead = $this->submit();

        $bot = Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->with(111, Mockery::any())->once()->andThrow(new \RuntimeException('blocked'));
        $bot->shouldReceive('sendMessage')->with(222, Mockery::any())->once()->andReturnNull();

        (new NotifyStaffOfWebsiteLead($lead->id))->handle($bot);
    }

    // Pages -----------------------------------------------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function locales(): array
    {
        return ['uz' => ['uz'], 'ru' => ['ru'], 'en' => ['en']];
    }

    #[DataProvider('locales')]
    public function test_the_service_and_custom_pages_exist_in_every_language(string $locale): void
    {
        $this->get(ShopLocale::url('shop.service', [], $locale))->assertOk()
            ->assertSee(trans('forms.service.title', [], $locale))
            ->assertSee('id="repair-form"', false)
            ->assertSee('<link rel="canonical" href="'.ShopLocale::url('shop.service', [], $locale).'">', false);

        $this->get(ShopLocale::url('shop.custom', [], $locale))->assertOk()
            ->assertSee(trans('forms.custom.title', [], $locale))
            ->assertSee('<meta name="robots" content="index, follow">', false);
    }

    public function test_every_page_has_both_modals_and_the_nav_links_are_wired(): void
    {
        $html = $this->get(route('shop.home'))->assertOk()->getContent();

        $this->assertStringContainsString('data-shop-layer="offer"', $html);
        $this->assertStringContainsString('data-shop-layer="callback"', $html);
        $this->assertStringContainsString('role="dialog" aria-modal="true" aria-labelledby="shop-offer-title"', $html);
        $this->assertStringContainsString('aria-labelledby="shop-callback-title"', $html);
        $this->assertStringContainsString('href="'.route('shop.service').'" data-shop-nav="service"', $html);
        $this->assertStringContainsString('href="'.route('shop.custom').'" data-shop-nav="custom"', $html);
        // Menu drawer and footer: "Get a quote" and "Request a call" open the modals.
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'data-shop-open="offer"'));
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'data-shop-open="callback"'));
        $this->assertStringNotContainsString('data-shop-placeholder', $html);
    }

    public function test_the_label_widget_order_button_opens_the_custom_page_with_its_size(): void
    {
        $html = $this->get(route('shop.home'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a class="btn btn-secondary" href="'.preg_quote(route('shop.custom'), '#').'\?roll=61&amp;h=40&amp;cols=1&amp;mat=thermal"\s+:href="customHref\(\)" data-shop-label-order>#', $html);
    }
}
