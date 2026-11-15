<?php

namespace App\Livewire\Crm\Orders;

use App\Livewire\Crm\Orders\Concerns\EditsOrderHeader;
use App\Models\Order;
use App\Services\Documents\OrderWorkflow;
use App\Services\Documents\TransitionNotAllowed;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * New order, step 1 "Order header" (user decisions 2026-10-21, the same flow as New offer): a plain form, no
 * document panel. "Continue to lines" validates and, in one transaction, creates the numbered 'new' order and
 * assigns its sales contract, then returns the order's editor URL (step 2). The page replaces the create URL in the
 * history, so Back never returns to a blank form. The client can't change after this.
 */
#[Layout('layouts::crm')]
class Create extends Component
{
    use EditsOrderHeader;

    public function mount(): void
    {
        $this->authorize('create', Order::class);

        // From the company card's "New order" (S8): the client filled in (ignored unless an active client).
        if (ctype_digit((string) request()->query('company'))) {
            $this->selectClient((int) request()->query('company'));
        }
    }

    /**
     * Validate step 1 and create the order. Returns the order's editor URL (step 2), or null when refused.
     */
    public function continueToLines(OrderWorkflow $workflow): ?string
    {
        $this->authorize('create', Order::class);
        $this->validate($this->headerRules());

        try {
            $order = $workflow->createDirect(auth()->user(), $this->headerForWorkflow());
        } catch (TransitionNotAllowed $exception) {
            $this->addError('transition', $exception->getMessage());

            return null;
        }

        session()->flash('order_created', $order->id);

        return route('crm.orders.edit', $order);
    }

    /**
     * Whether a field was changed: only then does leaving ask "Discard this new order?".
     */
    public function isTouched(): bool
    {
        return $this->companyId !== null || $this->languageChosen || trim($this->notes) !== '';
    }

    public function render(): View
    {
        return view('livewire.crm.orders.create')->title(__('orders.new'));
    }
}
