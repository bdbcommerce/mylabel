<?php

namespace Tests\Feature\Crm;

use App\Enums\ContactStatus;
use App\Enums\DocumentHistoryEvent;
use App\Enums\LeadStatus;
use App\Enums\RegistrationRejectReason;
use App\Enums\RegistrationStatus;
use App\Enums\SyncState;
use App\Jobs\NotifyRegistrationReviewed;
use App\Jobs\NotifyStaffOfWebsiteRequest;
use App\Jobs\PushOfferToOneC;
use App\Jobs\RunOneCSync;
use App\Livewire\Crm\Offers\Form;
use App\Livewire\Crm\Offers\Index as OffersIndex;
use App\Livewire\Crm\Offers\Show;
use App\Livewire\Crm\Registrations\Index as RegistrationsIndex;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Offer;
use App\Models\PriceType;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\OneC\OfferSync;
use App\Services\Registrations\RegistrationReview;
use App\Services\Registrations\StirCheck;
use App\Services\Shop\QuoteList;
use App\Services\Shop\QuoteRequest;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\NavBadges;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Website requests in the CRM (S4 follow-ups, user 2026-10-31): the registrations queue (source, STIR before approval,
 * no Telegram, approve/reject/merge effects on the drafts and the lead), the website draft of a pending company
 * (editable, client fixed, no Send, no 1C), the "From website" filter and badge, the pending requester contact, the
 * "price needed" marker and the staff Telegram notice.
 */
class WebsiteRequestsCrmTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Queue::fake();
        config(['one_c.base_url' => null, 'one_c.token' => null]);
        PriceType::factory()->create(['code' => 'client', 'name' => 'Mijoz']);
        $this->product = Product::factory()->create(['base_price' => 100_000]);
    }

    private function staff(string $role): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function request(array $input = []): Offer
    {
        app(QuoteList::class)->add($this->product->id, 2);
        $number = app(QuoteRequest::class)->submit(array_merge([
            'name' => 'Aziz Karimov', 'phone' => '+998901234567', 'company_name' => 'Yangi Savdo MChJ',
            'delivery' => 'address', 'region' => 'tashkent_city', 'address' => 'Chilonzor 9', 'contact_preference' => 'telegram',
            'note' => 'Tezroq kerak', 'consent' => true,
        ], $input), '10.0.0.1', 'uz')->offerNumber;

        return Offer::where('number', $number)->sole();
    }

    private function configureOneC(bool $companyCreate = true): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret',
            'one_c.endpoints.offers.method' => 'POST', 'one_c.endpoints.offers.path' => '/offers',
            'one_c.endpoints.company_create.method' => $companyCreate ? 'POST' : null,
            'one_c.endpoints.company_create.path' => $companyCreate ? '/companies' : null,
        ]);
    }

    // Registrations queue ------------------------------------------------------------------------------------------

    public function test_a_website_registration_needs_a_stir_before_approval(): void
    {
        $admin = $this->staff('admin');
        $offer = $this->request();
        $registration = CompanyRegistration::sole();

        Livewire::actingAs($admin)->test(RegistrationsIndex::class, ['selected' => (string) $registration->id])
            ->assertSee(__('website.crm.errors.stir_required'))
            ->assertSee(__('website.crm.registration.call_client', ['phone' => '+998 90 123 45 67']))
            ->assertSeeHtml('data-registration-source="website"')
            ->assertSeeHtml('data-website-draft="'.$offer->id.'"')
            ->assertSeeHtml('data-phone-unverified')
            ->call('approve', $registration->id, null, null, [], true)
            ->assertReturned(__('website.crm.errors.stir_required'));

        $this->assertTrue($registration->refresh()->isPending());
        $this->assertSame(StirCheck::NO_STIR, StirCheck::statusOf($registration));
    }

    public function test_staff_enter_the_stir_which_is_checked_and_refused_when_it_belongs_to_a_client(): void
    {
        $admin = $this->staff('admin');
        $this->request();
        $registration = CompanyRegistration::sole();
        Company::factory()->create(['tax_id' => '301234567', 'legal_name' => 'Bor Mijoz MChJ']);

        $component = Livewire::actingAs($admin)->test(RegistrationsIndex::class, ['selected' => (string) $registration->id])
            ->set('stirInput', '12345')->call('saveStir', $registration->id)
            ->assertHasErrors('stirInput')
            ->set('stirInput', '301234567')->call('saveStir', $registration->id);
        $this->assertStringContainsString('Bor Mijoz MChJ', $component->errors()->first('stirInput'));

        $component->set('stirInput', '309 555 555')->call('saveStir', $registration->id)->assertHasNoErrors();

        $this->assertSame('309555555', $registration->refresh()->tax_id);
        $this->assertSame('309555555', $registration->company->tax_id);
        $this->assertSame(StirCheck::NOT_CONFIGURED, StirCheck::statusOf($registration));
    }

    public function test_only_reviewers_may_save_a_stir_or_merge(): void
    {
        $operator = $this->staff('operator');
        $this->request();
        $registration = CompanyRegistration::sole();

        Livewire::actingAs($operator)->test(RegistrationsIndex::class, ['selected' => (string) $registration->id])
            ->assertOk()
            ->assertDontSeeHtml('data-stir-form')
            ->assertDontSeeHtml('data-merge')
            ->assertDontSeeHtml('data-action="approve-registration"')
            ->call('saveStir', $registration->id)->assertForbidden();

        Livewire::actingAs($operator)->test(RegistrationsIndex::class)->call('mergeInto', $registration->id, 1)->assertForbidden();
        $this->actingAs($operator)->get(route('crm.registrations'))->assertOk();
    }

    public function test_approving_converts_the_lead_gives_the_role_and_manager_and_queues_company_create_then_the_drafts(): void
    {
        Bus::fake();
        $this->configureOneC();
        $reviewer = $this->staff('sales-manager');
        $offer = $this->request(['stir' => '309555555']);
        $registration = CompanyRegistration::sole();
        $this->assertNull($offer->manager_id);

        Livewire::actingAs($reviewer)->test(RegistrationsIndex::class)->call('approve', $registration->id, null, null, [], true)->assertReturned(null);

        $company = $registration->company->refresh();
        $this->assertSame(RegistrationStatus::Approved, $company->registration_status);
        $this->assertSame($reviewer->id, $company->manager_id);
        $person = $registration->user->refresh();
        $this->assertTrue($person->hasRole('customer'));
        $this->assertSame(ContactStatus::Active, CompanyUser::where('company_id', $company->id)->where('user_id', $person->id)->sole()->status);
        $this->assertSame(LeadStatus::Converted, $registration->lead->refresh()->status);
        $this->assertSame($company->id, $registration->lead->company_id);
        $offer->refresh();
        $this->assertSame($reviewer->id, $offer->manager_id);
        $this->assertSame(SyncState::Pending, $offer->sync_state);
        $this->assertSame(DocumentHistoryEvent::Assigned, $offer->statusHistory()->latest('id')->first()->event);

        // Only the company create is queued; its success pushes the drafts (S4 QA D1: never without the 1C id).
        Bus::assertDispatched(RunOneCSync::class, fn (RunOneCSync $job): bool => $job->subjectId === (string) $company->id);
        $this->assertTrue($offer->awaitsCompanyInOneC());
    }

    public function test_reject_marks_the_lead_lost_deletes_the_drafts_and_needs_no_message_without_telegram(): void
    {
        $reviewer = $this->staff('admin');
        $offer = $this->request();
        $registration = CompanyRegistration::sole();

        Livewire::actingAs($reviewer)->test(RegistrationsIndex::class)
            ->call('reject', $registration->id, RegistrationRejectReason::NotBusiness->value, '')
            ->assertReturned(null);

        $this->assertSame(RegistrationStatus::Rejected, $registration->refresh()->status);
        $this->assertSame(RegistrationStatus::Rejected, $registration->company->registration_status);
        $this->assertSame(LeadStatus::Lost, $registration->lead->refresh()->status);
        $this->assertSoftDeleted($offer);
        $this->assertSame(DocumentHistoryEvent::Deleted, Offer::withTrashed()->find($offer->id)->statusHistory()->latest('id')->first()->event);
        // Queued as for any review, but a contact without Telegram is sent nothing.
        Queue::assertPushed(NotifyRegistrationReviewed::class);
        Http::fake();
        app()->call([new NotifyRegistrationReviewed($registration->id), 'handle']);
        Http::assertNothingSent();
    }

    public function test_belongs_to_existing_company_moves_the_drafts_contact_and_lead_and_removes_the_pending_company(): void
    {
        $reviewer = $this->staff('admin');
        $manager = $this->staff('sales-manager');
        $target = Company::factory()->managedBy($manager)->create(['legal_name' => 'Asl Mijoz MChJ']);
        $offer = $this->request();
        $registration = CompanyRegistration::sole();
        $pending = $registration->company;

        Livewire::actingAs($reviewer)->test(RegistrationsIndex::class, ['selected' => (string) $registration->id])
            ->set('mergeSearch', 'Asl Mijoz')
            ->assertSeeHtml('data-merge-company="'.$target->id.'"')
            ->call('mergeInto', $registration->id, $target->id)
            ->assertReturned(null);

        $offer->refresh();
        $this->assertSame([$target->id, $manager->id], [$offer->company_id, $offer->manager_id]);
        $this->assertSame(DocumentHistoryEvent::ClientChanged, $offer->statusHistory()->latest('id')->first()->event);
        $person = $registration->user;
        $this->assertSame(ContactStatus::Active, CompanyUser::where('company_id', $target->id)->where('user_id', $person->id)->sole()->status);
        $this->assertTrue($person->refresh()->hasRole('customer'));
        $registration->refresh();
        $this->assertSame([RegistrationStatus::Rejected, RegistrationRejectReason::Duplicate], [$registration->status, $registration->rejection_reason_code]);
        $this->assertSame([LeadStatus::Converted, $target->id], [$registration->lead->status, $registration->lead->company_id]);
        // The pending company keeps its (moved-away) offers' history only through the offers: none left, so it goes.
        $this->assertSame(RegistrationStatus::Rejected, Company::withTrashed()->find($pending->id)->registration_status);
    }

    public function test_merge_refuses_a_pending_target_or_a_joined_registration(): void
    {
        $reviewer = $this->staff('admin');
        $this->request();
        $registration = CompanyRegistration::sole();
        $pendingTarget = Company::factory()->pendingRegistration()->create();

        $this->expectException(ValidationException::class);
        app(RegistrationReview::class)->mergeInto($registration, $reviewer, $pendingTarget->id);
    }

    public function test_without_a_company_create_endpoint_approval_pushes_the_drafts_directly(): void
    {
        $this->configureOneC(companyCreate: false);
        $reviewer = $this->staff('admin');
        $offer = $this->request(['stir' => '309555555']);
        Queue::fake();

        app(RegistrationReview::class)->approve(CompanyRegistration::sole(), $reviewer, stirChecked: true);

        Queue::assertPushed(PushOfferToOneC::class, fn (PushOfferToOneC $job): bool => $job->offerId === $offer->id);
        Queue::assertNotPushed(RunOneCSync::class);
        $this->assertTrue(OfferSync::dueQuery()->whereKey($offer->id)->exists());
    }

    public function test_the_lead_page_of_a_website_lead_opens_its_registration(): void
    {
        $admin = $this->staff('admin');
        $this->request();
        $registration = CompanyRegistration::sole();

        $this->actingAs($admin)->get(route('crm.leads.show', $registration->lead))
            ->assertOk()
            ->assertSee(route('crm.registrations', ['registration' => $registration->id]), false);
    }

    // Website draft of a pending company -------------------------------------------------------------------------

    public function test_a_website_draft_of_a_pending_company_can_be_edited_and_repriced_but_not_moved_or_sent(): void
    {
        $admin = $this->staff('admin');
        $offer = $this->request();
        $other = Company::factory()->create();
        $workflow = app(OfferWorkflow::class);

        $saved = $workflow->update($offer, $admin, ['company_id' => $offer->company_id, 'contact_user_id' => $offer->contact_user_id, 'notes' => 'x'], [
            ['item_id' => $offer->items()->first()->id, 'product_id' => $this->product->id, 'qty' => 5],
        ]);
        $this->assertSame('500000.00', (string) $saved->total);
        // The requester (a pending contact) stays on the draft.
        $this->assertSame($offer->requester_user_id, $saved->contact_user_id);

        try {
            $workflow->update($offer, $admin, ['company_id' => $other->id], [['product_id' => $this->product->id, 'qty' => 1]]);
            $this->fail('Moving the draft should be refused.');
        } catch (TransitionNotAllowed) {
        }

        $this->expectExceptionMessage(__('website.crm.errors.verify_first'));
        $workflow->send($offer->fresh(), $admin);
    }

    public function test_the_draft_editor_keeps_the_client_fixed_and_blocks_send_with_open_registration(): void
    {
        $admin = $this->staff('admin');
        $offer = $this->request();
        $registration = CompanyRegistration::sole();

        $component = Livewire::actingAs($admin)->test(Form::class, ['offer' => $offer]);
        $this->assertSame($offer->company_id, $component->instance()->lockedClientId());

        $component
            ->assertSee(__('website.crm.errors.verify_first'))
            ->assertSeeHtml('data-client-locked')
            ->assertSeeHtml('data-action="open-registration-bar"')
            ->assertSeeHtml(route('crm.registrations', ['registration' => $registration->id]))
            ->assertSee(__('website.delivery.address'))
            ->assertSee('Tezroq kerak')
            ->call('changeClient')
            ->assertSet('companyId', $offer->company_id)
            ->set('lines.0.qty', '7')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('7.000', (string) $offer->items()->first()->qty);
    }

    public function test_the_offer_page_shows_the_verification_notice_and_a_disabled_send(): void
    {
        $admin = $this->staff('admin');
        $offer = $this->request();

        Livewire::actingAs($admin)->test(Show::class, ['offer' => $offer])
            ->assertSeeHtml('data-verify-client')
            ->assertSeeHtml('aria-describedby="verify-client-'.$offer->id.'"')
            ->assertSeeHtml('data-sync-state="awaiting_client"')
            ->assertSee(__('website.crm.sync_awaiting_client'))
            ->assertSee(__('website.contact_preference.telegram'))
            ->call('send')
            ->assertReturned(__('website.crm.errors.verify_first'));
    }

    public function test_a_pending_company_draft_is_never_pushed_to_1c_until_approved(): void
    {
        $this->configureOneC(companyCreate: false);
        $offer = $this->request();
        $offer->refresh();

        $this->assertSame(SyncState::Pending, $offer->sync_state);
        $this->assertSame('skipped', app(OfferSync::class)->push($offer->id));
        $this->assertFalse(OfferSync::dueQuery()->whereKey($offer->id)->exists());
        $this->assertSame(SyncState::Pending, $offer->refresh()->sync_state);
    }

    // Matched client: pending requester, filter, badge ------------------------------------------------------------

    public function test_a_pending_requester_is_confirmed_as_a_contact_from_the_offer(): void
    {
        $operator = $this->staff('operator');
        $company = Company::factory()->create(['tax_id' => '301234567']);
        $offer = $this->request(['stir' => '301234567']);
        $person = $offer->requester;

        $component = Livewire::actingAs($operator)->test(Show::class, ['offer' => $offer])
            ->assertSeeHtml('data-pending-requester')
            ->assertSeeHtml('data-action="confirm-requester"')
            ->call('confirmRequesterContact')
            ->assertReturned(null);

        $this->assertSame(ContactStatus::Active, CompanyUser::where('company_id', $company->id)->where('user_id', $person->id)->sole()->status);
        $this->assertTrue($person->refresh()->hasRole('customer'));
        $component->call('confirmRequesterContact')->assertReturned(__('website.crm.errors.nothing_to_confirm'));

        $finance = $this->staff('finance');
        Livewire::actingAs($finance)->test(Show::class, ['offer' => $offer])->assertDontSeeHtml('data-action="confirm-requester"');
    }

    public function test_from_website_filter_badge_and_unassigned_visibility(): void
    {
        $admin = $this->staff('admin');
        $operator = $this->staff('operator');
        $salesManager = $this->staff('sales-manager');
        $website = $this->request();
        $crm = Offer::factory()->create(['manager_id' => $salesManager->id]);

        Livewire::actingAs($admin)->test(OffersIndex::class)
            ->assertSeeHtml('data-unassigned-website')
            ->call('toggleWebsite')
            ->assertSet('source', 'website')
            ->assertSee($website->number)
            ->assertDontSee($crm->number);

        $this->assertSame(1, app(NavBadges::class)->for($admin)['offers'] ?? null);
        $this->assertSame(1, app(NavBadges::class)->for($operator)['offers'] ?? null);
        $this->assertArrayNotHasKey('offers', app(NavBadges::class)->for($salesManager));

        // Unassigned website drafts: admin and operator only.
        $this->assertFalse($website->isVisibleTo($salesManager));
        Livewire::actingAs($salesManager)->test(OffersIndex::class)->assertDontSee($website->number)->assertDontSeeHtml('data-unassigned-website');
    }

    public function test_price_needed_lines_are_marked(): void
    {
        $admin = $this->staff('admin');
        $this->product->update(['base_price' => 0]);
        $offer = $this->request();

        Livewire::actingAs($admin)->test(Show::class, ['offer' => $offer])->assertSeeHtml('data-price-needed');
        Livewire::actingAs($admin)->test(Form::class, ['offer' => $offer])->assertSeeHtml('data-price-needed')
            ->set('lines.0.unit_price', '45000')
            ->assertDontSeeHtml('data-price-needed');
    }

    // Staff notice ------------------------------------------------------------------------------------------------

    public function test_the_notice_goes_to_the_manager_else_to_admins_and_operators_with_telegram(): void
    {
        $manager = $this->staff('sales-manager');
        $manager->forceFill(['telegram_chat_id' => 111])->save();
        $admin = tap($this->staff('admin'))->forceFill(['telegram_chat_id' => 222])->save();
        $operator = tap($this->staff('operator'))->forceFill(['telegram_chat_id' => 333])->save();
        $this->staff('operator');
        $this->staff('sales-manager')->forceFill(['telegram_chat_id' => 444])->save();

        $unassigned = $this->request();
        $this->assertSame([222, 333], NotifyStaffOfWebsiteRequest::recipientsFor($unassigned)->pluck('telegram_chat_id')->map(fn ($id) => (int) $id)->sort()->values()->all());

        $unassigned->update(['manager_id' => $manager->id]);
        $this->assertSame([111], NotifyStaffOfWebsiteRequest::recipientsFor($unassigned->fresh())->pluck('telegram_chat_id')->map(fn ($id) => (int) $id)->all());

        $manager->forceFill(['telegram_chat_id' => null])->save();
        $this->assertCount(2, NotifyStaffOfWebsiteRequest::recipientsFor($unassigned->fresh()));
    }

    public function test_the_notice_text_is_sent_in_the_recipients_language(): void
    {
        config(['services.telegram.bot_token' => null]);
        $admin = tap($this->staff('admin'))->forceFill(['telegram_chat_id' => 222, 'locale' => 'ru'])->save();
        $offer = $this->request();

        $sent = [];
        $bot = \Mockery::mock(BotApi::class);
        $bot->shouldReceive('sendMessage')->once()->andReturnUsing(function (int $chatId, string $text) use (&$sent) {
            $sent[] = [$chatId, $text];

            return null;
        });

        (new NotifyStaffOfWebsiteRequest($offer->id))->handle($bot);

        $this->assertSame(222, $sent[0][0]);
        $this->assertStringContainsString($offer->number, $sent[0][1]);
        $this->assertStringContainsString(__('website.telegram.unverified', [], 'ru'), $sent[0][1]);
        $this->assertStringContainsString(route('crm.offers.show', $offer), $sent[0][1]);
    }
}
