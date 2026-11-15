<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Services\Documents\DeliveryNote;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The delivery note (S10 F33) as a print view and a PDF: DeliveryPolicy::print (deliveries.manage, or the assigned
 * courier for a delivery in their scope; out of scope = 404). Cancelled deliveries are printed only by managers,
 * with a watermark.
 */
class DeliveryDocumentController extends Controller
{
    public function print(Delivery $delivery): Response
    {
        $this->authorizeNote($delivery);

        return response(DeliveryNote::inLanguage($delivery, fn (): string => view('delivery-document.note', DeliveryNote::data($delivery))->render()));
    }

    public function pdf(Delivery $delivery): Response
    {
        $this->authorizeNote($delivery);

        return DeliveryNote::pdf($delivery);
    }

    private function authorizeNote(Delivery $delivery): void
    {
        Gate::authorize('print', $delivery);
    }
}
