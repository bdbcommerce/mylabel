<?php

namespace Tests\Feature\Telegram;

use App\Enums\ContactStatus;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\RegistrationRejectReason;
use App\Enums\RegistrationStatus;
use App\Livewire\Crm\Clients\Show;
use App\Livewire\Crm\Leads\Show as LeadShow;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Client card additions (telegram-intake mockup screen 4): types, registration, Telegram contacts.
 */
class CompanyCardTelegramTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
    }

    private function staff(string $role): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    /**
     * A contact of the company with a linked Telegram account and one incoming message.
     */
    private function telegramContact(Company $company, ContactStatus $status = ContactStatus::Active): TelegramAccount
    {
        $user = User::factory()->create(['name' => 'Malika Tursunova', 'email' => null]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'status' => $status]);
        $account = TelegramAccount::factory()->create(['user_id' => $user->id, 'username' => 'malika_t', 'phone' => '998935551122', 'language_code' => 'uz']);
        $conversation = TelegramConversation::factory()->create(['telegram_account_id' => $account->id, 'chat_id' => $account->telegram_user_id, 'chat_key' => 'bot:'.$account->telegram_user_id]);
        TelegramMessage::factory()->for($conversation, 'conversation')->create(['text' => 'Salom']);

        return $account;
    }

    public function test_the_types_card_saves_ticked_types_and_needs_at_least_one(): void
    {
        $company = Company::factory()->create(['is_client' => true, 'is_supplier' => false, 'is_transport' => false, 'is_other' => false]);

        $component = Livewire::actingAs($this->staff('operator'))->test(Show::class, ['company' => $company])
            ->assertSet('types.buyer', true)
            ->set('types.supplier', true)
            ->set('types.transport', true)
            ->call('saveTypes')
            ->assertHasNoErrors()
            ->assertSee(__('crm.company_card.types_saved'));

        $company->refresh();
        $this->assertTrue($company->is_client && $company->is_supplier && $company->is_transport);
        $this->assertFalse($company->is_other);

        $component->set('types', ['buyer' => false, 'supplier' => false, 'transport' => false, 'other' => false])
            ->call('saveTypes')
            ->assertHasErrors('types');
        $this->assertTrue($company->refresh()->is_client);
    }

    public function test_viewers_without_customers_manage_see_the_types_read_only(): void
    {
        $company = Company::factory()->create(['is_client' => true, 'is_supplier' => true]);

        Livewire::actingAs($this->staff('finance'))->test(Show::class, ['company' => $company])
            ->assertSee('data-company-types', false)
            ->assertDontSee('data-action="save-types"', false)
            ->call('saveTypes')
            ->assertForbidden();
    }

    public function test_the_registration_card_shows_who_when_the_decision_and_the_stir_check(): void
    {
        $reviewer = $this->staff('sales-manager');
        $company = Company::factory()->create();
        CompanyRegistration::factory()->approved()->create([
            'company_id' => $company->id, 'full_name' => 'Kamola Ergasheva', 'reviewed_by' => $reviewer->id,
            'stir_lookup' => ['status' => 'not_found', 'checked_at' => now()->subDay()->toIso8601String()],
            'stir_confirmed_by' => $reviewer->id, 'stir_confirmed_at' => now(),
        ]);

        $this->actingAs($this->staff('admin'))->get(route('crm.clients.show', $company))
            ->assertOk()
            ->assertSee('data-registration-card', false)
            ->assertSee('Kamola Ergasheva')
            ->assertSee($reviewer->name)
            ->assertSee('data-stir-status="not_found"', false)
            ->assertSee(__('crm.registrations.stir_confirmed', ['name' => $reviewer->name, 'date' => now()->translatedFormat('j M Y, H:i')]));
    }

    public function test_companies_made_by_staff_have_no_registration_card(): void
    {
        $this->actingAs($this->staff('admin'))->get(route('crm.clients.show', Company::factory()->create()))
            ->assertOk()
            ->assertDontSee('data-registration-card', false)
            ->assertDontSee('data-registration-banner', false);
    }

    public function test_a_pending_company_shows_the_waiting_banner(): void
    {
        $company = Company::factory()->pendingRegistration()->create();

        $this->actingAs($this->staff('admin'))->get(route('crm.clients.show', $company))
            ->assertSee('data-registration-banner="pending"', false)
            ->assertSee(__('crm.company_card.pending_banner'));
    }

    public function test_a_rejected_company_banner_shows_the_rejection_reason(): void
    {
        $company = Company::factory()->create(['registration_status' => RegistrationStatus::Rejected]);
        CompanyRegistration::factory()->rejected()->create([
            'company_id' => $company->id, 'rejection_reason_code' => 'not_business', 'rejection_reason' => 'Kechirasiz, biz faqat tashkilotlar bilan ishlaymiz.',
        ]);

        $this->actingAs($this->staff('admin'))->get(route('crm.clients.show', $company))
            ->assertSee('data-registration-banner="rejected"', false)
            ->assertSee('data-rejection-reason', false)
            ->assertSee(RegistrationRejectReason::NotBusiness->label())
            ->assertSee('Kechirasiz, biz faqat tashkilotlar bilan ishlaymiz.');
    }

    public function test_telegram_contacts_list_status_unread_and_the_conversation_link(): void
    {
        $company = Company::factory()->create();
        $account = $this->telegramContact($company, ContactStatus::Pending);
        $conversation = $account->conversations()->sole();
        $otherCompany = Company::factory()->create();
        $stranger = User::factory()->create(['name' => 'Begona Odam']);
        CompanyUser::create(['company_id' => $otherCompany->id, 'user_id' => $stranger->id, 'status' => ContactStatus::Active]);
        TelegramAccount::factory()->create(['user_id' => $stranger->id]);

        $this->actingAs($this->staff('sales-manager'))->get(route('crm.clients.show', ['company' => $company, 'tab' => 'contacts']))
            ->assertOk()
            ->assertSee('Malika Tursunova')
            ->assertSee('@malika_t')
            ->assertSee(__('crm.company_card.contact_status.pending'))
            ->assertSee('data-unread-count="1"', false)
            ->assertSee(route('crm.telegram.show', $conversation), false)
            ->assertDontSee('Begona Odam');

        // Operators may open the card but not Telegram conversations: no conversation link.
        $this->actingAs($this->staff('operator'))->get(route('crm.clients.show', ['company' => $company, 'tab' => 'contacts']))
            ->assertSee('Malika Tursunova')
            ->assertDontSee(route('crm.telegram.show', $conversation), false);
    }

    public function test_supplier_only_companies_open_for_supplier_viewers(): void
    {
        $supplier = Company::factory()->create(['is_client' => false, 'is_supplier' => true, 'price_type_id' => null]);

        $this->actingAs($this->staff('finance'))->get(route('crm.clients.show', $supplier))->assertOk();
        $this->actingAs($this->staff('purchase-manager'))->get(route('crm.clients.show', $supplier))->assertOk();
        // S8: a purchase manager reaches suppliers only; a client-only company is a 404.
        $this->actingAs($this->staff('purchase-manager'))->get(route('crm.clients.show', Company::factory()->create()))->assertNotFound();
    }

    public function test_a_converted_lead_links_its_company_and_its_contact(): void
    {
        $company = Company::factory()->create();
        $account = $this->telegramContact($company);
        $lead = Lead::factory()->create(['status' => LeadStatus::Converted, 'company_id' => $company->id, 'source' => LeadSource::TelegramMainProfile]);
        $account->update(['lead_id' => $lead->id]);

        Livewire::actingAs($this->staff('admin'))->test(LeadShow::class, ['lead' => $lead])
            ->assertSee(route('crm.clients.show', $company), false)
            ->assertSee('data-action="open-contact"', false)
            ->assertSee(route('crm.clients.show', ['company' => $company, 'tab' => 'contacts']).'#contact-'.$account->user_id, false);
    }

    public function test_the_card_renders_in_every_language(): void
    {
        $company = Company::factory()->pendingRegistration()->create();
        CompanyRegistration::factory()->create(['company_id' => $company->id, 'status' => RegistrationStatus::Pending]);
        $this->telegramContact($company);
        $admin = $this->staff('admin');

        foreach (config('crm.locales') as $locale) {
            $admin->forceFill(['locale' => $locale])->save();
            $this->actingAs($admin)->get(route('crm.clients.show', ['company' => $company, 'tab' => 'contacts']))->assertOk()->assertSee(__('crm.company_card.telegram_title', [], $locale));
        }
    }
}
