<?php

namespace Tests\Feature\Documents;

use App\Enums\OfferStatus;
use App\Enums\OrderStatus;
use App\Enums\PriceSource;
use App\Enums\StatusChangeSource;
use App\Models\Company;
use App\Models\CompanyAddress;
use App\Models\DocumentStatusHistory;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Documents\OfferWorkflow;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class OfferWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private OfferWorkflow $workflow;

    private User $operator;

    private User $salesManager;

    private Company $company;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->workflow = app(OfferWorkflow::class);
        $this->operator = User::factory()->create()->assignRole('operator');
        $this->salesManager = User::factory()->create()->assignRole('sales-manager');
        $this->company = Company::factory()->managedBy($this->salesManager)->create(['payment_terms_days' => 30]);
        $this->product = Product::factory()->create(['base_price' => 1_190_000, 'vat_rate' => 12]);
    }

    private function draft(?User $actor = null, array $lines = []): Offer
    {
        return $this->workflow->create($actor ?? $this->operator, ['company_id' => $this->company->id], $lines ?: [
            ['product_id' => $this->product->id, 'qty' => 20],
            ['product_id' => Product::factory()->create(['base_price' => 10_640_000])->id, 'qty' => 2, 'discount_pct' => 5],
            ['product_id' => Product::factory()->create(['base_price' => 150_000])->id, 'qty' => 10, 'unit_price' => '139000'],
        ]);
    }

    private function sent(): Offer
    {
        return $this->workflow->send($this->draft(), $this->operator);
    }

    /**
     * @return list<array{0: ?string, 1: string, 2: ?int, 3: StatusChangeSource, 4: ?string}>
     */
    private function history(Offer|Order $document): array
    {
        return $document->statusHistory()->orderBy('id')->get()
            ->map(fn (DocumentStatusHistory $row): array => [$row->from_status, $row->to_status, $row->user_id, $row->source, $row->comment])
            ->all();
    }

    public function test_create_numbers_the_draft_assigns_the_clients_manager_and_logs_creation(): void
    {
        $offer = $this->draft();

        $this->assertMatchesRegularExpression('/^OFR-'.today()->year.'-\d{6}$/', $offer->number);
        $this->assertSame(OfferStatus::Draft, $offer->status);
        $this->assertSame($this->salesManager->id, $offer->manager_id);
        $this->assertSame($this->operator->id, $offer->created_by);
        $this->assertSame(today()->addDays(14)->toDateString(), $offer->valid_until->toDateString());
        $this->assertSame([[null, 'draft', $this->operator->id, StatusChangeSource::User, null]], $this->history($offer));
    }

    public function test_create_stores_whole_sum_vat_inclusive_lines_and_totals(): void
    {
        $offer = $this->draft();
        $items = $offer->items()->get();

        $this->assertSame([23_800_000.0, 20_216_000.0, 1_390_000.0], $items->map(fn ($item): float => (float) $item->line_total)->all());
        $this->assertSame([2_550_000.0, 2_166_000.0, 148_929.0], $items->map(fn ($item): float => (float) $item->vat_amount)->all());
        $this->assertSame([PriceSource::Base, PriceSource::Base, PriceSource::Manual], $items->pluck('price_source')->all());
        $this->assertSame([45_406_000.0, 4_864_929.0, 40_541_071.0], [(float) $offer->total, (float) $offer->vat_total, (float) $offer->subtotal]);
    }

    public function test_unassigned_client_makes_the_creator_the_manager_and_validity_follows_the_setting(): void
    {
        Setting::create(['key' => 'offers.default_validity_days', 'value' => 7]);
        $this->company->update(['manager_id' => null]);

        $offer = $this->draft($this->salesManager);

        $this->assertSame($this->salesManager->id, $offer->manager_id);
        $this->assertNull($this->company->fresh()->manager_id);
        $this->assertSame(today()->addDays(7)->toDateString(), $offer->valid_until->toDateString());
    }

    public function test_offers_cannot_be_created_for_blocked_or_non_client_companies(): void
    {
        foreach ([Company::factory()->blocked()->create(), Company::factory()->supplier()->create()] as $company) {
            try {
                $this->workflow->create($this->operator, ['company_id' => $company->id], []);
                $this->fail('Expected TransitionNotAllowed.');
            } catch (TransitionNotAllowed) {
                $this->assertSame(0, Offer::count());
            }
        }
    }

    public function test_a_contact_from_another_company_is_dropped(): void
    {
        $stranger = User::factory()->create();
        $contact = User::factory()->create();
        $this->company->contacts()->attach($contact);

        $this->assertNull($this->workflow->create($this->operator, ['company_id' => $this->company->id, 'contact_user_id' => $stranger->id], [])->contact_user_id);
        $this->assertSame($contact->id, $this->workflow->create($this->operator, ['company_id' => $this->company->id, 'contact_user_id' => $contact->id], [])->contact_user_id);
    }

    public function test_editing_a_draft_reprices_automatic_lines_and_keeps_manual_ones(): void
    {
        $offer = $this->draft();
        $this->product->update(['base_price' => 1_000_000]);
        $items = $offer->items()->get();

        $updated = $this->workflow->update($offer, $this->operator, ['company_id' => $this->company->id], [
            ['item_id' => $items[0]->id, 'product_id' => $this->product->id, 'qty' => 1],
            ['item_id' => $items[2]->id, 'product_id' => $items[2]->product_id, 'qty' => 1, 'unit_price' => '139000'],
        ]);

        $this->assertSame([1_000_000.0, 139_000.0], $updated->items()->get()->map(fn ($item): float => (float) $item->unit_price)->all());
        $this->assertSame(1_139_000.0, (float) $updated->total);
        $this->assertCount(1, $this->history($updated), 'Edits are not status changes.');
    }

    public function test_changing_the_client_reassigns_the_manager(): void
    {
        $offer = $this->draft();
        $otherManager = User::factory()->create()->assignRole('sales-manager');
        $other = Company::factory()->managedBy($otherManager)->create();

        $updated = $this->workflow->update($offer, $this->operator, ['company_id' => $other->id], []);

        $this->assertSame($otherManager->id, $updated->manager_id);
    }

    public function test_send_locks_the_offer_and_there_is_no_way_back_to_draft(): void
    {
        $offer = $this->sent();

        $this->assertSame(OfferStatus::Sent, $offer->status);
        $this->assertSame([null, 'draft'], array_slice($this->history($offer)[0], 0, 2));
        $this->assertSame(['draft', 'sent', $this->operator->id], array_slice($this->history($offer)[1], 0, 3));

        foreach ([
            fn () => $this->workflow->update($offer, $this->operator, ['company_id' => $this->company->id], []),
            fn () => $this->workflow->delete($offer, $this->operator),
            fn () => $this->workflow->send($offer, $this->operator),
        ] as $action) {
            try {
                $action();
                $this->fail('A sent offer must stay locked.');
            } catch (TransitionNotAllowed) {
            }
        }

        $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);
        $this->assertCount(2, $this->history($offer));
    }

    public function test_send_guards(): void
    {
        $empty = $this->workflow->create($this->operator, ['company_id' => $this->company->id], []);
        $past = $this->draft();
        $past->update(['valid_until' => today()->subDay()]);
        $blocked = $this->draft();
        $this->company->update(['status' => 'blocked']);

        foreach ([$empty, $past, $blocked] as $offer) {
            try {
                $this->workflow->send($offer, $this->operator);
                $this->fail('Expected TransitionNotAllowed.');
            } catch (TransitionNotAllowed) {
                $this->assertSame(OfferStatus::Draft, $offer->fresh()->status);
            }
        }
    }

    public function test_only_drafts_are_soft_deleted(): void
    {
        $offer = $this->draft();

        $this->workflow->delete($offer, $this->operator);

        $this->assertSoftDeleted($offer);
    }

    public function test_reject_reason_is_optional_and_stored_as_the_history_comment(): void
    {
        $withReason = $this->workflow->reject($this->sent(), $this->operator, '  Lost to competitor  ');
        $withoutReason = $this->workflow->reject($this->sent(), $this->operator);

        $this->assertSame(OfferStatus::Rejected, $withReason->status);
        $this->assertSame('Lost to competitor', $this->history($withReason)[2][4]);
        $this->assertNull($this->history($withoutReason)[2][4]);
    }

    public function test_accept_creates_one_new_order_with_exact_copies_of_the_lines(): void
    {
        CompanyAddress::factory()->for($this->company)->create(['type' => 'delivery', 'is_default' => true]);
        $offer = $this->workflow->send($this->draft($this->salesManager), $this->salesManager);
        $acceptor = $this->operator;

        $order = $this->workflow->accept($offer, $acceptor);

        $offer->refresh();
        $this->assertSame(OfferStatus::Accepted, $offer->status);
        $this->assertSame(OrderStatus::New, $order->status);
        $this->assertTrue($offer->order->is($order));
        $this->assertMatchesRegularExpression('/^ORD-'.today()->year.'-\d{6}$/', $order->number);
        $this->assertSame($offer->manager_id, $order->manager_id);
        $this->assertSame($offer->created_by, $order->created_by);
        $this->assertSame(30, $order->payment_terms_days);
        $this->assertNotNull($order->delivery_address_id);
        $this->assertSame([(float) $offer->total, (float) $offer->vat_total, (float) $offer->subtotal], [(float) $order->total, (float) $order->vat_total, (float) $order->subtotal]);

        $columns = ['line_no', 'product_id', 'sku', 'name', 'unit', 'qty', 'unit_price', 'discount_pct', 'vat_rate', 'line_total', 'vat_amount', 'price_source'];
        $this->assertEquals(
            $offer->items()->get()->map(fn ($item): array => $item->only($columns) + ['offer_item_id' => $item->id])->all(),
            $order->items()->get()->map(fn ($item): array => $item->only([...$columns, 'offer_item_id']))->all(),
        );

        $this->assertSame(['sent', 'accepted', $acceptor->id, StatusChangeSource::User, null], $this->history($offer)[2]);
        $this->assertSame([[null, 'new', $acceptor->id, StatusChangeSource::User, $offer->number]], $this->history($order));
    }

    public function test_a_second_acceptance_is_refused_and_creates_no_second_order(): void
    {
        $offer = $this->sent();
        $staleCopy = Offer::find($offer->id);

        $this->workflow->accept($offer, $this->operator);

        $this->expectException(TransitionNotAllowed::class);

        try {
            $this->workflow->accept($staleCopy, $this->salesManager);
        } finally {
            $this->assertSame(1, Order::where('offer_id', $offer->id)->count());
            $this->assertCount(3, $this->history($offer));
        }
    }

    public function test_the_database_refuses_a_second_order_for_the_same_offer(): void
    {
        $offer = $this->sent();
        $this->workflow->accept($offer, $this->operator);

        $this->expectException(QueryException::class);

        Order::factory()->fromOffer($offer)->create();
    }

    public function test_accepting_after_valid_until_is_refused_even_before_the_expiry_job_runs(): void
    {
        $offer = $this->sent();
        $this->travelTo(today()->addDays(15)->setTime(9, 0));

        try {
            $this->workflow->accept($offer, $this->operator);
            $this->fail('Expected TransitionNotAllowed.');
        } catch (TransitionNotAllowed) {
            $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);
            $this->assertTrue($offer->fresh()->isOverdue());
            $this->assertSame(0, Order::count());
        }
    }

    public function test_offer_can_still_be_accepted_on_its_last_valid_day(): void
    {
        $offer = $this->sent();
        $this->travelTo($offer->valid_until->copy()->setTime(23, 50));

        $this->assertInstanceOf(Order::class, $this->workflow->accept($offer, $this->operator));
    }

    public function test_failed_order_creation_rolls_the_acceptance_back(): void
    {
        $offer = $this->sent();
        $this->mock(OrderWorkflow::class)->shouldReceive('createFromOffer')->andThrow(new RuntimeException('1C down'));

        try {
            app(OfferWorkflow::class)->accept($offer, $this->operator);
            $this->fail('Expected the order failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('1C down', $exception->getMessage());
        }

        $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);
        $this->assertCount(2, $this->history($offer));
    }

    public function test_an_offer_that_already_has_an_order_cannot_be_accepted(): void
    {
        $offer = $this->sent();
        Order::factory()->create(['offer_id' => $offer->id, 'company_id' => $offer->company_id]);

        try {
            $this->workflow->accept($offer, $this->operator);
            $this->fail('Expected TransitionNotAllowed.');
        } catch (TransitionNotAllowed) {
            $this->assertSame(OfferStatus::Sent, $offer->fresh()->status);
            $this->assertCount(2, $this->history($offer));
        }
    }

    public function test_expiry_command_expires_only_overdue_sent_offers_as_the_system(): void
    {
        $overdue = $this->sent();
        $lastDay = $this->sent();
        $lastDay->update(['valid_until' => today()->addDays(15)]);
        $draft = $this->draft();
        $accepted = $this->sent();
        $this->workflow->accept($accepted, $this->operator);

        $this->travelTo(today()->addDays(15)->setTime(0, 5));
        $this->artisan('offers:expire')->expectsOutputToContain('Expired 1 offer(s).')->assertSuccessful();

        $this->assertSame(OfferStatus::Expired, $overdue->fresh()->status);
        $this->assertSame(['sent', 'expired', null, StatusChangeSource::System, null], $this->history($overdue)[2]);
        $this->assertSame(OfferStatus::Sent, $lastDay->fresh()->status);
        $this->assertSame(OfferStatus::Draft, $draft->fresh()->status);
        $this->assertSame(OfferStatus::Accepted, $accepted->fresh()->status);

        $this->artisan('offers:expire')->expectsOutputToContain('Expired 0 offer(s).');
        $this->assertCount(3, $this->history($overdue));
    }

    public function test_expiry_is_scheduled_daily_just_after_midnight_tashkent_time(): void
    {
        $this->assertSame('Asia/Tashkent', config('app.timezone'));

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains($event->command ?? '', 'offers:expire'));

        $this->assertNotNull($event);
        $this->assertSame('5 0 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
