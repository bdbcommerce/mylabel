<?php

namespace App\Livewire\Crm\Concerns;

use App\Models\ClientInvoice;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\ServiceTicket;
use App\Services\Documents\DeliveryAlreadyBilled;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\Documents\TransitionNotAllowed;

/**
 * "Create invoice" (S11 spec §3.3) from the order panel, the delivery page / quick view and the "To be invoiced" queue:
 * creates the draft under lock and opens it (no confirm: a draft can be deleted). Lost race ("DLV-… is already on
 * INV-…"): nothing is created and the conflict is shown with a link. client-invoices.manage only; the order (or the
 * delivery) must be one the user can open, else 404.
 */
trait CreatesClientInvoices
{
    public ?string $invoiceConflict = null;

    public ?string $invoiceConflictId = null;

    public function createDeliveryInvoice(InvoiceWorkflow $workflow, string $deliveryId): void
    {
        $this->authorize('create', ClientInvoice::class);
        $delivery = Delivery::query()->with('order')->find($deliveryId);

        abort_if($delivery === null || ! ($delivery->order?->isVisibleTo(auth()->user()) || $delivery->isVisibleTo(auth()->user())), 404);

        $this->runInvoiceCreate(fn (): ClientInvoice => $workflow->createForDelivery($delivery, auth()->user()));
    }

    public function createServicesInvoice(InvoiceWorkflow $workflow, string $orderId): void
    {
        $this->authorize('create', ClientInvoice::class);
        $order = Order::query()->find($orderId);

        abort_if($order === null || ! $order->isVisibleTo(auth()->user()), 404);

        $this->runInvoiceCreate(fn (): ClientInvoice => $workflow->createForServices($order, auth()->user()));
    }

    /**
     * S14: "Create invoice" for a paid service ticket (the queue now; the ticket page in Part B).
     */
    public function createTicketInvoice(InvoiceWorkflow $workflow, string $ticketId): void
    {
        $this->authorize('create', ClientInvoice::class);
        $ticket = ServiceTicket::query()->find($ticketId);

        abort_if($ticket === null || ! $ticket->isVisibleTo(auth()->user()), 404);

        $this->runInvoiceCreate(fn (): ClientInvoice => $workflow->createForServiceTicket($ticket, auth()->user()));
    }

    /**
     * @param  callable(): ClientInvoice  $create
     */
    private function runInvoiceCreate(callable $create): void
    {
        $this->invoiceConflict = null;
        $this->invoiceConflictId = null;

        try {
            $invoice = $create();
        } catch (DeliveryAlreadyBilled $exception) {
            $this->invoiceConflict = $exception->getMessage();
            $this->invoiceConflictId = $exception->invoice->id;

            return;
        } catch (TransitionNotAllowed $exception) {
            $this->invoiceConflict = $exception->getMessage();

            return;
        }

        session()->flash('status', __('invoices.flash.created'));
        $this->redirectRoute('crm.invoices.show', $invoice);
    }
}
