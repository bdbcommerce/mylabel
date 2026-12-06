<?php

namespace Tests\Feature\Crm;

use App\Enums\IntegrationDirection;
use App\Enums\IntegrationLogStatus;
use App\Enums\IntegrationSystem;
use App\Enums\OneCSyncType;
use App\Enums\SyncTrigger;
use App\Jobs\RunOneCSync;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Models\IntegrationLog;
use App\Models\Offer;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OneCSyncPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create()->assignRole('admin');
        config(['one_c.base_url' => null, 'one_c.token' => null]);
    }

    private function configureStock(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.endpoints.stock.method' => 'GET',
            'one_c.endpoints.stock.path' => '/stock',
        ]);
    }

    public function test_without_a_connection_the_page_shows_not_configured_and_no_sync_button(): void
    {
        $page = $this->actingAs($this->admin)->get(route('crm.sync-1c'))
            ->assertOk()
            ->assertSee('data-sync-not-configured', false)
            ->assertSee(__('crm.sync.not_configured_title'))
            ->assertDontSee('data-sync-now=', false)
            ->getContent();

        foreach (OneCSyncType::cases() as $type) {
            $this->assertStringContainsString("data-sync-line=\"{$type->value}\"", $page);
            $this->assertStringContainsString("data-sync-now-disabled=\"{$type->value}\"", $page);
        }
    }

    public function test_only_configured_lines_get_an_active_sync_now_button(): void
    {
        $this->configureStock();

        $this->actingAs($this->admin)->get(route('crm.sync-1c'))
            ->assertOk()
            ->assertDontSee('data-sync-not-configured', false)
            ->assertSee(__('crm.sync.connected', ['host' => '1c.test']))
            ->assertSee('data-sync-now="stock"', false)
            ->assertSee('data-sync-now-disabled="prices"', false)
            ->assertDontSee('data-sync-now="prices"', false);
    }

    public function test_sync_now_queues_the_job_for_that_type(): void
    {
        Queue::fake();
        $this->configureStock();

        Livewire::actingAs($this->admin)->test(OneCSync::class)
            ->call('syncNow', 'stock')
            ->assertReturned(null)
            ->assertSee(__('crm.sync.queued', ['type' => OneCSyncType::Stock->label()]));

        Queue::assertPushed(RunOneCSync::class, fn (RunOneCSync $job): bool => $job->type === OneCSyncType::Stock
            && $job->trigger === SyncTrigger::Manual
            && $job->userId === $this->admin->id);
    }

    public function test_sync_now_on_a_line_that_is_not_configured_is_refused(): void
    {
        Queue::fake();
        $this->configureStock();

        Livewire::actingAs($this->admin)->test(OneCSync::class)
            ->call('syncNow', 'prices')
            ->assertReturned(__('crm.sync.not_configured_line'));

        Livewire::actingAs($this->admin)->test(OneCSync::class)
            ->call('syncNow', 'no-such-type')
            ->assertReturned(__('crm.sync.not_configured_line'));

        Queue::assertNothingPushed();
    }

    public function test_viewers_without_admin_see_the_page_but_cannot_sync(): void
    {
        Queue::fake();
        $this->configureStock();
        $viewer = User::factory()->create()->assignRole('operator');
        $viewer->givePermissionTo('integrations.view');

        $this->actingAs($viewer)->get(route('crm.sync-1c'))
            ->assertOk()
            ->assertDontSee('data-sync-now="stock"', false);

        Livewire::actingAs($viewer)->test(OneCSync::class)
            ->call('syncNow', 'stock')
            ->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_staff_without_integrations_view_get_403(): void
    {
        foreach (['operator', 'sales-manager', 'finance', 'purchase-manager'] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))
                ->get(route('crm.sync-1c'))
                ->assertForbidden();
        }
    }

    public function test_each_line_shows_its_latest_run_result_and_counts(): void
    {
        IntegrationLog::factory()->create([
            'system' => IntegrationSystem::OneC, 'direction' => IntegrationDirection::Inbound, 'operation' => 'sync.stock',
            'status' => IntegrationLogStatus::Success, 'started_at' => now()->subHour(), 'records_created' => 7, 'records_updated' => 3,
        ]);
        IntegrationLog::factory()->create([
            'system' => IntegrationSystem::OneC, 'direction' => IntegrationDirection::Inbound, 'operation' => 'sync.stock',
            'status' => IntegrationLogStatus::Failed, 'started_at' => now(), 'error' => '1C is unreachable: timeout',
        ]);
        IntegrationLog::factory()->create([
            'system' => IntegrationSystem::OneC, 'direction' => IntegrationDirection::Inbound, 'operation' => 'sync.prices',
            'status' => IntegrationLogStatus::Success, 'started_at' => now(), 'records_created' => 4, 'records_updated' => 12, 'records_failed' => 0,
        ]);

        $this->actingAs($this->admin)->get(route('crm.sync-1c'))
            ->assertOk()
            ->assertSee('1C is unreachable: timeout')
            ->assertSee(__('crm.sync.counts', ['created' => 4, 'updated' => 12, 'failed' => 0]))
            // S16 Part B: older runs are listed in the line's history (collapsed), so their counts are on the page too.
            ->assertSee('data-health-history', false)
            ->assertSee(__('crm.sync.never_run'));
    }

    public function test_the_offers_line_counts_states_flags_problems_and_sync_now_retries_all_waiting(): void
    {
        Queue::fake();
        $offers = Offer::withoutEvents(fn () => Offer::factory()->count(4)->create());
        Offer::whereKey($offers[0]->id)->toBase()->update(['sync_state' => 'pending', 'sync_next_attempt_at' => now()->addHour()]);
        Offer::whereKey($offers[1]->id)->toBase()->update(['sync_state' => 'synced']);
        Offer::whereKey($offers[2]->id)->toBase()->update(['sync_state' => 'synced']);
        Offer::whereKey($offers[3]->id)->toBase()->update(['sync_state' => 'failed', 'sync_next_attempt_at' => now()->addHour()]);

        $this->actingAs($this->admin)->get(route('crm.sync-1c'))
            ->assertOk()
            ->assertSee('data-sync-line="offers"', false)
            ->assertSee(__('crm.sync.document_state.pending').': 1')
            ->assertSee(__('crm.sync.document_state.synced').': 2')
            ->assertSee(__('crm.sync.offer_problem', ['count' => 1]));

        config([
            'one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret',
            'one_c.endpoints.offers.method' => 'POST', 'one_c.endpoints.offers.path' => '/offers',
        ]);

        Livewire::actingAs($this->admin)->test(OneCSync::class)->call('syncNow', 'offers')->assertReturned(null);

        $this->assertSame(2, Offer::where('sync_next_attempt_at', '<=', now())->count());
        Queue::assertPushed(RunOneCSync::class, fn (RunOneCSync $job): bool => $job->type === OneCSyncType::Offers);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function locales(): array
    {
        return ['uz' => ['uz'], 'ru' => ['ru'], 'en' => ['en']];
    }

    #[DataProvider('locales')]
    public function test_the_page_renders_in_each_language(string $locale): void
    {
        $this->admin->forceFill(['locale' => $locale])->save();
        $strings = require lang_path("{$locale}/crm.php");

        $this->actingAs($this->admin)->get(route('crm.sync-1c'))
            ->assertOk()
            ->assertSee($strings['nav']['sync-1c'])
            ->assertSee($strings['sync']['not_configured_title'])
            ->assertSee($strings['sync']['types']['company_create']['label'])
            ->assertSee($strings['sync']['direction']['outbound']);
    }
}
