<?php

namespace Tests\Feature\Orders;

use App\Enums\ContractType;
use App\Enums\IntegrationLogStatus;
use App\Enums\OneCSyncType;
use App\Enums\SyncState;
use App\Jobs\PushSalesContractToOneC;
use App\Livewire\Crm\Clients\Show as ClientCard;
use App\Livewire\Crm\Integrations\OneCSync;
use App\Livewire\Crm\Settings\Contracts;
use App\Models\IntegrationLog;
use App\Models\SalesContract;
use App\Services\Documents\ContractNumberFormat;
use App\Services\Documents\SalesContracts;
use App\Services\OneC\ContractSync;
use App\Services\OneC\OneCException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Settings → Contracts (format + yearly counters), the client card's contract type, and Contracts → 1C.
 */
class ContractSettingsAndSyncTest extends TestCase
{
    use OrderFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        config(['one_c.base_url' => null, 'one_c.token' => null, 'one_c.retries' => 0, 'one_c.retry_sleep_ms' => 0]);
    }

    private function configureContracts(): void
    {
        config([
            'one_c.base_url' => 'https://1c.test/hs/crm',
            'one_c.token' => 'secret',
            'one_c.idempotency_header' => 'Idempotency-Key',
            'one_c.endpoints.sales_contracts.method' => 'POST',
            'one_c.endpoints.sales_contracts.path' => '/contracts',
            'one_c.endpoints.sales_contracts.response_id_path' => 'guid',
        ]);
    }

    public function test_format_validation_and_warning(): void
    {
        $this->assertSame([], ContractNumberFormat::errors('{n}/{yyyy}'));
        $this->assertSame([], ContractNumberFormat::errors('SH-{yyyy}-{nnnn}'));
        $this->assertSame('SH-2026-0042', ContractNumberFormat::format('SH-{yyyy}-{nnnn}', 42, 2026));
        $this->assertSame('42/26', ContractNumberFormat::format('{n}/{yy}', 42, 2026));

        $this->assertSame([__('orders.settings.format_errors.no_number')], ContractNumberFormat::errors('SH-{yyyy}'));
        $this->assertSame([__('orders.settings.format_errors.two_numbers')], ContractNumberFormat::errors('{n}-{nnnn}'));
        $this->assertSame([__('orders.settings.format_errors.bad_character')], ContractNumberFormat::errors('{n}#{yyyy}'));
        $this->assertSame([__('orders.settings.format_errors.too_long', ['max' => 32])], ContractNumberFormat::errors('ShartnomaRaqami-{n}-{yyyy}-Toshkent'));
        $this->assertNotNull(ContractNumberFormat::warning('№{n}'));
        $this->assertNull(ContractNumberFormat::warning('{n}/{yy}'));
    }

    public function test_settings_page_previews_validates_and_saves_the_format(): void
    {
        $this->actingAs($this->salesManager)->get(route('crm.settings.contracts'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('crm.settings.contracts'))->assertOk()->assertSee('data-format-preview', false);

        Livewire::actingAs($this->admin)->test(Contracts::class)
            ->set('format', 'SH-{yyyy}')
            ->assertSee(['data-format-errors', __('orders.settings.format_errors.no_number')], false)
            ->call('save')
            ->assertHasErrors('format')
            ->set('format', 'SH-{yyyy}-{nnnn}')
            ->assertSee('SH-'.now()->year.'-0001')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('SH-{yyyy}-{nnnn}', ContractNumberFormat::current());
        $this->assertSame('SH-'.now()->year.'-0001', $this->newOrder($this->perOrderClient)->salesContract->number);
    }

    public function test_counters_never_go_back_to_an_issued_number_and_skipping_ahead_asks_first(): void
    {
        $this->newOrder($this->perOrderClient);
        $this->newOrder($this->perOrderClient);
        $year = now()->year;

        Livewire::actingAs($this->admin)->test(Contracts::class)
            ->assertSet("next.{$year}", '3')
            ->set("next.{$year}", '2')
            ->call('save')
            ->assertHasErrors("next.{$year}")
            ->assertSee(__('orders.settings.counter_errors.too_low', ['min' => 3, 'number' => '2/'.$year]))
            ->set("next.{$year}", '50')
            ->call('save')
            ->assertReturned(fn (?array $result): bool => ($result['confirm'] ?? false) === true)
            ->call('save', true)
            ->assertHasNoErrors();

        $this->assertSame('50/'.$year, $this->newOrder($this->perOrderClient)->salesContract->number);
    }

    public function test_the_client_card_changes_the_contract_type_only_with_customers_manage(): void
    {
        $order = $this->newOrder($this->annualClient);

        $this->actingAs($this->operator)->get(route('crm.clients.show', $this->annualClient))->assertOk()
            ->assertSee('data-contract-card', false);
        $this->actingAs($this->operator)->get(route('crm.clients.show', ['company' => $this->annualClient, 'tab' => 'documents']))->assertOk()
            ->assertSee(['data-contract-list', route('crm.orders', ['contract' => $order->sales_contract_id])], false);

        Livewire::actingAs($this->operator)->test(ClientCard::class, ['company' => $this->annualClient])
            ->call('setContractType', 'per_order')
            ->assertSee(__('orders.client.saved'));
        $this->assertSame(ContractType::PerOrder, $this->annualClient->fresh()->contract_type);
        $this->assertSame(ContractType::Annual, $order->fresh()->salesContract->type, 'existing contracts never change');

        $this->finance->givePermissionTo('customers.view');
        $this->actingAs($this->finance)->get(route('crm.clients.show', $this->annualClient))->assertOk()->assertSee('data-contract-type-text', false);
        Livewire::actingAs($this->finance)->test(ClientCard::class, ['company' => $this->annualClient])->call('setContractType', 'annual')->assertForbidden();
        $this->actingAs($this->courier)->get(route('crm.clients.show', $this->annualClient))->assertForbidden();
    }

    public function test_a_new_contract_waits_for_1c_quietly_while_not_configured(): void
    {
        Queue::fake();

        $contract = $this->newOrder()->salesContract;

        $this->assertSame(SyncState::Pending, $contract->fresh()->sync_state);
        Queue::assertNotPushed(PushSalesContractToOneC::class);
        $this->assertSame(0, IntegrationLog::count());
    }

    public function test_a_configured_push_creates_the_contract_in_1c_once_with_an_idempotency_key(): void
    {
        Queue::fake();
        $this->configureContracts();
        $contract = $this->newOrder()->salesContract;
        Queue::assertPushed(PushSalesContractToOneC::class, fn (PushSalesContractToOneC $job): bool => $job->contractId === $contract->id);

        Http::fake(['1c.test/*' => Http::response(['guid' => 'DG-1', 'number' => 'ДГ-000001'])]);

        $this->assertSame('created', app(ContractSync::class)->push($contract->id));
        $this->assertSame('skipped', app(ContractSync::class)->push($contract->id));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/contracts')
            && $request->header('Idempotency-Key')[0] === "sales_contract:{$contract->id}:v1"
            && $request['number'] === $contract->number && $request['type'] === 'annual' && $request['company_tax_id'] === '307654321');

        $fresh = $contract->fresh();
        $this->assertSame(SyncState::Synced, $fresh->sync_state);
        $this->assertSame('DG-1', $fresh->external_1c_id);
        $this->assertSame(IntegrationLogStatus::Success, IntegrationLog::sole()->status);
    }

    public function test_failures_back_off_and_become_a_sync_problem_after_24_hours(): void
    {
        $this->configureContracts();
        Queue::fake();
        $contract = $this->newOrder()->salesContract;
        Http::fake(['1c.test/*' => Http::response(['error' => 'Kontragent topilmadi'], 422)]);

        foreach ([1, 5, 15, 60] as $minutes) {
            try {
                app(ContractSync::class)->push($contract->id);
            } catch (OneCException) {
            }
            $this->assertEqualsWithDelta(now()->addMinutes($minutes)->timestamp, $contract->fresh()->sync_next_attempt_at->timestamp, 2);
        }
        $this->assertSame(SyncState::Pending, $contract->fresh()->sync_state);

        $this->travel(25)->hours();
        try {
            app(ContractSync::class)->push($contract->id);
        } catch (OneCException) {
        }
        $this->assertSame(SyncState::Failed, $contract->fresh()->sync_state);

        Livewire::actingAs($this->admin)->test(OneCSync::class)
            ->assertSee(['data-sync-line="sales_contracts"', 'data-contract-sync-problem'], false);
    }

    public function test_the_contracts_line_is_on_the_1c_page_and_scheduled_only_while_due(): void
    {
        $this->assertSame('* * * * *', OneCSyncType::SalesContracts->schedule());
        $this->assertFalse(OneCSyncType::SalesContracts->hasWork());

        SalesContract::factory()->create(['company_id' => $this->annualClient->id]);
        $this->assertTrue(OneCSyncType::SalesContracts->hasWork());

        Livewire::actingAs($this->admin)->test(OneCSync::class)
            ->assertSee(['data-sync-line="sales_contracts"', 'data-contract-sync-counts'], false)
            ->assertSee(__('crm.sync.types.sales_contracts.label'));
    }

    public function test_the_first_of_next_year_preview_follows_a_saved_next_year_counter(): void
    {
        $next = now()->year + 1;
        app(SalesContracts::class)->setNextNumber($next, 60);

        Livewire::actingAs($this->admin)->test(Contracts::class)
            ->set('format', 'SH-{nnnn}/{yy}')
            ->assertSee('SH-0060/'.substr((string) $next, -2));
    }
}
