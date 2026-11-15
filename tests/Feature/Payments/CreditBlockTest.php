<?php

namespace Tests\Feature\Payments;

use App\Enums\DocumentHistoryEvent;
use App\Enums\OrderStatus;
use App\Enums\StatusChangeSource;
use App\Jobs\NotifyFinanceOfCreditApproval;
use App\Jobs\NotifyRequesterOfCreditOverride;
use App\Livewire\Crm\Clients\Show as CompanyCard;
use App\Livewire\Crm\Orders\Form;
use App\Livewire\Crm\Orders\Index as OrdersIndex;
use App\Livewire\Crm\Orders\Show;
use App\Models\ClientInvoice;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\Order;
use App\Models\User;
use App\Services\Companies\BankAccounts;
use App\Services\Documents\CreditBlocked;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\DocumentTotals;
use App\Services\Documents\OfferDocument;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use App\Services\Payments\CreditPosition;
use App\Services\Payments\RefundWorkflow;
use App\Services\Telegram\BotApi;
use App\Services\Telegram\NavBadges;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * S11 Part C: the credit block on order accept (exposure A + B + C − D, limit / limit 0 / overdue invoices),
 * "Accept anyway" (admin / finance, reason, D4, sole admin), "Ask finance to approve" (Telegram, 30-minute
 * cooldown), what the block never stops, the screens (order panel, list chips, finance badge, company strip) and
 * the carried fixes.
 */
class CreditBlockTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    private const PRINTER = 6_900_000.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->printer->stockBalances()->update(['on_hand' => 50]);
    }

    private function orders(): OrderWorkflow
    {
        return app(OrderWorkflow::class);
    }

    private function limit(?float $limit): void
    {
        $this->annualClient->forceFill(['credit_limit' => $limit])->save();
    }

    private function overdueInvoice(int $days = 5): ClientInvoice
    {
        $invoice = $this->issued();
        $invoice->forceFill(['due_date' => today()->subDays($days)])->save();

        return $invoice->fresh();
    }

    private function blocked(callable $accept): CreditBlocked
    {
        try {
            $accept();
        } catch (CreditBlocked $exception) {
            return $exception;
        }

        $this->fail('The accept was not blocked.');
    }

    /**
     * @return array<string, mixed>
     */
    private function position(): array
    {
        return CreditPosition::for($this->annualClient->fresh());
    }

    // Exposure

    public function test_delivered_goods_not_yet_invoiced_count_as_unbilled(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 1]]);
        $this->deliver($order, $this->printer, 1);

        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertSame(['owed' => 0.0, 'unbilled' => self::PRINTER, 'exposure' => self::PRINTER], array_intersect_key($this->position(), array_flip(['owed', 'unbilled', 'exposure'])));
    }

    public function test_a_part_delivered_order_counts_the_invoice_as_owed_and_the_rest_as_unbilled(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 3]]);
        $this->issuedInvoice($this->deliver($order, $this->printer, 1));

        $position = $this->position();
        $this->assertSame(self::PRINTER, $position['owed']);
        $this->assertSame(2 * self::PRINTER, $position['unbilled']);
        $this->assertSame(3 * self::PRINTER, $position['exposure']);
    }

    public function test_a_reduced_order_counts_its_new_total(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->printer, 3]]);
        $line = $order->items()->sole();

        $this->orders()->reduceLines($order, $this->operator, [$line->id => 2], 'Mijoz kamaytirdi');

        $this->assertSame(2 * self::PRINTER, $this->position()['unbilled']);
    }

    public function test_a_cancelled_invoice_moves_back_to_unbilled(): void
    {
        $invoice = $this->issued();
        $this->assertSame([self::PRINTER, 0.0], [$this->position()['owed'], $this->position()['unbilled']]);

        $this->workflow()->cancel($invoice, $this->finance, 'Xato');

        $this->assertSame([0.0, self::PRINTER], [$this->position()['owed'], $this->position()['unbilled']]);
    }

    public function test_requested_refunds_hold_back_credit(): void
    {
        $account = app(BankAccounts::class)->save($this->annualClient, $this->admin, null, ['bank_name' => 'Asaka bank', 'mfo' => '00873', 'account_number' => '20208000900123456001', 'currency' => 'UZS']);
        $this->confirmedPayment(10_000_000);
        app(RefundWorkflow::class)->create($this->annualClient, $this->finance, ['amount' => 4_000_000, 'reason_code' => 'overpayment', 'bank_account_id' => $account->id]);

        $this->assertSame(6_000_000.0, $this->position()['credit']);
        $this->assertSame(-6_000_000.0, $this->position()['exposure']);
    }

    // Block rules

    public function test_no_limit_and_nothing_overdue_accepts_as_before(): void
    {
        $order = $this->newOrder($this->annualClient, [[$this->printer, 10]]);

        $this->assertSame(OrderStatus::Accepted, $this->orders()->accept($order, $this->operator)->status);
        $this->assertNull($order->fresh()->credit_override_at);
    }

    public function test_an_overdue_invoice_blocks_even_without_a_limit(): void
    {
        $invoice = $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        $blocked = $this->blocked(fn () => $this->orders()->accept($order, $this->admin));

        $this->assertTrue($blocked->check['blocked']);
        $this->assertFalse($blocked->check['over_limit']);
        $this->assertSame([$invoice->id], $blocked->check['overdue']->pluck('id')->all());
        $this->assertSame(OrderStatus::New, $order->fresh()->status);
        $this->assertSame(0, $order->items()->first()->reservations()->count());
    }

    public function test_an_invoice_due_today_is_not_overdue(): void
    {
        $this->issued()->forceFill(['due_date' => today()])->save();

        $this->assertSame(OrderStatus::Accepted, $this->orders()->accept($this->newOrder($this->annualClient, [[$this->toner, 1]]), $this->operator)->status);
    }

    public function test_a_zero_limit_accepts_an_order_fully_covered_by_prepaid_credit(): void
    {
        $this->limit(0);
        $this->confirmedPayment(1_290_000);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        $check = CreditPosition::check($this->annualClient->fresh(), $order);
        $this->assertSame(0.0, $check['exposure_with_order']);
        $this->assertFalse($check['blocked']);
        $this->assertSame(OrderStatus::Accepted, $this->orders()->accept($order, $this->operator)->status);
    }

    public function test_a_zero_limit_blocks_an_order_the_prepaid_credit_does_not_quite_cover(): void
    {
        $this->limit(0);
        $this->confirmedPayment(1_289_999);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        $blocked = $this->blocked(fn () => $this->orders()->accept($order, $this->operator));

        $this->assertTrue($blocked->check['no_credit']);
        $this->assertTrue($blocked->check['over_limit']);
        $this->assertSame(1.0, $blocked->check['over_by']);

        $this->actingAs($this->operator)->get(route('crm.orders.edit', $order))->assertOk()
            ->assertSee(__('credit.block.no_credit', ['amount' => '1']));
    }

    public function test_a_zero_limit_with_no_credit_blocks_any_order(): void
    {
        $this->limit(0);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        $this->assertSame(1_290_000.0, $this->blocked(fn () => $this->orders()->accept($order, $this->operator))->check['over_by']);
    }

    public function test_accept_anyway_in_the_editor_saves_unsaved_lines_and_checks_the_new_total(): void
    {
        $this->limit(2_000_000);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);
        $this->assertFalse(CreditPosition::check($this->annualClient->fresh(), $order)['blocked']);

        // Unsaved: toner ×2 = 2 580 000 > 2 000 000.
        $component = Livewire::actingAs($this->admin)->test(Form::class, ['order' => $order])
            ->call('addProduct', $this->toner->id);
        $dialog = $component->call('prepareOverride')->effects['returns'][0]['dialog'];

        $this->assertSame('2', (string) (float) $order->items()->sole()->qty, 'saved before the dialog');
        $this->assertContains(OfferDocument::money(580_000), array_column($dialog['summary'], 1));

        $component->call('acceptOverCredit', $dialog['signature'], 'Kelishildi')->assertRedirect(route('crm.orders.show', $order));
        $accepted = $order->fresh();
        $this->assertSame(OrderStatus::Accepted, $accepted->status);
        $this->assertSame(2_580_000.0, (float) $accepted->total);
        $this->assertNotNull($accepted->credit_override_at);
    }

    public function test_accept_anyway_in_the_editor_refuses_when_the_saved_lines_lift_the_block(): void
    {
        $this->limit(2_000_000);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 2]]);

        $component = Livewire::actingAs($this->admin)->test(Form::class, ['order' => $order])
            ->set('lines.0.qty', '1');
        $result = $component->call('prepareOverride')->effects['returns'][0];

        $this->assertSame(__('credit.errors.not_blocked'), $result['error']);
        $this->assertSame(1.0, (float) $order->items()->sole()->qty);
        $this->assertSame(OrderStatus::New, $order->fresh()->status);
    }

    public function test_the_limit_compares_owed_plus_unbilled_plus_this_order_minus_credit(): void
    {
        $this->issued();                                                    // A 6 900 000
        $this->confirmedPayment(1_000_000);                                 // D 1 000 000
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]); // C 1 290 000

        $this->limit(7_190_000);                                            // exactly A + C − D
        $check = CreditPosition::check($this->annualClient->fresh(), $order);
        $this->assertSame(7_190_000.0, $check['exposure_with_order']);
        $this->assertFalse($check['blocked']);

        $this->limit(7_189_999);
        $blocked = $this->blocked(fn () => $this->orders()->accept($order, $this->salesManager));
        $this->assertSame(1.0, $blocked->check['over_by']);

        $this->limit(7_190_000);
        $this->assertSame(OrderStatus::Accepted, $this->orders()->accept($order, $this->salesManager)->status);
    }

    public function test_the_block_stops_sales_managers_operators_and_admins_alike(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        foreach ([$this->salesManager, $this->operator, $this->admin] as $user) {
            $this->blocked(fn () => $this->orders()->accept($order, $user));
        }

        $this->assertSame(OrderStatus::New, $order->fresh()->status);
    }

    public function test_a_stale_dialog_signature_says_the_numbers_changed(): void
    {
        $this->limit(10_000_000);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);
        $signature = CreditPosition::check($this->annualClient->fresh(), $order)['signature'];
        $this->limit(1_000_000); // meanwhile finance lowers the limit

        $blocked = $this->blocked(fn () => $this->orders()->accept($order, $this->operator, null, $signature));

        $this->assertTrue($blocked->changed);
        $this->assertSame(__('credit.errors.changed'), $blocked->getMessage());
    }

    public function test_the_second_of_two_orders_sees_the_first_once_it_is_accepted(): void
    {
        $this->limit(10_000_000);
        $first = $this->newOrder($this->annualClient, [[$this->printer, 1]]);
        $second = $this->newOrder($this->annualClient, [[$this->printer, 1]]);

        // Each fits on its own …
        $this->assertFalse(CreditPosition::check($this->annualClient->fresh(), $first)['blocked']);
        $this->assertFalse(CreditPosition::check($this->annualClient->fresh(), $second)['blocked']);
        $secondSignature = CreditPosition::check($this->annualClient->fresh(), $second)['signature'];

        // … but under the company lock the second one counts the first in B.
        $this->orders()->accept($first, $this->operator);
        $blocked = $this->blocked(fn () => $this->orders()->accept($second, $this->operator, null, $secondSignature));

        $this->assertSame(2 * self::PRINTER, $blocked->check['exposure_with_order']);
        $this->assertTrue($blocked->changed);
    }

    // Accept anyway

    public function test_finance_accepts_over_the_block_with_a_reason(): void
    {
        $this->limit(1_000_000);
        $order = $this->newOrder($this->annualClient, [[$this->printer, 1]]);

        $accepted = $this->orders()->acceptOverCredit($order, $this->finance, 'Direktor bilan kelishildi');

        $this->assertSame(OrderStatus::Accepted, $accepted->status);
        $this->assertSame($this->finance->id, (int) $accepted->credit_override_by);
        $this->assertNotNull($accepted->credit_override_at);
        $this->assertSame(1, $accepted->items()->sole()->reservations()->count());
        $accept = $accepted->statusHistory()->where('to_status', OrderStatus::Accepted->value)->whereNull('event')->sole();
        $this->assertSame('Direktor bilan kelishildi', $accept->comment);
        $event = $accepted->statusHistory()->where('event', DocumentHistoryEvent::CreditOverride)->sole();
        $this->assertEquals(['exposure' => 6_900_000, 'limit' => 1_000_000, 'over_by' => 5_900_000], array_intersect_key($event->meta, array_flip(['exposure', 'limit', 'over_by'])));
        $this->assertArrayNotHasKey('self_override', $event->meta);
        Queue::assertNotPushed(NotifyRequesterOfCreditOverride::class);
    }

    public function test_accept_anyway_needs_a_reason_and_a_block(): void
    {
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        $this->assertThrows(fn () => $this->orders()->acceptOverCredit($order, $this->finance, '  '), TransitionNotAllowed::class, __('crm.confirm.reason_required'));

        $notBlocked = $this->blocked(fn () => $this->orders()->acceptOverCredit($order, $this->finance, 'Sabab'));
        $this->assertSame(__('credit.errors.no_longer_blocked'), $notBlocked->getMessage());
        $this->assertSame(OrderStatus::New, $order->fresh()->status);
    }

    public function test_only_admin_and_finance_may_accept_anyway(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        foreach ([$this->operator, $this->salesManager] as $user) {
            $this->assertThrows(fn () => $this->orders()->acceptOverCredit($order, $user, 'Sabab'), AuthorizationException::class);
        }

        $this->assertSame(OrderStatus::Accepted, $this->orders()->acceptOverCredit($order, $this->admin, 'Sabab')->status);
    }

    public function test_the_creator_cannot_override_their_own_order_unless_sole_admin(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->admin);
        $second = User::factory()->create()->assignRole('admin');

        $response = Gate::forUser($this->admin)->inspect('acceptOverCredit', $order);
        $this->assertFalse($response->allowed());
        $this->assertSame(__('credit.override.d4'), $response->message());
        $this->assertTrue(Gate::forUser($second)->allows('acceptOverCredit', $order));

        $second->delete();
        $accepted = $this->orders()->acceptOverCredit($order, $this->admin, 'Yagona admin');

        $this->assertTrue($accepted->statusHistory()->where('event', DocumentHistoryEvent::CreditOverride)->sole()->meta['self_override']);
    }

    public function test_finance_cannot_override_an_order_it_manages(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);
        $order->forceFill(['manager_id' => $this->finance->id])->save();

        $this->assertFalse(Gate::forUser($this->finance)->allows('acceptOverCredit', $order->fresh()));
    }

    public function test_accept_anyway_policy_for_every_role(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);
        $expected = ['admin' => true, 'finance' => true, 'operator' => false, 'sales-manager' => false, 'technical-service' => false, 'purchase-manager' => false, 'delivery' => false];

        foreach ($expected as $role => $allowed) {
            $user = User::factory()->create()->assignRole($role);
            $this->assertSame($allowed, Gate::forUser($user)->allows('acceptOverCredit', $order), $role);
        }

        $this->assertFalse(Gate::forUser($this->finance)->allows('accept', $order), 'finance never accepts normally');
        $this->orders()->acceptOverCredit($order, $this->finance, 'Sabab');
        $this->assertFalse(Gate::forUser($this->finance)->allows('acceptOverCredit', $order->fresh()), 'not new any more');
    }

    public function test_accepting_anyway_tells_whoever_asked_finance(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);
        $this->orders()->requestCreditApproval($order, $this->salesManager, 'Iltimos');

        $this->orders()->acceptOverCredit($order, $this->finance, 'Kelishildi');

        Queue::assertPushed(NotifyRequesterOfCreditOverride::class, fn ($job) => $job->orderId === $order->id);
        $this->assertSame(0, Order::query()->creditApprovalAsked()->count());
    }

    public function test_the_requester_notice_is_sent_in_their_language(): void
    {
        Log::spy();
        $this->salesManager->forceFill(['telegram_chat_id' => 4242, 'locale' => 'ru'])->save();
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);
        $this->orders()->requestCreditApproval($order, $this->salesManager);
        $request = $order->statusHistory()->where('event', DocumentHistoryEvent::CreditApprovalRequested)->sole();
        $this->orders()->acceptOverCredit($order, $this->finance, 'Kelishildi');

        (new NotifyRequesterOfCreditOverride($order->id, $request->id))->handle(app(BotApi::class));

        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'sendMessage') && $context['chat_id'] === 4242 && str_contains($context['text'], 'принят') && str_contains($context['text'], 'Feruza Finance'));
    }

    // Ask finance

    public function test_a_blocked_sales_manager_asks_finance(): void
    {
        $this->finance->forceFill(['telegram_chat_id' => 111])->save();
        $this->admin->forceFill(['telegram_chat_id' => 222])->save();
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);

        $sent = $this->orders()->requestCreditApproval($order, $this->salesManager, 'Mijoz ertaga toʻlaydi');

        $this->assertSame(2, $sent);
        $this->assertNotNull($order->fresh()->credit_approval_requested_at);
        $event = $order->statusHistory()->where('event', DocumentHistoryEvent::CreditApprovalRequested)->sole();
        $this->assertSame('Mijoz ertaga toʻlaydi', $event->comment);
        $this->assertSame(2, $event->meta['recipients']);
        Queue::assertPushed(NotifyFinanceOfCreditApproval::class, fn ($job) => $job->orderId === $order->id && $job->historyId === $event->id);
        $this->assertSame(1, Order::query()->creditApprovalAsked()->count());
    }

    public function test_asking_again_within_30_minutes_is_refused(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);
        $this->orders()->requestCreditApproval($order, $this->salesManager);

        $this->travel(29)->minutes();
        $this->assertThrows(fn () => $this->orders()->requestCreditApproval($order, $this->operator), TransitionNotAllowed::class);

        $this->travel(2)->minutes();
        $this->orders()->requestCreditApproval($order, $this->operator);
        $this->assertSame(2, $order->statusHistory()->where('event', DocumentHistoryEvent::CreditApprovalRequested)->count());
    }

    public function test_with_nobody_on_telegram_the_request_is_still_recorded(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);

        $this->assertSame(0, $this->orders()->requestCreditApproval($order, $this->salesManager));

        $this->assertNotNull($order->fresh()->credit_approval_requested_at);
        Queue::assertNotPushed(NotifyFinanceOfCreditApproval::class);
    }

    public function test_asking_needs_a_block_and_the_accept_permission(): void
    {
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);
        $this->assertThrows(fn () => $this->orders()->requestCreditApproval($order, $this->salesManager), TransitionNotAllowed::class, __('credit.errors.not_blocked'));

        $this->overdueInvoice();
        $this->assertThrows(fn () => $this->orders()->requestCreditApproval($order, $this->finance), AuthorizationException::class);
        $this->assertThrows(fn () => $this->orders()->requestCreditApproval($order, $this->otherManager), AuthorizationException::class);
    }

    public function test_the_finance_notice_carries_the_numbers_in_the_recipients_language(): void
    {
        Log::spy();
        $this->finance->forceFill(['telegram_chat_id' => 111, 'locale' => 'uz'])->save();
        $invoice = $this->overdueInvoice(3);
        $this->limit(1_000_000);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);
        $this->orders()->requestCreditApproval($order, $this->salesManager, 'Tez kerak');
        $event = $order->statusHistory()->where('event', DocumentHistoryEvent::CreditApprovalRequested)->sole();

        (new NotifyFinanceOfCreditApproval($order->id, $event->id))->handle(app(BotApi::class));

        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => str_contains($message, 'sendMessage') && $context['chat_id'] === 111
            && str_contains($context['text'], 'Kredit tasdigʻi soʻraldi')
            && str_contains($context['text'], $order->number)
            && str_contains($context['text'], $invoice->number)
            && str_contains($context['text'], 'Aziza Karimova')
            && str_contains($context['text'], 'Tez kerak'));
    }

    public function test_finance_gets_an_orders_badge_for_open_requests(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);
        $this->orders()->requestCreditApproval($order, $this->salesManager);

        $this->assertSame(1, app(NavBadges::class)->for($this->finance)['orders'] ?? null);
        $this->assertArrayNotHasKey('orders', app(NavBadges::class)->for($this->salesManager));

        $this->orders()->cancel($order, $this->operator, 'Bekor');
        $this->assertSame(0, app(NavBadges::class)->for($this->finance)['orders'] ?? 0);
    }

    // What the block never stops

    public function test_the_block_never_stops_new_orders_customer_acceptance_or_deliveries(): void
    {
        $accepted = $this->acceptedOrder($this->annualClient, [[$this->printer, 2]]);
        $this->overdueInvoice();
        $this->limit(0);

        // A direct new order is still created (only its accept is blocked).
        $this->assertSame(OrderStatus::New, $this->newOrder($this->annualClient, [[$this->toner, 1]])->status);

        // A customer accepting an offer still gets a new order.
        $offer = Offer::factory()->accepted()->create(['company_id' => $this->annualClient->id, 'manager_id' => $this->salesManager->id, 'created_by' => $this->salesManager->id, 'price_type_id' => $this->priceType->id]);
        OfferItem::factory()->for($offer)->create(['product_id' => $this->toner->id, 'qty' => 1, 'unit_price' => 1_290_000]);
        $offer->forceFill(DocumentTotals::header($offer->items()->get()))->save();
        $this->assertSame(OrderStatus::New, $this->orders()->createFromOffer($offer, null, StatusChangeSource::CustomerLink)->status);

        // An already accepted order still ships.
        $line = $accepted->items()->sole()->id;
        $delivery = app(DeliveryWorkflow::class)->create($accepted->fresh(), $this->operator, ['lines' => [['order_item_id' => $line, 'qty' => 1]], 'method' => 'pickup'])['delivery'];
        $this->assertNotNull($delivery->id);
    }

    // Screens

    public function test_the_order_panel_shows_the_block_and_the_commands_per_role(): void
    {
        $invoice = $this->overdueInvoice();
        $this->limit(1_000_000);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);

        $this->actingAs($this->salesManager)->get(route('crm.orders.edit', $order))->assertOk()
            ->assertSee('data-credit-block', false)
            ->assertSee(__('credit.block.title'))
            ->assertSee(__('credit.block.accept_hint'))
            ->assertSee($invoice->number)
            ->assertSee('data-action="ask-finance"', false)
            ->assertDontSee('data-action="accept-anyway"', false)
            ->assertSee('aria-describedby="accept-blocked-reason"', false);

        // The quick view on the list carries the same box, Accept disabled.
        Livewire::actingAs($this->salesManager)->test(OrdersIndex::class)
            ->set('selected', $order->id)->assertSee('data-credit-block', false);

        $this->actingAs($this->finance)->get(route('crm.orders.show', $order))->assertOk()
            ->assertSee('data-action="accept-anyway"', false)
            ->assertSee(route('crm.invoices.show', $invoice), false)
            ->assertDontSee('data-action="ask-finance"', false);

        $this->actingAs($this->operator)->get(route('crm.orders.edit', $order))->assertOk()
            ->assertSee('data-action="ask-finance"', false);
    }

    public function test_an_unblocked_order_shows_no_block(): void
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->toner, 1]]);

        $this->actingAs($this->operator)->get(route('crm.orders.show', $order))->assertOk()
            ->assertDontSee('data-credit-block', false)
            ->assertSee('data-terms-checked', false)
            ->assertSee(__('credit.terms_checked'));
    }

    public function test_accept_from_the_panel_is_refused_while_blocked(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        $result = Livewire::actingAs($this->operator)->test(Form::class, ['order' => $order])->call('prepareAccept')->effects['returns'][0];

        $this->assertSame(__('credit.errors.blocked'), $result['error']);
    }

    public function test_accept_anyway_and_ask_finance_from_the_panel(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);

        Livewire::actingAs($this->salesManager)->test(Form::class, ['order' => $order])
            ->call('askFinance', 'Iltimos')->assertReturned(null);
        $this->assertNotNull($order->fresh()->credit_approval_requested_at);

        $component = Livewire::actingAs($this->finance)->test(Show::class, ['order' => $order]);
        $dialog = $component->call('prepareOverride')->effects['returns'][0]['dialog'];
        $this->assertSame('required', $dialog['reason']);
        $this->assertSame(__('credit.override.confirm'), $dialog['confirm']);
        // The warning list is the stock shortage only (toner has no stock); the overdue invoice is a credit row.
        $this->assertSame(__('orders.accept.short_title'), $dialog['warningTitle']);
        $this->assertCount(1, $dialog['warnings']);
        $this->assertContains(__('credit.table.overdue').' '.ClientInvoice::query()->sole()->number, array_column($dialog['summary'], 0));

        $component->call('acceptOverCredit', $dialog['signature'], '')->assertReturned(__('crm.confirm.reason_required'));
        $component->call('acceptOverCredit', $dialog['signature'], 'Kelishildi')->assertReturned(null);

        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        $this->actingAs($this->finance)->get(route('crm.orders.show', $order))->assertSee('data-over-credit', false);
        $this->actingAs($this->salesManager)->get(route('crm.orders.show', $order))->assertDontSee('data-over-credit', false);
    }

    public function test_a_changed_position_keeps_the_override_dialog_open_with_new_numbers(): void
    {
        $this->limit(1_000_000);
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);
        $component = Livewire::actingAs($this->finance)->test(Show::class, ['order' => $order]);
        $dialog = $component->call('prepareOverride')->effects['returns'][0]['dialog'];

        $this->limit(500_000);

        $result = $component->call('acceptOverCredit', $dialog['signature'], 'Kelishildi')->effects['returns'][0];
        $this->assertTrue($result['changed']);
        $this->assertSame(__('credit.errors.changed'), $result['message']);
        $this->assertNotSame($dialog['signature'], $result['dialog']['signature']);
        $this->assertSame(OrderStatus::New, $order->fresh()->status);
    }

    public function test_list_chips_are_for_admin_and_finance_and_filter(): void
    {
        $this->overdueInvoice();
        $asked = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);
        $this->orders()->requestCreditApproval($asked, $this->salesManager);
        $over = $this->newOrder($this->annualClient, [[$this->toner, 1]]);
        $this->orders()->acceptOverCredit($over, $this->finance, 'Kelishildi');

        Livewire::actingAs($this->finance)->test(OrdersIndex::class)
            ->assertSee(__('credit.list.asked'))
            ->call('filterByStatus', OrdersIndex::CREDIT_ASKED_FILTER)
            ->assertSee($asked->number)->assertDontSee($over->number)
            ->call('filterByStatus', OrdersIndex::OVER_CREDIT_FILTER)
            ->assertSee($over->number)->assertDontSee($asked->number);

        Livewire::actingAs($this->salesManager)->test(OrdersIndex::class)
            ->assertDontSee(__('credit.list.asked'));
    }

    public function test_the_company_card_strip_says_whether_new_orders_are_accepted(): void
    {
        $this->actingAs($this->finance)->get(route('crm.clients.show', $this->annualClient))->assertOk()
            ->assertSee('data-finance-strip', false)
            ->assertSee('data-strip-state="ok"', false)
            ->assertSee(__('credit.strip.no_limit'));

        $this->overdueInvoice();
        $this->actingAs($this->finance)->get(route('crm.clients.show', $this->annualClient))
            ->assertSee('data-strip-state="blocked"', false)
            ->assertSee(__('credit.strip.blocked'));

        // Every tab, not just Moliya.
        Livewire::actingAs($this->finance)->test(CompanyCard::class, ['company' => $this->annualClient])
            ->call('setTab', 'contacts')->assertSee('data-finance-strip', false)->assertSee('data-action="open-finance"', false);
    }

    // Carried fixes

    public function test_the_archive_hint_lists_every_blocking_type(): void
    {
        $words = [
            'uz' => ['taqsimlanmagan toʻlovlar', 'qaytarishlar', 'manfiy'],
            'ru' => ['нераспределённых платежей', 'возвратов', 'отрицательного'],
            'en' => ['unallocated payments', 'refunds', 'negative'],
        ];

        foreach ($words as $locale => $expected) {
            foreach ($expected as $word) {
                $this->assertStringContainsString($word, __('companies.archive.hint', [], $locale), $locale);
            }
        }
    }

    public function test_english_credit_reasons_say_uzs(): void
    {
        foreach (['over_limit', 'no_credit', 'overdue'] as $key) {
            $text = __('credit.block.'.$key, [], 'en');
            $this->assertStringContainsString('UZS', $text, $key);
            $this->assertStringNotContainsString('soʻm', $text, $key);
        }
    }

    public function test_the_editor_header_summary_columns_follow_the_card_width(): void
    {
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]]);

        $this->actingAs($this->operator)->get(route('crm.orders.edit', $order))->assertOk()
            ->assertSee('class="@container rounded-[14px] border border-line bg-white px-4 py-3 sm:px-4.5" aria-labelledby="header-summary-title"', false)
            ->assertSee('@4xl:grid-cols-[repeat(3,minmax(0,auto)_1fr)]', false)
            ->assertDontSee('sm:grid-cols-[repeat(3,minmax(0,auto)_1fr)]', false);
    }

    public function test_the_payments_list_header_leaves_room_for_the_uz_unallocated_column(): void
    {
        $this->confirmedPayment(1_000_000);

        $this->actingAs($this->finance)->get(route('crm.payments'))->assertOk()
            ->assertSee('<col class="w-[15%]"><col class="w-[9%]"><col class="w-[20%]"><col class="w-[13%]"><col class="w-[15%]">', false);
    }
}
