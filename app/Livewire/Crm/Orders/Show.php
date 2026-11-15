<?php

namespace App\Livewire\Crm\Orders;

use App\Enums\OrderStatus;
use App\Livewire\Crm\Concerns\CreatesClientInvoices;
use App\Livewire\Crm\Orders\Concerns\OrderPanelActions;
use App\Models\Order;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * One order: lines on the left (read-only, with backorder flags and stock from Accepted on); the panel holds the
 * commands the user may take now (OrderPanelActions, shared with the editor and the list's quick view), details
 * (contract, source, 1C), stock, totals and history. A new order opens its editor instead for anyone who may edit
 * it (finance views it here, read-only).
 */
#[Layout('layouts::crm')]
class Show extends Component
{
    use CreatesClientInvoices;
    use OrderPanelActions;

    public Order $order;

    public function mount(Order $order): void
    {
        $this->authorize('view', $order);
        $this->order = $order;

        if ($order->status === OrderStatus::New && auth()->user()->can('update', $order)) {
            $this->redirectRoute('crm.orders.edit', $order);

            return;
        }

        $this->notice = session('status');
    }

    protected function panelOrder(): ?Order
    {
        return $this->order;
    }

    public function render(): View
    {
        $this->order->loadMissing(['company', 'contact', 'manager', 'creator', 'priceAgreement', 'priceType', 'salesContract', 'deliveryAddress', 'offer']);
        $this->order->load([
            'items.product', 'items.reservations.warehouse',
            'statusHistory' => fn ($query) => $query->with('user:id,name')->oldest('created_at')->oldest('id'),
        ]);

        return view('livewire.crm.orders.show')->title($this->order->number);
    }
}
