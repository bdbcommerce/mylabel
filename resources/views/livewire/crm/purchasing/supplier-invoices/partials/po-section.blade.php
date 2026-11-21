{{--
    "Hisob-fakturalar" panel section on the PO page ($purchaseOrder) and the receipt page ($receipt) (spec screen 10,
    §3.7): every supplier invoice with a line on that PO's lines (rejected muted, last), amounts = that PO's part, and
    "Hisobga olingan n/m" (committed invoiced qty / ordered). On a receipt also the invoices billing its expenses. Only
    for supplier-invoices.view; nobody else sees invoice numbers here.
--}}
@if (auth()->user()->can('supplier-invoices.view'))
    @php($poId = $forReceipt !== null ? $forReceipt->purchase_order_id : $purchaseOrder->id)
    @php($poItemIds = \App\Models\PurchaseOrderItem::query()->where('purchase_order_id', $poId)->pluck('id'))
    @php($lines = \App\Models\SupplierInvoiceItem::query()->with('supplierInvoice')
        ->where(fn ($query) => $query->whereIn('purchase_order_item_id', $poItemIds)
            ->when($forReceipt !== null, fn ($query) => $query->orWhereIn('goods_receipt_expense_id', $forReceipt->expenses()->select('id'))))
        ->get())
    @php($groups = $lines->groupBy('supplier_invoice_id')->map(fn ($group) => ['invoice' => $group->first()->supplierInvoice, 'amount' => $group->sum(fn ($line) => (float) $line->line_total)])
        ->filter(fn ($row) => $row['invoice'] !== null)
        ->sortBy(fn ($row) => ($row['invoice']->status === \App\Enums\SupplierInvoiceStatus::Rejected ? '1' : '0').$row['invoice']->number))
    @php($ordered = (float) \App\Models\PurchaseOrderItem::query()->where('purchase_order_id', $poId)->sum('qty'))
    @php($invoiced = $lines->filter(fn ($line) => $line->purchase_order_item_id !== null && $line->supplierInvoice?->isCommitted())->sum(fn ($line) => (float) $line->qty))
    <x-crm.panel-section name="{{ $forReceipt !== null ? 'gr' : 'po' }}-supplier-invoices" :title="__('supplier_invoices.ui.po_section.title')">
        <div class="px-4 pb-4 text-sm sm:px-4.5 sm:text-[13px]" data-supplier-invoices>
            @unless ($forReceipt !== null)
                <p class="mb-2 text-ink-soft" data-invoiced-share>{{ __('supplier_invoices.ui.po_section.invoiced', ['done' => \App\Services\Documents\OfferDocument::quantity($invoiced), 'total' => \App\Services\Documents\OfferDocument::quantity($ordered)]) }}</p>
            @else
                <p class="mb-2 text-[12.5px] text-ink-soft">{{ __('supplier_invoices.ui.po_section.receipt_hint') }}</p>
            @endunless
            @if ($groups->isEmpty())
                <p class="text-ink-soft">{{ __('supplier_invoices.ui.po_section.none') }}</p>
            @else
                <ul class="divide-y divide-line">
                    @foreach ($groups as $row)
                        @php($si = $row['invoice'])
                        <li @class(['flex flex-wrap items-center justify-between gap-2 py-2', 'text-ink-soft' => $si->status === \App\Enums\SupplierInvoiceStatus::Rejected]) wire:key="si-row-{{ $si->id }}">
                            <a href="{{ route('crm.supplier-invoices.show', $si) }}" class="inline-flex min-h-11 items-center font-mono font-semibold text-primary hover:underline sm:min-h-0">{{ $si->number }}</a>
                            <span class="flex items-center gap-1.5">
                                <x-crm.badge :tone="$si->status->tone()">{{ $si->status->label() }}</x-crm.badge>
                                @if ($si->status !== \App\Enums\SupplierInvoiceStatus::Rejected)<span class="tabular-nums">{{ \App\Services\Documents\OfferDocument::money($row['amount']) }}</span>@endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </x-crm.panel-section>
@endif
