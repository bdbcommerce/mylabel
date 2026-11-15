<?php

namespace Tests\Feature\Telegram;

use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Livewire\Crm\Leads\Index;
use App\Models\Lead;
use App\Models\User;
use App\Services\Leads\LeadQuery;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA coverage added 2026-10-24 for the Leads list role gates the developer's LeadsListTest didn't reach: guests,
 * every non-leads staff role, Take on a lead that isn't the viewer's to take, and the badge for roles without leads.
 */
class LeadsListQaTest extends TestCase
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

    public function test_guests_are_sent_to_the_login(): void
    {
        $this->get(route('crm.leads'))->assertRedirect(route('crm.login'));
    }

    public function test_roles_without_leads_view_are_forbidden_and_get_no_leads_badge(): void
    {
        Lead::factory()->create(['manager_id' => null, 'status' => LeadStatus::New, 'source' => LeadSource::TelegramMainProfile]);

        foreach (['operator', 'finance', 'delivery', 'technical-service', 'purchase-manager'] as $role) {
            $user = $this->staff($role);
            $this->actingAs($user)->get(route('crm.leads'))->assertForbidden();
            $this->assertStringNotContainsString('data-nav-badge="leads"', $this->actingAs($user)->get(route('crm.dashboard'))->getContent(), $role);
        }
    }

    public function test_a_sales_manager_cannot_take_another_managers_lead_or_a_closed_one(): void
    {
        $me = $this->staff('sales-manager');
        $other = $this->staff('sales-manager');
        $othersLead = Lead::factory()->create(['manager_id' => $other->id, 'status' => LeadStatus::New]);
        $lost = Lead::factory()->create(['manager_id' => null, 'status' => LeadStatus::Lost]);
        $converted = Lead::factory()->create(['manager_id' => null, 'status' => LeadStatus::Converted]);

        $component = Livewire::actingAs($me)->test(Index::class);

        $component->call('take', $othersLead->id)->assertNotSet('error', null);
        $this->assertSame($other->id, $othersLead->refresh()->manager_id);

        foreach ([$lost, $converted] as $closed) {
            $component->call('take', $closed->id)->assertNotSet('error', null);
            $this->assertNull($closed->refresh()->manager_id);
        }
    }

    public function test_take_keeps_the_status_new(): void
    {
        $me = $this->staff('sales-manager');
        $lead = Lead::factory()->create(['manager_id' => null, 'status' => LeadStatus::New, 'source' => LeadSource::TelegramMainProfile]);

        Livewire::actingAs($me)->test(Index::class)->call('take', $lead->id)->assertSet('error', null);

        $lead->refresh();
        $this->assertSame($me->id, $lead->manager_id);
        $this->assertSame(LeadStatus::New, $lead->status);
    }

    public function test_the_admin_badge_counts_every_new_unassigned_telegram_lead(): void
    {
        $admin = $this->staff('admin');
        Lead::factory()->count(2)->create(['manager_id' => null, 'status' => LeadStatus::New, 'source' => LeadSource::Telegram]);
        Lead::factory()->create(['manager_id' => $this->staff('sales-manager')->id, 'status' => LeadStatus::New, 'source' => LeadSource::Telegram]);

        $this->assertSame(2, app(LeadQuery::class)->badgeCount($admin));
    }
}
