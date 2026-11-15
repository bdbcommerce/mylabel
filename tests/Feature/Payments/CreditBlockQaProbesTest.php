<?php

namespace Tests\Feature\Payments;

use App\Enums\OrderStatus;
use App\Livewire\Crm\Orders\Form;
use App\Livewire\Crm\Orders\Show;
use App\Models\ClientInvoice;
use App\Models\User;
use App\Services\Documents\CreditBlocked;
use App\Services\Documents\OrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * QA probes for S11 Part C: direct Livewire calls of the credit commands by roles that must not have them, and the
 * paths that must never be blocked.
 */
class CreditBlockQaProbesTest extends TestCase
{
    use PaymentFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrders();
        Queue::fake();
        $this->printer->stockBalances()->update(['on_hand' => 50]);
    }

    private function overdueInvoice(): ClientInvoice
    {
        $invoice = $this->issued();
        $invoice->forceFill(['due_date' => today()->subDays(3)])->save();

        return $invoice->fresh();
    }

    public function test_viewers_and_sales_managers_cannot_accept_anyway_by_a_direct_call(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);

        foreach ([$this->salesManager, $this->operator] as $user) {
            Livewire::actingAs($user)->test(Form::class, ['order' => $order])
                ->call('acceptOverCredit', '', 'please')
                ->assertForbidden();
        }

        // The other sales manager can't even see it.
        $this->actingAs($this->otherManager)->get(route('crm.orders.show', $order))->assertNotFound();

        $this->assertSame(OrderStatus::New, $order->fresh()->status);
        $this->assertNull($order->fresh()->credit_override_by);
    }

    public function test_finance_cannot_ask_itself_and_a_plain_accept_by_admin_is_still_blocked(): void
    {
        $this->overdueInvoice();
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->salesManager);

        Livewire::actingAs($this->finance)->test(Show::class, ['order' => $order])
            ->call('askFinance', '')
            ->assertForbidden();

        try {
            app(OrderWorkflow::class)->accept($order, $this->admin);
            $this->fail('Admin accept was not blocked.');
        } catch (CreditBlocked) {
            $this->assertSame(OrderStatus::New, $order->fresh()->status);
        }
    }

    public function test_a_second_admin_may_override_an_order_the_first_admin_created(): void
    {
        $this->overdueInvoice();
        $second = User::factory()->create()->assignRole('admin');
        $order = $this->newOrder($this->annualClient, [[$this->toner, 1]], $this->admin);

        app(OrderWorkflow::class)->acceptOverCredit($order, $second, 'Director agreed by phone');

        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        $this->assertSame($second->id, $order->fresh()->credit_override_by);
    }
}
