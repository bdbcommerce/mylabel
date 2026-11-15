<?php

namespace Tests\Feature\Invoices;

use App\Models\ClientInvoice;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Documents\DeliveryWorkflow;
use App\Services\Documents\InvoiceWorkflow;
use App\Services\Documents\OrderWorkflow;
use Tests\Feature\Orders\OrderFixtures;

/**
 * S11 invoices on top of OrderFixtures: a mixed accepted order (printer ×3 + setup service), completed deliveries
 * with chosen accepted quantities, and invoices made / issued through InvoiceWorkflow by finance.
 */
trait InvoiceFixtures
{
    use OrderFixtures;

    protected function workflow(): InvoiceWorkflow
    {
        return app(InvoiceWorkflow::class);
    }

    /**
     * Accepted: printer ×3 (5 in stock) and the setup service ×1 (250 000).
     */
    protected function mixedOrder(?Order $order = null): Order
    {
        return $order ?? $this->acceptedOrder($this->annualClient, [[$this->printer, 3], [$this->service, 1]]);
    }

    /**
     * Ship $qty of $product on a new delivery and complete it with $accepted accepted.
     */
    protected function deliver(Order $order, Product $product, float $qty, ?float $accepted = null): Delivery
    {
        $deliveries = app(DeliveryWorkflow::class);
        $line = $order->items()->where('product_id', $product->id)->value('id');
        $delivery = $deliveries->create($order->fresh(), $this->operator, ['lines' => [['order_item_id' => $line, 'qty' => $qty]], 'method' => 'pickup'])['delivery'];
        $item = $delivery->items->sole();
        $accepted ??= $qty;

        return $deliveries->complete($delivery, $this->operator, ['recipient_name' => 'Dilshod', 'accepted' => [$item->id => $accepted]]
            + ($accepted < $qty ? ['reason_code' => 'damaged'] : []))->fresh();
    }

    protected function serviceOnlyOrder(): Order
    {
        $order = $this->acceptedOrder($this->annualClient, [[$this->service, 2]]);

        return app(OrderWorkflow::class)->complete($order, $this->operator)->fresh();
    }

    protected function issuedInvoice(Delivery $delivery, ?User $actor = null): ClientInvoice
    {
        $actor ??= $this->finance;
        $draft = $this->workflow()->createForDelivery($delivery, $actor);

        return $this->workflow()->issue($draft, $actor)->fresh();
    }
}
