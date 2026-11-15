<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Documents\OrderDocument;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The customer-facing order document from the CRM: print view and PDF, any status, for whoever may view the order
 * (orders.view + OrderPolicy scope; out of scope = 404). Finance prints too. Cancelled orders carry a watermark.
 */
class OrderDocumentController extends Controller
{
    public function print(Order $order): Response
    {
        Gate::authorize('view', $order);

        // Rendered here, inside the order's language; a lazily rendered view would use the viewer's.
        return response(OrderDocument::inLanguage($order, fn (): string => view('order-document.print', OrderDocument::data($order))->render()));
    }

    public function pdf(Order $order): Response
    {
        Gate::authorize('view', $order);

        return OrderDocument::pdf($order);
    }
}
