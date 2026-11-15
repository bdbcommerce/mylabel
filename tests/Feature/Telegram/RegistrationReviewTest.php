<?php

namespace Tests\Feature\Telegram;

use App\Enums\ContactStatus;
use App\Enums\LeadStatus;
use App\Enums\RegistrationStatus;
use App\Jobs\NotifyRegistrationReviewed;
use App\Livewire\Crm\Registrations\Index;
use App\Models\Company;
use App\Models\CompanyRegistration;
use App\Models\CompanyUser;
use App\Models\Lead;
use App\Models\TelegramAccount;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        Queue::fake();
    }

    private function staff(string $role): User
    {
        return tap(User::factory()->create())->assignRole($role);
    }

    private function pendingRegistration(): CompanyRegistration
    {
        $registration = CompanyRegistration::factory()->create();
        CompanyUser::create(['company_id' => $registration->company_id, 'user_id' => $registration->user_id, 'status' => ContactStatus::Pending]);

        return $registration;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reviewerRoles(): array
    {
        return ['admin' => ['admin'], 'sales-manager' => ['sales-manager']];
    }

    #[DataProvider('reviewerRoles')]
    public function test_approving_makes_the_approver_the_manager_and_queues_the_notice(string $role): void
    {
        $reviewer = $this->staff($role);
        $registration = $this->pendingRegistration();

        Livewire::actingAs($reviewer)->test(Index::class)->call('approve', $registration->id)->assertReturned(null);

        $company = $registration->company->refresh();
        $this->assertSame(RegistrationStatus::Approved, $company->registration_status);
        $this->assertSame($reviewer->id, $company->manager_id);
        $this->assertSame(RegistrationStatus::Approved, $registration->refresh()->status);
        $this->assertSame($reviewer->id, $registration->reviewed_by);
        $this->assertSame(ContactStatus::Active, CompanyUser::where('company_id', $company->id)->where('user_id', $registration->user_id)->sole()->status);
        $this->assertTrue($registration->user->hasRole('customer'));
        $this->assertFalse($registration->user->can('crm.access'));

        Queue::assertPushed(NotifyRegistrationReviewed::class, fn (NotifyRegistrationReviewed $job): bool => $job->registrationId === $registration->id);
    }

    public function test_the_approver_may_pick_another_manager(): void
    {
        $other = $this->staff('sales-manager');
        $registration = $this->pendingRegistration();

        Livewire::actingAs($this->staff('admin'))->test(Index::class)
            ->call('approve', $registration->id, $other->id)
            ->assertReturned(null);

        $this->assertSame($other->id, $registration->company->refresh()->manager_id);
    }

    public function test_a_non_manager_cannot_be_picked_as_manager(): void
    {
        $operator = $this->staff('operator');
        $registration = $this->pendingRegistration();

        Livewire::actingAs($this->staff('admin'))->test(Index::class)
            ->call('approve', $registration->id, $operator->id)
            ->assertReturned(__('crm.registrations.errors.manager'));

        $this->assertSame(RegistrationStatus::Pending, $registration->refresh()->status);
    }

    public function test_approving_converts_the_persons_telegram_lead(): void
    {
        $registration = $this->pendingRegistration();
        $lead = Lead::factory()->create(['status' => LeadStatus::New]);
        $account = TelegramAccount::factory()->create(['user_id' => $registration->user_id, 'lead_id' => $lead->id]);
        $registration->update(['telegram_account_id' => $account->id]);

        Livewire::actingAs($this->staff('sales-manager'))->test(Index::class)->call('approve', $registration->id);

        $lead->refresh();
        $this->assertSame(LeadStatus::Converted, $lead->status);
        $this->assertSame($registration->company_id, $lead->company_id);
        $this->assertSame($registration->company->legal_name, $lead->statusHistory()->where('to_status', 'converted')->sole()->comment);
    }

    public function test_rejecting_marks_the_new_company_rejected_and_removes_the_pending_contact(): void
    {
        $registration = $this->pendingRegistration();

        Livewire::actingAs($this->staff('sales-manager'))->test(Index::class)
            ->call('reject', $registration->id, 'other', 'STIR does not match the company name.')
            ->assertReturned(null);

        $registration->refresh();
        $this->assertSame(RegistrationStatus::Rejected, $registration->status);
        $this->assertSame('STIR does not match the company name.', $registration->rejection_reason);
        $this->assertSame(RegistrationStatus::Rejected, $registration->company->registration_status);
        $this->assertFalse(CompanyUser::where('company_id', $registration->company_id)->where('user_id', $registration->user_id)->exists());
        Queue::assertPushed(NotifyRegistrationReviewed::class);
    }

    public function test_rejecting_a_join_leaves_the_existing_company_as_it_was(): void
    {
        $company = Company::factory()->create();
        $registration = CompanyRegistration::factory()->create(['company_id' => $company->id, 'joined_existing_company' => true]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $registration->user_id, 'status' => ContactStatus::Pending]);

        Livewire::actingAs($this->staff('admin'))->test(Index::class)->call('reject', $registration->id, 'duplicate', 'Siz allaqachon roʻyxatdan oʻtgansiz.');

        $this->assertSame(RegistrationStatus::Approved, $company->refresh()->registration_status);
    }

    public function test_an_already_reviewed_registration_cannot_be_reviewed_again(): void
    {
        $registration = CompanyRegistration::factory()->rejected()->create();

        Livewire::actingAs($this->staff('admin'))->test(Index::class)
            ->call('approve', $registration->id)
            ->assertReturned(__('crm.registrations.errors.already_reviewed'));

        Queue::assertNothingPushed();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesWithoutRegistrations(): array
    {
        return ['finance' => ['finance'], 'purchase-manager' => ['purchase-manager']];
    }

    public function test_an_operator_sees_the_queue_but_cannot_review(): void
    {
        $operator = $this->staff('operator');
        $registration = $this->pendingRegistration();

        $this->actingAs($operator)->get(route('crm.registrations'))->assertOk();
        Livewire::actingAs($operator)->test(Index::class)
            ->call('approve', $registration->id)->assertForbidden();
        Livewire::actingAs($operator)->test(Index::class)
            ->call('reject', $registration->id, 'verify', 'x')->assertForbidden();

        $this->assertSame(RegistrationStatus::Pending, $registration->refresh()->status);
    }

    #[DataProvider('rolesWithoutRegistrations')]
    public function test_other_roles_cannot_open_or_review_registrations(string $role): void
    {
        $user = $this->staff($role);
        $registration = $this->pendingRegistration();

        $this->actingAs($user)->get(route('crm.registrations'))->assertForbidden();
        Livewire::actingAs($user)->test(Index::class)->assertForbidden();

        $this->assertSame(RegistrationStatus::Pending, $registration->refresh()->status);
    }

    public function test_approve_and_reject_open_the_confirm_dialog_instead_of_acting_inline(): void
    {
        $registration = $this->pendingRegistration();

        $this->actingAs($this->staff('admin'))->get(route('crm.registrations', ['registration' => $registration->id]))
            ->assertOk()
            ->assertSee(['data-quick-view', 'data-action="approve-registration"', 'data-action="reject-registration"', '$store.confirm.ask('], false)
            ->assertSee(__('crm.registrations.approve_open'))
            ->assertDontSee('wire:click="approve(', false)
            ->assertDontSee('wire:click="reject(', false);
    }

    public function test_a_too_long_rejection_message_is_refused_in_the_dialog(): void
    {
        $registration = $this->pendingRegistration();

        Livewire::actingAs($this->staff('admin'))->test(Index::class)
            ->call('reject', $registration->id, 'other', str_repeat('x', 1001))
            ->assertReturned(fn (?string $error): bool => filled($error));

        $this->assertSame(RegistrationStatus::Pending, $registration->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_the_queue_lists_pending_registrations_by_default(): void
    {
        $pending = $this->pendingRegistration();
        $rejected = CompanyRegistration::factory()->rejected()->create(['full_name' => 'Rejected Person']);

        $this->actingAs($this->staff('sales-manager'))->get(route('crm.registrations'))
            ->assertOk()
            ->assertSee($pending->full_name)
            ->assertDontSee($rejected->full_name);
    }
}
