<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Offer;
use App\Services\Documents\OfferDocument;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The customer document from the CRM (addendum A6): print view and PDF, any status, for whoever may view
 * the offer (offers.view + OfferPolicy scope; out of scope = 404). Drafts carry a DRAFT watermark, rejected
 * and expired offers a status watermark. Same partial as the customer link, so no internal data shows.
 */
class OfferDocumentController extends Controller
{
    public function print(Offer $offer): Response
    {
        Gate::authorize('view', $offer);

        // Rendered here, inside the offer's language; a lazily rendered view would use the viewer's.
        return response(OfferDocument::inLanguage($offer, fn (): string => view('offer-document.print', OfferDocument::data($offer))->render()));
    }

    public function pdf(Offer $offer): Response
    {
        Gate::authorize('view', $offer);

        return OfferDocument::pdf($offer);
    }
}
