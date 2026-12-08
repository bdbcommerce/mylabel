<?php

namespace Tests\Feature\Crm;

use App\Enums\ContactStatus;
use App\Enums\LeadKind;
use App\Livewire\Crm\Leads\Index as LeadsIndex;
use App\Livewire\Crm\Leads\Show;
use App\Livewire\Crm\Registrations\Index as RegistrationsIndex;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\LeadQuery;
use App\Services\Shop\Storefront;
use App\Services\Telegram\InitData;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S5 on the staff side and the partner links: shop form leads on the lead page, in the leads list and the sidebar
 * badge; the "wants dealer/integrator prices" mark from the shop's "Become a dealer" link (Mini App start parameter)
 * shown to the approver; the dealer link and the Telegram channel block on the shop.
 */
class WebsiteFormLeadsCrmTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'assistant-test-token';

    private const TELEGRAM_ID = 610000777;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    // Lead page and list ----------------------------------------------------------------------------------------------

    public function test_the_lead_page_shows_the_form_answers_the_phone_and_the_matched_client(): void
    {
        $company = Company::factory()->create(['legal_name' => 'Toshkent Ofis Servis MChJ']);
        $lead = Lead::factory()->fromWebsiteForm(LeadKind::CustomLabel, [
            'roll_width' => '61', 'label_width' => '58', 'label_height' => '40', 'columns' => '1', 'material' => 'polypropylene',
            'quantity' => '10 000', 'comment' => "Logotip bilan\nmuzlatkichda", 'language' => 'ru', 'ip' => '10.0.0.1',
        ])->create(['contact_phone' => '998901234567', 'matched_company_id' => $company->id]);

        Livewire::actingAs($this->staff('sales-manager'))->test(Show::class, ['lead' => $lead])
            ->assertOk()
            ->assertSeeHtml('data-lead-request')
            ->assertSee(LeadKind::CustomLabel->label())
            ->assertSee([__('leads.detail_fields.roll_width'), __('leads.detail_fields.label_width'), __('leads.detail_fields.quantity')])
            ->assertSeeHtml('data-detail="material">'.e(__('shop.specs.label_material.polypropylene')))
            ->assertSeeHtml('data-detail="language">Русский')
            ->assertSee('+998 90 123 45 67')
            ->assertSeeHtml('data-lead-matched')
            ->assertSee('Toshkent Ofis Servis MChJ')
            ->assertSee(route('crm.clients.show', $company), false)
            ->assertDontSeeHtml('lead-conversation-heading')
            ->assertSeeHtml('data-action="take-lead"');
    }

    public function test_a_sales_manager_sees_and_takes_an_unassigned_form_lead(): void
    {
        $manager = $this->staff('sales-manager');
        $lead = Lead::factory()->fromWebsiteForm(LeadKind::Repair)->create(['name' => 'Botir Rasulov']);

        $this->assertSame(1, app(LeadQuery::class)->badgeCount($manager));

        Livewire::actingAs($manager)->test(LeadsIndex::class)
            ->assertSee('Botir Rasulov')
            ->assertSee('Etiketka xira chiqadi')
            ->assertSee(LeadKind::Repair->label());

        Livewire::actingAs($manager)->test(Show::class, ['lead' => $lead])->call('take');

        $this->assertSame($manager->id, $lead->fresh()->manager_id);
        $this->assertSame(0, app(LeadQuery::class)->badgeCount($this->staff('sales-manager')));
    }

    public function test_detail_rows_follow_the_field_order_and_skip_empty_values(): void
    {
        $lead = Lead::factory()->fromWebsiteForm(LeadKind::Repair, ['fault' => 'Yoqilmaydi', 'device_model' => 'Honeywell 1470g', 'serial' => '', 'comment' => null])->make();

        $this->assertSame(['device_model', 'fault'], array_column($lead->detailRows(), 'key'));
        $this->assertSame('Yoqilmaydi', $lead->requestSummary());
    }

    // Dealer mark ------------------------------------------------------------------------------------------------------

    private function miniAppInitData(?string $startParam = null): string
    {
        return InitData::sign(array_filter([
            'auth_date' => (string) now()->getTimestamp(),
            'query_id' => 'AAHdF6IQAAAAAN0XohDhrOrc',
            'user' => json_encode(['id' => self::TELEGRAM_ID, 'first_name' => 'Javlon', 'language_code' => 'uz']),
            'start_param' => $startParam,
        ]), self::TOKEN);
    }

    private function registerInMiniApp(?string $startParam = null, array $extra = []): CompanyRegistration
    {
        config(['services.telegram.bot_token' => self::TOKEN, 'services.telegram.init_data_ttl' => 3600]);
        $person = User::factory()->create(['email' => null]);
        $person->forceFill(['phone' => '998901234567', 'telegram_chat_id' => self::TELEGRAM_ID])->save();

        $this->json('POST', route('mini-app.registration'), ['full_name' => 'Javlon Saidov', 'stir' => '309845120', 'company_types' => ['buyer'], ...$extra],
            ['Authorization' => 'tma '.$this->miniAppInitData($startParam)])->assertCreated();

        return CompanyRegistration::sole();
    }

    public function test_the_dealer_start_parameter_marks_the_registration(): void
    {
        $this->assertTrue($this->registerInMiniApp(Storefront::DEALER_START_PARAM)->wants_dealer_prices);
    }

    public function test_a_plain_registration_has_no_dealer_mark(): void
    {
        $this->assertFalse($this->registerInMiniApp()->wants_dealer_prices);
    }

    public function test_the_mini_app_form_may_tick_the_dealer_mark_itself(): void
    {
        $this->assertTrue($this->registerInMiniApp(extra: ['wants_dealer_prices' => true])->wants_dealer_prices);
    }

    public function test_the_approver_sees_the_mark_and_still_picks_the_price_type(): void
    {
        $company = Company::factory()->create(['registration_status' => 'pending', 'price_type_id' => null, 'manager_id' => null]);
        $person = User::factory()->create();
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $person->id, 'status' => ContactStatus::Pending]);
        $registration = CompanyRegistration::factory()->wantsDealerPrices()->create(['company_id' => $company->id, 'user_id' => $person->id, 'tax_id' => $company->tax_id]);
        $plain = CompanyRegistration::factory()->create();

        Livewire::actingAs($this->staff('sales-manager'))->test(RegistrationsIndex::class)
            ->assertSeeHtml('data-wants-dealer')
            ->assertSee(__('crm.registrations.wants_dealer'))
            ->call('openRegistration', $registration->id)
            ->assertSee(__('crm.registrations.wants_dealer_hint'));

        $this->assertFalse($plain->fresh()->wants_dealer_prices);
    }

    // Shop links -------------------------------------------------------------------------------------------------------

    public function test_become_a_dealer_opens_the_mini_app_with_the_dealer_mark(): void
    {
        config(['services.telegram.bot_username' => 'MyLabelBot', 'services.telegram.assistant.bot_token' => null]);

        $html = $this->get(route('shop.home'))->assertOk()->getContent();

        $this->assertSame('https://t.me/MyLabelBot?startapp=dealer', app(Storefront::class)->dealerUrl());
        $this->assertStringContainsString('href="https://t.me/MyLabelBot?startapp=dealer" target="_blank" rel="noopener" data-shop-dealer-link', $html);
        $this->assertStringContainsString('data-shop-dealer-band', $html);
    }

    public function test_without_a_bot_become_a_dealer_falls_back_to_the_call_back_form(): void
    {
        config(['services.telegram.bot_username' => null, 'services.telegram.assistant.bot_token' => null]);

        $html = $this->get(route('shop.home'))->assertOk()->getContent();

        $this->assertNull(app(Storefront::class)->dealerUrl());
        $this->assertStringNotContainsString('t.me/', $html);
        $this->assertStringContainsString('data-shop-open="callback"', $html);
        $this->assertStringContainsString('data-shop-prefill="'.e(__('forms.dealer.prefill')).'" data-shop-dealer-link="callback"', $html);
    }

    /**
     * Redesign 2026-12 (user, 2026-12-07): the home "Subscribe on Telegram" block is gone; the channel link lives in the
     * footer only, and only with a valid https://t.me/ URL.
     */
    public function test_the_telegram_channel_link_shows_only_with_a_channel_url(): void
    {
        config(['shop.telegram_channel_url' => '']);
        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-shop-newsletter', false)->assertDontSee('data-shop-telegram-channel', false);

        config(['shop.telegram_channel_url' => 'javascript:alert(1)']);
        $this->get(route('shop.home'))->assertOk()->assertDontSee('data-shop-telegram-channel', false);

        config(['shop.telegram_channel_url' => 'https://t.me/MyLabelNews']);
        $html = $this->get(route('shop.home'))->assertOk()
            ->assertDontSee('data-shop-newsletter', false)
            ->assertDontSee('type="email"', false)
            ->getContent();
        $footer = substr($html, strpos($html, '<footer class="footer">'));
        $this->assertSame(1, substr_count($html, 'data-shop-telegram-channel'));
        $this->assertStringContainsString('href="https://t.me/MyLabelNews" target="_blank" rel="noopener" data-shop-telegram-channel', $footer);
        $this->assertStringContainsString(__('forms.newsletter.footer_link'), $footer);
    }
}
