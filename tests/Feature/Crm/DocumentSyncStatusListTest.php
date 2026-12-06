<?php

namespace Tests\Feature\Crm;

use App\Enums\GoodsReceiptStatus;
use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SyncState;
use App\Livewire\Crm\Offers\Index as OffersIndex;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptExpense;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\OneC\DocumentSyncStatus;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S16 Part C: one 1C status per row on the document lists (sent + 1C number, waiting, waiting for …, problem,
 * by hand, not sent yet), "1C problem" / "1C waiting" chips in the URL, nothing while the type isn't connected
 * (one header hint instead), a flat query count, and nothing for couriers.
 */
class DocumentSyncStatusListTest extends TestCase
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

    private function connect(string ...$types): void
    {
        config(['one_c.base_url' => 'https://1c.test/hs/crm', 'one_c.token' => 'secret']);

        foreach ($types as $type) {
            config(["one_c.endpoints.{$type}.method" => 'POST', "one_c.endpoints.{$type}.path" => "/{$type}"]);
        }
    }

    private function offer(array $attributes = []): Offer
    {
        $offer = Offer::factory()->sent()->create(['company_id' => Company::factory()->create(['external_1c_id' => 'C-'.fake()->unique()->numberBetween(1, 99999)])->id]);
        // Written past the model events (a saved change marks the offer "waiting for 1C" again).
        Offer::query()->whereKey($offer->id)->update(collect($attributes)->map(fn ($value) => $value instanceof \BackedEnum ? $value->value : $value)->all());

        return $offer->refresh();
    }

    public function test_nothing_shows_while_the_type_is_not_connected(): void
    {
        $offer = $this->offer(['sync_state' => SyncState::Failed]);

        $this->assertNull(DocumentSyncStatus::for($offer));

        $this->actingAs($this->admin)->get(route('crm.offers'))
            ->assertOk()
            ->assertSee('data-sync-not-connected', false)
            ->assertDontSee('data-sync-status=', false)
            ->assertDontSee('data-sync-chip=', false);
    }

    public function test_each_offer_state_has_its_tone_and_label(): void
    {
        $this->connect('offers');

        $cases = [
            ['sent', 'ok', $this->offer(['sync_state' => SyncState::Synced, 'external_1c_number' => 'KP-77'])],
            ['waiting', 'info', $this->offer(['sync_state' => SyncState::Pending])],
            ['problem', 'bad', $this->offer(['sync_state' => SyncState::Failed])],
            ['not_sent', 'muted', $this->offer(['sync_state' => null])],
        ];

        foreach ($cases as [$state, $tone, $offer]) {
            $status = DocumentSyncStatus::for($offer);
            $this->assertSame($state, $status['state']);
            $this->assertSame($tone, $status['tone']);
        }

        $this->assertStringContainsString('KP-77', DocumentSyncStatus::for($cases[0][2])['label']);
        $this->assertNull(DocumentSyncStatus::for($this->offer(['status' => OfferStatus::Rejected, 'sync_state' => null])), 'a rejected offer never goes to 1C');
    }

    public function test_by_hand_states_for_a_cancelled_order_and_a_closed_purchase_order(): void
    {
        $this->connect('orders', 'purchase_orders');

        $order = Order::factory()->create(['status' => OrderStatus::Cancelled, 'external_1c_id' => 'O-1', 'sync_state' => SyncState::Synced]);
        $this->assertSame('manual', DocumentSyncStatus::for($order)['state']);
        $this->assertSame('warn', DocumentSyncStatus::for($order)['tone']);

        $po = PurchaseOrder::factory()->make(['status' => PurchaseOrderStatus::Closed, 'external_1c_id' => 'PO-1', 'sync_state' => SyncState::Synced]);
        $this->assertSame(__('crm.sync.document_status.manual.close'), DocumentSyncStatus::for($po)['label']);
    }

    public function test_a_receipt_shows_the_worst_of_itself_and_its_expenses(): void
    {
        $this->connect('goods_receipts');

        $receipt = GoodsReceipt::factory()->make(['status' => GoodsReceiptStatus::Posted, 'sync_state' => SyncState::Synced, 'external_1c_id' => 'GR-1']);
        $receipt->setRelation('expenses', collect([
            GoodsReceiptExpense::factory()->make(['sync_state' => SyncState::Synced, 'cancelled_at' => null]),
            GoodsReceiptExpense::factory()->make(['sync_state' => SyncState::Failed, 'cancelled_at' => null]),
            GoodsReceiptExpense::factory()->make(['sync_state' => SyncState::Failed, 'cancelled_at' => now()]),
        ]));

        $status = DocumentSyncStatus::for($receipt);
        $this->assertSame('problem', $status['state']);
        $this->assertStringContainsString(__('crm.sync.document_status.expenses', ['sent' => 1, 'total' => 2]), $status['title']);

        $draft = GoodsReceipt::factory()->make(['status' => GoodsReceiptStatus::Draft, 'sync_state' => null]);
        $this->assertSame('not_sent', DocumentSyncStatus::for($draft)['state']);
    }

    public function test_a_company_shows_only_while_it_waits_for_the_create_by_stir(): void
    {
        $this->connect('company_create');

        $waiting = Company::factory()->create(['external_1c_id' => null, 'tax_id' => '301234567', 'is_foreign' => false])->refresh();
        $known = Company::factory()->create(['external_1c_id' => 'C-9']);

        $this->assertSame('waiting', DocumentSyncStatus::for($waiting)['state']);
        $this->assertNull(DocumentSyncStatus::for($known));
    }

    public function test_the_offers_list_shows_the_column_card_line_and_quick_view(): void
    {
        $this->connect('offers');
        $offer = $this->offer(['sync_state' => SyncState::Failed]);

        $this->actingAs($this->admin)->get(route('crm.offers'))
            ->assertOk()
            ->assertSee('data-sync-cell', false)
            ->assertSee('data-sync-status="problem"', false)
            ->assertSee('data-sync-card-line', false)
            ->assertSee('data-sync-chip="problem"', false);

        $this->actingAs($this->admin)->get(route('crm.offers', ['offer' => $offer->id]))
            ->assertSee('data-quick-view', false)
            ->assertSee(__('crm.sync.document_state.failed'));
    }

    public function test_the_chips_filter_through_the_url(): void
    {
        $this->connect('offers');
        $failed = $this->offer(['sync_state' => SyncState::Failed]);
        $synced = $this->offer(['sync_state' => SyncState::Synced]);
        $pending = $this->offer(['sync_state' => SyncState::Pending]);

        Livewire::actingAs($this->admin)->withQueryParams(['sync' => 'problem'])->test(OffersIndex::class)
            ->assertSee($failed->number)->assertDontSee($synced->number)->assertDontSee($pending->number)
            ->call('toggleSync', 'waiting')
            ->assertSet('sync', 'waiting')
            ->assertSee($pending->number)->assertDontSee($failed->number)
            ->call('toggleSync', 'waiting')
            ->assertSet('sync', '');
    }

    public function test_the_list_query_count_stays_flat(): void
    {
        $this->connect('offers', 'orders');
        $operator = User::factory()->create()->assignRole('operator');
        $count = function (string $route) use ($operator): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            // An operator: no 1C health badge in the sidebar (admins only), so only the list's own queries count.
            $this->actingAs($operator)->get(route($route))->assertOk();

            return count(DB::getQueryLog());
        };

        foreach (range(1, 2) as $i) {
            $this->offer(['sync_state' => SyncState::Synced, 'external_1c_number' => "KP-{$i}"]);
        }
        $count('crm.offers'); // warms the permission cache
        $few = $count('crm.offers');

        foreach (range(3, 10) as $i) {
            $this->offer(['sync_state' => SyncState::Pending]);
        }
        $this->assertSame($few, $count('crm.offers'), 'no query per offer row');
    }

    public function test_couriers_see_no_1c_state_and_the_url_filter_is_ignored(): void
    {
        $this->connect('deliveries');
        $courier = User::factory()->create()->assignRole('delivery');

        $this->actingAs($courier)->get(route('crm.deliveries', ['sync' => 'problem']))
            ->assertOk()
            ->assertDontSee('data-sync-status=', false)
            ->assertDontSee('data-sync-chip=', false)
            ->assertDontSee('data-sync-not-connected', false);
    }

    public function test_every_list_renders_with_the_column_connected_and_not(): void
    {
        foreach ([false, true] as $connected) {
            if ($connected) {
                $this->connect('orders', 'deliveries', 'client_invoices', 'refunds', 'purchase_orders', 'goods_receipts', 'supplier_invoices', 'service_parts', 'company_create');
            }

            foreach (['crm.orders', 'crm.deliveries', 'crm.invoices', 'crm.refunds', 'crm.purchase-orders', 'crm.goods-receipts', 'crm.supplier-invoices', 'crm.service-tickets', 'crm.customers', 'crm.suppliers'] as $route) {
                $page = $this->actingAs($this->admin)->get(route($route, ['sync' => 'waiting']))->assertOk();
                $connected
                    ? $page->assertDontSee('data-sync-not-connected', false)
                    : $page->assertSee('data-sync-not-connected', false);
            }
        }
    }
}
