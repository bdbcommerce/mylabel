<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\ClientInvoice;
use App\Services\Documents\InvoiceDocument;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The customer-facing invoice from the CRM (S11 spec §3.4): print view and PDF, from issue on (no draft PDF, Q3), for
 * whoever may view the invoice (client-invoices.view + scope; out of scope = 404). Cancelled ones carry a watermark.
 */
class InvoiceDocumentController extends Controller
{
    public function print(ClientInvoice $invoice): Response
    {
        Gate::authorize('print', $invoice);

        // Rendered here, inside the invoice's language; a lazily rendered view would use the viewer's.
        return response(InvoiceDocument::inLanguage($invoice, fn (): string => view('invoice-document.print', InvoiceDocument::data($invoice))->render()));
    }

    public function pdf(ClientInvoice $invoice): Response
    {
        Gate::authorize('print', $invoice);

        return InvoiceDocument::pdf($invoice);
    }
}
