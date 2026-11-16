<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Services\Documents\PurchaseOrderDocument;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Gate;

/**
 * The PO for the supplier (print view and PDF, S12 G35): a priced document, so only for roles that see PO money (D2;
 * others get 403). The receiving sheet (G36) for anyone who may view the receipt (no prices).
 */
class PurchaseOrderDocumentController extends Controller
{
    public function print(PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('view', $purchaseOrder);
        Gate::authorize('viewMoney', $purchaseOrder);

        return response(PurchaseOrderDocument::inLanguage($purchaseOrder, fn (): string => view('purchase-order-document.print', PurchaseOrderDocument::data($purchaseOrder))->render()));
    }

    public function pdf(PurchaseOrder $purchaseOrder): Response
    {
        Gate::authorize('view', $purchaseOrder);
        Gate::authorize('viewMoney', $purchaseOrder);

        return PurchaseOrderDocument::pdf($purchaseOrder);
    }

    public function receivingSheet(GoodsReceipt $receipt): Response
    {
        Gate::authorize('view', $receipt);
        $data = PurchaseOrderDocument::sheetData($receipt);
        $previous = App::getLocale();
        App::setLocale($data['locale']);

        try {
            return response(view('purchase-order-document.receiving', $data)->render());
        } finally {
            App::setLocale($previous);
        }
    }
}
