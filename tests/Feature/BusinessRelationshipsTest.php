<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\ServiceTicketType;
use App\Enums\StatusChangeSource;
use App\Models\ClientInvoice;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\DeliveryItem;
use App\Models\DocumentStatusHistory;
use App\Models\Equipment;
use App\Models\GoodsReceipt;
use App\Models\Offer;
use App\Models\OfferItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ServiceTicket;
use App\Models\SupplierInvoice;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessRelationshipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_items_resolve_their_product_and_order(): void
    {
        $product = Product::factory()->equipment()->create();
        $order = Order::factory()->create();
        $item = OrderItem::factory()->for($order)->for($product)->create(['qty' => 2]);

        $this->assertTrue($order->items->first()->is($item));
        $this->assertTrue($order->items->first()->product->is($product));
        $this->assertTrue($item->order->is($order));
        $this->assertSame($product->sku, $item->sku);
        $this->assertEquals(2 * (float) $product->base_price, (float) $item->line_total);
    }

    public function test_order_created_from_an_offer_links_both_ways_and_direct_orders_have_no_offer(): void
    {
        $offer = Offer::factory()->accepted()->create();
        $offerItem = OfferItem::factory()->for($offer)->create();
        $order = Order::factory()->fromOffer($offer)->accepted()->create();
        $orderItem = OrderItem::factory()->for($order)->create(['offer_item_id' => $offerItem->id, 'product_id' => $offerItem->product_id]);
        $directOrder = Order::factory()->create();

        $this->assertTrue($order->offer->is($offer));
        $this->assertTrue($offer->order->is($order));
        $this->assertTrue($orderItem->offerItem->is($offerItem));
        $this->assertSame(OrderStatus::Accepted, $order->status);
        $this->assertNull($directOrder->offer);
    }

    public function test_order_deliveries_track_quantities_per_order_line(): void
    {
        $order = Order::factory()->accepted()->create();
        $line = OrderItem::factory()->for($order)->create(['qty' => 10]);
        $first = Delivery::factory()->for($order)->delivered()->create();
        $second = Delivery::factory()->for($order)->partial()->create();
        DeliveryItem::factory()->for($first)->for($line)->create(['qty' => 6, 'qty_accepted' => 6]);
        DeliveryItem::factory()->for($second)->for($line)->create(['qty' => 3, 'qty_accepted' => 2]);

        $this->assertCount(2, $order->deliveries);
        $this->assertTrue($order->deliveries->first()->items->first()->orderItem->is($line));
        $this->assertEquals(9, $line->deliveryItems()->sum('qty'));
        $this->assertTrue($first->order->is($order));
        $this->assertSame($order->company_id, $first->company_id);
    }

    public function test_purchase_order_has_goods_receipts_and_supplier_invoices(): void
    {
        $purchaseOrder = PurchaseOrder::factory()->imported('USD', 12650)->sent()->create();
        $poLine = PurchaseOrderItem::factory()->for($purchaseOrder)->create(['qty' => 4]);
        $receipt = GoodsReceipt::factory()->for($purchaseOrder)->posted()->create();
        $receiptLine = $receipt->items()->create(['purchase_order_item_id' => $poLine->id, 'product_id' => $poLine->product_id, 'qty_received' => 4]);
        $invoice = SupplierInvoice::factory()->inCurrency('USD', 12680)->create([
            'company_id' => $purchaseOrder->company_id,
            'purchase_order_id' => $purchaseOrder->id,
        ]);

        $this->assertTrue($purchaseOrder->goodsReceipts->first()->is($receipt));
        $this->assertTrue($receipt->purchaseOrder->is($purchaseOrder));
        $this->assertTrue($receiptLine->purchaseOrderItem->is($poLine));
        $this->assertTrue($poLine->goodsReceiptItems->first()->is($receiptLine));
        $this->assertTrue($invoice->purchaseOrder->is($purchaseOrder));
        $this->assertTrue($purchaseOrder->supplierInvoices->first()->is($invoice));
        $this->assertSame('USD', $purchaseOrder->currency);
        $this->assertSame('12650.000000', $purchaseOrder->exchange_rate);
        $this->assertSame('USD', $invoice->currency);
    }

    public function test_back_to_back_purchase_line_points_at_the_client_order_line(): void
    {
        $orderLine = OrderItem::factory()->backorder()->create();
        $poLine = PurchaseOrderItem::factory()->create(['order_item_id' => $orderLine->id, 'product_id' => $orderLine->product_id]);

        $this->assertTrue($poLine->orderItem->is($orderLine));
        $this->assertTrue($orderLine->purchaseOrderItems->first()->is($poLine));
        $this->assertTrue($orderLine->is_backorder);
    }

    public function test_one_payment_can_be_allocated_across_several_client_invoices(): void
    {
        $company = Company::factory()->create();
        $payment = Payment::factory()->confirmed()->for($company)->create(['amount' => 15_000_000]);
        $firstInvoice = ClientInvoice::factory()->issued()->for($company)->create(['total' => 10_000_000]);
        $secondInvoice = ClientInvoice::factory()->issued()->for($company)->create(['total' => 8_000_000]);

        PaymentAllocation::factory()->for($payment)->toInvoice($firstInvoice)->create(['amount' => 10_000_000]);
        PaymentAllocation::factory()->for($payment)->toInvoice($secondInvoice)->create(['amount' => 5_000_000]);

        $this->assertCount(2, $payment->allocations);
        $this->assertTrue($payment->allocations->first()->allocatable->is($firstInvoice));
        $this->assertEqualsCanonicalizing([$firstInvoice->id, $secondInvoice->id], $payment->clientInvoices->pluck('id')->all());
        $this->assertEquals(5_000_000, $secondInvoice->payments->first()->pivot->amount);
        $this->assertEquals(5_000_000, $secondInvoice->allocations()->sum('amount'));
    }

    public function test_outgoing_payment_allocates_to_a_supplier_invoice(): void
    {
        $invoice = SupplierInvoice::factory()->approved()->inCurrency('USD', 12680)->create(['total' => 2000]);
        $payment = Payment::factory()->outgoing()->confirmed()->create([
            'company_id' => $invoice->company_id, 'amount' => 1000, 'currency' => 'USD', 'exchange_rate' => 12710,
        ]);

        $payment->supplierInvoices()->attach($invoice->id, ['amount' => 1000]);

        $this->assertTrue($invoice->payments->first()->is($payment));
        $this->assertTrue($payment->allocations->first()->allocatable->is($invoice));
        $this->assertCount(0, $payment->clientInvoices);
    }

    public function test_equipment_carries_its_service_history(): void
    {
        $company = Company::factory()->create();
        $unit = Equipment::factory()->soldTo($company)->create();
        $repair = ServiceTicket::factory()->for($company)->create(['equipment_id' => $unit->id]);
        $preSale = ServiceTicket::factory()->preSale()->create();

        $this->assertTrue($unit->serviceTickets->first()->is($repair));
        $this->assertTrue($repair->equipment->is($unit));
        $this->assertTrue($unit->company->is($company));
        $this->assertSame(ServiceTicketType::PreSale, $preSale->type);
        $this->assertNull($preSale->company_id);
        $this->assertTrue($preSale->equipment->condition->value === 'refurbished');
    }

    public function test_status_history_is_polymorphic_over_ulid_and_bigint_records(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->create();
        $tender = Tender::factory()->create();

        DocumentStatusHistory::factory()->forDocument($order)->create(['from_status' => 'new', 'to_status' => 'accepted', 'user_id' => $user->id]);
        DocumentStatusHistory::factory()->forDocument($tender)->create(['to_status' => 'preparing', 'source' => StatusChangeSource::System]);

        $entry = $order->statusHistory->sole();
        $this->assertSame('accepted', $entry->to_status);
        $this->assertSame($order->id, $entry->documentable_id);
        $this->assertTrue($entry->documentable->is($order));
        $this->assertTrue($entry->user->is($user));
        $this->assertCount(1, $tender->statusHistory);
        $this->assertTrue($tender->statusHistory->first()->documentable->is($tender));
    }

    public function test_company_contacts_and_document_ownership(): void
    {
        $manager = User::factory()->create();
        $company = Company::factory()->clientAndSupplier()->managedBy($manager)->create();
        $contact = User::factory()->create();
        $company->contacts()->attach($contact->id, ['position' => 'Direktor', 'is_primary' => true]);
        $otherCompany = Company::factory()->create();
        $contact->companies()->attach($otherCompany->id);
        $order = Order::factory()->for($company)->create();

        $this->assertTrue($company->contacts->first()->pivot->is_primary);
        $this->assertCount(2, $contact->companies);
        $this->assertTrue($company->is_client && $company->is_supplier);
        $this->assertSame($manager->id, $order->manager_id);
        $this->assertTrue($order->manager->is($manager));
        $this->assertTrue($manager->managedCompanies->first()->is($company));
        $this->assertTrue($manager->managedOrders->first()->is($order));
    }

    public function test_compatibility_links_consumables_and_device_models_both_ways(): void
    {
        $printer = Product::factory()->equipment()->create();
        $toner = Product::factory()->consumable()->create();
        $toner->compatibleModels()->attach($printer->id);

        $this->assertTrue($toner->compatibleModels->first()->is($printer));
        $this->assertTrue($printer->compatibleSupplies->first()->is($toner));
    }
}
