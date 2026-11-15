<?php

namespace Tests\Feature\Telegram;

use App\Enums\CompanyType;
use App\Enums\ContactStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Enums\RegistrationStatus;
use App\Enums\StatusChangeSource;
use App\Enums\TelegramSource;
use App\Livewire\Crm\Leads\Show;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\PriceType;
use App\Models\TelegramAccount;
use App\Models\TelegramConversation;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Leads\LeadWorkflow;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The lead page (telegram-intake mockup screen 2): the Telegram conversation, Take / Assign, company commands, lost.
 */
class LeadPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        PriceType::factory()->create(['code' => 'dealer', 'name' => 'Diler', 'is_default' => false]);
        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz', 'is_default' => true]);
    }

    private function staff(string $role): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    /**
     * An unassigned Telegram lead with a main-profile chat.
     */
    private function telegramLead(array $leadAttributes = [], array $accountAttributes = []): Lead
    {
        $lead = Lead::factory()->create(array_merge(['name' => 'Farhod Toshmatov', 'source' => LeadSource::TelegramMainProfile, 'status' => LeadStatus::New, 'manager_id' => null, 'company_id' => null], $leadAttributes));
        $account = TelegramAccount::factory()->create(array_merge(['first_name' => 'Farhod', 'last_name' => 'Toshmatov', 'username' => 'farhod_t', 'lead_id' => $lead->id, 'phone' => '998901112233'], $accountAttributes));
        $conversation = TelegramConversation::factory()->create([
            'source' => TelegramSource::MainProfile, 'telegram_account_id' => $account->id, 'chat_id' => $account->telegram_user_id,
            'chat_key' => 'main:1:'.$account->telegram_user_id,
        ]);
        TelegramMessage::factory()->for($conversation, 'conversation')->create(['text' => 'HP printer bormi?', 'source' => TelegramSource::MainProfile, 'sent_at' => now()->subHour()]);

        return $lead;
    }

    public function test_admin_sees_any_lead_and_a_sales_manager_only_own_or_unassigned(): void
    {
        $owner = $this->staff('sales-manager');
        $other = $this->staff('sales-manager');
        $unassigned = $this->telegramLead();
        $owned = Lead::factory()->create(['manager_id' => $owner->id]);

        $this->actingAs($this->staff('admin'))->get(route('crm.leads.show', $owned))->assertOk();
        $this->actingAs($owner)->get(route('crm.leads.show', $owned))->assertOk();
        $this->actingAs($other)->get(route('crm.leads.show', $owned))->assertNotFound();
        $this->actingAs($other)->get(route('crm.leads.show', $unassigned))->assertOk();
        $this->actingAs($this->staff('operator'))->get(route('crm.leads.show', $unassigned))->assertForbidden();
    }

    public function test_the_lead_page_shows_the_conversation_and_system_events(): void
    {
        $lead = $this->telegramLead();
        $account = $lead->telegramAccount;
        $reviewer = $this->staff('sales-manager');
        $registration = CompanyRegistration::factory()->create(['telegram_account_id' => $account->id, 'status' => RegistrationStatus::Approved]);
        $registration->statusHistory()->create(['to_status' => 'pending', 'source' => StatusChangeSource::Telegram, 'created_at' => now()->subMinutes(30)]);
        $registration->statusHistory()->create(['from_status' => 'pending', 'to_status' => 'approved', 'user_id' => $reviewer->id, 'source' => StatusChangeSource::User, 'created_at' => now()->subMinutes(20)]);
        $lead->statusHistory()->create(['from_status' => 'new', 'to_status' => 'converted', 'user_id' => $reviewer->id, 'comment' => 'Qodirov Print MChJ', 'created_at' => now()->subMinutes(19)]);

        $company = $registration->company->legal_name;

        $this->actingAs($this->staff('admin'))->get(route('crm.leads.show', $lead))
            ->assertOk()
            ->assertSee('data-conversation-log', false)
            ->assertSeeInOrder([
                'HP printer bormi?',
                __('telegram.crm.conversations.events.registration_submitted', ['company' => $company]),
                __('telegram.crm.conversations.events.registration_approved', ['company' => $company, 'name' => $reviewer->name]),
                __('telegram.crm.conversations.events.lead_converted', ['company' => 'Qodirov Print MChJ']),
            ]);
    }

    public function test_a_sales_manager_takes_an_unassigned_lead_and_history_records_it(): void
    {
        $lead = $this->telegramLead();
        $manager = $this->staff('sales-manager');

        Livewire::actingAs($manager)->test(Show::class, ['lead' => $lead])
            ->call('take')
            ->assertSet('notice', __('leads.notices.taken'))
            ->assertDontSee('data-action="take-lead"', false);

        $lead->refresh();
        $this->assertSame($manager->id, $lead->manager_id);
        $this->assertSame(LeadStatus::New, $lead->status);
        $entry = $lead->statusHistory()->sole();
        $this->assertSame(DocumentHistoryEvent::Assigned, $entry->event);
        $this->assertSame($manager->id, $entry->user_id);
    }

    public function test_the_second_taker_loses_the_race_and_is_told_who_won(): void
    {
        $lead = $this->telegramLead();
        $first = $this->staff('sales-manager');
        $second = $this->staff('sales-manager');

        $component = Livewire::actingAs($second)->test(Show::class, ['lead' => $lead]);
        app(LeadWorkflow::class)->take($lead, $first);

        $component->call('take')->assertHasErrors('lead')->assertSee(__('leads.errors.already_taken', ['name' => $first->name]));

        $this->assertSame($first->id, $lead->refresh()->manager_id);
        $this->assertSame(1, $lead->statusHistory()->count());
    }

    public function test_an_admin_assigns_a_manager_from_the_dialog(): void
    {
        $lead = $this->telegramLead();
        $manager = $this->staff('sales-manager');

        Livewire::actingAs($this->staff('admin'))->test(Show::class, ['lead' => $lead])
            ->assertSee('data-action="assign-lead"', false)
            ->call('assign', $manager->id)
            ->assertReturned(null);

        $this->assertSame($manager->id, $lead->refresh()->manager_id);

        Livewire::actingAs($this->staff('admin'))->test(Show::class, ['lead' => $lead])
            ->call('assign', $this->staff('operator')->id)
            ->assertReturned(__('leads.errors.manager'));
    }

    public function test_a_sales_manager_cannot_assign_someone_else(): void
    {
        $lead = $this->telegramLead();

        Livewire::actingAs($this->staff('sales-manager'))->test(Show::class, ['lead' => $lead])
            ->assertDontSee('data-action="assign-lead"', false)
            ->call('assign', $this->staff('sales-manager')->id)
            ->assertForbidden();
    }

    public function test_mark_as_lost_needs_a_reason_and_records_it(): void
    {
        $lead = $this->telegramLead();
        $manager = $this->staff('sales-manager');

        $component = Livewire::actingAs($manager)->test(Show::class, ['lead' => $lead]);
        $component->call('markLost', '  ')->assertReturned(__('crm.confirm.reason_required'));
        $this->assertSame(LeadStatus::New, $lead->refresh()->status);

        $component->call('markLost', 'Faqat narx soʻradi')->assertReturned(null);

        $lead->refresh();
        $this->assertSame(LeadStatus::Lost, $lead->status);
        $this->assertSame($manager->id, $lead->manager_id);
        $this->assertSame('Faqat narx soʻradi', $lead->statusHistory()->where('to_status', 'lost')->sole()->comment);
    }

    public function test_create_company_from_lead_makes_an_approved_client_with_the_client_price_type_and_a_linked_contact(): void
    {
        $lead = $this->telegramLead();
        $manager = $this->staff('sales-manager');
        app(LeadWorkflow::class)->take($lead, $manager);

        Livewire::actingAs($manager)->test(Show::class, ['lead' => $lead->refresh()])
            ->call('openCompanyForm', 'create')
            ->set('companyName', 'Toshmatov Savdo MChJ')
            ->set('taxId', '309111222')
            ->call('createCompany')
            ->assertHasNoErrors()
            ->assertSet('notice', __('leads.notices.company_created'));

        $company = Company::where('tax_id', '309111222')->sole();
        $this->assertTrue($company->isActiveClient());
        $this->assertSame('client', $company->priceType->code);
        $this->assertSame($manager->id, $company->manager_id);

        $account = $lead->telegramAccount->refresh();
        $contact = $account->user;
        $this->assertNotNull($contact);
        $this->assertSame($account->telegram_user_id, (int) $contact->telegram_chat_id);
        $this->assertSame('998901112233', $contact->phone);
        $this->assertTrue($contact->hasRole('customer'));
        $this->assertSame(ContactStatus::Active, CompanyUser::where('company_id', $company->id)->where('user_id', $contact->id)->sole()->status);

        $lead->refresh();
        $this->assertSame(LeadStatus::Converted, $lead->status);
        $this->assertSame($company->id, $lead->company_id);
    }

    public function test_create_company_refuses_a_known_stir_and_validates_the_form(): void
    {
        Company::factory()->create(['tax_id' => '309111222']);
        $lead = $this->telegramLead();

        $component = Livewire::actingAs($this->staff('admin'))->test(Show::class, ['lead' => $lead]);
        $component->set('companyName', '')->set('taxId', '12')->call('createCompany')->assertHasErrors(['companyName', 'taxId']);
        $component->set('companyName', 'Yangi MChJ')->set('taxId', '309111222')->call('createCompany')->assertHasErrors('taxId');

        $this->assertSame(LeadStatus::New, $lead->refresh()->status);
    }

    public function test_link_to_an_existing_company_adds_the_contact_with_the_company_roles(): void
    {
        $company = Company::factory()->create(['legal_name' => 'Navoiy Savdo MChJ', 'is_client' => true, 'is_supplier' => true]);
        $lead = $this->telegramLead();

        Livewire::actingAs($this->staff('admin'))->test(Show::class, ['lead' => $lead])
            ->call('openCompanyForm', 'link')
            ->set('companySearch', 'navoiy')
            ->assertSee('Navoiy Savdo MChJ')
            ->set('linkCompanyId', $company->id)
            ->call('linkCompany')
            ->assertHasNoErrors();

        $contact = $lead->telegramAccount->refresh()->user;
        $this->assertTrue($contact->hasRole('customer'));
        $this->assertTrue($contact->hasRole('supplier'));
        $this->assertTrue(CompanyUser::where('company_id', $company->id)->where('user_id', $contact->id)->exists());
        $this->assertSame(LeadStatus::Converted, $lead->refresh()->status);
    }

    public function test_a_pending_registration_disables_create_and_link_and_offers_open_registration(): void
    {
        $lead = $this->telegramLead();
        $registration = CompanyRegistration::factory()->create(['telegram_account_id' => $lead->telegramAccount->id]);

        $component = Livewire::actingAs($this->staff('sales-manager'))->test(Show::class, ['lead' => $lead])
            ->assertSee(route('crm.registrations', ['registration' => $registration->id]), false)
            ->assertSee(__('leads.errors.registration_pending'));

        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*data-action="create-company"|<button[^>]*data-action="create-company"[^>]*disabled/', $component->html());

        $this->expectException(ValidationException::class);
        app(LeadWorkflow::class)->createCompany($lead, $this->staff('admin'), ['legal_name' => 'X MChJ']);
    }

    public function test_a_converted_lead_has_no_commands_and_links_its_company(): void
    {
        $company = Company::factory()->create();
        $lead = $this->telegramLead(['status' => LeadStatus::Converted, 'company_id' => $company->id]);

        Livewire::actingAs($this->staff('admin'))->test(Show::class, ['lead' => $lead])
            ->assertDontSee(['data-action="take-lead"', 'data-action="mark-lost"', 'data-action="create-company"'], false)
            ->assertSee(route('crm.clients.show', $company), false);

        $this->expectException(ValidationException::class);
        app(LeadWorkflow::class)->markLost($lead, $this->staff('admin'), 'late');
    }

    public function test_the_conversation_page_links_the_lead_and_shows_the_registration_status(): void
    {
        $lead = $this->telegramLead();
        CompanyRegistration::factory()->create(['telegram_account_id' => $lead->telegramAccount->id, 'company_types' => [CompanyType::Buyer->value]]);
        $conversation = $lead->telegramAccount->conversations()->sole();

        $this->actingAs($this->staff('sales-manager'))->get(route('crm.telegram.show', $conversation))
            ->assertOk()
            ->assertSee('data-lead-link', false)
            ->assertSee(route('crm.leads.show', $lead), false)
            ->assertSee(RegistrationStatus::Pending->label());
    }

    public function test_the_lead_page_renders_in_every_language(): void
    {
        $lead = $this->telegramLead();
        $admin = $this->staff('admin');

        foreach (config('crm.locales') as $locale) {
            $admin->forceFill(['locale' => $locale])->save();

            $this->actingAs($admin)->get(route('crm.leads.show', $lead))->assertOk()->assertSee(__('leads.actions.take', [], $locale));
        }
    }
}
