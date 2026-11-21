{{--
    "Qatorlar va solishtirish" (spec §3.2, screen 3/5): one row per line — product (+ the supplier's text) and PO line,
    qty with received-not-invoiced, price vs PO, line total, result chip (stored match state). While $editing the name
    is a button that opens the line dialog; otherwise it expands the details (ordered / received / invoiced / VAT).
    Values come from the page's lines (unsaved edits show at once); the result is the last server check.
--}}
@php($items = $invoice->items->keyBy('line_no'))
@php($money = fn ($value) => \App\Services\Documents\OfferDocument::money($value))
@php($qty = fn ($value) => \App\Services\Documents\OfferDocument::quantity($value))
@php($tone = fn ($state) => match ($state?->value) { 'matched', 'price_below' => 'ok', 'unmatched' => 'warn', null => 'muted', default => 'bad' })
@php($poCount = collect($lines)->pluck('purchase_order_item_id')->filter()->map(fn ($id) => $this->poLines[(int) $id]['po'] ?? null)->filter()->unique()->count())
<section class="@container overflow-hidden rounded-[14px] border border-line bg-white" aria-labelledby="si-lines-title" id="si-lines" tabindex="-1" data-lines>
    <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
        <h2 id="si-lines-title" class="text-[15px] font-bold">{{ __('supplier_invoices.ui.lines.title') }}</h2>
        <span class="text-ink-soft">{{ count($lines) }}</span>
        @if ($poCount > 1)<span class="ml-auto text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.lines.several_pos', ['count' => $poCount]) }}</span>@endif
    </div>
    @if ($lines === [])
        <p class="px-4 py-6 text-center text-sm text-ink-soft">{{ __('supplier_invoices.ui.lines.none') }}</p>
    @else
        <ul class="divide-y divide-line">
            @foreach ($lines as $index => $line)
                @php($item = $items[$line['line_no']] ?? null)
                @php($po = $line['purchase_order_item_id'] !== '' ? ($this->poLines[(int) $line['purchase_order_item_id']] ?? null) : null)
                @php($expense = $line['goods_receipt_expense_id'] !== '' ? ($this->expenses[(int) $line['goods_receipt_expense_id']] ?? $item?->goodsReceiptExpense) : null)
                @php($isExpense = $line['line_type'] === 'expense')
                @php($product = $line['product_id'] ? ($item?->product_id === $line['product_id'] ? $item->product : \App\Models\Product::withTrashed()->find($line['product_id'])) : null)
                @php($unitPrice = (float) $line['qty'] > 0 ? (float) $line['line_total'] / (float) $line['qty'] : 0)
                @php($issues = collect((array) ($item?->match_issues ?? [])))
                @php($hasLineError = $errors->has("lines.{$index}"))
                <li wire:key="si-line-{{ $line['line_no'] }}" x-data="{ open: false }" @class(['px-4 py-3', 'bg-bad-bg/40' => $hasLineError]) data-line="{{ $line['line_no'] }}">
                    <div class="grid gap-x-4 gap-y-1 @3xl:grid-cols-[minmax(0,2.4fr)_minmax(0,1fr)_minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1.2fr)] @3xl:items-start">
                        <div class="min-w-0">
                            @if ($editing)
                                <button type="button" wire:click="openLine({{ $index }})" id="si-line-btn-{{ $index }}" class="cursor-pointer text-left font-semibold text-primary hover:underline" data-line-open="{{ $index }}">
                                    <span class="text-ink-soft">{{ $line['line_no'] }} ·</span> {{ $isExpense ? __('supplier_invoices.line_type.expense') : ($product?->name ?? __('supplier_invoices.ui.lines.no_product')) }}
                                </button>
                            @else
                                <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" class="cursor-pointer text-left font-semibold hover:underline">
                                    <span class="text-ink-soft">{{ $line['line_no'] }} ·</span> {{ $isExpense ? __('supplier_invoices.line_type.expense') : ($product?->name ?? __('supplier_invoices.ui.lines.no_product')) }}
                                </button>
                            @endif
                            @if ($product && $product->status === \App\Enums\ProductStatus::Archived)<x-crm.badge tone="muted">{{ __('supplier_invoices.ui.archived') }}</x-crm.badge>@endif
                            <span class="block text-[12px] text-ink-soft [overflow-wrap:anywhere]">
                                @if ($isExpense)
                                    {{ $expense ? __('supplier_invoices.ui.lines.expense_of', ['receipt' => $expense->goodsReceipt?->number, 'type' => $expense->type->label()]) : __('supplier_invoices.ui.lines.no_expense') }}
                                @else
                                    {{ $po ? $po['po'].' · '.$po['line_no'] : __('supplier_invoices.ui.lines.no_po_line') }}
                                @endif
                                · «{{ $line['raw_description'] ?: $line['name'] }}»
                            </span>
                        </div>
                        <div class="text-[13px] tabular-nums">
                            <span class="font-semibold">{{ $qty($line['qty']) }}</span> {{ $line['unit'] }}
                            @if ($po)<span class="block text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.lines.rni', ['qty' => $qty($po['rni'])]) }}</span>@endif
                        </div>
                        <div class="text-[13px] tabular-nums">
                            {{ $money($unitPrice) }}
                            @if ($po)<span class="block text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.lines.po_price', ['price' => $money($po['unit_price'])]) }}</span>@endif
                            @if ($isExpense && $expense)<span class="block text-[12px] text-ink-soft">{{ __('supplier_invoices.ui.lines.expense_amount', ['amount' => $money($expense->amount)]) }}</span>@endif
                        </div>
                        <div class="text-[13px] font-semibold tabular-nums">{{ $money($line['line_total']) }}</div>
                        <div class="flex flex-wrap gap-1">
                            @if ($item?->match_state)
                                <x-crm.badge :tone="$tone($item->match_state)" data-match="{{ $item->match_state->value }}">{{ $item->match_state->label() }}@if ($pct = $issues->firstWhere('code', 'price_below')['pct'] ?? $issues->firstWhere('code', 'price_far_below')['pct'] ?? $issues->firstWhere('code', 'price_above')['pct'] ?? null) {{ $pct }}@endif</x-crm.badge>
                            @endif
                        </div>
                    </div>
                    @error("lines.{$index}")<p class="mt-1 text-[12px] font-semibold text-bad-fg" role="alert">{{ $message }}</p>@enderror
                    @if (! $editing)
                        <dl x-show="open" x-cloak class="mt-2 grid grid-cols-[minmax(0,auto)_1fr] gap-x-4 gap-y-1 rounded-lg bg-canvas px-3 py-2 text-[12.5px]">
                            @if ($po)
                                <dt class="text-ink-soft">{{ __('supplier_invoices.ui.lines.ordered') }}</dt><dd>{{ $qty($po['ordered']) }}</dd>
                                <dt class="text-ink-soft">{{ __('supplier_invoices.ui.lines.received') }}</dt><dd>{{ $qty($po['received']) }}</dd>
                                <dt class="text-ink-soft">{{ __('supplier_invoices.ui.lines.invoiced_elsewhere') }}</dt><dd>{{ $qty($po['invoiced']) }}</dd>
                            @endif
                            <dt class="text-ink-soft">{{ __('supplier_invoices.ui.lines.vat') }}</dt>
                            <dd>{{ rtrim(rtrim($line['vat_rate'], '0'), '.') ?: '0' }}% · {{ $money($item?->vat_amount ?? 0) }}@if ($item?->vat_amount_read !== null) ({{ __('supplier_invoices.ui.lines.vat_read', ['amount' => $money($item->vat_amount_read)]) }})@endif</dd>
                            @foreach ($issues->reject(fn ($issue) => in_array($issue['code'], ['product_unlinked', 'line_unlinked'], true)) as $issue)
                                <dt class="text-ink-soft">{{ __('supplier_invoices.ui.lines.note') }}</dt><dd>{{ \App\Services\Documents\SupplierInvoiceMatcher::messages([$issue])[0] }}</dd>
                            @endforeach
                        </dl>
                    @endif
                </li>
            @endforeach
        </ul>
        <div class="flex flex-wrap gap-x-6 gap-y-1 border-t border-line px-4 py-3 text-[13px]" data-lines-total>
            <span>{{ __('supplier_invoices.ui.lines.sum') }} <b class="tabular-nums">{{ $money(collect($lines)->sum(fn ($line) => (float) $line['line_total'])) }}</b></span>
            @if ($invoice->declared_total !== null)<span>{{ __('supplier_invoices.ui.lines.on_document') }} <b class="tabular-nums">{{ $money($invoice->declared_total) }}</b></span>@endif
            <span class="text-ink-soft">{{ __('supplier_invoices.ui.lines.vat') }} {{ $money($invoice->vat_total) }}</span>
        </div>
    @endif
</section>
